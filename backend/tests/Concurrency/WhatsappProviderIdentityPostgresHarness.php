<?php

/** QA local exclusivamente: Graph falso al sembrar; ACK/inbound concurrentes reales sin red. */
declare(strict_types=1);

use App\Jobs\ProcessMetaWebhookEvent;
use App\Models\AuditLog;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\MetaWebhookEvent;
use App\Services\Meta\MetaLeadService;
use App\Services\Meta\MetaWebhookIngestService;
use App\Services\Meta\MetaWebhookService;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Run\OutreachException;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\OutreachWhatsappProviderIdentities;
use App\Services\Outreach\Run\WhatsappC9Authorization;
use App\Services\Outreach\Run\WhatsappRetrySafety;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Schema\OutreachConsentFixtures;
use Tests\Feature\Outreach\W9\Support\W9World;

function providerNeed(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
$base = dirname(__DIR__, 2);
providerNeed(realpath($base) === '/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/campanas-contactos-nuevos/Iron-Body/backend' && ! is_file($base.'/.env'), 'Worktree QA sin .env');
providerNeed(getenv('APP_ENV') === 'testing' && getenv('DB_CONNECTION') === 'pgsql' && getenv('DB_HOST') === '127.0.0.1' && getenv('DB_PORT') === '55432', 'Solo testing loopback55432');
providerNeed(getenv('DB_USERNAME') === 'ironbody' && in_array(getenv('DB_PASSWORD'), ['', false], true) && in_array(getenv('DB_URL'), ['', false], true), 'Credencial local');
providerNeed(getenv('PGSERVICE') === false && getenv('PGSERVICEFILE') === false && getenv('PGOPTIONS') === false, 'Sin servicios PG externos');
providerNeed(preg_match('/^subs_bea_qa_wa_provider_[0-9]{14}_[0-9]+$/D', (string) getenv('DB_DATABASE')) === 1, 'Solo base QA nueva');
providerNeed(is_string(getenv('APP_CONFIG_CACHE')) && ! file_exists((string) getenv('APP_CONFIG_CACHE')), 'Sin caché externa');
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): never {
    fwrite(STDERR, 'PROVIDER_QA_ERROR '.$e::class.' '.$e->getMessage()."\n");
    exit(2);
});
Http::preventStrayRequests();
Http::fake();
Queue::fake();
Carbon::setTestNow(Carbon::parse('2026-11-17 15:15:00', 'UTC'));
config(['commercial.events_enabled' => true, 'meta.enabled' => false, 'meta.whatsapp_phone_number_id' => '1098765', 'meta.whatsapp_business_account_id' => '123456789',
    'meta.webhook_secret' => 'synthetic-provider-pg', 'outreach.whatsapp.contact_preparation_enabled' => true,
    'outreach.whatsapp.verified_destinations_enabled' => false, 'outreach_consents.require_confirmed_whatsapp_commercial' => true,
    'cache.default' => 'array', 'marketing.inbound.auto_analyze' => false]);
$server = DB::selectOne('SELECT current_database() db,current_user usr,host(inet_server_addr()) host,inet_server_port() port,pg_backend_pid() pid');
providerNeed($app->environment('testing') && $server->db === getenv('DB_DATABASE') && $server->usr === 'ironbody' && $server->host === '127.0.0.1' && (int) $server->port === 55432, 'Servidor real QA');
providerNeed((new ReflectionClass(OutreachWhatsappProviderIdentities::class))->getFileName() === $base.'/app/Services/Outreach/Run/OutreachWhatsappProviderIdentities.php', 'Fuente exclusiva');
DB::statement("SET statement_timeout='30s'");
DB::statement("SET lock_timeout='20s'");
$mode = $argv[1] ?? '';
if ($mode === 'guard') {
    echo json_encode(['guard' => 'PASS', 'database' => $server->db, 'host' => $server->host, 'port' => $server->port], JSON_THROW_ON_ERROR)."\n";
    exit;
}

final class ProviderPgWorld
{
    use OutreachConsentFixtures;
    use W9World;

    public function proof(int $member, int $lead, string $phone): int
    {
        $grant = $this->resolveConsent($this->requestConsent(['member_id' => $member, 'subject_key' => 'm:'.$member,
            'phone_ref' => PhoneRef::fromRaw($phone), 'created_at' => now()]), 'granted', ['created_at' => now()]);

        return (int) DB::table(WhatsappDestination::TABLE)->insertGetId(['uuid' => (string) Str::uuid(), 'client_request_id' => (string) Str::uuid(),
            'member_id' => $member, 'lead_id' => $lead, 'phone_ref' => PhoneRef::fromRaw($phone),
            'verified_by_admin_id' => $this->threePeople()['ana']->id, 'verified_by_identity_id' => $this->people()[1],
            'authorization_reference' => 'SYNTHETIC-PG-PROVIDER', 'evidence' => 'Prueba PG sintética de identidad, sin personas ni autorizaciones reales.',
            'verified_at' => now(), 'revoked_at' => null, 'preparation_mode' => 'member_first_contact', 'consent_uuid' => $grant['uuid'],
            'preparation_request_hash' => hash('sha256', 'synthetic-provider-pg')]);
    }

    public function seed(): array
    {
        Carbon::setTestNow(Carbon::parse('2026-11-17 15:00:00', 'UTC'));
        config(['outreach.whatsapp.contact_preparation_enabled' => false, 'outreach_consents.require_confirmed_whatsapp_commercial' => false]);
        $p = $this->plannedWhatsappJob(self::utcAt('2026-11-17 15:00:00'));
        DB::table('marketing_conversations')->delete();
        DB::table('members')->where('id', $p['member']['member'])->update(['phone' => '573001234567']);
        DB::table('marketing_leads')->where('id', $p['member']['lead'])->update(['meta_user_id' => null, 'consent_status' => 'unknown']);
        $destination = $this->proof($p['member']['member'], $p['member']['lead'], '573001234567');
        config(['outreach.whatsapp.contact_preparation_enabled' => true, 'outreach.whatsapp.verified_destinations_enabled' => true,
            'outreach_consents.require_confirmed_whatsapp_commercial' => true]);
        app()->instance(WhatsappC9Authorization::class, new WhatsappC9Authorization(static fn (): bool => true));
        app()->instance(WhatsappRetrySafety::class, new WhatsappRetrySafety(static fn (): bool => true));
        app()->instance(OutreachWhatsappProviderIdentities::class, new class extends OutreachWhatsappProviderIdentities
        {
            public function reconcileAcknowledgement(MarketingMessage $message): void {} // Sembrar ACK real-falso pendiente, no abrir la constante.
        });
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['messaging_product' => 'whatsapp',
            'contacts' => [['input' => '573001234567', 'wa_id' => '573001234567']], 'messages' => [['id' => 'wamid.SYNTHETIC-PG-ACCEPTED']]], 200)]);
        providerNeed(($this->openDispatcher()->dispatch(now(), null, true)['results'] ?? null) === ['started' => 1], 'Sembrar mensaje mediante dispatcher/outbox reales con Graph falso');
        Http::assertSentCount(1);
        $message = MarketingMessage::query()->sole();
        providerNeed(data_get($message->metadata, OutreachWhatsappProviderIdentities::META.'.state') === 'pending', 'ACK cifrado pendiente');
        app()->forgetInstance(OutreachWhatsappProviderIdentities::class);
        config(['meta.enabled' => false, 'meta.webhook_secret' => 'synthetic-provider-pg', 'outreach.whatsapp.verified_destinations_enabled' => false]);
        $event = $this->event(null, 'CO.SyntheticProviderPg', 'wamid.SYNTHETIC-PG-INBOUND', $message->meta_message_id);

        return ['lead' => $p['member']['lead'], 'destination' => $destination, 'message' => $message->id, 'event' => $event->id];
    }

    public function other(): array
    {
        $member = $this->socio([], ['phone' => '573005550999'])['member'];
        $lead = $this->lead(['member_id' => $member, 'phone' => '573005550999', 'meta_user_id' => null, 'consent_status' => 'unknown']);
        $this->proof($member, $lead, '573005550999');

        return ['lead' => $lead, 'event' => $this->event('573005550999', 'CO.SyntheticProviderPg', 'wamid.SYNTHETIC-PG-COLLISION')->id];
    }

    public function event(?string $phone, string $user, string $id, ?string $quoted = null): MetaWebhookEvent
    {
        $message = ['id' => $id, 'type' => 'text', 'text' => ['body' => 'BAJA'], 'from_user_id' => $user];
        if ($phone !== null) {
            $message['from'] = $phone;
        }
        if ($quoted !== null) {
            $message['context'] = ['id' => $quoted];
        }
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => '123456789', 'changes' => [['field' => 'messages',
            'value' => ['metadata' => ['phone_number_id' => '1098765'], 'messages' => [$message]]]]]]];
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        providerNeed(app(MetaWebhookService::class)->validateSignature($raw, 'sha256='.hash_hmac('sha256', $raw, 'synthetic-provider-pg')), 'Firma sintética validada antes del ledger');

        return app(MetaWebhookIngestService::class)->record($raw, $payload, (string) Str::uuid())['event'];
    }
}

if ($mode === 'worker') {
    $payload = json_decode($argv[2], true, 8, JSON_THROW_ON_ERROR);
    DB::select("SELECT set_config('application_name',?,false)", [$payload['label']]);
    if ($payload['operation'] === 'ack') {
        AuditLog::creating(static function (AuditLog $audit) use ($payload): void {
            if ($audit->entity === 'whatsapp_provider_identity') {
                DB::select('SELECT pg_advisory_lock_shared(?)', [$payload['barrier']]);
                DB::select('SELECT pg_advisory_unlock_shared(?)', [$payload['barrier']]);
            }
        });
        app(OutreachWhatsappProviderIdentities::class)->reconcileAcknowledgement(MarketingMessage::findOrFail($payload['message']));
    } else {
        $event = MetaWebhookEvent::findOrFail($payload['event']);
        $parsed = app(MetaWebhookService::class)->parseEvents($event->payload)[0];
        app()->call([new ProcessMetaWebhookEvent($event->id), 'handle']);
        $inbound = MarketingMessage::query()->where('meta_message_id', $parsed['message_id'])->sole();
        providerNeed((int) $inbound->conversation?->lead_id === $payload['lead'] && $inbound->direction === 'inbound'
            && $event->fresh()->status === 'processed', 'Job firmado conservó el contacto explícito y la BAJA');
        providerNeed(DB::table('outreach_consents')->where('kind', 'revoked')->count() === 1, 'BAJA real-falsa revocó C9 con el esquema PostgreSQL');
    }
    Http::assertNothingSent();
    providerNeed(! OutreachSendGate::sendsEnabledInCode(), 'Gate cerrado en worker');
    echo json_encode(['result' => 'PASS', 'process' => getmypid(), 'backend_pid' => $server->pid, 'operation' => $payload['operation'], 'http_requests' => 0], JSON_THROW_ON_ERROR)."\n";
    exit;
}
providerNeed($mode === 'run' && is_dir($argv[2] ?? ''), 'Modo run con directorio QA temporal');
$directory = realpath($argv[2]);
providerNeed(str_starts_with($directory, realpath(sys_get_temp_dir()).'/wa-provider-pg-'), 'Directorio temporal exclusivo');
providerNeed(DB::table('admins')->count() === 0 && DB::table(OutreachWhatsappProviderIdentities::TABLE)->count() === 0, 'Base nueva sin datos');
$world = new ProviderPgWorld;
$fixture = $world->seed();
$barrier = random_int(8100000, 8190000);
DB::select('SELECT pg_advisory_lock(?)', [$barrier]);
function providerSpawn(array $payload, string $directory): array
{
    $out = $directory.'/'.$payload['operation'].'.json';
    $err = $directory.'/'.$payload['operation'].'.err';
    $process = proc_open([PHP_BINARY, __FILE__, 'worker', json_encode($payload, JSON_THROW_ON_ERROR)], [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, base_path(), getenv());
    providerNeed(is_resource($process), 'Proceso PHP real');
    fclose($pipes[0]);

    return compact('process', 'out', 'err');
}
function providerWaitLocks(int $count): array
{
    $end = microtime(true) + 15;
    do {
        $rows = DB::select("SELECT pid,wait_event,pg_blocking_pids(pid)::text blockers FROM pg_stat_activity WHERE application_name LIKE 'h9-provider-pg-%' AND wait_event_type='Lock'");
        if (count($rows) >= $count) {
            return $rows;
        }
        usleep(20000);
    } while (microtime(true) < $end);
    throw new RuntimeException('Sin contención PostgreSQL real');
}
$workers = [];
try {
    $workers[] = providerSpawn($fixture + ['operation' => 'ack', 'barrier' => $barrier, 'label' => 'h9-provider-pg-ack'], $directory);
    providerWaitLocks(1);
    $workers[] = providerSpawn($fixture + ['operation' => 'inbound', 'barrier' => $barrier, 'label' => 'h9-provider-pg-inbound'], $directory);
    $locked = providerWaitLocks(2);
    $pids = array_map(static fn ($row) => (string) $row->pid, $locked);
    providerNeed(count(array_filter($locked, static fn ($row) => array_intersect($pids, explode(',', trim($row->blockers, '{}'))) !== [])) >= 1, 'Un worker bloquea al otro');
    providerNeed(in_array('transactionid', array_column(array_map(static fn ($row) => (array) $row, $locked), 'wait_event'), true), 'Contención de fila member/lead además del cerrojo de auditoría');
    DB::select('SELECT pg_advisory_unlock(?)', [$barrier]);
    $outputs = [];
    foreach ($workers as $worker) {
        $exit = proc_close($worker['process']);
        providerNeed($exit === 0, 'Worker falló: '.file_get_contents($worker['err']));
        $outputs[] = json_decode(file_get_contents($worker['out']), true, 8, JSON_THROW_ON_ERROR);
    }
    $workers = [];
    providerNeed(count(array_unique(array_column($outputs, 'process'))) === 2 && count(array_unique(array_column($outputs, 'backend_pid'))) === 2, 'Dos procesos y conexiones');
    providerNeed(DB::table(OutreachWhatsappProviderIdentities::TABLE)->count() === 2, 'Un wa_id y un alias opaco, sin duplicados');
    providerNeed(MarketingLead::findOrFail($fixture['lead'])->meta_user_id === '573001234567', 'ACK e inbound no se sobrescribieron');
    providerNeed(data_get(MarketingMessage::findOrFail($fixture['message'])->metadata, OutreachWhatsappProviderIdentities::META.'.state') === 'bound', 'ACK reparado');
    $aliases = DB::table(OutreachWhatsappProviderIdentities::TABLE)->count();
    $other = $world->other();
    $event = MetaWebhookEvent::findOrFail($other['event']);
    try {
        app(MetaLeadService::class)->resolveAuthenticatedWhatsapp($event, app(MetaWebhookService::class)->parseEvents($event->payload)[0]);
        throw new RuntimeException('Se esperaba cuarentena del alias de otra persona');
    } catch (OutreachException $e) {
        providerNeed($e->errorCode === 'provider_identity_unverifiable', 'Colisión fail-closed');
    }
    providerNeed(DB::table(OutreachWhatsappProviderIdentities::TABLE)->count() === $aliases && MarketingLead::findOrFail($other['lead'])->meta_user_id === null, 'Colisión no alteró asociaciones');
    providerNeed(DB::table(WhatsappDestination::TABLE)->where('lead_id', $other['lead'])->value('revoked_at') !== null
        && DB::table('audit_logs')->where('entity', 'whatsapp_destination_identity_hold')->count() === 1, 'Colisión auténtica retuvo el destino con auditoría atómica');
    providerNeed(MarketingMessage::query()->count() === 2 && DB::table('marketing_conversations')->count() === 1, 'Un saliente y una BAJA firmada en el mismo hilo; sin mensajes inventados');
    providerNeed(! OutreachSendGate::sendsEnabledInCode(), 'Gate final cerrado');
    echo json_encode(['result' => 'PASS', 'cases' => 2, 'real_process_races' => 1, 'database' => $server->db, 'host' => $server->host, 'port' => $server->port,
        'seed_graph_calls' => 1, 'seed_graph_is_http_fake' => true, 'worker_http_requests' => 0, 'gate_closed' => true,
        'scope' => 'ACK real service vs authenticated inbound job y retirada C9 reales; Graph falso al sembrar; sin red ni producción',
        'source_sha256' => hash_file('sha256', $base.'/app/Services/Outreach/Run/OutreachWhatsappProviderIdentities.php'),
        'lock_waits' => array_map(static fn ($row) => $row->wait_event, $locked), 'workers' => $outputs], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
} finally {
    DB::select('SELECT pg_advisory_unlock(?)', [$barrier]);
    foreach ($workers as $worker) {
        if (is_resource($worker['process'])) {
            proc_terminate($worker['process'], 9);
            proc_close($worker['process']);
        }
    }
}
