<?php

// SOLO LECTURA. Lo que exige el paso 0 del guion para la UNIDAD 7 (PT-15 + Enmienda A4-8), leído en producción ANTES
// de desplegar: la clave de configuración nueva tiene que estar ausente, la variable de entorno también, y ai/check
// tiene que estar hoy en el cubo común del asesor. Sin secretos. La sesión de la base va en solo lectura.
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
echo 'limitador internal-marketing-ai-check registrado hoy: '.(RateLimiter::limiter('internal-marketing-ai-check') === null ? 'no' : 'SÍ')."\n";
echo 'limitador internal-marketing-ai (el común del asesor) registrado: '.(RateLimiter::limiter('internal-marketing-ai') === null ? 'NO' : 'sí')."\n";
echo 'rutas registradas: '.count(app('router')->getRoutes())."\n";
echo 'compilador del asesor en producción: '.(defined('App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler::VERSION') ? var_export(constant('App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler::VERSION'), true) : '?')."\n";
echo 'llaves de llamadas y envíos: CALLS '.var_export(constant('App\Services\Voice\VoiceCallPolicy::CALLS_ENABLED_IN_CODE'), true).' · SENDS '.var_export(constant('App\Services\Outreach\Run\OutreachSendGate::SENDS_ENABLED_IN_CODE'), true)."\n";
echo "FIN (solo lectura)\n";
