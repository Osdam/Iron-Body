<?php

// SOLO LECTURA (03-12-2026) · A-8 del protocolo AUT-VOZ-3B, el mismo control del 24-11 (`03b-controles-pre-a1`, §8):
// dos GET a ElevenLabs con la clave del servidor (leída de la configuración dentro del proceso; NUNCA se imprime):
//  · GET /v1/convai/phone-numbers   → números importados: últimos 4, proveedor, entrantes/salientes, agente asignado (sí/no);
//  · GET /v1/convai/secrets         → por secreto: tipo, nombre RECORTADO y cuántos recursos lo usan (used_by por clase).
// E22-8 se cumple si el secreto de Twilio («twilio_token_account_…») lo usa SOLO el número (phone_numbers=1, tools 0,
// agents 0). Sin valores de secretos, sin ids completos. No escribe nada (ni base de datos: no la toca).
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-a8-e22-8.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Voice\ElevenLabs\ElevenLabsConfig;
use Illuminate\Support\Facades\Http;

echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
try {
    $base = ElevenLabsConfig::fromConfig()->baseUrl();
    $clave = trim((string) config('voice.elevenlabs.api_key'));
    if ($base === null || $clave === '') {
        echo "[1] sin base o sin clave configurada: no se consulta\n";
        exit(0);
    }
    $http = Http::withHeaders(['xi-api-key' => $clave])->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(15);
    unset($clave);

    $r = $http->get(rtrim($base, '/').'/v1/convai/phone-numbers');
    $nums = $r->json();
    $nums = is_array($nums) && array_is_list($nums) ? $nums : ($nums['phone_numbers'] ?? []);
    echo '[1] números importados: HTTP '.$r->status().' · '.count($nums)."\n";
    foreach ($nums as $i => $n) {
        $tel = preg_replace('/\D/', '', (string) ($n['phone_number'] ?? ''));
        echo '  #'.($i + 1).' · termina en '.substr($tel, -4).' · proveedor '.($n['provider'] ?? '-').' · entrantes '.json_encode($n['supports_inbound'] ?? null)
            .' · salientes '.json_encode($n['supports_outbound'] ?? null).' · agente asignado '.json_encode(! empty($n['assigned_agent'])).' · id '.substr((string) ($n['phone_number_id'] ?? ''), 0, 12)."…\n";
    }

    $r = $http->get(rtrim($base, '/').'/v1/convai/secrets', ['page_size' => 100]);
    $sec = $r->json('secrets') ?? [];
    echo '[2] secretos: HTTP '.$r->status().' · '.count($sec).' · ¿más páginas? '.json_encode($r->json('has_more'))."\n";
    foreach ($sec as $i => $s) {
        $usado = is_array($s['used_by'] ?? null) ? $s['used_by'] : [];
        $cuenta = [];
        foreach ($usado as $clase => $lista) {
            if (is_array($lista)) {
                $cuenta[$clase] = count($lista);
            }
        }
        echo '  #'.($i + 1).' · tipo '.($s['type'] ?? '-').' · nombre «'.mb_substr((string) ($s['name'] ?? ''), 0, 24).'…» · lo usan: '.json_encode($cuenta)."\n";
    }
} catch (Throwable $e) {
    echo 'FALLO: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
}
echo "FIN (solo lectura, solo GET)\n";
