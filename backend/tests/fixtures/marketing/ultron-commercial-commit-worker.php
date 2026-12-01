<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// Local integration fixture only. Never calls a model or a real provider.
ini_set('display_errors', '0');
try {
    if (getenv('APP_ENV') !== 'testing' || getenv('DB_HOST') !== '127.0.0.1'
        || getenv('DB_PORT') !== '55432'
        || ! str_starts_with((string) getenv('DB_DATABASE'), 'ultron_studio_pt17_commit_')
        || ! getenv('APP_CONFIG_CACHE') || is_file(getenv('APP_CONFIG_CACHE'))) {
        throw new RuntimeException('Disposable uncached local test environment required.');
    }
    require dirname(__DIR__, 3).'/vendor/autoload.php';
    $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $db = config('database.connections.pgsql');
    if (config('database.default') !== 'pgsql' || ($db['host'] ?? '') !== '127.0.0.1'
        || (string) ($db['port'] ?? '') !== '55432'
        || ! str_starts_with((string) ($db['database'] ?? ''), 'ultron_studio_pt17_commit_')) {
        throw new RuntimeException('Unsafe fixture database.');
    }
    $mode = $argv[1] ?? '';
    $folder = $argv[2] ?? '';
    $payload = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    if (! in_array($mode, ['first', 'second'], true) || ! is_dir($folder) || ! is_array($payload)) {
        throw new RuntimeException('Invalid synthetic worker input.');
    }
    $conversationId = (int) $payload['conversation_id'];
    config(['cache.default' => 'array', 'marketing.ultron.enabled' => true,
        'automation.internal_secret' => 'synthetic-commit-worker-secret',
        'meta.enabled' => true, 'meta.access_token' => 'synthetic-meta-token', 'meta.app_secret' => 'synthetic-meta-secret',
        'meta.whatsapp_phone_number_id' => '123456', 'marketing.ai.enabled' => true, 'marketing.ai.driver' => 'fake',
        'marketing.inbound.auto_analyze' => false, 'marketing.ultron.payment_links_enabled' => false,
        'marketing.ultron.studio_config' => 'canary', 'marketing.ultron.studio_prompts' => 'canary',
        'automation.rate_limits.marketing_ai' => 100000]);
    // El alcance lo da la plaza canaria que la prueba deja en la base compartida (la variable ya no se lee).
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/*' => function ($request) use ($folder, $mode, $conversationId) {
        file_put_contents($folder.'/provider-posts.ndjson', json_encode([
            'mode' => $mode, 'conversation_id' => $conversationId,
            'recipient_sha256' => hash('sha256', (string) $request['to']),
            'body_sha256' => hash('sha256', (string) data_get($request->data(), 'text.body')),
            'transaction_level' => DB::transactionLevel(),
        ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);

        return Http::response(['messages' => [['id' => 'wamid.commit.synthetic.'.$conversationId.'.'.getmypid()]]], 200);
    }]);
    $backendPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
    file_put_contents($folder.'/'.$mode.'-entered.json', json_encode(['backend_pid' => $backendPid,
        'conversation_id' => $conversationId, 'cache_store' => config('cache.default')], JSON_THROW_ON_ERROR));
    $held = false;
    DB::listen(function (QueryExecuted $query) use ($mode, $folder, $backendPid, $conversationId, &$held): void {
        if ($mode !== 'first' || $held || ! str_starts_with(strtolower($query->sql), 'insert into "marketing_ai_actions"')) {
            return;
        }
        $held = true;
        file_put_contents($folder.'/first-holding.json', json_encode(['backend_pid' => $backendPid,
            'conversation_id' => $conversationId, 'transaction_level' => DB::transactionLevel()], JSON_THROW_ON_ERROR));
        $deadline = microtime(true) + 25;
        while (! is_file($folder.'/release-first') && microtime(true) < $deadline) {
            usleep(10000);
        }
        if (! is_file($folder.'/release-first')) {
            throw new RuntimeException('Synthetic action barrier expired.');
        }
    });
    $request = Request::create('/api/internal/marketing/ai/commit', 'POST', [], [], [],
        ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer synthetic-commit-worker-secret'], json_encode($payload, JSON_THROW_ON_ERROR));
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request);
    $body = json_decode($response->getContent(), true);
    $summary = ['backend_pid' => $backendPid, 'conversation_id' => $conversationId,
        'http_status' => $response->getStatusCode(), 'code' => $body['code'] ?? null,
        'ai_action_id' => $body['ai_action_id'] ?? null, 'outbound_message_id' => $body['message_id'] ?? null,
        'outcome' => $body['outcome'] ?? null, 'provider_message_id' => $body['provider_message_id'] ?? null];
    $kernel->terminate($request, $response);
    file_put_contents($folder.'/'.$mode.'-result.json', json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    echo json_encode($summary, JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
    // No SQL, bindings, tokens, raw payloads or exception messages in fixture output.
    echo json_encode(['fixture_failed' => true, 'exception_class' => get_class($error)], JSON_THROW_ON_ERROR)."\n";
    exit(2);
}
