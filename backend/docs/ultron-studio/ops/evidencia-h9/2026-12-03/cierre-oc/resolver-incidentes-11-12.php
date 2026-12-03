<?php

// CIERRE CONTROLADO de los incidentes #11 y #12 de IRON GUARD (cierre del Centro de Operaciones, 03-12-2026). Adaptado por
// el lead de `general-20261202/incidentes/resolver-incidentes.php` (02-12-2026), con la misma mecánica:
//
// Hace lo MISMO que IronGuardController::updateStatus() con status=resolved (estado, resolved_at, la nota y el suceso de
// estado con IncidentRecorder::addEvent()), firmado por quien lo ejecuta de verdad: ACTOR = el lead por orden expresa del
// propietario del 03-12-2026 («Resuelve correctamente los incidentes #11 y #12»); la nota lo dice. Nada de SQL a mano; el
// CRM no tiene pantalla para resolver incidentes. No se suplanta a ninguna persona.
//
// Falla cerrado: solo #11 y #12; cada uno con EXACTAMENTE su fuente, tipo, gravedad, estado `open`, ocurrencias y última
// vez (las de #11 se fijan por variable tras la primera pasada limpia del monitor desplegado: si el detector vuelve a
// anotar, la evidencia ya no vale y se para); la condición que lo abre se vuelve a comprobar EN VIVO; una transacción por
// incidente con la fila bloqueada; solo pueden cambiar status/resolved_at/resolution/updated_at y debe haber exactamente
// un suceso nuevo. Primero se comprueban TODOS; si uno falla, no se toca ninguno. El #9 (freno cost_cap de hoy) NO está:
// sigue echado y la lista previa lo deja aparte por diseño.
//
// Variables (sudo tiene env_reset: van con `env` DESPUÉS de sudo):
//   RESOLVER_IDS=11,12           ids a cerrar (subconjunto de EXPECTED)
//   OCC11=<n> LAST11='<AAAA-MM-DD HH:MM:SS>'   ocurrencias y última vez del #11 tras la última pasada con el código viejo
//   SOLO_COMPROBAR=si            solo valida, en transacción READ ONLY; no escribe nada
//   RESOLVER_AUTORIZADO=si       obligatorio para escribir
// Uso:
//   ssh -o BatchMode=yes ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data env SOLO_COMPROBAR=si RESOLVER_IDS=11,12 OCC11=9 LAST11='2026-12-03 20:00:15' php" < resolver-incidentes-11-12.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Incident;
use App\Models\IncidentEvent;
use App\Models\Voice\VoiceBrakeEntry;
use App\Services\IronGuard\IncidentRecorder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

const ACTOR = 'lead:orden-del-propietario-2026-12-03';
const PREFIJO_NOTA = 'Cerrado por el lead (Claude) por orden expresa del propietario del 03-12-2026 («Resuelve correctamente los incidentes #11 y #12. No liberes frenos de voz innecesariamente ni desactives protecciones para forzar el 11/11»), tras comprobar en vivo que la condición que lo abrió ya no se da. ';

$occ11 = getenv('OCC11');
$last11 = getenv('LAST11');
if (! is_string($occ11) || preg_match('/^[1-9][0-9]{0,4}$/D', $occ11) !== 1 || ! is_string($last11) || preg_match('/^2026-12-03 [0-2][0-9]:[0-5][0-9]:[0-5][0-9]$/D', $last11) !== 1) {
    echo "PARADO (no se ha tocado nada): faltan OCC11 y LAST11 (ocurrencias y última vez del #11 tras la última pasada con el código viejo)\n";
    exit(2);
}

$EXPECTED = [
    11 => [
        'source' => 'ultron_studio', 'kind' => 'publication_drift', 'severity' => 'high', 'status' => 'open',
        'occurrences' => (int) $occ11, 'last_seen_at' => $last11, 'condicion' => 'publicacion_cuadra_con_el_general',
        'nota' => 'Resuelto con evidencia (03-12-2026). Falso positivo del monitor del H7: desde la aprobación del General (15:42:25 UTC) el motor lee governance.canaryOnly = false y la versión 5c6acd6c declara true; es la deriva documentada del General (RUNBOOK_MODO_GENERAL §1), no una desviación indebida. El monitor la trataba como cualquier deriva: salía con 1, dejaba un ERROR en cada pasada y reabría este incidente. Corrección desplegada por E.1 con la enmienda A4-28 / L9-144 (MONITOR-DERIVA-GENERAL-1): el monitor da por esperada SOLO esa deriva y solo con el General en vigor; cualquier otra deriva, esa sin el General o una lectura caída siguen abriendo publication_drift. Comprobado en vivo: monitor --check=publication --dry-run sale con 0, sin problemas y con expectedDrift = [governance.canaryOnly], y la primera pasada programada tras el despliegue salió sin ERROR. Las puertas de publicar y promover no cambian.',
    ],
    12 => [
        'source' => 'voice', 'kind' => 'voice_brake', 'severity' => 'high', 'status' => 'open',
        'occurrences' => 1, 'last_seen_at' => '2026-12-03 17:11:52', 'condicion' => 'freno_guard_c95bed5b_suelto',
        'nota' => 'Resuelto con evidencia (03-12-2026). El freno de voz c95bed5b (guard_violation, código voice_notice_missing) lo echó el guardián de la transcripción en la llamada canaria de AUT-VOZ-3C: la llamada se contestó, el propietario no oyó nada y a los 10 s el teléfono la cortó, así que el aviso de IA no llegó a decirse. Causa principal (no demostrada): la detección de contestador síncrona de Twilio retenía la llamada; corregida para el registro canario por la Enmienda 23 del H8, desplegada por E.1 el 03-12-2026. El propietario soltó ese freno desde el CRM con su nota, por su decisión del 03-12-2026 (P3: «Lo suelto yo en el CRM»). Comprobado en vivo: c95bed5b suelto; salientes de voz apagadas y cupo diario 0; el freno cost_cap del 03-12 (incidente #9) sigue echado. No hay llamadas hasta AUT-VOZ-3D (04-12-2026).',
    ],
];
const CAMBIOS_PERMITIDOS = ['status', 'resolved_at', 'resolution', 'updated_at'];

function para(string $motivo): never
{
    echo "PARADO (no se ha tocado nada más): {$motivo}\n";
    exit(2);
}

// Condición en vivo: la misma comprobación que el detector que abre el incidente.
function condicionViva(string $condicion): array
{
    if ($condicion === 'publicacion_cuadra_con_el_general') {
        $codigo = Artisan::call('ultron-studio:monitor', ['--check' => ['publication'], '--dry-run' => true, '--json' => true]);
        $r = json_decode(Artisan::output(), true);
        $p = $r['checks']['publication'] ?? [];
        $ok = $codigo === 0 && ($r['dryRun'] ?? null) === true && ($p['ok'] ?? null) === true && ($p['problems'] ?? null) === []
            && ($p['expectedDrift'] ?? null) === ['governance.canaryOnly'];

        return [$ok, 'monitor_publication codigo='.$codigo.' ok='.json_encode($p['ok'] ?? null).' problems='.json_encode($p['problems'] ?? null).' expectedDrift='.json_encode($p['expectedDrift'] ?? null)];
    }
    if ($condicion === 'freno_guard_c95bed5b_suelto') {
        $fila = VoiceBrakeEntry::query()->where('kind', VoiceBrakeEntry::KIND_OPEN)->where('uuid', 'like', 'c95bed5b%')->first();
        $esLaDel12 = $fila !== null && $fila->reason === 'guard_violation' && $fila->created_at?->format('Y-m-d H:i:s') === '2026-12-03 17:11:52';
        $suelta = $fila !== null && VoiceBrakeEntry::query()->where('kind', VoiceBrakeEntry::KIND_RELEASE)->where('brake_id', $fila->id)->exists();
        $otrasGuard = VoiceBrakeEntry::query()->from('voice_brakes as o')->where('o.kind', VoiceBrakeEntry::KIND_OPEN)->where('o.reason', 'guard_violation')
            ->whereNotExists(fn ($q) => $q->from('voice_brakes as r')->whereColumn('r.brake_id', 'o.id'))->count();
        $vozQuieta = ! filter_var(config('voice.outbound.enabled'), FILTER_VALIDATE_BOOLEAN) && (int) config('voice.twilio.daily_call_cap') === 0;

        return [$esLaDel12 && $suelta && $otrasGuard === 0 && $vozQuieta,
            'c95bed5b_es_la_del_12='.json_encode($esLaDel12).' suelto='.json_encode($suelta).' otras_guard_abiertas='.$otrasGuard.' salientes_apagadas_y_cupo_0='.json_encode($vozQuieta)];
    }

    return [false, "condicion_desconocida={$condicion}"];
}

function comprueba(array $EXPECTED, int $id, bool $bloquear): Incident
{
    $e = $EXPECTED[$id];
    $q = Incident::query()->whereKey($id);
    $i = ($bloquear ? $q->lockForUpdate() : $q)->first();
    if ($i === null) {
        para("#{$id} no existe");
    }
    $visto = [
        'source' => (string) $i->source, 'kind' => (string) $i->kind, 'severity' => (string) $i->severity, 'status' => (string) $i->status,
        'occurrences' => (int) $i->occurrences, 'last_seen_at' => $i->last_seen_at?->format('Y-m-d H:i:s'),
    ];
    foreach ($visto as $k => $v) {
        if ($v !== $e[$k]) {
            para("#{$id}: {$k} es ".json_encode($v).', se esperaba '.json_encode($e[$k]).' (el incidente cambió desde el diagnóstico)');
        }
    }
    if ($i->resolved_at !== null || $i->acknowledged_at !== null) {
        para("#{$id}: ya tiene resolved_at/acknowledged_at");
    }
    [$ok, $detalle] = condicionViva($e['condicion']);
    if (! $ok) {
        para("#{$id}: la condición sigue activa o no se pudo comprobar ({$detalle})");
    }
    echo "  #{$id} OK: ".json_encode($visto, JSON_UNESCAPED_UNICODE)." · {$detalle}\n";

    return $i;
}

// ── Entrada ──────────────────────────────────────────────────────────────────
$soloComprobar = getenv('SOLO_COMPROBAR') === 'si';
$autorizado = getenv('RESOLVER_AUTORIZADO') === 'si';
$idsTexto = (string) getenv('RESOLVER_IDS');
echo '[0] '.gmdate('Y-m-d H:i:s').' UTC · modo='.($soloComprobar ? 'SOLO_COMPROBAR' : ($autorizado ? 'RESOLVER' : '¿?'))."\n";
if (! $soloComprobar && ! $autorizado) {
    para('falta RESOLVER_AUTORIZADO=si (o SOLO_COMPROBAR=si)');
}
if (preg_match('/^[1-9][0-9]*(,[1-9][0-9]*)*$/D', $idsTexto) !== 1) {
    para('RESOLVER_IDS vacío o con formato inválido (ej. 11,12)');
}
$ids = array_values(array_unique(array_map('intval', explode(',', $idsTexto))));
foreach ($ids as $id) {
    if (! isset($EXPECTED[$id])) {
        para("#{$id} no está en la lista de este guion (solo #11 y #12)");
    }
}
echo '  firmante='.ACTOR." (quien lo ejecuta de verdad; lo dice también la nota)\n";

// ── 1. Comprobación de TODOS antes de tocar nada (READ ONLY) ─────────────────
echo "[1] COMPROBACIÓN PREVIA (READ ONLY)\n";
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
try {
    foreach ($ids as $id) {
        comprueba($EXPECTED, $id, false);
    }
} finally {
    DB::rollBack();
}
if ($soloComprobar) {
    echo 'SOLO_COMPROBAR: todo en verde; APLICARÍA el cierre de '.implode(', ', array_map(fn ($i) => "#{$i}", $ids)).". No se ha escrito nada.\n";
    exit(0);
}

// ── 2. Cierre, uno por uno, una transacción por incidente ────────────────────
echo "[2] CIERRE\n";
$hechos = [];
foreach ($ids as $id) {
    try {
        DB::transaction(function () use ($EXPECTED, $id): void {
            $antes = comprueba($EXPECTED, $id, true)->getAttributes();
            $sucesosAntes = IncidentEvent::query()->where('incident_id', $id)->count();
            $nota = PREFIJO_NOTA.$EXPECTED[$id]['nota'];
            $fila = Incident::query()->whereKey($id)->first();
            $fila->forceFill(['status' => Incident::STATUS_RESOLVED, 'resolved_at' => now(), 'resolution' => $nota])->save();
            app(IncidentRecorder::class)->addEvent($fila, IncidentEvent::KIND_STATUS, 'Estado cambiado a resolved: '.$nota, ['status' => Incident::STATUS_RESOLVED], ACTOR);

            $despues = Incident::query()->whereKey($id)->first();
            $cambiadas = array_keys(array_filter($despues->getAttributes(), fn ($v, $k) => ($antes[$k] ?? null) != $v, ARRAY_FILTER_USE_BOTH));
            if (array_diff($cambiadas, CAMBIOS_PERMITIDOS) !== []) {
                throw new RuntimeException("#{$id}: cambiaron columnas no previstas: ".implode(',', array_diff($cambiadas, CAMBIOS_PERMITIDOS)));
            }
            if ($despues->status !== Incident::STATUS_RESOLVED || $despues->resolved_at === null || $despues->resolution !== $nota) {
                throw new RuntimeException("#{$id}: la fila no quedó resuelta con su nota");
            }
            $nuevos = IncidentEvent::query()->where('incident_id', $id)->orderByDesc('id')->limit(2)->get();
            if (IncidentEvent::query()->where('incident_id', $id)->count() !== $sucesosAntes + 1
                || $nuevos->first()->kind !== IncidentEvent::KIND_STATUS || $nuevos->first()->actor !== ACTOR) {
                throw new RuntimeException("#{$id}: el suceso de estado no es el esperado");
            }
        });
        $hechos[] = $id;
        echo "  #{$id} RESUELTO (firmante ".ACTOR.")\n";
    } catch (Throwable $e) {
        echo "  #{$id} NO SE CERRÓ (".class_basename($e).': '.mb_substr($e->getMessage(), 0, 200).")\n";
        echo 'PARADO. Cerrados en esta pasada: '.($hechos === [] ? 'ninguno' : implode(', ', array_map(fn ($i) => "#{$i}", $hechos)))."\n";
        exit(3);
    }
}
echo 'FIN: cerrados '.implode(', ', array_map(fn ($i) => "#{$i}", $hechos)).". Comprobar la lista previa (no_serious_incidents) y que ninguno se reabra en las pasadas siguientes del monitor.\n";
