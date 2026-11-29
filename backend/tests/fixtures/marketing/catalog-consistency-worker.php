<?php

use App\Models\Plan;
use App\Services\Marketing\Ultron\UltronCommercialCatalog;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// Test-only process: fresh dedicated loopback PostgreSQL, no external I/O.
require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = config('database.connections.pgsql');
if (app()->environment() !== 'testing' || config('database.default') !== 'pgsql'
    || ($db['host'] ?? '') !== '127.0.0.1' || (string) ($db['port'] ?? '') !== '55432'
    || ! str_starts_with((string) ($db['database'] ?? ''), 'ultron_studio_pt17_catalog_')) {
    throw new RuntimeException('A dedicated disposable loopback catalogue database is required.');
}
config(['meta.enabled' => false, 'marketing.ai.driver' => 'fake']);
Http::preventStrayRequests();
Http::fake();
$mode = $argv[1] ?? '';
$id = (int) ($argv[2] ?? 0);
$folder = $argv[3] ?? '';
if ($id < 1 || ! in_array($mode, ['hold-reader', 'read-once', 'write-price', 'write-benefits', 'write-sellable', 'write-duration_days', 'write-access_mode', 'write-entry_credits', 'write-access_days', 'write-access_windows', 'write-features'], true)
    || ! is_dir($folder) || ! str_starts_with($folder, storage_path('test-results/pt17-coherencia-comercial-20261125/catalog-workers-'))) {
    throw new RuntimeException('Invalid synthetic catalogue fixture arguments.');
}
$pid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
$started = hrtime(true);
try {
    DB::beginTransaction();
    DB::statement("SET LOCAL lock_timeout = '350ms'");
    DB::statement("SET LOCAL statement_timeout = '3000ms'");
    if (str_starts_with($mode, 'write-')) {
        // Match the existing CRM writer's row-lock strength, not a synthetic
        // lock mode weaker than PlanController::lockedPlan().
        $plan = Plan::query()->whereKey($id)->lock('for no key update')->firstOrFail();
        $field = substr($mode, strlen('write-'));
        $value = match ($field) {
            'price' => ['price' => 87000],
            'benefits' => ['benefits' => json_encode(['Beneficio sintético actualizado'])],
            'sellable' => ['sellable' => false],
            'duration_days' => ['duration_days' => 45],
            'access_mode' => ['access_mode' => 'unlimited', 'entry_credits' => null],
            'entry_credits' => ['entry_credits' => 15],
            'access_days' => ['access_days' => [1, 3, 5]],
            'access_windows' => ['access_windows' => [['from' => '06:00', 'to' => '10:00']]],
            'features' => ['features' => ['classes' => true]],
        };
        $plan->forceFill($value)->save();
        DB::commit();
        echo json_encode(['state' => 'updated', 'backendPid' => $pid,
            'stamp' => UltronCommercialCatalog::stamp($app->make(UltronCommercialCatalog::class)->capture())], JSON_THROW_ON_ERROR)."\n";
        exit(0);
    }
    $snapshot = $app->make(UltronCommercialCatalog::class)->capture(lockRows: true);
    $out = ['state' => 'captured', 'backendPid' => $pid, 'stamp' => UltronCommercialCatalog::stamp($snapshot)];
    if ($mode === 'hold-reader') {
        file_put_contents($folder.'/reader-held.json', json_encode($out, JSON_THROW_ON_ERROR));
        $deadline = microtime(true) + 10;
        while (! is_file($folder.'/release-reader') && microtime(true) < $deadline) {
            usleep(10000);
        }
        if (! is_file($folder.'/release-reader')) {
            throw new RuntimeException('Synthetic shared-reader barrier expired.');
        }
        $out['state'] = 'released';
    }
    DB::commit();
    echo json_encode($out, JSON_THROW_ON_ERROR)."\n";
} catch (QueryException $e) {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    $sqlState = $e->errorInfo[0] ?? null;
    // Never print query bindings, credentials or exception text.
    echo json_encode(['state' => $sqlState === '55P03' ? 'blocked' : 'database_error',
        'backendPid' => $pid, 'sqlState' => $sqlState,
        'elapsedMs' => (int) round((hrtime(true) - $started) / 1000000)], JSON_THROW_ON_ERROR)."\n";
    exit($sqlState === '55P03' ? 0 : 2);
} catch (Throwable $e) {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    echo json_encode(['state' => 'fixture_error', 'errorClass' => get_class($e), 'backendPid' => $pid], JSON_THROW_ON_ERROR)."\n";
    exit(2);
}
