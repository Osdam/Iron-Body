<?php

/**
 * Carrera focalizada LOCAL del registro de destinos verificados. No pertenece
 * a la suite ni expone una ruta. Dos procesos PHP reales, PostgreSQL55432,
 * base QA nueva y fixtures sintéticos. No realiza envíos ni crea entradas falsas.
 * Modos: guard | run|run-ensure <directorio temporal> | worker <payload JSON>.
 */
declare(strict_types=1);

use App\Models\Admin;
use App\Services\Audit\AuditTrail;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Run\OutreachException;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\OutreachWhatsappDestinationPreparation;
use App\Services\Outreach\Run\WhatsappPreparationConsent;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Run\Support\RunWorld;
use Tests\Feature\Outreach\Schema\OutreachConsentFixtures;

$base = dirname(__DIR__, 2);
$expectedBase = '/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/campanas-contactos-nuevos/Iron-Body/backend';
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
need(preg_match('/^subs_bea_qa_wa_new_[0-9]{14}_[0-9]+$/D', (string) getenv('DB_DATABASE')) === 1, 'Solo base nueva QA con prefijo cerrado');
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
    'outreach.whatsapp.contact_preparation_enabled' => true,
    'outreach_consents.legal.commercial.version' => 'c9-whatsapp-comercial/2026-11-22.1',
    'outreach_consents.legal.commercial.text' => 'Autorizo a Iron Body a escribirme por WhatsApp con ofertas.',
    'outreach_consents.require_confirmed_whatsapp_commercial' => true,
]);
Carbon::setTestNow(Carbon::parse('2026-12-10 18:00:00', 'UTC'));
$server = DB::selectOne('SELECT current_database() db,current_user usr,host(inet_server_addr()) host,inet_server_port() port,pg_backend_pid() pid');
need($app->environment('testing') && DB::getDriverName() === 'pgsql', 'Guardia runtime testing');
need($server->db === getenv('DB_DATABASE') && $server->usr === 'ironbody' && $server->host === '127.0.0.1' && (int) $server->port === 55432, 'Guardia servidor real');
need(config('database.connections.pgsql.host') === '127.0.0.1' && (int) config('database.connections.pgsql.port') === 55432, 'Guardia configuración efectiva');
need(in_array(config('database.connections.pgsql.password'), ['', null], true) && in_array(config('database.connections.pgsql.url'), ['', null], true), 'Sin credencial/URL externa efectiva');
$source = (new ReflectionClass(OutreachWhatsappDestinationPreparation::class))->getFileName();
need($source === $base.'/app/Services/Outreach/Run/OutreachWhatsappDestinationPreparation.php', 'Clase del worktree exclusivo');
DB::statement("SET statement_timeout='30s'");
DB::statement("SET lock_timeout='20s'");
$mode = $argv[1] ?? '';
if ($mode === 'guard') {
    echo json_encode(['guard' => 'PASS', 'source' => $source, 'database' => $server->db, 'host' => $server->host, 'port' => $server->port, 'user' => $server->usr], JSON_THROW_ON_ERROR)."\n";
    exit(0);
}

final class NewContactSyntheticWorld
{
    use OutreachConsentFixtures;
    use RunWorld;

    public function actor(): Admin
    {
        return $this->threePeople()['ana'];
    }

    public function fixture(string $phone): array
    {
        $p = $this->socio([], ['phone' => $phone]);
        $request = $this->requestConsent(['member_id' => $p['member'], 'phone_ref' => PhoneRef::fromRaw($phone)]);
        $grant = $this->resolveConsent($request);

        return ['member' => $p['member'], 'phone' => $phone, 'grant' => $grant, 'input' => [
            'memberId' => $p['member'], 'mode' => 'create', 'phoneRef' => PhoneRef::fromRaw($phone),
            'clientRequestId' => (string) Str::uuid(), 'authorizationReference' => 'SYNTHETIC-PG-NEW-CONTACT',
            'evidence' => 'Fixture sintético de concurrencia local; no representa una persona o consentimiento real.',
            'identityAttested' => true, 'numberOwnershipAttested' => true,
        ]];
    }

    public function withdraw(array $f): void
    {
        $this->revokeConsent(['member_id' => $f['member'], 'phone_ref' => PhoneRef::fromRaw($f['phone']), 'created_at' => now()]);
    }
}
function requestFor(int $actor): Request
{
    $r = Request::create('/ops/synthetic-qa-new-contact', 'POST');
    $r->attributes->set('auth_admin', Admin::findOrFail($actor));

    return $r;
}
function preparation(AuditTrail $audit): OutreachWhatsappDestinationPreparation
{
    return new OutreachWhatsappDestinationPreparation(new WhatsappPreparationConsent, $audit);
}
if ($mode === 'worker') {
    fwrite(STDERR, "QA_WORKER_BOOTSTRAPPED\n");
    $payload = json_decode($argv[2] ?? '', true, 32, JSON_THROW_ON_ERROR);
    DB::select("SELECT set_config('application_name',?,false)", [$payload['label']]);
    fwrite(STDERR, "QA_WORKER_LABELED\n");
    $out = ['pid' => getmypid(), 'backend_pid' => (int) $server->pid, 'driver' => 'pgsql'];
    try {
        DB::select('SELECT pg_advisory_lock_shared(?)', [$payload['barrier']]);
        DB::select('SELECT pg_advisory_unlock_shared(?)', [$payload['barrier']]);
        $audit = new class((int) $payload['audit_barrier'], (bool) ($payload['audit_failure'] ?? false)) extends AuditTrail
        {
            public function __construct(private int $barrier, private bool $fail) {}

            public function record(Request $r, array $event): void
            {
                parent::record($r, $event);
                DB::select('SELECT pg_advisory_lock_shared(?)', [$this->barrier]);
                DB::select('SELECT pg_advisory_unlock_shared(?)', [$this->barrier]);
                if ($this->fail) {
                    throw new RuntimeException('SYNTHETIC_NEW_CONTACT_AUDIT_FAILURE');
                }
            }
        };
        $out['result'] = preparation($audit)->prepare(requestFor($payload['actor']), $payload['input']);
    } catch (OutreachException $e) {
        $out['domain'] = ['code' => $e->errorCode, 'status' => $e->status];
    } catch (Throwable $e) {
        $out['error'] = ['class' => $e::class, 'message' => $e->getMessage()];
    }
    need(! OutreachSendGate::sendsEnabledInCode(), 'Gate debe seguir cerrado');
    Http::assertNothingSent();
    echo json_encode($out, JSON_THROW_ON_ERROR)."\n";
    exit(0);
}
need($mode === 'run' && is_dir($argv[2] ?? ''), 'Uso run <temporal QA>');
$directory = realpath($argv[2]);
need(is_string($directory) && str_starts_with($directory, realpath(sys_get_temp_dir()).'/wa-registry-pg-'), 'Temporal QA exclusivo');
need(DB::table('members')->count() === 0 && DB::table('admins')->count() === 0, 'DB nueva vacía');
$world = new NewContactSyntheticWorld;
$actor = (int) $world->actor()->id;
function immutableSnapshot(): string
{
    $out = [];
    foreach (['members', 'users', 'outreach_consents'] as $t) {
        $out[$t] = DB::table($t)->orderBy('id')->get()->all();
    }

    return json_encode($out, JSON_THROW_ON_ERROR);
}
function counts(): array
{
    return ['lead' => DB::table('marketing_leads')->count(), 'dest' => DB::table(WhatsappDestination::TABLE)->count(), 'audit' => DB::table('audit_logs')->where('entity', 'whatsapp_destination')->count()];
}
function unchangedComms(): void
{
    foreach (['marketing_conversations', 'marketing_messages', 'outreach_jobs', 'outreach_outcomes'] as $t) {
        need(DB::table($t)->count() === 0, 'Cero comunicaciones/jobs: '.$t);
    }
    need(DB::table('marketing_leads')->whereNotNull('meta_user_id')->count() === 0, 'No inventar ID Meta');
    need(DB::table('marketing_leads')->where('consent_status', '!=', 'unknown')->count() === 0, 'No inventar granted legado');
    need(! OutreachSendGate::sendsEnabledInCode(), 'Gatefalse');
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
        if ((int) $row->n >= $count) {
            if (! $domainContention) {
                return;
            }
            // El servicio nuevo serializa primero por número con un advisory
            // transaccional: es contención del dominio aunque ambos wait_event
            // sean advisory. Exigimos que un WORKER bloquee al otro; la barrera
            // artificial del padre por sí sola nunca satisface este control.
            $waiting = DB::select("SELECT pid,pg_blocking_pids(pid)::text blockers FROM pg_stat_activity WHERE application_name LIKE ? AND wait_event_type='Lock'", [$label.'%']);
            $pids = array_column(array_map(static fn ($v): array => (array) $v, $waiting), 'pid');
            foreach ($waiting as $connection) {
                if (array_intersect($pids, array_filter(explode(',', trim($connection->blockers, '{}')))) !== []) {
                    return;
                }
            }
        }
        usleep(20_000);
    } while (microtime(true) < $deadline);
    $activity = DB::select('SELECT pid, application_name, wait_event_type, wait_event, state FROM pg_stat_activity WHERE datname = current_database()');
    throw new RuntimeException('No se acreditó la contención real de '.$count.' procesos '.json_encode($activity, JSON_THROW_ON_ERROR));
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
$f = $world->fixture('3005550911');
$before = immutableSnapshot();
$n = counts();
$r = raceRegistry('new-same-operation', $actor, $f['input'], $f['input'], $directory);
$rows = array_values(array_filter($r['workers'], fn ($w) => isset($w['result'])));
need(count($rows) === 2 && count(array_filter($rows, fn ($w) => $w['result']['replayed'] === false)) === 1 && count(array_filter($rows, fn ($w) => $w['result']['replayed'] === true)) === 1, 'Create y replay reales');
need($rows[0]['result']['prepared']['uuid'] === $rows[1]['result']['prepared']['uuid'], 'Mismo destino persistente');
need(counts() === ['lead' => $n['lead'] + 1, 'dest' => $n['dest'] + 1, 'audit' => $n['audit'] + 1] && immutableSnapshot() === $before, 'Una alta completa sin tocar C9/fichas');
unchangedComms();
$results['same_operation'] = $r;

$a = $world->fixture('3005550912');
$b = $world->fixture('3005550913');
$b['input']['clientRequestId'] = $a['input']['clientRequestId'];
$before = immutableSnapshot();
$n = counts();
$r = raceRegistry('new-same-uuid-different-members', $actor, $a['input'], $b['input'], $directory);
need(count(array_filter($r['workers'], fn ($w) => isset($w['result']))) === 1, 'Solo una operación gana');
need(count(array_filter($r['workers'], fn ($w) => ($w['domain']['status'] ?? null) === 409)) === 1, 'Otra operación 409');
need(counts() === ['lead' => $n['lead'] + 1, 'dest' => $n['dest'] + 1, 'audit' => $n['audit'] + 1] && immutableSnapshot() === $before, 'Sin lead parcial ni cruce de miembro');
unchangedComms();
$results['same_uuid_different_members'] = $r;

$f = $world->fixture('3005550914');
$other = $f['input'];
$other['clientRequestId'] = (string) Str::uuid();
$before = immutableSnapshot();
$n = counts();
$r = raceRegistry('new-same-member-different-uuid', $actor, $f['input'], $other, $directory);
need(count(array_filter($r['workers'], fn ($w) => isset($w['result']))) === 1 && count(array_filter($r['workers'], fn ($w) => ($w['domain']['status'] ?? null) === 409)) === 1, 'Un solo contacto para miembro');
need(counts() === ['lead' => $n['lead'] + 1, 'dest' => $n['dest'] + 1, 'audit' => $n['audit'] + 1] && immutableSnapshot() === $before, 'No duplicar contacto con otra clave');
unchangedComms();
$results['same_member_different_uuid'] = $r;

$f = $world->fixture('3005550915');
$before = immutableSnapshot();
$n = counts();
$base = random_int(7800000, 7890000);
$w = spawnRegistryWorker(['actor' => $actor, 'input' => $f['input'], 'label' => 'new-audit-failure', 'barrier' => $base, 'audit_barrier' => $base + 1, 'audit_failure' => true], $directory);
$failure = collectRegistryWorker($w);
need(($failure['error']['message'] ?? null) === 'SYNTHETIC_NEW_CONTACT_AUDIT_FAILURE', 'Auditó y falló de forma sintética');
need(counts() === $n && immutableSnapshot() === $before, 'Rollback lead+destino+auditoría');
$retry = preparation(new AuditTrail)->prepare(requestFor($actor), $f['input']);
need($retry['replayed'] === false && counts() === ['lead' => $n['lead'] + 1, 'dest' => $n['dest'] + 1, 'audit' => $n['audit'] + 1], 'Retry limpio tras rollback');
unchangedComms();
$results['audit_rollback'] = ['failed' => $failure, 'retry' => $retry];

$f = $world->fixture('3005550916');
$world->withdraw($f);
$before = immutableSnapshot();
$n = counts();
try {
    preparation(new AuditTrail)->prepare(requestFor($actor), $f['input']);
    throw new RuntimeException('No debe aceptar baja');
} catch (OutreachException $e) {
    need($e->status === 409, 'Rechazo con baja');
    $results['withdrawn_consent'] = ['code' => $e->errorCode];
}
need(counts() === $n && immutableSnapshot() === $before, 'Baja conservada y cero alta');
unchangedComms();
echo json_encode(['result' => 'PASS', 'cases' => count($results), 'database' => $server->db, 'host' => $server->host, 'port' => $server->port, 'two_process_races' => 3, 'gate_closed' => true, 'http_requests' => 0, 'synthetic_only' => true, 'source_sha256' => hash_file('sha256',$source), 'details' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
