<?php

// Synthetic QA only: no provider transport is obtained, all external HTTP fails closed.
use App\Models\Admin;
use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use App\Services\Outreach\Run\Offers\ApprovedOfferDenied;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 5).'/vendor/autoload.php';
$app = require dirname(__DIR__, 5).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script,$contextPath,$operation,$marker] = $argv;
$context = json_decode(file_get_contents($contextPath), true, 32, JSON_THROW_ON_ERROR);
if (config('database.connections.pgsql.host') !== '127.0.0.1' || (string) config('database.connections.pgsql.port') !== '55432' || ! preg_match('/^subs_bea_qa_r02_[a-z0-9_]+$/D', config('database.connections.pgsql.database'))) {
    exit(90);
}
Carbon::setTestNow(Carbon::parse('2026-12-11T20:00:00Z'));
config(['outreach_offers.enabled' => true]);
Http::preventStrayRequests();
$wait = static function (string $path): void {
    $end = microtime(true) + 20;
    while (! is_file($path)) {
        if (microtime(true) > $end) {
            throw new RuntimeException('QA barrier timeout');
        } usleep(10000);
    }
};
touch($marker.'.ready');
$wait($marker.'.go');
touch($marker.'.attempting');
try {
    $a = app(ApprovedOfferAuthorization::class);
    $result = match ($operation) {
        'prepare' => $a->prepare(Admin::findOrFail($context['author']), $context['request'], $context['proposal']),
        'approve' => $a->approve(Admin::findOrFail($context['reviewer']), $context['offer_uuid'], $context['evidence']),
        'revoke' => $a->revoke(Admin::findOrFail($context['reviewer']), $context['offer_uuid'], 'QA authentic source revocation'),
        'context' => ['allowed' => $a->contextForContent('whatsapp', 'commercial', $context['proposal']['content']) !== null],
        'hold-fence' => app(CanaryAuthorization::class)->withEmergencyFence(static function () use ($marker, $wait): array {
            if (DB::transactionLevel() !== 0) {
                throw new RuntimeException('HTTP fenced inside transaction');
            } touch($marker.'.http_started');
            $wait($marker.'.release');

            return ['fake_http' => 1, 'transaction_level' => DB::transactionLevel()];
        }),
        default => throw new RuntimeException('Unknown QA operation'),
    };
    echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'reason' => $e instanceof ApprovedOfferDenied ? $e->reason : $e::class], JSON_THROW_ON_ERROR);
}
touch($marker.'.finished');
