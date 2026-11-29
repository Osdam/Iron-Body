<?php

namespace Tests\Feature\Marketing;

use App\Models\Plan;
use App\Services\Marketing\Ultron\UltronCommercialCatalog;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Real loopback PostgreSQL sessions; no provider, WhatsApp or production DB. */
final class UltronCommercialCatalogPgConsistencyTest extends TestCase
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
        $this->assertSame('55432', (string) $db['port']);
        $this->assertStringStartsWith('ultron_studio_pt17_catalog_', $db['database']);
        $this->migrateDisposableDatabase();
    }

    private function requireDisposablePg(): void
    {
        if (config('database.default') !== 'pgsql') {
            $this->markTestSkipped('Requires a fresh dedicated ultron_studio_pt17_catalog_ loopback PostgreSQL database.');
        }
    }

    private function plan(): Plan
    {
        return Plan::create(['name' => 'Oferta sintética de concurrencia', 'price' => 65000,
            'duration_days' => 30, 'active' => true, 'sellable' => true,
            'benefits' => json_encode(['Beneficio sintético inicial']), 'access_mode' => 'entries', 'entry_credits' => 20]);
    }

    private function folder(): string
    {
        $folder = storage_path('test-results/pt17-coherencia-comercial-20261125/catalog-workers-'.Str::uuid());
        mkdir($folder, 0700, true);

        return $folder;
    }

    private function worker(string $mode, int $planId, string $folder): Process
    {
        $db = config('database.connections.pgsql');
        $env = ['APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'APP_DEBUG' => 'false',
            'APP_CONFIG_CACHE' => $folder.'/no-cached-config.php', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '',
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => '55432', 'DB_DATABASE' => $db['database'],
            'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => (string) ($db['password'] ?? ''),
            'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'META_ENABLED' => 'false',
            'MARKETING_AI_DRIVER' => 'fake'];

        return new Process([PHP_BINARY, base_path('tests/fixtures/marketing/catalog-consistency-worker.php'),
            $mode, (string) $planId, $folder], base_path(), $env, timeout: 15);
    }

    private function awaitReader(Process $reader, string $folder): array
    {
        $deadline = microtime(true) + 8;
        while (! is_file($folder.'/reader-held.json') && $reader->isRunning() && microtime(true) < $deadline) {
            usleep(10000);
        }
        $this->assertFileExists($folder.'/reader-held.json', 'The isolated reader did not acquire its bounded shared lock.');

        return json_decode(file_get_contents($folder.'/reader-held.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function releaseReader(Process $reader, string $folder): array
    {
        file_put_contents($folder.'/release-reader', 'release only the synthetic local reader');
        $reader->wait();
        $this->assertTrue($reader->isSuccessful(), $reader->getErrorOutput());

        return json_decode($reader->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_two_shared_readers_complete_while_the_first_transaction_stays_open(): void
    {
        $this->requireDisposablePg();
        $plan = $this->plan();
        $folder = $this->folder();
        $first = $this->worker('hold-reader', (int) $plan->id, $folder);
        $first->start();
        try {
            $held = $this->awaitReader($first, $folder);
            $second = $this->worker('read-once', (int) $plan->id, $folder);
            $second->mustRun();
            $other = json_decode($second->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('captured', $other['state']);
            $this->assertTrue($first->isRunning(), 'The second reader completed before releasing the first.');
            $this->assertFileDoesNotExist($folder.'/release-reader');
            $this->assertNotSame($held['backendPid'], $other['backendPid']);
            $this->assertSame($held['stamp'], $other['stamp']);
        } finally {
            $winner = $this->releaseReader($first, $folder);
        }
        $this->assertSame('released', $winner['state']);
        file_put_contents($folder.'/result.json', json_encode(['first' => $winner, 'second' => $other,
            'scope' => 'two actual shared catalogue readers, not a full conversational throughput certificate'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    public static function fields(): array
    {
        return ['price' => ['price'], 'benefits' => ['benefits'], 'WhatsApp eligibility' => ['sellable'],
            'validity' => ['duration_days'], 'access mode' => ['access_mode'], 'entry allowance' => ['entry_credits'],
            'allowed days' => ['access_days'], 'allowed hours' => ['access_windows'], 'class eligibility' => ['features']];
    }

    #[DataProvider('fields')]
    public function test_a_commercial_writer_waits_for_capture_then_changes_the_current_stamp(string $field): void
    {
        $this->requireDisposablePg();
        $plan = $this->plan();
        $initial = app(UltronCommercialCatalog::class)->capture();
        $stamp = UltronCommercialCatalog::stamp($initial);
        $folder = $this->folder();
        $reader = $this->worker('hold-reader', (int) $plan->id, $folder);
        $reader->start();
        try {
            $held = $this->awaitReader($reader, $folder);
            $writer = $this->worker('write-'.$field, (int) $plan->id, $folder);
            $writer->mustRun();
            $blocked = json_decode($writer->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('blocked', $blocked['state']);
            $this->assertSame('55P03', $blocked['sqlState']);
            $this->assertNotSame($held['backendPid'], $blocked['backendPid']);
            $this->assertGreaterThanOrEqual(200, $blocked['elapsedMs']);
            $this->assertSame($initial, app(UltronCommercialCatalog::class)->capture());
            $this->assertTrue($reader->isRunning());
        } finally {
            $released = $this->releaseReader($reader, $folder);
        }
        $this->assertSame('released', $released['state']);
        $writer = $this->worker('write-'.$field, (int) $plan->id, $folder);
        $writer->mustRun();
        $written = json_decode($writer->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('updated', $written['state']);
        $this->assertSame('catalog_changed', app(UltronCommercialCatalog::class)->assertCurrent($stamp));
        file_put_contents($folder.'/result.json', json_encode(['field' => $field, 'reader' => $released,
            'blockedWriter' => $blocked, 'writerAfterCommit' => $written,
            'scope' => 'existing-row shared-lock consistency; no claim that row locks prevent phantom inserts or changes after send'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }
}
