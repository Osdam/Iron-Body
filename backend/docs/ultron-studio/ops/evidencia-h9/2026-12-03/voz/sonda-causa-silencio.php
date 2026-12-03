<?php

// SOLO LECTURA (03-12-2026). ¿Por qué el propietario no oyó nada y su iPhone dijo «Error en la llamada»? Solo GET, sin
// imprimir credenciales (se leen de la configuración dentro del proceso) ni números completos:
//  [T] Twilio, con la key RESTRINGIDA de voz (la de la conciliación): la llamada (estado, duración, horas, precio,
//      answered_by), sus Notifications (códigos de error), sus Events (peticiones que hizo Twilio: host, método, estado
//      HTTP, duración) y el resumen de Voice Insights (quién desconectó, causa Q.850, última respuesta SIP, PDD), si la key
//      tiene permiso;
//  [E] ElevenLabs: metadatos de la conversación (has_audio/has_user_audio/has_response_audio, phone_call, error, motivo
//      del fin, coste) y la ficha del agente observado (formatos de audio de entrada y salida, idioma, modelo de TTS).
// No escribe nada.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-causa-silencio.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Voice\ElevenLabs\ElevenLabsConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$tapa = static fn ($s) => preg_replace(['/\+?\d{8,}/', '/(CA|AC|SK|PN|conv_|agent_|phnum_)[A-Za-z0-9]{6,}/'], ['…', '$1…'], (string) $s);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
$c = DB::table('voice_calls')->where('id', 2)->first(['provider_call_sid', 'provider_conversation_id', 'provider_agent_id', 'observed_agent_id']);
$c->provider_call_sid = trim((string) $c->provider_call_sid);

try {
    $ac = trim((string) config('voice.twilio.account_sid'));
    $tw = Http::withBasicAuth(trim((string) config('voice.twilio.api_key_sid')), trim((string) config('voice.twilio.api_key_secret')))->acceptJson()->connectTimeout(5)->timeout(20);
    $base = 'https://api.twilio.com/2010-04-01/Accounts/'.$ac.'/Calls/'.$c->provider_call_sid;
    $r = $tw->get($base.'.json');
    $j = $r->json() ?? [];
    echo '[T1] llamada: HTTP '.$r->status().' · '.json_encode(array_intersect_key($j, array_flip(['status', 'direction', 'duration', 'start_time', 'end_time', 'answered_by', 'price', 'price_unit', 'forwarded_from', 'queue_time']))).' · padre '.json_encode(! empty($j['parent_call_sid']))."\n";
    $r = $tw->get($base.'/Notifications.json');
    $n = $r->json('notifications') ?? [];
    echo '[T2] notificaciones de la llamada: HTTP '.$r->status().' · '.count($n)."\n";
    foreach ($n as $x) {
        echo '     código '.($x['error_code'] ?? '-').' · nivel '.($x['log'] ?? '-').' · '.($x['message_date'] ?? $x['date_created'] ?? '-').' · '.mb_substr($tapa(urldecode((string) ($x['message_text'] ?? ''))), 0, 260)."\n";
    }
    $r = $tw->get($base.'/Events.json', ['PageSize' => 50]);
    $ev = $r->json('events') ?? [];
    echo '[T3] eventos de la llamada (peticiones de Twilio): HTTP '.$r->status().' · '.count($ev)."\n";
    foreach ($ev as $x) {
        $req = $x['request'] ?? [];
        $res = $x['response'] ?? [];
        $host = parse_url((string) ($req['url'] ?? ''), PHP_URL_HOST);
        echo '     '.($req['method'] ?? '-').' '.$host.' · respuesta HTTP '.($res['response_code'] ?? '-').' · '.($res['request_duration'] ?? '-').' ms · error '.json_encode($res['error'] ?? null)
            .' · parámetros '.json_encode(array_values(array_intersect(array_keys((array) ($req['parameters'] ?? [])), ['CallStatus', 'CallDuration', 'SipResponseCode', 'ErrorCode', 'AnsweredBy', 'StreamEvent', 'StreamError'])))
            .' · CallStatus '.json_encode($req['parameters']['CallStatus'] ?? null).' · SipResponseCode '.json_encode($req['parameters']['SipResponseCode'] ?? null).' · ErrorCode '.json_encode($req['parameters']['ErrorCode'] ?? null)."\n";
    }
    $r = $tw->get('https://insights.twilio.com/v1/Voice/'.$c->provider_call_sid.'/Summary');
    $s = $r->json() ?? [];
    echo '[T4] Voice Insights: HTTP '.$r->status().' · '.mb_substr(json_encode(array_intersect_key($s, array_flip(['call_state', 'call_type', 'processing_state', 'duration', 'connect_duration', 'properties', 'tags'])), JSON_UNESCAPED_SLASHES), 0, 900)."\n";
} catch (Throwable $e) {
    echo '[T] FALLO: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
}

try {
    $base = rtrim((string) ElevenLabsConfig::fromConfig()->baseUrl(), '/');
    $el = Http::withHeaders(['xi-api-key' => trim((string) config('voice.elevenlabs.api_key'))])->acceptJson()->connectTimeout(5)->timeout(20);
    $d = $el->get($base.'/v1/convai/conversations/'.$c->provider_conversation_id)->json() ?? [];
    $m = $d['metadata'] ?? [];
    echo '[E1] audio: '.json_encode(array_intersect_key($d, array_flip(['has_audio', 'has_user_audio', 'has_response_audio']))).' · estado '.json_encode($d['status'] ?? null)
        .' · motivo del fin '.json_encode($m['termination_reason'] ?? null).' · error '.json_encode($m['error'] ?? null).' · duración '.json_encode($m['call_duration_secs'] ?? null)
        .' · coste '.json_encode($m['cost'] ?? null).' · charging '.mb_substr(json_encode($m['charging'] ?? null), 0, 200)."\n";
    echo '[E2] claves de metadata: '.implode(',', array_keys($m)).' · phone_call: '.mb_substr($tapa(json_encode($m['phone_call'] ?? null)), 0, 300)."\n";
    $agente = (string) ($c->observed_agent_id ?: $c->provider_agent_id);
    $a = $el->get($base.'/v1/convai/agents/'.$agente)->json() ?? [];
    $cc = $a['conversation_config'] ?? [];
    echo '[E3] agente observado: tts.agent_output_audio_format '.json_encode($cc['tts']['agent_output_audio_format'] ?? null).' · asr.user_input_audio_format '.json_encode($cc['asr']['user_input_audio_format'] ?? null)
        .' · tts.model_id '.json_encode($cc['tts']['model_id'] ?? null).' · idioma '.json_encode($cc['agent']['language'] ?? null).' · primer mensaje '.mb_strlen((string) ($cc['agent']['first_message'] ?? '')).' car.'
        .' · max_duration '.json_encode($cc['conversation']['max_duration_seconds'] ?? null)."\n";
} catch (Throwable $e) {
    echo '[E] FALLO: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
}
echo "FIN (solo lectura, solo GET)\n";
// Añadido: la lista de llamadas con el MISMO cliente que la conciliación, y los avisos y el estado del stream de ElevenLabs.
try {
    $p = app(App\Services\Twilio\TwilioVoiceCarrier::class)->listCalls(new DateTimeImmutable('2026-12-03 00:00:00', new DateTimeZone('UTC')), null);
    echo '[T5] lista de la conciliación: '.json_encode(['outcome' => $p->outcome ?? null, 'llamadas' => count($p->calls ?? [])])."\n";
    foreach (($p->calls ?? []) as $k) {
        echo '     '.json_encode(['estado' => $k->status ?? null, 'dirección' => $k->direction ?? null, 'inicio' => $k->startTime ?? null, 'fin' => $k->endTime ?? null, 'duración' => $k->durationSeconds ?? null,
            'precio' => $k->price ?? ($k->priceMicros ?? null), 'a' => $k->toLast4 ?? null, 'de' => $k->fromLast4 ?? null])."\n";
    }
    $base = rtrim((string) App\Services\Voice\ElevenLabs\ElevenLabsConfig::fromConfig()->baseUrl(), '/');
    $conv = (string) Illuminate\Support\Facades\DB::table('voice_calls')->where('id', 2)->value('provider_conversation_id');
    $d = Illuminate\Support\Facades\Http::withHeaders(['xi-api-key' => trim((string) config('voice.elevenlabs.api_key'))])->acceptJson()->timeout(20)->get($base.'/v1/convai/conversations/'.$conv)->json() ?? [];
    $m = $d['metadata'] ?? [];
    echo '[E4] avisos '.mb_substr(json_encode($m['warnings'] ?? null, JSON_UNESCAPED_UNICODE), 0, 400).' · stream_state '.mb_substr(json_encode($m['stream_state'] ?? null), 0, 300)
        .' · aceptada '.json_encode(isset($m['accepted_time_unix_secs']) ? gmdate('H:i:s', (int) $m['accepted_time_unix_secs']) : null).' · espera '.json_encode($m['queue_wait_secs'] ?? null)
        .' · features '.mb_substr(json_encode($m['features_usage'] ?? null), 0, 200).' · coste_fiat '.json_encode($m['cost_fiat'] ?? null)."\n";
} catch (Throwable $e) {
    echo '[T5/E4] FALLO: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
}
