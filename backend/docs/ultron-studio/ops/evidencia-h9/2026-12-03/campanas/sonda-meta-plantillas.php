<?php
// SOLO LECTURA (03-12-2026). Plantillas de Meta en producción, SIN red: el driver efectivo, si hay WABA y token utilizables
// (StudioMetaTemplates::configurationProblem, que no llama a Meta) y el host de la Graph API. Sin valores de credenciales.
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
try {
    $m = app(App\Services\UltronStudio\StudioMetaTemplates::class);
    echo 'driver configurado: '.json_encode(config('ultron_studio.meta_templates.driver')).' · driver efectivo: '.json_encode(App\Services\UltronStudio\StudioMetaTemplates::driver())
        .' · WABA presente: '.json_encode($m->wabaId() !== null).' · problema de configuración (sin red): '.json_encode($m->configurationProblem())."\n";
} catch (Throwable $e) {
    echo 'FALLO: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
}
