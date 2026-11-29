<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Two actual OS processes/PG sessions, independent caches, no real provider. */
class OutboxPostgresConcurrencyTest extends TestCase
{
    use DatabaseMigrations {
        runDatabaseMigrations as private migrateDisposableDatabase;
    }

    public function runDatabaseMigrations(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }
        $db = config('database.connections.pgsql');
        $this->assertSame('127.0.0.1', $db['host']);
        $this->assertStringStartsWith('ultron_studio_', $db['database']);
        $this->migrateDisposableDatabase();
    }

    public function test_two_real_workers_cannot_both_send_one_message_even_with_independent_caches(): void
    {
        if (config('database.default') !== 'pgsql') {
            $this->markTestSkipped('Requires disposable local PostgreSQL and two committed sessions.');
        }
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound',
            'phone' => '3000000001', 'name' => 'Synthetic concurrent', 'status' => MarketingLead::STATUS_NEW]);
        $conversation = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp',
            'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false]);
        $message = MarketingMessage::create(['conversation_id' => $conversation->id,
            'direction' => 'outbound', 'sender_type' => 'ai', 'body' => 'Synthetic concurrent reply.',
            'status' => 'queued', 'metadata' => ['recipient' => '573000000001']]);
        $folder = storage_path('test-results/pt17-integral-local-20261125/delivery-workers-'.Str::uuid());
        mkdir($folder, 0700, true);
        $db = config('database.connections.pgsql');
        $env = ['APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'APP_DEBUG' => 'false',
            'APP_CONFIG_CACHE' => $folder.'/no-cached-config.php', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '',
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $db['port'], 'DB_DATABASE' => $db['database'],
            'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => (string) ($db['password'] ?? ''),
            'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync'];
        $make = static fn (string $mode): Process => new Process([PHP_BINARY,
            base_path('tests/fixtures/marketing/outbox-concurrency-worker.php'), (string) $message->id, $mode, $folder],
            base_path(), $env, timeout: 15);
        $first = $make('hold');
        $second = $make('second');
        $first->start();
        try {
            $deadline = microtime(true) + 8;
            while (! is_file($folder.'/first-entered') && $first->isRunning() && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($folder.'/first-entered', $first->getErrorOutput());
            $second->mustRun();
            $other = json_decode($second->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('delivery_in_progress', $other['result']['reason']);
            $this->assertFalse($other['result']['sent']);
        } finally {
            file_put_contents($folder.'/release-first', 'release synthetic response');
            $first->wait();
        }
        $this->assertTrue($first->isSuccessful(), $first->getErrorOutput());
        $winner = json_decode($first->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($winner['result']['sent']);
        $this->assertNotSame($winner['backendPid'], $other['backendPid']);
        $posts = file($folder.'/provider-posts.ndjson', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertCount(1, $posts);
        $this->assertSame(1, $message->fresh()->send_attempts);
        $this->assertSame($winner['result']['provider_message_id'], $message->fresh()->meta_message_id);
        file_put_contents($folder.'/result.json', json_encode(['providerPosts' => count($posts),
            'winner' => $winner, 'other' => $other], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }
}
