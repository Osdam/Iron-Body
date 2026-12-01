<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Models\UltronCanarySlot;
use App\Services\Marketing\Ultron\UltronDecideToken;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;

/** Real root commit races: two processes/PG sessions, fake Graph, no model. */
class UltronCommercialCommitPostgresConcurrencyTest extends TestCase
{
    use DatabaseMigrations;
    use PromptPublications;

    public function runDatabaseMigrations(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }
        $db = config('database.connections.pgsql');
        $this->assertSame('127.0.0.1', $db['host']);
        $this->assertSame('55432', (string) $db['port']);
        $this->assertStringStartsWith('ultron_studio_pt17_commit_', $db['database']);
        // Real signed /2 publications are append-only. Their down() correctly
        // refuses a downgrade: refresh only this dedicated DB before each test,
        // never disable that guard or roll back the publication chain.
        $this->beforeRefreshingDatabase();
        $this->refreshTestDatabase();
        $this->afterRefreshingDatabase();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'pgsql') {
            $this->markTestSkipped('Root commit concurrency requires disposable loopback PostgreSQL.');
        }
        config(['app.key' => 'base64:'.base64_encode(str_repeat('c', 32)),
            'marketing.ultron.enabled' => true, 'automation.internal_secret' => 'synthetic-commit-worker-secret',
            'meta.enabled' => false, 'marketing.ai.enabled' => true, 'marketing.ai.driver' => 'fake',
            'marketing.inbound.auto_analyze' => false, 'marketing.ultron.payment_links_enabled' => false,
            'marketing.ultron.studio_config' => 'canary', 'marketing.ultron.studio_prompts' => 'canary',
            'automation.rate_limits.marketing_ai' => 100000]);
        Http::preventStrayRequests();
        foreach ([[3, 'Plan Valera', 65000, ['Acceso al gimnasio']], [4, 'Plan Mensual', 80000, ['Acceso al gimnasio', 'Clases grupales']],
            [8, 'Élite', 180000, ['Acceso al gimnasio', 'Plan nutricional personalizado']]] as $i => [$id, $name, $price, $benefits]) {
            (new Plan)->forceFill(['id' => $id, 'name' => $name, 'price' => $price, 'duration_days' => 30,
                'active' => true, 'sellable' => true, 'sort_order' => $i, 'benefits' => json_encode($benefits),
                'features' => ['classes' => $id === 4]])->save();
        }
        $this->publicaEntrada('ultron-engine-config/2', self::parteV2('c0000000-0000-4000-8000-0000000000c9',
            ['persona.tone' => 'profesional', 'persona.maxChars' => 200]), null);
    }

    private function payload(int $number): array
    {
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '300000000'.$number,
            'meta_user_id' => '57300000000'.$number, 'name' => 'Synthetic root race '.$number, 'status' => MarketingLead::STATUS_NEW]);
        $conversation = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp',
            'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false]);
        $message = MarketingMessage::create(['conversation_id' => $conversation->id, 'direction' => 'inbound',
            'sender_type' => 'lead', 'body' => '¿Qué planes tienen?', 'meta_message_id' => 'wamid.root.synthetic.'.$number]);
        // Each isolated fixture process has its own explicit approved canary.
        // This is not an assertion that production permits multiple canaries.
        // The scope now lives in the shared database: one canary slot per conversation, kept side by side.
        DB::table('marketing_agent_settings')->where('id', 1)->update(['scope' => 'canary', 'general_activated_at' => null]);
        UltronCanarySlot::query()->create(['uuid' => (string) Str::uuid(), 'slot_no' => $number, 'conversation_id' => $conversation->id,
            'lead_id' => $lead->id, 'origin' => UltronCanarySlot::ORIGIN_MANUAL, 'pinned' => true, 'assigned_by_type' => 'system',
            'assigned_at' => now(), 'reason' => 'prueba']);
        $decide = $this->postJson('/api/internal/marketing/ai/decide', ['conversation_id' => $conversation->id,
            'message_id' => $message->id, 'prompt_contract' => 'ultron-prompts/1', 'generation_contract' => 'ultron-list-turn/1'],
            ['Authorization' => 'Bearer synthetic-commit-worker-secret'])->assertOk()->json();
        $token = app(UltronDecideToken::class)->peek($decide['decide_token'], $conversation->id, $message->id);
        $this->assertSame(9, $token['extra']['sp']['k']);
        $this->assertArrayHasKey('cc', $token['extra']);

        return ['source_type' => 'inbound_message', 'source_event_id' => $message->id, 'idempotency_key' => $message->meta_message_id,
            'conversation_id' => $conversation->id, 'decide_token' => $decide['decide_token'],
            'proposal' => ['strategy_goal' => 'resolve_objection', 'next_state' => 'GOAL_DISCOVERY', 'intent' => 'pricing_question',
                'reply_draft' => 'Estos son nuestros planes: {{LISTA_DE_PLANES}}', 'recommended_plan_id' => null,
                'main_barrier' => null, 'next_best_action' => 'answer', 'confidence' => .9, 'tools_requested' => []],
            'critic' => ['verdict' => 'pass', 'attempt' => 3, 'score' => .9, 'notes' => '', 'issues' => [], 'hard_fail' => null]];
    }

    private function folder(): string
    {
        $folder = storage_path('test-results/pt17-integral-local-20261125/root-commit-workers-'.Str::uuid());
        mkdir($folder, 0700, true);

        return $folder;
    }

    private function worker(string $mode, string $folder, array $payload): Process
    {
        $db = config('database.connections.pgsql');
        $process = new Process([PHP_BINARY, base_path('tests/fixtures/marketing/ultron-commercial-commit-worker.php'), $mode, $folder], base_path(),
            ['APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'APP_DEBUG' => 'false',
                'APP_CONFIG_CACHE' => $folder.'/no-cached-config.php', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '',
                'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $db['port'], 'DB_DATABASE' => $db['database'],
                'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => (string) ($db['password'] ?? ''),
                'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync'], timeout: 35);
        $process->setInput(json_encode($payload, JSON_THROW_ON_ERROR));

        return $process;
    }

    private function awaitFile(string $file, Process $process): array
    {
        $deadline = microtime(true) + 10;
        while (! is_file($file) && $process->isRunning() && microtime(true) < $deadline) {
            usleep(10000);
        }
        $this->assertFileExists($file, $process->getOutput().$process->getErrorOutput());

        return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }

    private function workerResult(Process $process): array
    {
        $process->wait();
        $this->assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function releaseWorkers(string $folder, Process ...$workers): void
    {
        file_put_contents($folder.'/release-first', 'release owned synthetic worker transaction');
        foreach ($workers as $worker) {
            if ($worker->isStarted() && $worker->isRunning()) {
                try {
                    $worker->wait();
                } finally {
                    // Never leave owned test sessions alive for another test.
                    if ($worker->isRunning()) {
                        $worker->stop(1);
                    }
                }
            }
        }
    }

    public function test_two_real_root_commits_of_the_same_source_register_and_send_only_one_reply(): void
    {
        $payload = $this->payload(1);
        $folder = $this->folder();
        $first = $this->worker('first', $folder, $payload);
        $second = $this->worker('second', $folder, $payload);
        $first->start();
        try {
            $holding = $this->awaitFile($folder.'/first-holding.json', $first);
            $this->assertSame(1, $holding['transaction_level']);
            $second->start();
            $entered = $this->awaitFile($folder.'/second-entered.json', $second);
            $this->assertSame('array', $entered['cache_store']);
            $this->assertNotSame($holding['backend_pid'], $entered['backend_pid']);
            $deadline = microtime(true) + 8;
            do {
                $waiting = DB::selectOne('SELECT wait_event_type FROM pg_stat_activity WHERE pid = ?', [$entered['backend_pid']]);
                if (($waiting->wait_event_type ?? null) === 'Lock' || ! $second->isRunning()) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            $this->assertSame('Lock', $waiting->wait_event_type ?? null, 'Second actual PG session must contend while the first transaction is open.');
        } finally {
            $this->releaseWorkers($folder, $first, $second);
        }
        $winner = $this->workerResult($first);
        $other = $this->workerResult($second);
        $this->assertSame(200, $winner['http_status']);
        $this->assertContains($other['http_status'], [409, 422]);
        $this->assertContains($other['code'], ['already_committed', 'stale_decision']);
        $this->assertSame(1, MarketingAiAction::count());
        $this->assertSame(1, MarketingMessage::where('direction', 'outbound')->count());
        $posts = file($folder.'/provider-posts.ndjson', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertCount(1, $posts);
        $this->assertSame(0, json_decode($posts[0], true)['transaction_level']);
        $this->assertSame($payload['source_event_id'], MarketingAiAction::sole()->source_event_id);
        file_put_contents($folder.'/result.json', json_encode(['scope' => 'same customer/source, real root commit with two independent PG sessions',
            'winner' => $winner, 'other' => $other, 'second_wait_event_type' => $waiting->wait_event_type,
            'actions' => MarketingAiAction::count(), 'outbounds' => MarketingMessage::where('direction', 'outbound')->count(),
            'provider_posts' => count($posts), 'provider_transaction_level' => json_decode($posts[0], true)['transaction_level']], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    public function test_distinct_customer_root_commits_progress_concurrently_without_cross_customer_state(): void
    {
        $one = $this->payload(1);
        $two = $this->payload(2);
        $folder = $this->folder();
        $first = $this->worker('first', $folder, $one);
        $second = $this->worker('second', $folder, $two);
        $first->start();
        try {
            $holding = $this->awaitFile($folder.'/first-holding.json', $first);
            $this->assertSame(1, $holding['transaction_level']);
            $second->start();
            $entered = $this->awaitFile($folder.'/second-entered.json', $second);
            $this->assertSame('array', $entered['cache_store']);
            $this->assertNotSame($holding['backend_pid'], $entered['backend_pid']);
            $second->setTimeout(12);
            $other = $this->workerResult($second);
            $this->assertSame(200, $other['http_status']);
            $this->assertTrue($first->isRunning(), 'The first action remains held until explicit release.');
            $this->assertFileDoesNotExist($folder.'/release-first');
            $this->assertSame(1, MarketingAiAction::count(), 'Only the second customer is committed while the first is held.');
            $this->assertSame($two['conversation_id'], MarketingAiAction::sole()->conversation_id);
        } finally {
            $this->releaseWorkers($folder, $first, $second);
        }
        $winner = $this->workerResult($first);
        $this->assertSame(200, $winner['http_status']);
        $this->assertSame(2, MarketingAiAction::count());
        $this->assertSame(2, MarketingMessage::where('direction', 'outbound')->count());
        foreach ([$one, $two] as $payload) {
            $action = MarketingAiAction::where('conversation_id', $payload['conversation_id'])->sole();
            $this->assertSame($payload['source_event_id'], $action->source_event_id);
            $outbound = MarketingMessage::where('conversation_id', $payload['conversation_id'])->where('direction', 'outbound')->sole();
            $this->assertSame($action->id, $outbound->metadata['ai_action_id']);
            $this->assertSame($outbound->id, $action->metadata['commercial_delivery_receipt']['message_id']);
            $conversation = MarketingConversation::find($payload['conversation_id']);
            $this->assertSame($payload['source_event_id'], $conversation->memory['last_user_question']['message_id']);
        }
        $posts = array_map(fn ($line) => json_decode($line, true), file($folder.'/provider-posts.ndjson', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $this->assertCount(2, $posts);
        $this->assertSame([0, 0], array_column($posts, 'transaction_level'));
        $this->assertCount(2, array_unique(array_column($posts, 'recipient_sha256')));
        file_put_contents($folder.'/result.json', json_encode(['scope' => 'distinct customers, second real root commit completed before first transaction release',
            'first' => $winner, 'second' => $other, 'actions' => MarketingAiAction::count(),
            'outbounds' => MarketingMessage::where('direction', 'outbound')->count(), 'provider_posts' => count($posts),
            'provider_transaction_levels' => array_column($posts, 'transaction_level')], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }
}
