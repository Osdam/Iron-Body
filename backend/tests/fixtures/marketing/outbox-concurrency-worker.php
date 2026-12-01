<?php

use App\Models\MarketingMessage;
use App\Services\Marketing\WhatsappOutboxService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// Test-only subprocess: explicit disposable local PostgreSQL, fake HTTP only.
require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = config('database.connections.pgsql');
if (config('database.default') !== 'pgsql' || ($db['host'] ?? '') !== '127.0.0.1'
    || ! str_starts_with((string) ($db['database'] ?? ''), 'ultron_studio_')) {
    throw new RuntimeException('Disposable loopback database required.');
}
// El saliente es de la IA: el outbox pregunta a `UltronScope::authorizes()` (A.2). ULTRON encendido; el alcance es el
// que la prueba dejó en la base compartida (modo General de la batería).
config(['cache.default' => 'array', 'meta.enabled' => true, 'meta.access_token' => 'synthetic-worker-token',
    'meta.app_secret' => 'synthetic-secret', 'meta.whatsapp_phone_number_id' => '123456', 'marketing.ultron.enabled' => true]);
$messageId = (int) ($argv[1] ?? 0);
$mode = $argv[2] ?? '';
$folder = $argv[3] ?? '';
if ($messageId < 1 || ! in_array($mode, ['hold', 'second'], true) || ! is_dir($folder)) {
    throw new RuntimeException('Invalid local fixture arguments.');
}
Http::preventStrayRequests();
Http::fake(function () use ($folder, $mode) {
    file_put_contents($folder.'/provider-posts.ndjson', json_encode(['pid' => getmypid(), 'mode' => $mode])."\n", FILE_APPEND | LOCK_EX);
    if ($mode === 'hold') {
        file_put_contents($folder.'/first-entered', 'synthetic provider reached');
        $deadline = microtime(true) + 10;
        while (! is_file($folder.'/release-first') && microtime(true) < $deadline) {
            usleep(10000);
        }
        if (! is_file($folder.'/release-first')) {
            throw new RuntimeException('Synthetic barrier timeout.');
        }
    }

    return Http::response(['messages' => [['id' => 'wamid.synthetic.'.getmypid()]]], 200);
});
$pid = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
$message = MarketingMessage::findOrFail($messageId);
$result = $app->make(WhatsappOutboxService::class)->deliver($message, '573000000001');
echo json_encode(['backendPid' => (int) $pid, 'result' => $result], JSON_THROW_ON_ERROR)."\n";
