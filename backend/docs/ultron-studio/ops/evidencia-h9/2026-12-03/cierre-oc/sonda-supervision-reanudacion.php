<?php

// SOLO LECTURA (03-12-2026). Verificación posterior y supervisión del modo GENERAL de ULTRON (se repite cada pocos minutos
// durante 15). Sin textos de conversaciones, teléfonos, nombres, IPs ni tokens: ids, horas, recuentos, estados.
//  [1] modo: ajustes, modo efectivo, techo, freno de ULTRON, freno de la voz;
//  [2] la aprobación del General: quién pidió y quién aprobó (ids, roles, llaves, distintos), y si sus sesiones al pedir y
//      al aprobar usaban el mismo navegador o la misma red (solo «igual/distinto»);
//  [3] Studio: 5c6acd6c (estado, integridad), cabeza de la cadena (firma), partes canario/resto, deriva, sello, oferta;
//  [4] contadores de operación desde la activación y en los últimos 15 min; presupuesto (turnos admitidos 1 h / 24 h);
//      umbrales de bajada; guarda y vigía;
//  [5] mensajes desde la activación: entrantes de prospectos, salientes de ULTRON (conversaciones, longitudes, sello del
//      Studio por estado/versión/paquete), salientes humanos;
//  [6] G-1: ¿ULTRON escribió en alguna conversación con atención humana en las 24 h previas a su mensaje?;
//  [7] errores: ERROR del log desde la activación (recortados, dígitos tapados), trabajos fallidos y colas pendientes;
//  [8] frenos de ULTRON desde la activación y abiertos; [9] voz: freno y llamadas desde la activación.
// Transacción READ ONLY explícita; SAVEPOINT por bloque.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-supervision-general.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Admin;
use App\Models\MarketingAgentSetting;
use App\Models\MarketingMessage;
use App\Models\UltronAbort;
use App\Models\UltronOperationApproval;
use App\Models\UltronStudio\StudioVersion;
use App\Models\Voice\VoiceCall;
use App\Services\Marketing\Ultron\Operations\OperationsGuard;
use App\Services\Marketing\Ultron\Operations\OperationsMetrics;
use App\Services\Marketing\Ultron\UltronScope;
use App\Services\Telephony\VoiceBrake;
use App\Services\UltronStudio\StudioPublications;
use App\Services\UltronStudio\StudioVersions;
use App\Support\Access\CrmPermission;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '45s'");
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$bloque = static function (string $n, callable $f): void {
    DB::statement('SAVEPOINT b');
    try {
        $f();
        DB::statement('RELEASE SAVEPOINT b');
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT b');
        echo "[$n] no se pudo leer: ".class_basename($e).' · '.mb_substr($e->getMessage(), 0, 180)."\n";
    }
};
$ajustes = MarketingAgentSetting::query()->firstOrFail();
$activado = $ajustes->general_activated_at ? Carbon::parse($ajustes->general_activated_at) : null;
// Cierre del Centro de Operaciones (03-12-2026): esta copia cuenta desde la REANUDACIÓN del General (`resumed_at`, que
// pone el CRM al quitar la pausa), no desde la activación de las 15:42:25 UTC: la pausa de 17:44:19 está en medio.
// Si todavía no se ha reanudado (resumed_at anterior a la activación), cuenta desde la activación, como la original.
$reanudado = $ajustes->resumed_at ? Carbon::parse($ajustes->resumed_at) : null;
$porReanudacion = $reanudado !== null && $activado !== null && $reanudado->greaterThan($activado);
$desde = $porReanudacion ? $reanudado : ($activado ?? now()->subMinutes(30));
echo '[0] '.gmdate('Y-m-d H:i:s').' UTC · General activado: '.($activado?->toIso8601String() ?? 'NO').' · pausado: '.($ajustes->paused ? 'SÍ' : 'no')
    .' · cuenta desde la '.($porReanudacion ? 'REANUDACIÓN '.$reanudado->toIso8601String() : 'activación').' · minutos: '.$desde->diffInMinutes(now())."\n";

$bloque('1', function () use ($ajustes, $j): void {
    $scope = app(UltronScope::class);
    echo '[1] ajustes: scope '.$ajustes->scope.' · pausado '.$j((bool) $ajustes->paused).' · operations_version '.$ajustes->operations_version
        .' · presupuesto '.$j([$ajustes->general_budget_turns_per_hour, $ajustes->general_budget_turns_per_day]).' · umbrales '.$j($ajustes->general_descent_thresholds)
        .' · recencia '.$j($ajustes->general_recency_minutes).' min · cortesía '.$j($ajustes->human_cooldown_minutes).' min'."\n";
    echo '    modo efectivo '.$scope->effectiveMode().' · General activo '.$j($scope->generalActive($ajustes)).' · techo '.$j($scope->ceilingEnabled())
        .' · freno de ULTRON '.$j($scope->brakeEngaged()).' · freno de la voz echado '.$j(VoiceBrake::isOpen())."\n";
});

$bloque('2', function () use ($j): void {
    $a = UltronOperationApproval::query()->where('kind', UltronOperationApproval::KIND_MODE_GENERAL)->orderByDesc('id')->first();
    if ($a === null) {
        echo "[2] no hay ninguna aprobación del General\n";

        return;
    }
    $pidio = Admin::query()->find((int) $a->requested_by_admin_id);
    $aprobo = $a->decided_by_admin_id ? Admin::query()->find((int) $a->decided_by_admin_id) : null;
    $llaves = fn (?Admin $x) => $x === null ? '-' : $x->role.' · '.$x->status.' · mode_general '.$j(CrmPermission::allows($x, 'ultron.mode_general')).' · operations_view '.$j(CrmPermission::allows($x, 'ultron.operations_view'));
    echo '[2] aprobación '.substr((string) $a->uuid, 0, 8).' · estado '.$a->status.' · pedida '.$a->created_at?->format('H:i:s').' UTC por #'.$a->requested_by_admin_id.' ('.$llaves($pidio).')'
        ."\n    decidida ".($a->decided_at?->format('H:i:s') ?? '-').' UTC por #'.($a->decided_by_admin_id ?? '-').' ('.$llaves($aprobo).') · personas distintas por cuenta '
        .$j((int) $a->requested_by_admin_id !== (int) $a->decided_by_admin_id).' · caducaba '.($a->expires_at?->format('Y-m-d H:i') ?? '-')."\n";
    $sesion = static function (?int $admin, $cuando) {
        if ($admin === null || $cuando === null) {
            return null;
        }
        $t = Carbon::parse($cuando)->format('Y-m-d H:i:s');

        return DB::table('admin_sessions')->where('admin_id', $admin)->where('created_at', '<=', $t)
            ->where(fn ($q) => $q->whereNull('revoked_at')->orWhere('revoked_at', '>=', $t))->orderByDesc('created_at')->first(['user_agent', 'ip_address', 'created_at']);
    };
    $sp = $sesion((int) $a->requested_by_admin_id, $a->created_at);
    $sa = $sesion($a->decided_by_admin_id ? (int) $a->decided_by_admin_id : null, $a->decided_at);
    if ($sp !== null && $sa !== null) {
        $red = fn ($ip) => implode('.', array_slice(explode('.', (string) $ip), 0, 3));
        echo '    sesión de quien pidió (inicio '.substr((string) $sp->created_at, 11, 8).') frente a la de quien aprobó (inicio '.substr((string) $sa->created_at, 11, 8).'): '
            .(md5((string) $sp->user_agent) === md5((string) $sa->user_agent) ? 'MISMO navegador' : 'otro navegador').' · '
            .($red($sp->ip_address) === $red($sa->ip_address) ? 'MISMA red' : 'otra red')."\n";
    } else {
        echo '    sesiones: no se pudieron emparejar (pidió '.$j($sp !== null).', aprobó '.$j($sa !== null).")\n";
    }
});

$bloque('3', function () use ($j): void {
    $v = StudioVersion::query()->where('uuid', 'like', '5c6acd6c%')->firstOrFail();
    $pub = app(StudioPublications::class);
    $s = $pub->state();
    $t = $pub->promptsTrace();
    echo '[3] 5c6acd6c · '.$v->statusEnum()->value.' · íntegra '.$j(StudioVersions::integrityOk($v)).' · cabeza seq '.($s['head']['seq'] ?? '-').' ('.($s['head']['action'] ?? '-')
        .', firma '.$j($s['head']['signatureOk'] ?? null).') · canario '.$j($s['canary']['versionUuid'] ?? null).' · resto '.$j($s['rest']['versionUuid'] ?? null)
        .' · deriva '.$j($s['drift']).' · sello '.$s['state'].' · oferta '.$j(['modo' => $t['current']['mode'] ?? null, 'version8' => substr((string) ($t['current']['version'] ?? ''), 0, 8), 'paquete8' => substr((string) ($t['current']['bundleHash'] ?? ''), 0, 8)])."\n";
});

$bloque('4', function () use ($desde, $ajustes, $j): void {
    $m = app(OperationsMetrics::class);
    $scope = app(UltronScope::class);
    echo '[4] contadores desde la activación '.$j($m->counters($desde))."\n";
    echo '    últimos 15 min '.$j($m->counters(now()->subMinutes(15)))."\n";
    echo '    presupuesto: admitidos en 1 h '.$scope->admittedTurnsSince(now()->subHour()).' / '.$ajustes->general_budget_turns_per_hour
        .' · en 24 h '.$scope->admittedTurnsSince(now()->subDay()).' / '.$ajustes->general_budget_turns_per_day."\n";
    try {
        echo '    guarda (medidas de bajada) '.mb_substr($j(app(OperationsGuard::class)->measures()), 0, 700)."\n";
    } catch (Throwable $e) {
        echo '    guarda: no se pudo medir · '.class_basename($e)."\n";
    }
});

$bloque('5', function () use ($desde, $j): void {
    $base = MarketingMessage::query()->where('created_at', '>=', $desde);
    $ent = (clone $base)->where('direction', MarketingMessage::DIRECTION_INBOUND);
    $ia = (clone $base)->where('direction', MarketingMessage::DIRECTION_OUTBOUND)->where('sender_type', MarketingMessage::SENDER_AI)->get(['id', 'conversation_id', 'body', 'metadata', 'status', 'created_at']);
    $hum = (clone $base)->where('direction', MarketingMessage::DIRECTION_OUTBOUND)->where('sender_type', MarketingMessage::SENDER_HUMAN);
    $largos = $ia->map(fn ($x) => mb_strlen((string) $x->body));
    echo '[5] desde la activación: entrantes '.(clone $ent)->count().' en '.(clone $ent)->distinct()->count('conversation_id').' conversaciones · salientes de ULTRON '.$ia->count()
        .' en '.$ia->pluck('conversation_id')->unique()->count().' conversaciones · salientes humanos '.(clone $hum)->count()
        .' · longitud de ULTRON máx '.($largos->max() ?? '-').' · media '.($largos->isEmpty() ? '-' : (int) round($largos->avg())).' · estados de envío '.$j($ia->countBy('status')->all())."\n";
    $sellos = $ia->map(function ($x) {
        $m = is_array($x->metadata) ? $x->metadata : [];
        $st = $m['studio'] ?? $m['studio_prompts'] ?? null;

        return is_array($st) ? (($st['state'] ?? $st['offered']['mode'] ?? '?').'/'.substr((string) ($st['version8'] ?? $st['version'] ?? $st['offered']['version8'] ?? ''), 0, 8).'/'.substr((string) ($st['bundle8'] ?? $st['bundle_hash'] ?? $st['offered']['bundle8'] ?? ''), 0, 8)) : 'sin sello en el mensaje';
    })->countBy()->all();
    echo '    sello de los salientes de ULTRON (estado/versión/paquete): '.$j($sellos).' · conversaciones: '.$j($ia->pluck('conversation_id')->unique()->values()->all())."\n";
});

$bloque('6', function () use ($desde, $ajustes): void {
    $ia = MarketingMessage::query()->where('created_at', '>=', $desde)->where('direction', MarketingMessage::DIRECTION_OUTBOUND)->where('sender_type', MarketingMessage::SENDER_AI)->get(['id', 'conversation_id', 'created_at']);
    $min = max(1, (int) ($ajustes->human_cooldown_minutes ?? 1440));
    $violaciones = $ia->filter(fn ($x) => MarketingMessage::query()->where('conversation_id', $x->conversation_id)->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
        ->where('sender_type', MarketingMessage::SENDER_HUMAN)->where('id', '<', $x->id)->where('created_at', '>=', Carbon::parse($x->created_at)->subMinutes($min))->exists());
    echo '[6] G-1: salientes de ULTRON en conversaciones con atención humana en las '.$min.' min previas: '.$violaciones->count()
        .($violaciones->isEmpty() ? '' : ' → conversaciones '.json_encode($violaciones->pluck('conversation_id')->unique()->values()->all()))."\n";
    $conHumano = MarketingMessage::query()->where('created_at', '>=', $desde)->where('direction', MarketingMessage::DIRECTION_INBOUND)
        ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('marketing_messages as h')->whereColumn('h.conversation_id', 'marketing_messages.conversation_id')
            ->where('h.direction', 'outbound')->where('h.sender_type', 'human')->whereColumn('h.id', '<', 'marketing_messages.id')
            ->whereRaw("h.created_at >= marketing_messages.created_at - interval '{$min} minutes'"))->count();
    echo '    entrantes desde la activación en conversaciones con atención humana reciente (ULTRON debe abstenerse): '.$conHumano."\n";
});

$bloque('7', function () use ($desde, $j): void {
    $t = $desde->copy()->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
    $err = [];
    foreach (glob(storage_path('logs/*.log')) ?: [] as $f) {
        foreach (new SplFileObject($f) as $l) {
            $l = (string) $l;
            if (preg_match('/^\[(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d:\d\d)[^\]]*\] (\w+)\.(ERROR|CRITICAL|ALERT|EMERGENCY): (.{0,90})/', $l, $m) && ($m[1].' '.$m[2]) >= $t) {
                $err[] = $m[2].' · '.basename($f).' · '.$m[4].' · '.preg_replace(['/wamid\.[A-Za-z0-9=_\-]+/', '/\d{6,}/'], ['wamid.…', '…'], $m[5]);
            }
        }
    }
    echo '[7] ERROR/CRITICAL del log desde la activación: '.count($err)."\n";
    foreach (array_slice($err, -10) as $e) {
        echo '    '.$e."\n";
    }
    echo '    trabajos fallidos desde la activación: '.$j(DB::table('failed_jobs')->where('failed_at', '>=', $desde)->selectRaw('queue, count(*) as n')->groupBy('queue')->pluck('n', 'queue')->all())
        .' · pendientes por cola: '.$j(DB::table('jobs')->selectRaw('queue, count(*) as n, min(available_at) as mas_viejo')->groupBy('queue')->get()
            ->mapWithKeys(fn ($r) => [$r->queue => $r->n.' (el más viejo hace '.max(0, time() - (int) $r->mas_viejo).' s)'])->all())."\n";
});

$bloque('8', function () use ($desde, $j): void {
    echo '[8] frenos de ULTRON: echados desde la activación '.UltronAbort::query()->where('engaged_at', '>=', $desde)->count().' · abiertos ahora '.UltronAbort::query()->open()->count()
        .' · titulares de brake_engage '.$j(Admin::query()->where('status', 'active')->get()->filter(fn ($a) => CrmPermission::allows($a, 'ultron.brake_engage'))->pluck('id')->map(fn ($i) => '#'.$i)->values()->all())
        .' · de brake_release '.$j(Admin::query()->where('status', 'active')->get()->filter(fn ($a) => CrmPermission::allows($a, 'ultron.brake_release'))->pluck('id')->map(fn ($i) => '#'.$i)->values()->all())."\n";
});

$bloque('9', function () use ($desde, $j): void {
    echo '[9] voz (Sofía): freno echado '.$j(VoiceBrake::isOpen()).' · llamadas creadas desde la activación '.VoiceCall::query()->where('created_at', '>=', $desde)->count()
        .' · llamadas en las últimas 24 h '.VoiceCall::query()->where('created_at', '>=', now()->subDay())->count()."\n";
});

DB::rollBack();
echo "FIN (solo lectura)\n";
