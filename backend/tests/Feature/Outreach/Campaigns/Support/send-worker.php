<?php

use App\Models\Admin;
use App\Models\MarketingMessage;
use App\Services\Marketing\WhatsappOutboxService;
use App\Services\Outreach\Run\Campaigns\CampaignSendAuthorization;
use App\Services\Outreach\Run\Campaigns\CampaignSendDenied;
use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use App\Services\Outreach\Run\WhatsappC9Authorization;
use App\Services\Outreach\Run\WhatsappRetrySafety;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

[$script,$contextPath,$operation,$marker] = $argv;
$backend = dirname(__DIR__, 5);
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.host') !== '127.0.0.1'
    || (string) config('database.connections.pgsql.port') !== '55432' || ! preg_match('/^subs_bea_qa_campaign_send_race_[a-z0-9_]+$/D', config('database.connections.pgsql.database'))) {
    fwrite(STDERR, 'Unsafe QA connection');
    exit(2);
}
$context = json_decode(file_get_contents($contextPath), true, 512, JSON_THROW_ON_ERROR);
config($context['config']);
Carbon::setTestNow(Carbon::parse($context['now']));
Http::preventStrayRequests();
$authority = new CampaignSendAuthorization(static fn (): bool => true);
$app->instance(CampaignSendAuthorization::class, $authority);
$app->instance(WhatsappC9Authorization::class, new WhatsappC9Authorization(static fn (): bool => true));
$app->instance(WhatsappRetrySafety::class, new WhatsappRetrySafety(static fn (): bool => true));
$wait = static function (string $path): void {
    $end = microtime(true) + 25;
    while (! is_file($path)) {
        if (microtime(true) > $end) {
            throw new RuntimeException('Synthetic QA barrier timed out');
        }usleep(10000);
    }
};
touch($marker.'.ready');
$wait($marker.'.go');
touch($marker.'.attempting');
try {
    $result = match ($operation) {
        'prepare' => $authority->prepare(Admin::findOrFail($context['author']), $context['offer_id'], 'canary', $context['members'], 3, 40000,
            new DateTimeImmutable('2026-12-12T20:00:00Z'), $context['request'], ['reference' => 'Synthetic QA initial grant request']),
        'approve' => $authority->approve(Admin::findOrFail($context['reviewer']), $context['grant_uuid'], $context['approval']),
        'revoke' => $authority->revoke(Admin::findOrFail($context['reviewer']), $context['grant_uuid'], 'Synthetic QA concurrent withdrawal'),
        'hold-fence' => app(CanaryAuthorization::class)->withEmergencyFence(function () use ($marker, $wait): array {
            touch($marker.'.http_started');
            $wait($marker.'.release');

            return ['transaction_level' => DB::transactionLevel()];
        }),
        'allows-job' => ['allowed' => $authority->allowsJob($context['job_uuid'], $context['to'])],
        'deliver' => (function () use ($context, $marker, $wait): array {
            Http::fake(['graph.facebook.com/*' => function () use ($context, $marker, $wait) {
                touch($marker.'.http_started');
                if (($context['hold_http'] ?? false) === true) {
                    $wait($marker.'.release');
                }

                return Http::response(['messages' => [['id' => 'wamid.CAMPAIGN.PG.QA']]], 200);
            }]);
            $r = app(WhatsappOutboxService::class)->deliver(MarketingMessage::findOrFail($context['message_id']), $context['to']);

            return ['delivery' => $r, 'http_count' => Http::recorded()->count()];
        })(),
        default => throw new RuntimeException('Unknown QA operation'),
    };
    touch($marker.'.finished');
    echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    touch($marker.'.finished');
    echo json_encode(['ok' => false, 'class' => $e::class, 'reason' => $e instanceof CampaignSendDenied ? $e->reason : 'qa_operation_failed'], JSON_THROW_ON_ERROR);
}
