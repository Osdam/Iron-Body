<?php

// Subproceso exclusivo del banco PG desechable. Nunca realiza HTTP.
use App\Models\Admin;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Services\Marketing\MarketingMessageDispatcher;
use App\Services\Marketing\OutreachTemplateMessage;
use App\Services\Marketing\Ultron\Operations\OperationsActor;
use App\Services\Marketing\Ultron\Operations\OperationsState;
use App\Services\Marketing\WhatsappOutboxService;
use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use App\Services\Outreach\Run\Canary\CanaryAuthorizationDenied;
use App\Services\Outreach\Run\WhatsappC9Authorization;
use App\Services\Outreach\Run\WhatsappRetrySafety;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FixedCanaryScope;

[$script, $contextPath, $operation, $messageId, $marker] = $argv + [null, null, null, null, null];
$c = json_decode(file_get_contents($contextPath), true, 512, JSON_THROW_ON_ERROR);
if (is_file($c['backend'].'/.env')) {
    throw new RuntimeException('QA .env prohibited');
}
require $c['backend'].'/vendor/autoload.php';
$app = require $c['backend'].'/bootstrap/app.php';
if ($app->configurationIsCached()) {
    throw new RuntimeException('QA config cache prohibited');
}
$app->make(Kernel::class)->bootstrap();
$db = config('database.connections.'.config('database.default'));
if (! $app->environment('testing') || ($db['driver'] ?? '') !== 'pgsql' || ($db['host'] ?? '') !== '127.0.0.1'
    || (string) ($db['port'] ?? '') !== '55432' || ! preg_match('/^subs_bea_qa_canary_[a-z0-9_]+$/D', $db['database'] ?? '')
    || ! empty($db['url']) || ! str_starts_with((new ReflectionClass(CanaryAuthorization::class))->getFileName(), $c['backend'].'/app/')) {
    throw new RuntimeException('Worker only permits local isolated PG QA');
}
config($c['configuration']);
Carbon::setTestNow(Carbon::parse($c['now'], 'UTC'));
Http::preventStrayRequests();
$authority = new CanaryAuthorization(new FixedCanaryScope($c['profile']), static fn (): bool => true);
$app->instance(CanaryAuthorization::class, $authority);
$app->instance(WhatsappRetrySafety::class, new WhatsappRetrySafety(static fn (): bool => true));
$app->instance(WhatsappC9Authorization::class, new WhatsappC9Authorization(static fn (): bool => true));
$deadline = microtime(true) + 20;
$wait = static function (string $file) use ($deadline): void {
    while (! is_file($file)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('QA barrier timed out');
        }
        usleep(10000);
    }
};
file_put_contents($marker.'.ready', (string) getmypid());
$wait($marker.'.go');
$at = microtime(true);
try {
    if ($operation === 'bind') {
        $message = MarketingMessage::query()->findOrFail((int) $messageId);
        file_put_contents($marker.'.attempting', (string) microtime(true));
        $ok = $authority->bindMessage($message->correlation_id, $message, data_get($message->metadata, 'recipient'), now()->toDateTimeImmutable());
        $out = ['ok' => $ok];
    } elseif ($operation === 'fence') {
        $message = MarketingMessage::query()->findOrFail((int) $messageId);
        $out = $authority->withHttpFence($message, data_get($message->metadata, 'recipient'), function () use ($marker, $wait): array {
            file_put_contents($marker.'.inside', json_encode(['at' => microtime(true), 'transactionLevel' => DB::transactionLevel()]));
            $wait($marker.'.release');
            file_put_contents($marker.'.http_done', (string) microtime(true));

            return ['ok' => true, 'message_id' => 'wamid.CANARY_QA.PG_FENCE'];
        });
    } elseif ($operation === 'receipt') {
        $message = MarketingMessage::query()->findOrFail((int) $messageId);
        file_put_contents($marker.'.attempting', (string) microtime(true));
        $out = app(WhatsappOutboxService::class)->deliver($message, data_get($message->metadata, 'recipient'));
        file_put_contents($marker.'.finished', (string) microtime(true));
    } elseif ($operation === 'competing_dispatch') {
        $message = MarketingMessage::query()->findOrFail((int) $messageId);
        $lead = MarketingLead::query()->findOrFail(DB::table('marketing_conversations')->where('id', $message->conversation_id)->value('lead_id'));
        $template = OutreachTemplateMessage::fromStored($c['approved_template_metadata'] ?? $message->metadata, $message->body);
        $paused = false;
        DB::listen(function ($query) use (&$paused, $marker, $wait): void {
            if (! $paused && str_contains(strtolower($query->sql), 'marketing_leads') && str_contains(strtolower($query->sql), 'for update')) {
                $paused = true;
                file_put_contents($marker.'.lead_locked', (string) microtime(true));
                $wait($marker.'.release_lead');
            }
        });
        $out = app(MarketingMessageDispatcher::class)->dispatchWhatsappTemplate($lead, $template, $c['competing_job_uuid']);
    } elseif ($operation === 'revoke') {
        file_put_contents($marker.'.revoking', (string) microtime(true));
        $request = Request::create('/ops/qa/concurrent-stop', 'POST');
        $request->attributes->set('auth_admin', Admin::query()->findOrFail(3));
        $actor = OperationsActor::person($request);
        $operations = app(OperationsState::class);
        if ($c['stop_path'] === 'off') {
            $operations->changeMode($actor, OperationsState::MODE_OFF, 'Parada sintética QA', (string) Str::uuid());
        } else {
            $operations->engageBrake($actor, 'Parada sintética QA', (string) Str::uuid());
        }
        $out = ['revoked' => (int) (DB::table(CanaryAuthorization::AUTHORIZATIONS)->value('status') === 'revoked')];
        file_put_contents($marker.'.ack', (string) microtime(true));
    } else {
        throw new RuntimeException('Unknown QA operation');
    }
    Http::assertNothingSent();
    echo json_encode($out + ['began' => $at, 'ended' => microtime(true)], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (CanaryAuthorizationDenied $e) {
    echo json_encode(['denied' => $e->reason, 'began' => $at, 'ended' => microtime(true)], JSON_THROW_ON_ERROR).PHP_EOL;
}
