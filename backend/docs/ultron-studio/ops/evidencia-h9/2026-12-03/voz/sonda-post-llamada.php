<?php
// SOLO LECTURA (03-12-2026). Post-llamada de la llamada #2 (AUT-VOZ-3C): eventos (tipo, herramienta, desenlace, códigos,
// actor), la fila de la llamada (sin hashes ni ids completos) y las líneas del registro de voz de hoy de esa llamada
// (recortadas, sin teléfonos). Transacción READ ONLY explícita.
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
try {
    $id = 2;
    echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
    foreach (DB::table('voice_call_events')->where('call_id', $id)->orderBy('id')->get(['kind', 'tool', 'outcome', 'codes', 'actor_type', 'actor_admin_id', 'occurred_at', 'created_at']) as $e) {
        echo '[E] '.substr((string) $e->created_at, 11, 8).' (ocurrió '.substr((string) $e->occurred_at, 11, 8).') '.$e->kind.' · herramienta '.json_encode($e->tool).' · desenlace '.json_encode($e->outcome)
            .' · códigos '.mb_substr((string) $e->codes, 0, 300).' · actor '.$e->actor_type.($e->actor_admin_id ? ' #'.$e->actor_admin_id : '')."\n";
    }
    $c = DB::table('voice_calls')->where('id', $id)->first();
    $vis = array_filter((array) $c, fn ($v, $k) => ! preg_match('/(hash|encrypted|provider_call_sid|provider_conversation_id|provider_agent_id|observed_agent_id|client_request_id|uuid|call_ref|requested_by_name)/', (string) $k), ARRAY_FILTER_USE_BOTH);
    echo '[C] fila: '.json_encode($vis, JSON_UNESCAPED_UNICODE)."\n";
    $conv = (string) ($c->provider_conversation_id ?? '');
    $sid = (string) ($c->provider_call_sid ?? '');
    echo '[C] SID de Twilio '.($sid !== '' ? substr($sid, 0, 6).'…' : 'null').' · conversación de ElevenLabs '.($conv !== '' ? substr($conv, 0, 9).'…' : 'null')."\n";
    $lineas = [];
    foreach (glob(storage_path('logs/voice-2026-12-03.log')) ?: [] as $f) {
        foreach (new SplFileObject($f) as $l) {
            $l = (string) $l;
            if (($conv !== '' && str_contains($l, $conv)) || ($sid !== '' && str_contains($l, $sid)) || str_contains($l, '"call_id":'.$id) || str_contains($l, '"callId":'.$id) || str_contains($l, 'voice.outbound')) {
                $lineas[] = mb_substr(preg_replace(['/\+?\d{9,}/', '/(CA|conv_|agent_|phnum_)[A-Za-z0-9]{8,}/'], ['…', '$1…'], $l), 0, 420);
            }
        }
    }
    echo '[L] líneas del registro de voz de esta llamada: '.count($lineas)."\n";
    foreach ($lineas as $x) {
        echo '    '.trim($x)."\n";
    }
} catch (Throwable $e) {
    echo 'no se pudo leer: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 200)."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
