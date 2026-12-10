<?php

/**
 * Carrera focalizada LOCAL del registro de destinos verificados. No pertenece
 * a la suite ni expone una ruta. Dos procesos PHP reales, PostgreSQL55432,
 * base QA nueva y fixtures sintéticos. No realiza envíos ni crea entradas falsas.
 * Modos: guard | run|run-ensure <directorio temporal> | worker <payload JSON>.
 */
declare(strict_types=1);

use App\Models\Admin;
use App\Models\MarketingLead;
use App\Services\Audit\AuditTrail;
use App\Services\Meta\MetaLeadService;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Run\OutreachException;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\OutreachWhatsappDestinations;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Run\Support\RunWorld;

$base = dirname(__DIR__, 2);
$expectedBase = '/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/campanas-destinatarios-verificados/Iron-Body/backend';
function need(bool $condition, string $reason): void
{
    if (! $condition) {
        throw new RuntimeException($reason);
    }
}
need(realpath($base) === $expectedBase && ! is_file($base.'/.env'), 'Guardia de worktree/sin .env');
need(getenv('APP_ENV') === 'testing' && getenv('DB_CONNECTION') === 'pgsql', 'Solo entorno testing PostgreSQL');
need(getenv('DB_HOST') === '127.0.0.1' && getenv('DB_PORT') === '55432', 'Solo loopback55432');
need(getenv('DB_USERNAME') === 'ironbody' && in_array(getenv('DB_PASSWORD'), ['', false], true) && in_array(getenv('DB_URL'), ['', false], true), 'Credenciales solo locales');
need(getenv('PGSERVICE') === false && getenv('PGSERVICEFILE') === false && getenv('PGOPTIONS') === false, 'Servicios/opciones PG no admitidos');
need(preg_match('/^subs_bea_qa_wa_registry_[0-9]{14}_[0-9]+$/D', (string) getenv('DB_DATABASE')) === 1, 'Solo base nueva QA con prefijo cerrado');
need(is_string(getenv('APP_CONFIG_CACHE')) && ! file_exists((string) getenv('APP_CONFIG_CACHE')), 'No cargar caché externa');
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'LOCAL_HARNESS_ERROR: '.$error::class.' '.$error->getMessage()."\n");
    exit(2);
});
Http::preventStrayRequests();
Http::fake();
config([
    'cache.default' => 'array', 'meta.enabled' => false,
    'outreach.whatsapp.verified_destinations_enabled' => false,
    'outreach_consents.require_confirmed_whatsapp_commercial' => true,
]);
Carbon::setTestNow(Carbon::parse('2026-12-10 18:00:00', 'UTC'));
$server = DB::selectOne('SELECT current_database() db,current_user usr,host(inet_server_addr()) host,inet_server_port() port,pg_backend_pid() pid');
need($app->environment('testing') && DB::getDriverName() === 'pgsql', 'Guardia runtime testing');
need($server->db === getenv('DB_DATABASE') && $server->usr === 'ironbody' && $server->host === '127.0.0.1' && (int) $server->port === 55432, 'Guardia servidor real');
need(config('database.connections.pgsql.host') === '127.0.0.1' && (int) config('database.connections.pgsql.port') === 55432, 'Guardia configuración efectiva');
need(in_array(config('database.connections.pgsql.password'), ['', null], true) && in_array(config('database.connections.pgsql.url'), ['', null], true), 'Sin credencial/URL externa efectiva');
$source = (new ReflectionClass(OutreachWhatsappDestinations::class))->getFileName();
need($source === $base.'/app/Services/Outreach/Run/OutreachWhatsappDestinations.php', 'Clase del worktree exclusivo');
DB::statement("SET statement_timeout='30s'");
DB::statement("SET lock_timeout='20s'");
$mode = $argv[1] ?? '';
if ($mode === 'guard') {
    echo json_encode(['guard' => 'PASS', 'source' => $source, 'database' => $server->db, 'host' => $server->host, 'port' => $server->port, 'user' => $server->usr], JSON_THROW_ON_ERROR)."\n";
    exit(0);
}

final class RegistrySyntheticWorld
{
    use RunWorld;

    public function actor(): Admin
    {
        return $this->threePeople()['ana'];
    }

    public function fixture(string $phone): array
    {
        $person = $this->socio([], ['phone' => $phone]);
        $lead = $this->lead(['member_id' => $person['member'], 'phone' => $phone, 'meta_user_id' => '57'.$phone, 'consent_status' => 'unknown']);

        return ['member' => $person['member'], 'lead' => $lead, 'input' => [
            'memberId' => $person['member'], 'leadId' => $lead, 'phoneRef' => (string) PhoneRef::fromRaw($phone),
            'clientRequestId' => (string) Str::uuid(), 'authorizationReference' => 'SYNTHETIC-PG-TEST-ONLY',
            'evidence' => 'Evidencia exclusivamente sintética para carrera local; ninguna autorización real.',
            'identityAttested' => true, 'numberOwnershipAttested' => true, 'providerIdentityAttested' => true,
        ]];
    }
}

function requestFor(int $actorId): Request
{
    $request = Request::create('/ops/synthetic-local-registry-only', 'POST');
    $request->attributes->set('auth_admin', Admin::findOrFail($actorId));

    return $request;
}

if ($mode === 'worker') {
    $payload = json_decode($argv[2] ?? '', true, 32, JSON_THROW_ON_ERROR);
    need(is_int($payload['actor'] ?? null) && is_array($payload['input'] ?? null), 'Payload sintético');
    DB::select("SELECT set_config('application_name',?,false)", [$payload['label']]);
    $out = ['pid' => getmypid(), 'backend_pid' => (int) $server->pid, 'driver' => 'pgsql'];
    try {
        DB::select('SELECT pg_advisory_lock_shared(?)', [$payload['barrier']]);
        DB::select('SELECT pg_advisory_unlock_shared(?)', [$payload['barrier']]);
        if (in_array($payload['operation'] ?? null, ['ensure', 'ensure-held-commit', 'ensure-held-rollback'], true)) {
            config(['outreach.whatsapp.verified_destinations_enabled' => true]);
            need(WhatsappDestination::enabled() && WhatsappDestination::verified([(int) $payload['lead']]) !== [], 'Rama explícita verificada de ensureConversation');
            $held = $payload['operation'] !== 'ensure';
            if ($held) {
                DB::beginTransaction();
            }
            $conversation = (new MetaLeadService)->ensureConversation(MarketingLead::findOrFail($payload['lead']), 'whatsapp');
            if ($held) {
                DB::select('SELECT pg_advisory_lock_shared(?)', [$payload['audit_barrier']]);
                DB::select('SELECT pg_advisory_unlock_shared(?)', [$payload['audit_barrier']]);
                if ($payload['operation'] === 'ensure-held-rollback') {
                    DB::rollBack();
                } else {
                    DB::commit();
                }
            }
            $out['ensure'] = ['conversation_id' => (int) $conversation->id, 'rolled_back' => $payload['operation'] === 'ensure-held-rollback', 'verified_branch' => true];
        } else {
            $audit = new class((int) $payload['audit_barrier'], (bool) ($payload['audit_failure'] ?? false)) extends AuditTrail
            {
                public function __construct(private int $barrier, private bool $fail) {}

                public function record(Request $request, array $event): void
                {
                    parent::record($request, $event);
                    DB::select('SELECT pg_advisory_lock_shared(?)', [$this->barrier]);
                    DB::select('SELECT pg_advisory_unlock_shared(?)', [$this->barrier]);
                    if ($this->fail) {
                        throw new RuntimeException('SYNTHETIC_AUDIT_FAILURE_AFTER_INSERT');
                    }
                }
            };
            $out['result'] = (new OutreachWhatsappDestinations($audit))->verify(requestFor($payload['actor']), $payload['input']);
        }
    } catch (OutreachException $e) {
        $out['domain'] = ['code' => $e->errorCode, 'status' => $e->status];
    } catch (Throwable $e) {
        $out['error'] = ['class' => $e::class, 'message' => $e->getMessage()];
    }
    need(! OutreachSendGate::sendsEnabledInCode(), 'Gate cerrado en worker');
    Http::assertNothingSent();
    echo json_encode($out, JSON_THROW_ON_ERROR)."\n";
    exit(0);
}

need(in_array($mode, ['run', 'run-ensure'], true) && is_dir($argv[2] ?? ''), 'Uso run|run-ensure <directorio temporal>');
$directory = realpath($argv[2]);
need(is_string($directory) && str_starts_with($directory, realpath(sys_get_temp_dir()).'/wa-registry-pg-'), 'Directorio temporal exclusivo');
need(DB::table(WhatsappDestination::TABLE)->count() === 0 && DB::table('admins')->count() === 0, 'Solo base nueva sin fixtures previos');
$world = new RegistrySyntheticWorld;
$actor = (int) $world->actor()->id;

function auditCount(): int
{
    return DB::table('audit_logs')->where('entity', 'whatsapp_destination')->count();
}
function pristine(): array
{
    return [
        'members' => DB::table('members')->orderBy('id')->get()->all(),
        'leads' => DB::table('marketing_leads')->orderBy('id')->get()->all(),
    ];
}
function noMessages(): void
{
    foreach (['marketing_conversations', 'marketing_messages', 'outreach_consents', 'outreach_jobs'] as $table) {
        need(DB::table($table)->count() === 0, 'Sin contaminación de '.$table);
    }
    need(! OutreachSendGate::sendsEnabledInCode(), 'Gate cerrado');
    Http::assertNothingSent();
}
function spawnRegistryWorker(array $payload, string $directory): array
{
    $out = $directory.'/'.$payload['label'].'.json';
    $err = $directory.'/'.$payload['label'].'.err';
    $process = proc_open([PHP_BINARY, '-d', 'memory_limit=512M', __FILE__, 'worker', json_encode($payload, JSON_THROW_ON_ERROR)],
        [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, base_path(), getenv());
    need(is_resource($process), 'Crear proceso real');
    fclose($pipes[0]);

    return ['process' => $process, 'out' => $out, 'err' => $err];
}
function collectRegistryWorker(array $worker): array
{
    $deadline = microtime(true) + 30;
    do {
        $status = proc_get_status($worker['process']);
        if (! $status['running']) {
            break;
        }
        usleep(20_000);
    } while (microtime(true) < $deadline);
    if ($status['running']) {
        proc_terminate($worker['process'], 9);
    }
    proc_close($worker['process']);
    $err = file_get_contents($worker['err']);
    need(! $status['running'], 'Worker excedió límite: '.$err);
    $data = json_decode((string) file_get_contents($worker['out']), true);
    need(is_array($data) && ($data['driver'] ?? null) === 'pgsql', 'Worker inválido: '.$err);

    return $data;
}
function waitForLocks(string $label, int $count, bool $domainContention = false): void
{
    $deadline = microtime(true) + 15;
    do {
        $row = DB::selectOne("SELECT count(*) n,count(*) FILTER (WHERE wait_event<>'advisory') domain_waits FROM pg_stat_activity WHERE application_name LIKE ? AND wait_event_type='Lock'", [$label.'%']);
        if ((int) $row->n >= $count && (! $domainContention || (int) $row->domain_waits >= 1)) {
            return;
        }
        usleep(20_000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('No se acreditó la contención real de '.$count.' procesos');
}
function raceRegistry(string $case, int $actor, array $one, array $two, string $directory): array
{
    $base = random_int(7300000, 7390000);
    DB::select('SELECT pg_advisory_lock(?)', [$base]);
    DB::select('SELECT pg_advisory_lock(?)', [$base + 1]);
    $workers = [];
    try {
        foreach ([$one, $two] as $i => $input) {
            $workers[] = spawnRegistryWorker(['actor' => $actor, 'input' => $input, 'label' => $case.'-'.$i, 'barrier' => $base, 'audit_barrier' => $base + 1], $directory);
        }
        waitForLocks($case, 2); // Los DOS procesos esperan simultáneamente en la barrera.
        DB::select('SELECT pg_advisory_unlock(?)', [$base]);
        waitForLocks($case, 2, true); // Uno retiene la transacción/auditoría; otro espera la fila/índice.
        $locked = DB::select("SELECT pid,wait_event,pg_blocking_pids(pid)::text blockers FROM pg_stat_activity WHERE application_name LIKE ? AND wait_event_type='Lock'", [$case.'%']);
        need(count($locked) === 2 && count(array_unique(array_column(array_map(fn ($v) => (array) $v, $locked), 'pid'))) === 2, 'Dos conexiones en contención');
        $workerPids = array_column(array_map(fn ($v) => (array) $v, $locked), 'pid');
        $blockedByWorker = false;
        foreach ($locked as $row) {
            $blockers = array_filter(explode(',', trim($row->blockers, '{}')));
            if (array_intersect($workerPids, $blockers) !== []) {
                $blockedByWorker = true;
            }
        }
        need($blockedByWorker, 'Un worker bloquea realmente al otro');
        DB::select('SELECT pg_advisory_unlock(?)', [$base + 1]);
        $results = array_map('collectRegistryWorker', $workers);
        need(count(array_unique(array_column($results, 'pid'))) === 2 && count(array_unique(array_column($results, 'backend_pid'))) === 2, 'Dos procesos y conexiones reales');

        return ['workers' => $results, 'lock_waits' => array_column(array_map(fn ($v) => (array) $v, $locked), 'wait_event')];
    } catch (Throwable $error) {
        $diagnostic = [];
        foreach ($workers as $worker) {
            $diagnostic[] = ['out' => (string) file_get_contents($worker['out']), 'err' => (string) file_get_contents($worker['err'])];
        }
        throw new RuntimeException($error->getMessage().' '.json_encode($diagnostic, JSON_THROW_ON_ERROR), 0, $error);
    } finally {
        DB::select('SELECT pg_advisory_unlock(?)', [$base]);
        DB::select('SELECT pg_advisory_unlock(?)', [$base + 1]);
        foreach ($workers as $worker) {
            if (is_resource($worker['process']) && proc_get_status($worker['process'])['running']) {
                proc_terminate($worker['process'], 9);
                proc_close($worker['process']);
            }
        }
    }
}

$results = [];
if ($mode === 'run') {
    // Misma referencia y pareja: exactamente un alta y un replay, una sola auditoría.
    $fixture = $world->fixture('3005550801');
    $before = pristine();
    $rows = DB::table(WhatsappDestination::TABLE)->count();
    $audits = auditCount();
    $r = raceRegistry('same-operation', $actor, $fixture['input'], $fixture['input'], $directory);
    need(count(array_filter($r['workers'], fn ($w) => isset($w['result']) && $w['result']['replayed'] === false)) === 1, 'Un alta');
    need(count(array_filter($r['workers'], fn ($w) => isset($w['result']) && $w['result']['replayed'] === true)) === 1, 'Un replay');
    need($r['workers'][0]['result']['uuid'] === $r['workers'][1]['result']['uuid'], 'Mismo UUID persistente');
    need(DB::table(WhatsappDestination::TABLE)->count() === $rows + 1 && auditCount() === $audits + 1, 'Una fila/una auditoría');
    need(pristine() == $before, 'Fichas intactas');
    noMessages();
    $results['same_operation'] = $r;

    // Misma referencia en parejas distintas: índice único arbitra sin asociación cruzada.
    $a = $world->fixture('3005550802');
    $b = $world->fixture('3005550803');
    $b['input']['clientRequestId'] = $a['input']['clientRequestId'];
    $before = pristine();
    $rows = DB::table(WhatsappDestination::TABLE)->count();
    $audits = auditCount();
    $r = raceRegistry('same-client-other-pair', $actor, $a['input'], $b['input'], $directory);
    need(count(array_filter($r['workers'], fn ($w) => isset($w['result']))) === 1, 'Una pareja gana');
    $conflicts = array_values(array_filter($r['workers'], fn ($w) => isset($w['domain'])));
    need(count($conflicts) === 1 && $conflicts[0]['domain']['status'] === 409 && in_array($conflicts[0]['domain']['code'], ['destination_registration_conflict', 'destination_idempotency_conflict'], true), 'Conflicto persistente atómico');
    $row = DB::table(WhatsappDestination::TABLE)->where('client_request_id', $a['input']['clientRequestId'])->first();
    need($row !== null && (((int) $row->member_id === $a['member'] && (int) $row->lead_id === $a['lead']) || ((int) $row->member_id === $b['member'] && (int) $row->lead_id === $b['lead'])), 'Pareja íntegra');
    need(DB::table(WhatsappDestination::TABLE)->count() === $rows + 1 && auditCount() === $audits + 1 && pristine() == $before, 'Sin fila/auditoría parcial ni contaminación');
    noMessages();
    $results['same_client_different_pairs'] = $r;

    // Mismo lead/pareja con referencias diferentes: una sola asociación.
    $a = $world->fixture('3005550804');
    $b = $a['input'];
    $b['clientRequestId'] = (string) Str::uuid();
    $before = pristine();
    $rows = DB::table(WhatsappDestination::TABLE)->count();
    $audits = auditCount();
    $r = raceRegistry('same-lead-new-requests', $actor, $a['input'], $b, $directory);
    need(count(array_filter($r['workers'], fn ($w) => isset($w['result']))) === 1, 'Una asociación');
    $conflicts = array_values(array_filter($r['workers'], fn ($w) => isset($w['domain'])));
    need(count($conflicts) === 1 && $conflicts[0]['domain'] === ['code' => 'destination_already_registered', 'status' => 409], 'Segundo registro rechazado');
    need(DB::table(WhatsappDestination::TABLE)->where('lead_id', $a['lead'])->where('member_id', $a['member'])->count() === 1, 'Lead conservó pareja');
    need(DB::table(WhatsappDestination::TABLE)->count() === $rows + 1 && auditCount() === $audits + 1 && pristine() == $before, 'Sin contaminación');
    noMessages();
    $results['same_lead_different_requests'] = $r;

    // Fallo DESPUÉS de insertar la auditoría: rollback real de ambas tablas y retry limpio.
    $fixture = $world->fixture('3005550805');
    $before = pristine();
    $rows = DB::table(WhatsappDestination::TABLE)->count();
    $audits = auditCount();
    $base = random_int(7400000, 7490000);
    $worker = spawnRegistryWorker(['actor' => $actor, 'input' => $fixture['input'], 'label' => 'audit-failure', 'barrier' => $base, 'audit_barrier' => $base + 1, 'audit_failure' => true], $directory);
    $failed = collectRegistryWorker($worker);
    need(($failed['error']['message'] ?? null) === 'SYNTHETIC_AUDIT_FAILURE_AFTER_INSERT', 'Se ejercitó fallo posterior a insertar auditoría');
    need(DB::table(WhatsappDestination::TABLE)->count() === $rows && auditCount() === $audits && pristine() == $before, 'Rollback completo ante fallo de auditoría');
    $retry = (new OutreachWhatsappDestinations)->verify(requestFor($actor), $fixture['input']);
    need($retry['replayed'] === false && DB::table(WhatsappDestination::TABLE)->count() === $rows + 1 && auditCount() === $audits + 1, 'Retry sin residuos');
    noMessages();
    $results['audit_failure_atomic'] = ['rolled_back_registry_and_audit' => true, 'retry_created_exactly_one' => true, 'worker' => $failed];
}

function ensureConversationRace(string $case, int $actor, array $fixture, string $directory, bool $rollback): array
{
    $base = random_int(7500000, 7590000);
    DB::select('SELECT pg_advisory_lock(?)', [$base + 1]);
    $workers = [];
    try {
        $workers[] = spawnRegistryWorker(['actor' => $actor, 'input' => $fixture['input'], 'lead' => $fixture['lead'], 'label' => $case.'-a', 'barrier' => $base, 'audit_barrier' => $base + 1,
            'operation' => $rollback ? 'ensure-held-rollback' : 'ensure-held-commit'], $directory);
        // A ya ejecutó ensureConversation y conserva su transacción/lead bloqueado.
        waitForLocks($case.'-a', 1);
        $workers[] = spawnRegistryWorker(['actor' => $actor, 'input' => $fixture['input'], 'lead' => $fixture['lead'], 'label' => $case.'-b', 'barrier' => $base, 'audit_barrier' => $base + 1, 'operation' => 'ensure'], $directory);
        waitForLocks($case, 2, true);
        $locked = DB::select("SELECT pid,wait_event,pg_blocking_pids(pid)::text blockers FROM pg_stat_activity WHERE application_name LIKE ? AND wait_event_type='Lock'", [$case.'%']);
        need(count($locked) === 2, 'Dos procesos ensure retenidos');
        $pids = array_column(array_map(fn ($v) => (array) $v, $locked), 'pid');
        $crossBlocked = false;
        foreach ($locked as $row) {
            if (array_intersect($pids, array_filter(explode(',', trim($row->blockers, '{}')))) !== []) {
                $crossBlocked = true;
            }
        }
        need($crossBlocked, 'B espera realmente el lock del lead de A');
        need(DB::table('marketing_conversations')->where('lead_id', $fixture['lead'])->count() === 0, 'Conversación sin confirmar invisible');
        DB::select('SELECT pg_advisory_unlock(?)', [$base + 1]);
        $out = array_map('collectRegistryWorker', $workers);
        need(count(array_unique(array_column($out, 'pid'))) === 2 && count(array_unique(array_column($out, 'backend_pid'))) === 2, 'Dos procesos/conexiones ensure reales');
        need(isset($out[0]['ensure'],$out[1]['ensure']), 'Ambas llamadas ensure terminaron');
        need($out[0]['ensure']['verified_branch'] === true && $out[1]['ensure']['verified_branch'] === true, 'Rama verificada ejercitada');
        need($out[0]['ensure']['rolled_back'] === $rollback && $out[1]['ensure']['rolled_back'] === false, 'Resultado de transacciones esperado');
        $a = $out[0]['ensure']['conversation_id'];
        $b = $out[1]['ensure']['conversation_id'];
        need($rollback ? $a !== $b : $a === $b, 'Tras commit se reutiliza; tras rollback se crea limpio');
        need(DB::table('marketing_conversations')->where('lead_id', $fixture['lead'])->count() === 1, 'Un único hilo persistente');
        need((int) DB::table('marketing_conversations')->where('lead_id', $fixture['lead'])->value('id') === $b, 'Hilo final corresponde a B');
        need(DB::table('marketing_messages')->count() === 0 && DB::table('outreach_consents')->count() === 0 && DB::table('outreach_jobs')->count() === 0, 'Cero mensajes/C9/jobs ficticios');
        Http::assertNothingSent();

        return ['workers' => $out, 'lock_waits' => array_column(array_map(fn ($v) => (array) $v, $locked), 'wait_event'), 'one_persistent_conversation' => true, 'no_messages_created' => true];
    } finally {
        DB::select('SELECT pg_advisory_unlock(?)', [$base + 1]);
        foreach ($workers as $worker) {
            if (is_resource($worker['process']) && proc_get_status($worker['process'])['running']) {
                proc_terminate($worker['process'], 9);
                proc_close($worker['process']);
            }
        }
    }
}
// Servicio real compartido. NO equivale a dispatchWhatsappTemplate H9 de punta
// a punta: no se inserta un saliente manual para fingir ese alcance.
foreach ([false, true] as $rollback) {
    $fixture = $world->fixture($rollback ? '3005550807' : '3005550806');
    (new OutreachWhatsappDestinations)->verify(requestFor($actor), $fixture['input']);
    $before = pristine();
    $audits = auditCount();
    $case = $rollback ? 'ensure-after-rollback' : 'ensure-after-commit';
    $results[$case] = ensureConversationRace($case, $actor, $fixture, $directory, $rollback);
    need(pristine() == $before && auditCount() === $audits, 'Ensure no muta miembros/leads/registro ni auditoría');
}
need(! OutreachSendGate::sendsEnabledInCode(),'Gate final cerrado');
echo json_encode(['result' => 'PASS', 'cases' => count($results), 'database' => $server->db, 'host' => $server->host, 'port' => $server->port, 'real_two_process_races' => $mode === 'run' ? 5 : 2, 'synthetic_only' => true, 'http_requests' => 0, 'gate_closed' => true,
    'scope_note' => 'Registry real PostgreSQL y dos ensureConversation reales; no E2E H9 PG ni envíos.',
    'registry_source_sha256' => hash_file('sha256',$source), 'meta_lead_service_source_sha256' => hash_file('sha256',(new ReflectionClass(MetaLeadService::class))->getFileName()),
    'details' => $results],JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
