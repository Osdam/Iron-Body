<?php

// SOLO LECTURA (03-12-2026). Estado de la voz antes de pedir decisiones al propietario: salientes, cupo diario y frenos
// (echados o sueltos). Sin teléfonos, sin ids de proveedor, sin evidencias. Transacción READ ONLY explícita.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-voz-estado-1905.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Telephony\VoiceBrake;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
$cupos = [];
$voz = (array) config('voice');
array_walk_recursive($voz, function ($v, $k) use (&$cupos): void {
    if (is_string($k) && str_contains($k, 'daily_call_cap')) {
        $cupos[$k] = $v;
    }
});
echo '[V] voice.outbound.enabled='.$j(config('voice.outbound.enabled')).' · cupos='.$j($cupos)
    .' · CALLS_ENABLED_IN_CODE='.$j(App\Services\Voice\VoiceCallPolicy::CALLS_ENABLED_IN_CODE)."\n";
echo '[F] freno echado (alguna apertura sin suelta): '.$j(VoiceBrake::isOpen())."\n";
foreach (VoiceBrake::list(10) as $f) {
    echo '[F] '.str_pad((string) $f['reason'], 16).' abierto '.$f['openedAt'].' · suelto '.$j($f['released']).($f['released'] ? ' '.$f['releasedAt'] : '')."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
