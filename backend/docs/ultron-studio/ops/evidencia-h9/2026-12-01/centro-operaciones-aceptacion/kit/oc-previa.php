<?php

// SOLO LECTURA. Centro de Operaciones de ULTRON STUDIO: el estado de producción que condiciona el PASO 1, leído ANTES
// de desplegar. Sin secretos ni datos de personas: solo valores de configuración no secretos, recuentos, estados y
// antigüedades en minutos. La sesión de la base va en solo lectura. No escribe nada.
// Uso: cd /var/www/api/backend && sudo -u www-data php < oc-previa.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Solo lectura DE VERDAD: dentro de una transacción READ ONLY explícita. «SET default_transaction_read_only» solo no
// basta en Laravel 12: un 25006 lo toma por conexión perdida y repite la orden en una sesión nueva que sí escribe.
DB::statement('SET default_transaction_read_only = on');
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
$v = static fn ($x): string => var_export($x, true);

echo '[0] '.gmdate('Y-m-d H:i:s')." UTC · PCRE ".PCRE_VERSION."\n";

// [1] Configuración (la caché que se sirve). Ninguno es un secreto.
echo '[1] marketing.ultron.enabled = '.$v(config('marketing.ultron.enabled'))."\n";
echo '    marketing.ultron.canary_conversation_id = '.$v(config('marketing.ultron.canary_conversation_id'))."\n";
echo '    marketing.ultron.payment_canary_conversation_id = '.$v(config('marketing.ultron.payment_canary_conversation_id'))."\n";
echo '    marketing.ultron.payment_links_enabled = '.$v(config('marketing.ultron.payment_links_enabled'))."\n";
echo '    marketing.inbound.auto_analyze = '.$v(config('marketing.inbound.auto_analyze'))."\n";
$almacen = (string) config('cache.default');
echo '    app.locale = '.$v(config('app.locale')).' · cache.default = '.$v($almacen).' (driver '.$v(config("cache.stores.$almacen.driver")).') · queue.default = '.$v(config('queue.default'))."\n";

// [2] El esquema del Centro de Operaciones todavía no existe.
$tablas = [];
foreach (['ultron_canary_slots', 'ultron_operation_approvals', 'ultron_operation_events'] as $t) {
    $tablas[] = $t.'='.(Schema::hasTable($t) ? 'EXISTE' : 'no');
}
echo '[2] '.implode(' · ', $tablas).' · marketing_agent_settings.scope='.(Schema::hasColumn('marketing_agent_settings', 'scope') ? 'EXISTE' : 'no')."\n";

// [3] Pausa y freno.
$f = DB::table('marketing_agent_settings')->where('id', 1)->first(['paused']);
echo '[3] fila 1 de marketing_agent_settings: '.($f === null ? 'NO EXISTE' : 'paused='.$v((bool) $f->paused))."\n";
echo '    frenos abiertos (ultron_aborts sin released_at): '.DB::table('ultron_aborts')->whereNull('released_at')->count()."\n";

// [4] La conversación canaria que la migración convertirá en la plaza 1 (sin nombre ni teléfono).
$id = (int) config('marketing.ultron.canary_conversation_id');
$c = $id > 0 ? DB::table('marketing_conversations')->where('id', $id)->first() : null;
if ($c === null) {
    echo "[4] conversación canaria: NO EXISTE (la migración no crearía ninguna plaza: ULTRON no atendería a nadie)\n";
} else {
    $ultimaHumana = DB::table('marketing_messages')->where('conversation_id', $id)->where('direction', 'outbound')
        ->where('sender_type', 'human')->max('created_at');
    $ultimaEntrante = DB::table('marketing_messages')->where('conversation_id', $id)->where('direction', 'inbound')->max('created_at');
    $min = static fn ($t): string => $t === null ? 'nunca' : 'hace '.(int) round((time() - strtotime((string) $t.' UTC')) / 60).' min';
    echo '[4] conversación '.$id.': canal='.$c->channel.' · estado='.$c->status.' · ai_enabled='.$v((bool) $c->ai_enabled)
        .' · relevo='.$v((bool) $c->human_takeover).' · asignada='.$v($c->assigned_to_admin_id !== null)
        .' · revisión='.$v((bool) ($c->staff_review_pending ?? false))."\n";
    echo '    último saliente humano: '.$min($ultimaHumana).' (con la cortesía por defecto de 1440 min, uno más reciente pararía el turno) · último entrante: '.$min($ultimaEntrante)."\n";
}

// [5] Cuatro ojos: cuántas cuentas activas tienen el rol que recibirá las cinco llaves por defecto.
echo '[5] cuentas activas con rol Super Admin: '.DB::table('admins')->where('role', 'Super Admin')->where('status', 'active')->count()."\n";

// [6] Las expresiones regulares nuevas del Centro de Operaciones compilan y se comportan igual en el PCRE del servidor.
$casos = [
    ['/^[a-z_]+\.[a-z_]+$/', 'slot.assigned', 1],
    ['/^\d{4}-\d{2}-\d{2}$/D', '2026-12-01', 1],
    ['/^\d{4}$/D', '0101', 1],
    ['/^\d{1,18}$/D', '991', 1],
    ["/^[\\p{L}\\p{M}][\\p{L}\\p{M}\\s'.\\-]*$/uD", 'Prospecto Sintético', 1],
    ['/\p{L}/u', 'Ñu', 1],
    ['/\p{Nd}(?:[\s().+\-]*\p{Nd}){4,}/u', '+57 300 000 0101', 1],
    ['/\p{Nd}(?:[\s().+\-]*\p{Nd}){4,}/u', 'Prospecto S.', 0],
    ['/\s+/u', 'a b', 1],
    ['/\D+/', '300-000', 1],
];
$mal = 0;
foreach ($casos as [$re, $texto, $esperado]) {
    $r = @preg_match($re, $texto);
    if ($r !== $esperado) {
        $mal++;
        echo '    ✗ '.$re.' con «'.$texto.'» dio '.$v($r).' (esperado '.$esperado.') · '.preg_last_error_msg()."\n";
    }
}
echo '[6] expresiones regulares nuevas: '.($mal === 0 ? 'las 10 comprobaciones dan lo esperado' : $mal.' FALLAN')."\n";

DB::rollBack();
