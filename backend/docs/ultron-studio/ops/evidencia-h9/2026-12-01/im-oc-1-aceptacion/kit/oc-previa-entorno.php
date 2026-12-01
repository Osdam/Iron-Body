<?php

// SOLO LECTURA. Lo que oc-previa.php no mira y el PASO 1 necesita, leído en producción ANTES de desplegar:
//  (1) que el FICHERO de entorno defina MARKETING_ULTRON_CANARY_CONVERSATION_ID=991. La migración 5 (la plaza 1) corre
//      con la caché de configuración VACIADA por ironbody-migrate (config:clear antes de migrar), así que lee el fichero,
//      no la caché: si el fichero no lo tuviera, no crearía ninguna plaza y ULTRON dejaría de atender a la #991.
//      Del fichero se lee UNA clave, por su nombre exacto, y solo se imprime su forma (991 · otro valor · vacía ·
//      ausente · repetida): nunca otra línea ni otro valor (memoria «env-nunca-grep-por-prefijo»).
//  (2) la voz, porque el guion va con --llamadas=abiertas: llamadas vivas, trabajos en la cola voice y el freno de voz.
//  (3) los recuentos de partida: rutas, tareas del programador y las dos órdenes nuevas (todavía no registradas).
// La base, dentro de una transacción READ ONLY explícita (con solo default_transaction_read_only, Laravel reintenta un
// 25006 en una sesión nueva: ver oc-posterior.php). Sin secretos ni datos de personas.
// Uso: cd /var/www/api/backend && sudo -u www-data php < oc-previa-entorno.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";

$k = 'MARKETING_ULTRON_CANARY_CONVERSATION_ID';
$txt = @file_get_contents(base_path('.env'));
if ($txt === false) {
    $forma = 'FICHERO ILEGIBLE';
} else {
    $n = preg_match_all('/^[ \t]*(?:export[ \t]+)?'.$k.'[ \t]*=/m', $txt);
    try {
        $vals = Dotenv\Dotenv::parse($txt);
    } catch (Throwable $e) {
        $vals = null;
    }
    if ($vals === null) {
        $forma = 'NO SE PUEDE ANALIZAR';
    } elseif (! array_key_exists($k, $vals)) {
        $forma = 'ausente';
    } elseif ($n > 1) {
        $forma = 'repetida ('.$n.' líneas)';
    } elseif ($vals[$k] === null || $vals[$k] === '') {
        $forma = 'vacía';
    } else {
        $forma = $vals[$k] === '991' ? '991' : 'otro valor';
    }
    unset($txt, $vals);
}
echo "[1] {$k} en el fichero de entorno: {$forma} (la caché de configuración dice ".var_export(config('marketing.ultron.canary_conversation_id'), true).")\n";

try {
    echo '[2] voz: llamadas vivas '.App\Models\Voice\VoiceCall::query()->whereIn('status', App\Models\Voice\VoiceCall::LIVE)->count()
        .' ('.implode(', ', App\Models\Voice\VoiceCall::LIVE).') · trabajos en la cola voice: '.DB::table('jobs')->where('queue', 'voice')->count()."\n";
    echo '    freno de voz: '.(App\Services\Telephony\VoiceBrake::isOpen() ? 'ECHADO' : 'suelto')."\n";
} catch (Throwable $e) {
    echo '[2] voz: NO SE PUDO LEER ('.class_basename($e).")\n";
}
echo '    llaves de llamadas y envíos: CALLS '.var_export(constant('App\Services\Voice\VoiceCallPolicy::CALLS_ENABLED_IN_CODE'), true)
    .' · SENDS '.var_export(constant('App\Services\Outreach\Run\OutreachSendGate::SENDS_ENABLED_IN_CODE'), true)."\n";

$ordenes = Artisan::all();
echo '[3] rutas registradas: '.count(app('router')->getRoutes()).' · tareas del programador: '.count(app(Schedule::class)->events())
    .' · bajo api/admin/ultron/operations: '.count(array_filter(iterator_to_array(app('router')->getRoutes()), static fn ($r) => str_starts_with($r->uri(), 'api/admin/ultron/operations')))
    .' · órdenes nuevas registradas: '.((int) isset($ordenes['ultron:release-idle-slots']) + (int) isset($ordenes['ultron:operations-guard']))."\n";
echo '    compilador del asesor: '.var_export(constant('App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler::VERSION'), true)."\n";
DB::rollBack();
echo "FIN (solo lectura)\n";
