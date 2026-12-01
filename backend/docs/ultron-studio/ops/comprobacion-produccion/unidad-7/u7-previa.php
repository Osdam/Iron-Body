<?php

// SOLO LECTURA. Lo que exige el paso 0 del guion para el PASO 2 de la UNIDAD 7 (PT-15), leído en producción ANTES de
// desplegar: la clave de configuración nueva tiene que estar ausente, la variable de entorno también, y ai/check tiene
// que estar hoy en el cubo común del asesor. Desde el paso 1, el limitador internal-marketing-ai-check tiene que estar
// YA registrado por el código que se sirve (60 por minuto, su propia clave): es lo que quita la ventana del 500. Y,
// porque las llamadas están ABIERTAS en el código (el guion va con --llamadas=abiertas): ninguna llamada viva, ningún
// trabajo de voz en espera y el estado del freno de voz. Sin secretos ni datos de personas. La sesión de la base va en
// solo lectura; leer el limitador solo construye su Limit (no toca el almacén del cupo).
// Uso: cd /var/www/api/backend && sudo -u www-data php < u7-previa.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

DB::statement('SET default_transaction_read_only = on');
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
$limites = (array) config('automation.rate_limits', []);
echo 'automation.rate_limits.marketing_ai_check en la caché de configuración: '.(array_key_exists('marketing_ai_check', $limites) ? 'PRESENTE ('.var_export($limites['marketing_ai_check'], true).')' : 'ausente')."\n";
echo 'claves de automation.rate_limits hoy: '.implode(', ', array_keys($limites))."\n";
$env = @file(base_path('.env'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
$hay = count(array_filter($env, static fn (string $l): bool => str_starts_with(ltrim($l), 'MARKETING_AI_CHECK_RATE_LIMIT_PER_MINUTE=')));
echo 'MARKETING_AI_CHECK_RATE_LIMIT_PER_MINUTE en el entorno: '.($hay > 0 ? 'PRESENTE' : 'ausente')."\n";
$ruta = null;
foreach (app('router')->getRoutes() as $r) {
    if ($r->uri() === 'api/internal/marketing/ai/check' && in_array('POST', $r->methods(), true)) {
        $ruta = $r;
    }
}
echo 'POST api/internal/marketing/ai/check hoy: '.($ruta === null ? 'NO EXISTE' : 'middleware '.implode(' · ', array_map('strval', $ruta->gatherMiddleware())))."\n";
$cb = RateLimiter::limiter('internal-marketing-ai-check');
$lim = $cb === null ? null : $cb(Illuminate\Http\Request::create('/api/internal/marketing/ai/check', 'POST'));
$lim = is_array($lim) ? ($lim[0] ?? null) : $lim;
echo 'limitador internal-marketing-ai-check registrado hoy: '.($cb === null ? 'no' : 'SÍ · '.($lim instanceof Illuminate\Cache\RateLimiting\Limit
    ? $lim->maxAttempts.' por '.$lim->decaySeconds.' s · clave '.$lim->key : 'sin Limit legible'))."\n";
echo 'limitador internal-marketing-ai (el común del asesor) registrado: '.(RateLimiter::limiter('internal-marketing-ai') === null ? 'NO' : 'sí')."\n";
echo 'rutas registradas: '.count(app('router')->getRoutes())."\n";
echo 'compilador del asesor en producción: '.(defined('App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler::VERSION') ? var_export(constant('App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler::VERSION'), true) : '?')."\n";
echo 'llaves de llamadas y envíos: CALLS '.var_export(constant('App\Services\Voice\VoiceCallPolicy::CALLS_ENABLED_IN_CODE'), true).' · SENDS '.var_export(constant('App\Services\Outreach\Run\OutreachSendGate::SENDS_ENABLED_IN_CODE'), true)."\n";
try {
    echo 'voz: llamadas vivas '.App\Models\Voice\VoiceCall::query()->whereIn('status', App\Models\Voice\VoiceCall::LIVE)->count()
        .' ('.implode(', ', App\Models\Voice\VoiceCall::LIVE).') · trabajos en la cola voice: '.DB::table('jobs')->where('queue', 'voice')->count()."\n";
    echo 'freno de voz: '.(App\Services\Telephony\VoiceBrake::isOpen() ? 'ECHADO' : 'suelto')."\n";
} catch (Throwable $e) {
    echo 'voz: NO SE PUDO LEER ('.class_basename($e).")\n";
}
echo "FIN (solo lectura)\n";
