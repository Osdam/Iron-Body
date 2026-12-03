<?php
// SOLO LECTURA (03-12-2026). La lista de llamadas de Twilio (el MISMO recurso que lista la conciliación: Calls.json), para
// leer de la llamada de hoy los campos que el DTO de la conciliación no guarda: answered_by (resultado de la detección de
// contestador), estado, duración, precio y horas. Un GET; credenciales leídas dentro del proceso, nunca impresas.
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\Http;
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
try {
    $ac = trim((string) config('voice.twilio.account_sid'));
    $r = Http::withBasicAuth(trim((string) config('voice.twilio.api_key_sid')), trim((string) config('voice.twilio.api_key_secret')))
        ->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(20)
        ->get('https://api.twilio.com/2010-04-01/Accounts/'.$ac.'/Calls.json', ['PageSize' => 20, 'StartTime>' => '2026-12-02']);
    echo '[1] HTTP '.$r->status().' · llamadas: '.count($r->json('calls') ?? [])."\n";
    foreach (($r->json('calls') ?? []) as $c) {
        echo '    '.json_encode([
            'sid' => substr((string) ($c['sid'] ?? ''), 0, 6).'…', 'estado' => $c['status'] ?? null, 'dirección' => $c['direction'] ?? null,
            'answered_by' => $c['answered_by'] ?? null, 'duración' => $c['duration'] ?? null, 'precio' => $c['price'] ?? null, 'moneda' => $c['price_unit'] ?? null,
            'inicio' => $c['start_time'] ?? null, 'fin' => $c['end_time'] ?? null, 'a' => substr(preg_replace('/\D/', '', (string) ($c['to'] ?? '')), -4),
            'de' => substr(preg_replace('/\D/', '', (string) ($c['from'] ?? '')), -4), 'hijas' => $c['subresource_uris'] ? count($c['subresource_uris']) : null,
        ], JSON_UNESCAPED_UNICODE)."\n";
    }
} catch (Throwable $e) {
    echo 'FALLO: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
}
echo "FIN (solo lectura, solo GET)\n";
