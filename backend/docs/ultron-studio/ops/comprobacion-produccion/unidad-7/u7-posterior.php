<?php

// SOLO LECTURA. Comprobaciones posteriores al PASO 2 de la UNIDAD 7 (PT-15: la clave y la ruta de ai/check), en
// producción y con el código desplegado. También sirve ANTES: entonces enseña el comportamiento de hoy. No envía nada,
// no llama a ningún proveedor y no escribe: la sesión de la base va en solo lectura. Sin datos de personas. La tabla de
// [2] mide la política HISTÓRICA de la lista de planes (pideElPanorama): la regla de agradecer del paso 1 es de la rama
// del compilador 9 y no la mueve, así que en el paso 2 tiene que dar «antes» 15 de 15 en las dos lecturas (la columna
// «después» es la expectativa de la Enmienda A4-8 del 23-11, que no va en esta unidad).
// Uso: cd /var/www/api/backend && sudo -u www-data php < u7-posterior.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\CommercialTurnPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

DB::statement('SET default_transaction_read_only = on');
DB::statement("SET statement_timeout = '20s'");
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";

echo "[1] El cubo propio de ai/check\n";
$limites = (array) config('automation.rate_limits', []);
echo '  automation.rate_limits.marketing_ai_check = '.var_export($limites['marketing_ai_check'] ?? null, true)." (antes del paso 2: NULL · después: 60)\n";
$ruta = null;
foreach (app('router')->getRoutes() as $r) {
    if ($r->uri() === 'api/internal/marketing/ai/check' && in_array('POST', $r->methods(), true)) {
        $ruta = $r;
    }
}
echo '  POST api/internal/marketing/ai/check: '.($ruta === null ? 'NO EXISTE' : implode(' · ', array_map('strval', $ruta->gatherMiddleware())))." (antes del paso 2: throttle:internal-marketing-ai · después: throttle:internal-marketing-ai-check)\n";
echo '  limitador internal-marketing-ai-check registrado: '.(RateLimiter::limiter('internal-marketing-ai-check') === null ? 'no' : 'sí').' (desde el paso 1: sí) · el común internal-marketing-ai: '.(RateLimiter::limiter('internal-marketing-ai') === null ? 'NO' : 'sí')."\n";
echo '  rutas registradas (antes 1052): '.count(app('router')->getRoutes())."\n";

echo "[2] La lista de planes, con el código desplegado (función pura; ningún mensaje se envía)\n";
$politica = ['intent' => SalesIntents::GENERAL_INFO, 'reception_mode' => false, 'memory_mode' => false, 'goal_takes_turn' => false];
$casos = [
    // [mensaje, lo esperado DESPUÉS de la unidad 7, lo que hace producción ANTES]
    ['¿Qué planes tienen?', true, true],
    ['¿Qué planes tienen y cuánto cuesta la mensualidad?', true, true],
    ['¿Qué planes tienen y abren los domingos?', true, true],
    ['¿Qué planes tienen? ¿Abren los festivos?', true, true],
    ['Hola, ¿qué planes tienen y puedo llevar un acompañante?', true, true],
    ['Cuéntame de los planes, ¿es seguro?', true, true],
    ['¿Qué planes tienen sauna?', false, true],
    ['¿Los planes tienen permanencia?', false, true],
    ['¿Los precios incluyen IVA?', false, true],
    ['Gracias por los precios', false, true],
    ['¿Qué planes tienen? Tengo asma', false, true],
    ['¿Qué planes tienen y cuánto vale la inscripción?', false, true],
    ['¿Qué planes tienen y cuál es el horario?', false, false],
    ['¿Qué planes tienen y puedo pagar con Nequi?', false, false],
    ['¿Qué planes tienen y cuál me recomienda?', false, false],
];
$comoDespues = 0;
$comoAntes = 0;
foreach ($casos as [$texto, $despues, $antes]) {
    try {
        $r = CommercialTurnPolicy::pideElPanorama($texto, $politica, []);
    } catch (Throwable $e) {
        $r = null;
    }
    $comoDespues += $r === $despues ? 1 : 0;
    $comoAntes += $r === $antes ? 1 : 0;
    echo '  '.($r === true ? 'lista    ' : ($r === false ? 'sin lista' : 'ERROR    ')).' · '.$texto.'  (después: '.($despues ? 'lista' : 'sin lista').' · antes: '.($antes ? 'lista' : 'sin lista').")\n";
}
$n = count($casos);
echo "  RESULTADO: coincide con «después de la unidad 7» en {$comoDespues} de {$n} · con «antes» en {$comoAntes} de {$n}\n";

echo "[3] El resto sigue igual\n";
echo '  compilador del asesor: '.var_export(constant('App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler::VERSION'), true)." (tiene que seguir en 9)\n";
echo '  llaves de llamadas y envíos: CALLS '.var_export(constant('App\Services\Voice\VoiceCallPolicy::CALLS_ENABLED_IN_CODE'), true).' · SENDS '.var_export(constant('App\Services\Outreach\Run\OutreachSendGate::SENDS_ENABLED_IN_CODE'), true)."\n";
try {
    echo '  WhatsApp: entregas de Meta de las últimas 24 h sin procesar: '.(int) DB::selectOne("select count(*) as n from meta_webhook_events where created_at >= now() - interval '24 hours' and status <> 'processed'")->n."\n";
    echo '  colas: trabajos en espera '.(int) DB::selectOne('select count(*) as n from jobs')->n.' · fallidos de la última hora '.(int) DB::selectOne("select count(*) as n from failed_jobs where failed_at >= now() - interval '1 hour'")->n."\n";
    echo '  precios de los planes (huella; b1df8d5b2f35): '.(string) DB::selectOne('select substr(md5(string_agg(id || $$:$$ || price, $$,$$ order by id)), 1, 12) as v from plans')->v."\n";
    echo '  voz: llamadas vivas '.App\Models\Voice\VoiceCall::query()->whereIn('status', App\Models\Voice\VoiceCall::LIVE)->count()
        .' · freno '.(App\Services\Telephony\VoiceBrake::isOpen() ? 'ECHADO' : 'suelto')." (tiene que seguir igual)\n";
} catch (Throwable $e) {
    echo '  NO SE PUDO LEER ('.class_basename($e).")\n";
}
echo "FIN (solo lectura)\n";
