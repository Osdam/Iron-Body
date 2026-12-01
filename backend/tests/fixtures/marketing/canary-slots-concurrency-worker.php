<?php

use App\Models\Admin;
use App\Services\Marketing\Ultron\Operations\CanarySlots;
use App\Services\Marketing\Ultron\Operations\OperationsActor;
use App\Services\Marketing\Ultron\Operations\OperationsException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Subproceso de prueba: una asignación de plaza real contra un PostgreSQL local y desechable (sin red ni proveedores).
require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = config('database.connections.pgsql');
if (config('database.default') !== 'pgsql' || ($db['host'] ?? '') !== '127.0.0.1'
    || ! str_starts_with((string) ($db['database'] ?? ''), 'ultron_ops_')) {
    throw new RuntimeException('Disposable loopback database required.');
}
config(['cache.default' => 'array']);
$conversationId = (int) ($argv[1] ?? 0);
$adminId = (int) ($argv[2] ?? 0);
$clientRequestId = (string) ($argv[3] ?? '');
$folder = (string) ($argv[4] ?? '');
if ($conversationId < 1 || $adminId < 1 || $clientRequestId === '' || ! is_dir($folder)) {
    throw new RuntimeException('Invalid local fixture arguments.');
}

$request = Request::create('/api/admin/ultron/operations/slots', 'POST');
$request->attributes->set('auth_admin', Admin::query()->findOrFail($adminId));
$actor = OperationsActor::person($request);
$pid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
file_put_contents($folder.'/ready-'.getmypid(), (string) $pid);
$deadline = microtime(true) + 10;
while (! is_file($folder.'/go') && microtime(true) < $deadline) {
    usleep(2000);
}

try {
    $r = $app->make(CanarySlots::class)->assign($actor, $conversationId, false, 'Carrera de la prueba', $clientRequestId);
    echo json_encode(['backendPid' => $pid, 'ok' => true, 'slot_no' => (int) $r['slot']->slot_no, 'replayed' => $r['replayed']], JSON_THROW_ON_ERROR)."\n";
} catch (OperationsException $e) {
    echo json_encode(['backendPid' => $pid, 'ok' => false, 'code' => $e->errorCode, 'blockers' => $e->details['blockers'] ?? null], JSON_THROW_ON_ERROR)."\n";
}
