<?php

// SOLO LECTURA (03-12-2026). La conversación de ElevenLabs de la llamada #2 (AUT-VOZ-3C), con un GET y la clave del servidor
// (leída dentro del proceso; NUNCA se imprime): estado, duración, motivo del fin, coste, análisis y la transcripción por
// turnos. De Sofía se imprime su texto (no es personal); del propietario, el comienzo de cada turno (es su propia prueba).
// Sin teléfonos ni ids completos. No escribe nada.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-conversacion-el.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Voice\ElevenLabs\ElevenLabsConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
try {
    $conv = (string) DB::table('voice_calls')->where('id', 2)->value('provider_conversation_id');
    $base = rtrim((string) ElevenLabsConfig::fromConfig()->baseUrl(), '/');
    $clave = trim((string) config('voice.elevenlabs.api_key'));
    if ($conv === '' || $base === '' || $clave === '') {
        echo "[1] falta la conversación, la base o la clave: no se consulta\n";
        exit(0);
    }
    $r = Http::withHeaders(['xi-api-key' => $clave])->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(20)->get($base.'/v1/convai/conversations/'.$conv);
    unset($clave);
    $d = $r->json() ?? [];
    $m = $d['metadata'] ?? [];
    echo '[1] HTTP '.$r->status().' · estado '.json_encode($d['status'] ?? null).' · duración '.json_encode($m['call_duration_secs'] ?? null).' s · motivo del fin '.json_encode($m['termination_reason'] ?? null)
        .' · coste '.json_encode($m['cost'] ?? null).' · inicio '.json_encode(isset($m['start_time_unix_secs']) ? gmdate('H:i:s', (int) $m['start_time_unix_secs']) : null)
        .' · éxito (análisis) '.json_encode($d['analysis']['call_successful'] ?? null)."\n";
    $tel = $m['phone_call'] ?? null;
    if (is_array($tel)) {
        echo '    llamada telefónica: '.json_encode(array_intersect_key($tel, array_flip(['direction', 'type', 'call_sid_present'])) + ['tipo' => $tel['type'] ?? null])."\n";
    }
    foreach (($d['transcript'] ?? []) as $i => $t) {
        $rol = (string) ($t['role'] ?? '?');
        $txt = (string) ($t['message'] ?? '');
        $tiempo = $t['time_in_call_secs'] ?? null;
        echo '  turno '.$i.' · '.$rol.' · t='.json_encode($tiempo).'s · '.($rol === 'agent' ? '«'.mb_substr($txt, 0, 400).'»' : mb_strlen($txt).' car. «'.mb_substr($txt, 0, 80).'»')
            .(! empty($t['interrupted']) ? ' · INTERRUMPIDO' : '').(isset($t['tool_calls']) && $t['tool_calls'] ? ' · herramientas '.count($t['tool_calls']) : '')."\n";
    }
} catch (Throwable $e) {
    echo 'FALLO: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
}
echo "FIN (solo lectura, solo GET)\n";
