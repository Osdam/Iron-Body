<?php

// SOLO LECTURA. Centro de Operaciones de ULTRON STUDIO: lo que tiene que verse en producción DESPUÉS del PASO 1 (y sigue
// valiendo tras el PASO 2, que no toca esquema, rutas ni programador). Con el código que se sirve: la caché de
// configuración y la de rutas reales. No envía nada, no llama a ningún proveedor y no escribe: la sesión de la base va en
// solo lectura. Sin secretos ni datos de personas: solo identificadores de conversación, recuentos, estados y nombres de
// objetos del esquema. Sale con 0 si todo cuadra y con 1 si algo no (cada ✗ dice qué).
// Uso: cd /var/www/api/backend && sudo -u www-data php -- [--pausa=false|true] [--frenos=<n>] < oc-posterior.php
//   --pausa y --frenos: lo que dio oc-previa.php [3] ANTES de desplegar («pausa y freno como antes»). Sin ellos, false y 0
//   (lo leído el 01-12) y se dice.

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Marketing\Ultron\UltronScope;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// Solo lectura DE VERDAD: dentro de una transacción READ ONLY explícita. Con solo «SET default_transaction_read_only = on»
// no basta en Laravel: un 25006 («Read only sql transaction») lo toma por una conexión perdida (LostConnectionDetector),
// RECONECTA y repite la orden en una sesión nueva que sí escribe (comprobado en local el 01-12). Dentro de una
// transacción no reintenta: relanza. Se deshace al final; nada queda abierto.
DB::statement('SET default_transaction_read_only = on');
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");

const CANARIA = 991;
$opc = ['pausa' => 'false', 'frenos' => '0'];
$dadas = [];
foreach (array_slice($argv ?? [], 1) as $a) {
    if (preg_match('/^--(pausa|frenos)=(true|false|[0-9]{1,4})$/D', (string) $a, $m) === 1) {
        $opc[$m[1]] = $m[2];
        $dadas[] = $m[1];
    }
}
$mal = 0;
$si = static function (string $t): void { echo '   ✓ '.$t."\n"; };
$no = static function (string $t) use (&$mal): void { echo '   ✗ '.$t."\n"; $mal++; };
$ok = static function (bool $c, string $t) use ($si, $no): void { $c ? $si($t) : $no($t); };
$v = static fn ($x): string => var_export($x, true);
$q = static fn (string $sql, array $b = []) => DB::select($sql, $b);
$uno = static fn (string $sql, array $b = []) => DB::selectOne($sql, $b);

echo '[0] '.gmdate('Y-m-d H:i:s').' UTC · sesión de base: solo lectura · «como antes»: pausa='.$opc['pausa'].' frenos='.$opc['frenos']
    .(count($dadas) === 2 ? ' (los de oc-previa.php)' : ' (POR DEFECTO, lo leído el 01-12: pasa --pausa y --frenos con lo de antes)')."\n";

try {
    // [1] Las cinco migraciones, registradas.
    echo "[1] Migraciones del Centro de Operaciones\n";
    $migs = [
        '2026_12_01_100001_add_operations_to_marketing_agent_settings',
        '2026_12_01_100002_create_ultron_canary_slots_table',
        '2026_12_01_100003_create_ultron_operation_approvals_table',
        '2026_12_01_100004_create_ultron_operation_events_table',
        '2026_12_01_100005_seed_ultron_canary_slot_from_env',
    ];
    $reg = DB::table('migrations')->whereIn('migration', $migs)->count();
    $ok($reg === 5, "registradas: {$reg} de 5");

    // [2] El esquema: tres tablas, los privilegios de la aplicación, las 17 columnas, las llaves, los CHECK y los índices.
    echo "[2] Esquema\n";
    $yo = (string) $uno('select current_user as u')->u;
    foreach (['ultron_canary_slots', 'ultron_operation_approvals', 'ultron_operation_events'] as $t) {
        $f = $uno('select r.rolname as dueno from pg_class c join pg_roles r on r.oid = c.relowner where c.oid = to_regclass(?)', ["public.$t"]);
        if ($f === null) {
            $no("{$t}: NO EXISTE");
            continue;
        }
        if ($f->dueno === $yo) {
            $si("{$t}: existe · dueño {$f->dueno} · la sesión es el dueño (no la aplicación): privilegios no comprobados");
            continue;
        }
        $p = $uno("select has_table_privilege(current_user, ?, 'SELECT') as r, has_table_privilege(current_user, ?, 'INSERT') as a,
                          has_table_privilege(current_user, ?, 'UPDATE') as w, has_table_privilege(current_user, ?, 'DELETE') as d,
                          has_table_privilege(current_user, ?, 'TRUNCATE') as tr, has_table_privilege(current_user, ?, 'REFERENCES') as x,
                          has_table_privilege(current_user, ?, 'TRIGGER') as tg", array_fill(0, 7, "public.$t"));
        $s = $uno("select count(*) as n, count(*) filter (where has_sequence_privilege(current_user, s.oid, 'USAGE')) as u
                     from pg_depend d join pg_class s on s.oid = d.objid and s.relkind = 'S'
                    where d.classid = 'pg_class'::regclass and d.refobjid = to_regclass(?) and d.deptype in ('a', 'i')", ["public.$t"]);
        $priv = ($p->r ? 'r' : '').($p->a ? 'a' : '').($p->w ? 'w' : '').($p->d ? 'd' : '').($p->tr ? 'D' : '').($p->x ? 'x' : '').($p->tg ? 't' : '');
        $ok($priv === 'rawd' && (int) $s->n === 1 && (int) $s->u === 1,
            "{$t}: existe · dueño {$f->dueno} · {$yo} con «{$priv}» (esperado rawd, lo declarado) · secuencias {$s->n}, con USAGE {$s->u} (esperado 1 y 1)");
    }
    $nuevas = ['scope', 'canary_capacity', 'canary_auto_assign', 'canary_auto_max_per_hour', 'canary_auto_recent_hours',
        'canary_idle_minutes', 'canary_long_occupancy_minutes', 'human_cooldown_minutes', 'general_activated_at',
        'general_activated_by', 'general_approved_by', 'general_budget_turns_per_hour', 'general_budget_turns_per_day',
        'general_descent_thresholds', 'general_recency_minutes', 'general_declarations', 'operations_version'];
    $hay = array_map(static fn ($r) => $r->n, $q("select a.attname as n from pg_attribute a where a.attrelid = to_regclass('public.marketing_agent_settings') and a.attnum > 0 and not a.attisdropped"));
    $faltan = array_values(array_diff($nuevas, $hay));
    $ok($faltan === [], 'marketing_agent_settings: las 17 columnas nuevas'.($faltan === [] ? '' : ' · FALTAN '.implode(', ', $faltan)));
    $con = [];
    foreach ($q("select c.conname as n, c.contype as t, c.convalidated as ok, coalesce(c.confrelid::regclass::text, '-') as ref, c.confdeltype as del
                   from pg_constraint c where c.conrelid in (to_regclass('public.marketing_agent_settings'), to_regclass('public.ultron_canary_slots'),
                        to_regclass('public.ultron_operation_approvals'))") as $r) {
        $con[$r->n] = $r;
    }
    foreach (['mas_scope_valid', 'mas_canary_capacity_range', 'ucs_slot_no_range', 'ucs_origin_valid', 'uoa_kind_valid', 'uoa_status_valid', 'uoa_four_eyes'] as $c) {
        $ok(isset($con[$c]) && $con[$c]->t === 'c' && $con[$c]->ok, "CHECK {$c}: ".(isset($con[$c]) ? 'presente y validado' : 'NO EXISTE'));
    }
    $fk = static fn (string $n): string => isset($con[$n]) && $con[$n]->t === 'f' ? $con[$n]->ref.' · ON DELETE '.$con[$n]->del.' · validada '.$v($con[$n]->ok) : 'NO EXISTE';
    foreach (['marketing_agent_settings_general_activated_by_foreign' => 'admins · ON DELETE n · validada true',
        'marketing_agent_settings_general_approved_by_foreign' => 'admins · ON DELETE n · validada true',
        'ultron_canary_slots_conversation_id_foreign' => 'marketing_conversations · ON DELETE c · validada true'] as $n => $esp) {
        $ok($fk($n) === $esp, "llave {$n} → ".$fk($n)." (esperado {$esp})");
    }
    $ix = [];
    foreach ($q("select c.relname as n, i.indisunique as u, i.indpred is not null as parcial from pg_index i join pg_class c on c.oid = i.indexrelid
                  where i.indrelid = to_regclass('public.ultron_canary_slots')") as $r) {
        $ix[$r->n] = $r;
    }
    foreach (['ucs_conversation_active', 'ucs_slot_no_active'] as $n) {
        $ok(isset($ix[$n]) && $ix[$n]->u && $ix[$n]->parcial, "índice único parcial {$n}: ".(isset($ix[$n]) ? 'único '.$v($ix[$n]->u).' · parcial '.$v($ix[$n]->parcial) : 'NO EXISTE'));
    }

    // [3] La fila única de ajustes: alcance Canarios, automática apagada, General inactivo y sin cifras.
    echo "[3] Ajustes (fila 1 de marketing_agent_settings)\n";
    $a = DB::table('marketing_agent_settings')->where('id', 1)->first();
    if ($a === null) {
        $no('la fila 1 NO EXISTE');
    } else {
        // CIERRE DEL CENTRO DE OPERACIONES, 03-12-2026: el General está APROBADO desde las 15:42:25 UTC (aprobación
        // 6bebb588) y en PAUSA desde las 17:44:19 UTC (modo off; la aprobación se conserva). Esta copia del kit comprueba
        // ese estado (las del 01-12 y 02-12 esperaban Canarios y el General inactivo) y deja la línea del General para que
        // el lanzador exija que sea la MISMA antes y después de desplegar.
        $ok($a->scope === 'general', 'scope = '.$v($a->scope).' (esperado general: aprobado el 03-12 a las 15:42:25 UTC)');
        $ok((int) $a->canary_capacity === 1, 'canary_capacity = '.$v($a->canary_capacity).' (esperado 1)');
        $ok(! (bool) $a->canary_auto_assign, 'canary_auto_assign = '.$v((bool) $a->canary_auto_assign).' (esperado false: la automática, apagada)');
        $nulos = ['general_activated_at', 'general_activated_by', 'general_approved_by'];
        $vacias = array_values(array_filter($nulos, static fn ($c) => $a->{$c} === null));
        $ok($vacias === [], 'General aprobado: activación y aprobación con valor ('.count($nulos).' columnas)'.($vacias === [] ? '' : ' · VACÍAS: '.implode(', ', $vacias)));
        echo '   · línea del General: activado '.$v($a->general_activated_at).' por #'.$v($a->general_activated_by).' · aprobado por #'.$v($a->general_approved_by)."\n";
        $ok((int) $a->general_budget_turns_per_hour === 30 && (int) $a->general_budget_turns_per_day === 200,
            'presupuestos del General guardados el 02-12: '.$v($a->general_budget_turns_per_hour).'/h y '.$v($a->general_budget_turns_per_day).'/día (esperado 30 y 200)');
        $ok($a->general_descent_thresholds !== null && $a->general_declarations !== null, 'umbrales y declaraciones del General guardados');
        echo '   · huella de umbrales y declaraciones del General: '.substr(hash('sha256', (string) $a->general_descent_thresholds.'|'.(string) $a->general_declarations), 0, 16)."\n";
        echo '   · por defecto: auto_max_per_hour '.$a->canary_auto_max_per_hour.' · auto_recent_hours '.$a->canary_auto_recent_hours
            .' · idle '.$a->canary_idle_minutes.' min · ocupación larga '.$a->canary_long_occupancy_minutes.' min · cortesía humana '
            .$a->human_cooldown_minutes.' min · recencia General '.$a->general_recency_minutes.' min · operations_version '.$a->operations_version."\n";
        $ok($v((bool) $a->paused) === $opc['pausa'], 'paused = '.$v((bool) $a->paused).' (como antes: '.$opc['pausa'].')');
    }

    // [4] Las plazas: una, la 1, de la canaria, fijada, activa, migrada; ninguna otra.
    echo "[4] Plazas canarias\n";
    $total = DB::table('ultron_canary_slots')->count();
    $activas = DB::table('ultron_canary_slots')->whereNull('released_at')->get();
    $ok($total === 1 && $activas->count() === 1, "filas {$total} · activas {$activas->count()} (esperado 1 y 1: ninguna otra plaza)");
    $cfg = config('marketing.ultron.canary_conversation_id');
    $ok((int) $cfg === CANARIA, 'la variable de la canaria sigue en el entorno: marketing.ultron.canary_conversation_id = '.$v($cfg).' (esperado '.CANARIA.' hasta aceptar todo)');
    $p1 = $activas->first();
    if ($p1 !== null) {
        $ok((int) $p1->slot_no === 1 && (int) $p1->conversation_id === CANARIA && (bool) $p1->pinned && $p1->origin === 'migrated'
            && $p1->suspended_at === null && $p1->assigned_by_type === 'system',
            'plaza '.$p1->slot_no.' · conversación '.$p1->conversation_id.' · fijada '.$v((bool) $p1->pinned).' · origen '.$p1->origin
            .' · suspendida '.$v($p1->suspended_at !== null).' · asignada por '.$p1->assigned_by_type.' (esperado 1 · '.CANARIA.' · true · migrated · false · system)');
        $lc = DB::table('marketing_conversations')->where('id', (int) $p1->conversation_id)->value('lead_id');
        $ok($lc !== null && (int) $lc === (int) $p1->lead_id, 'el lead de la plaza es el de la conversación: '.$v($lc !== null && (int) $lc === (int) $p1->lead_id));
    }

    // [5] El historial y las aprobaciones.
    echo "[5] Historial y aprobaciones\n";
    $migradas = DB::table('ultron_operation_events')->where('event', 'slot.migrated')->where('conversation_id', CANARIA)->count();
    $ok($migradas === 1, "evento slot.migrated de la conversación ".CANARIA.": {$migradas} (esperado 1)");
    $porEvento = DB::table('ultron_operation_events')->selectRaw('event, count(*) as n')->groupBy('event')->orderBy('event')->get()
        ->map(static fn ($r) => $r->event.' '.$r->n)->implode(' · ');
    echo '   · eventos por tipo: '.($porEvento === '' ? 'ninguno' : $porEvento)." (justo tras el paso 1: solo slot.migrated 1)\n";
    $porEstado = DB::table('ultron_operation_approvals')->selectRaw('kind, status, count(*) as n')->groupBy('kind', 'status')->orderBy('kind')->get()
        ->map(static fn ($r) => $r->kind.'/'.$r->status.' '.$r->n)->implode(' · ');
    echo '   · aprobaciones: '.($porEstado === '' ? 'ninguna' : $porEstado)." (justo tras el paso 1: ninguna)\n";

    // [6] El freno y el alcance que decide el servidor (UltronScope, solo lectura).
    echo "[6] Freno y alcance\n";
    $frenos = DB::table('ultron_aborts')->whereNull('released_at')->count();
    $ok((string) $frenos === $opc['frenos'], "frenos abiertos (ultron_aborts sin released_at): {$frenos} (como antes: {$opc['frenos']})");
    $scope = app(UltronScope::class);
    $modo = $scope->effectiveMode();
    $esperado = $frenos > 0 ? 'brake' : ($opc['pausa'] === 'true' ? 'off' : 'canary');
    $ok($modo === $esperado, "modo efectivo: {$modo} (esperado {$esperado})");
    $d = $scope->authorizes(CANARIA);
    $okCanaria = $esperado === 'canary'
        ? ($d->allowed && $d->reason === UltronScope::REASON_ADMITTED_SLOT && $d->part === 'canary')
        : ! $d->allowed;
    $ok($okCanaria, 'conversación '.CANARIA.': '.($d->allowed ? 'ADMITIDA' : 'no admitida').' · '.$d->reason.' · modo '.$d->mode.' · parte '.$v($d->part)
        .($esperado === 'canary' ? ' (esperado ADMITIDA · admitted_canary_slot · canary: como hoy)' : ' (esperado no admitida: pausa o freno)'));
    $d0 = $scope->authorizes(0);
    $ok(! $d0->allowed, 'una conversación sin plaza (id 0): '.($d0->allowed ? 'ADMITIDA' : 'no admitida').' · '.$d0->reason.' (esperado no admitida)');

    // [7] La configuración que no cambia.
    echo "[7] Configuración (la caché que se sirve)\n";
    $ok(config('marketing.ultron.enabled') === true, 'marketing.ultron.enabled = '.$v(config('marketing.ultron.enabled')).' (esperado true)');
    $ok((int) config('marketing.ultron.payment_canary_conversation_id') === CANARIA, 'payment_canary_conversation_id = '.$v(config('marketing.ultron.payment_canary_conversation_id')));
    $ok(config('marketing.ultron.payment_links_enabled') === false, 'payment_links_enabled = '.$v(config('marketing.ultron.payment_links_enabled')).' (esperado false)');
    $ok(config('marketing.inbound.auto_analyze') === false, 'marketing.inbound.auto_analyze = '.$v(config('marketing.inbound.auto_analyze')).' (esperado false)');
    $ok(constant('App\Services\Voice\VoiceCallPolicy::CALLS_ENABLED_IN_CODE') === true && constant('App\Services\Outreach\Run\OutreachSendGate::SENDS_ENABLED_IN_CODE') === false,
        'llaves de llamadas y envíos: CALLS '.$v(constant('App\Services\Voice\VoiceCallPolicy::CALLS_ENABLED_IN_CODE')).' · SENDS '
        .$v(constant('App\Services\Outreach\Run\OutreachSendGate::SENDS_ENABLED_IN_CODE')).' (esperado true · false, como antes)');

    // [8] Las 20 rutas, de la caché de rutas que se sirve.
    echo "[8] Rutas\n";
    $esperadas = ['GET|HEAD api/admin/ultron/operations', 'GET|HEAD api/admin/ultron/operations/approvals',
        'GET|HEAD api/admin/ultron/operations/candidates', 'GET|HEAD api/admin/ultron/operations/events',
        'GET|HEAD api/admin/ultron/operations/general/readiness', 'GET|HEAD api/admin/ultron/operations/slots',
        'POST api/admin/ultron/operations/approvals', 'POST api/admin/ultron/operations/approvals/{uuid}/cancel',
        'POST api/admin/ultron/operations/approvals/{uuid}/decide', 'POST api/admin/ultron/operations/brake/engage',
        'POST api/admin/ultron/operations/general/declarations', 'POST api/admin/ultron/operations/mode',
        'POST api/admin/ultron/operations/slots', 'POST api/admin/ultron/operations/slots/{uuid}/handoff',
        'POST api/admin/ultron/operations/slots/{uuid}/pin', 'POST api/admin/ultron/operations/slots/{uuid}/release',
        'POST api/admin/ultron/operations/slots/{uuid}/resume', 'POST api/admin/ultron/operations/slots/{uuid}/suspend',
        'POST api/admin/ultron/operations/slots/{uuid}/unpin', 'PUT api/admin/ultron/operations/settings'];
    $todas = app('router')->getRoutes();
    $vistas = [];
    foreach ($todas as $r) {
        if (str_starts_with($r->uri(), 'api/admin/ultron/operations')) {
            $vistas[] = implode('|', $r->methods()).' '.$r->uri();
        }
    }
    sort($vistas, SORT_STRING);
    $e2 = $esperadas;
    sort($e2, SORT_STRING);
    $ok($vistas === $e2, 'bajo api/admin/ultron/operations: '.count($vistas).' rutas, exactamente las 20 de rutas.txt'
        .($vistas === $e2 ? '' : ' · DISTINTAS: sobran ['.implode(' | ', array_diff($vistas, $e2)).'] faltan ['.implode(' | ', array_diff($e2, $vistas)).']'));
    echo '   · rutas registradas en total: '.count($todas)." (antes 1052; después 1072)\n";

    // [9] Las dos tareas nuevas y el vigía, en el programador; y las órdenes, registradas.
    echo "[9] Programador y órdenes\n";
    $tareas = [];
    foreach (app(Schedule::class)->events() as $e) {
        $tareas[] = $e->expression.' '.Illuminate\Console\Scheduling\Event::normalizeCommand((string) ($e->command ?? ''));
    }
    foreach (['ultron:release-idle-slots', 'ultron:operations-guard', 'ultron:turn-watchdog'] as $c) {
        $n = count(array_filter($tareas, static fn ($t) => $t === '*/5 * * * * php artisan '.$c));
        $ok($n === 1, "schedule: «*/5 * * * * php artisan {$c}»: {$n} (esperado 1)");
    }
    $ordenes = Artisan::all();
    $ok(isset($ordenes['ultron:release-idle-slots'], $ordenes['ultron:operations-guard']), 'órdenes ultron:release-idle-slots y ultron:operations-guard registradas');
} catch (Throwable $e) {
    $no('NO SE PUDO LEER ('.class_basename($e).' en '.basename($e->getFile()).':'.$e->getLine().')');
}

try {
    $ro = (string) DB::selectOne('show transaction_read_only')->transaction_read_only;
} catch (Throwable $e) {
    $ro = '?';
}
$ok($ro === 'on', "la transacción de esta lectura: transaction_read_only = {$ro} (esperado on)");
DB::rollBack();
echo $mal === 0 ? "RESULTADO: EN VERDE (solo lectura)\n" : "RESULTADO: {$mal} COMPROBACIÓN(ES) EN ROJO (solo lectura)\n";
exit($mal === 0 ? 0 : 1);
