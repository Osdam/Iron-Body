<?php

// SOLO LECTURA Y SIN RED (03-12-2026, cierre del Centro de Operaciones). Verifica con el código QUE SIRVE producción la
// Enmienda 23 del H8: construye con `ElevenLabsCallStarter::requestBody()` (función pura, no llama a nadie) el cuerpo de
// dos peticiones FICTICIAS (agente, número y destino inventados: +573000000042, el de las pruebas) y dice si llevan
// `telephony_call_config.twilio_machine_detection`: la del registro canario NO debe llevarla y la de otro destino SÍ.
// Antes del despliegue el código no conoce `canaryRegistry` y lo dice. Imprime además el tope por llamada
// (`voice.limits.per_call_max_seconds`, que debe ser ≥ 300 s, la duración del perfil publicado), las salientes, el cupo
// y los frenos de voz. Sin teléfonos reales, sin ids de proveedor, sin secretos. No escribe en la base.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-voz-cuerpo.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Telephony\VoiceBrake;
use App\Services\Voice\Dto\OutboundCallRequest;
use App\Services\Voice\ElevenLabs\ElevenLabsCallStarter;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
$f = (new ReflectionClass(ElevenLabsCallStarter::class))->getFileName();
echo '[A] ElevenLabsCallStarter.php: sha256 '.substr(hash_file('sha256', $f), 0, 16).' · OutboundCallRequest.php: sha256 '
    .substr(hash_file('sha256', (new ReflectionClass(OutboundCallRequest::class))->getFileName()), 0, 16)."\n";

$variables = ['call_direction' => 'saliente', 'call_ref' => '9a7c1e2b-3d4f-4a5b-8c6d-7e8f9a0b1c2d', 'caller_authorized' => 'si', 'version_label' => 'v12'];
$cuerpo = static function (bool $canario) use ($variables): array {
    $args = ['agent_sealed_0001', 'phnum_0001', '+573000000042', '9a7c1e2b-3d4f-4a5b-8c6d-7e8f9a0b1c2d', $variables, 30, 'hang_up'];

    return ElevenLabsCallStarter::requestBody($canario ? new OutboundCallRequest(...$args, canaryRegistry: true) : new OutboundCallRequest(...$args));
};
try {
    $alCanario = $cuerpo(true);
    $aOtro = $cuerpo(false);
    $tieneC = array_key_exists('twilio_machine_detection', (array) ($alCanario['telephony_call_config'] ?? []));
    $tieneO = array_key_exists('twilio_machine_detection', (array) ($aOtro['telephony_call_config'] ?? []));
    echo '[B] registro canario: lleva detección de contestador = '.$j($tieneC).' (esperado false)'."\n";
    echo '[B] otro destino:     lleva detección de contestador = '.$j($tieneO).' (esperado true) · valor '.$j($aOtro['telephony_call_config']['twilio_machine_detection'] ?? null)."\n";
    $sinDeteccion = $aOtro;
    unset($sinDeteccion['telephony_call_config']['twilio_machine_detection']);
    echo '[B] el resto del cuerpo es idéntico en los dos: '.$j($sinDeteccion === $alCanario)."\n";
    echo '[B] VEREDICTO: '.(! $tieneC && $tieneO && $sinDeteccion === $alCanario ? 'ENMIENDA 23 SERVIDA' : 'NO CUADRA')."\n";
} catch (Throwable $e) {
    echo '[B] el código servido no construye la petición del canario: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 120)." (esperado ANTES de desplegar)\n";
}

echo '[C] voice.limits.per_call_max_seconds = '.$j(config('voice.limits.per_call_max_seconds')).' (esperado ≥ 300) · salientes '.$j(config('voice.outbound.enabled'))
    .' · cupo diario '.$j(config('voice.twilio.daily_call_cap') ?? null)."\n";
echo '[F] freno de voz echado: '.$j(VoiceBrake::isOpen())."\n";
foreach (VoiceBrake::list(10) as $fr) {
    echo '[F] '.str_pad((string) $fr['reason'], 16).' abierto '.$fr['openedAt'].' · suelto '.$j($fr['released']).($fr['released'] ? ' '.$fr['releasedAt'] : '')."\n";
}
DB::rollBack();
echo "FIN (solo lectura, sin red)\n";
