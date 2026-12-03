<?php

// SOLO LECTURA (GET a Graph y lecturas de la base en transacción READ ONLY). Segunda pasada de G-1, tras la suscripción
// que el propietario hizo el 02-12-2026 a las 13:44 UTC (08:44 Bogotá). Amplía sonda-suscripcion-ecos.php con:
// 1. GET /{app-id}/subscriptions: además de los campos, la VERSIÓN de cada uno, si está activo y el host del callback.
// 2. GET /{waba-id}/subscribed_apps: qué apps reciben los eventos de la cuenta (la asociación app ↔ WABA).
// 3. Eventos crudos con `smb_message_echoes` desde la suscripción: cuántos, cuándo y de qué tipo (sin textos ni ids de Meta).
// 4. Salientes humanos guardados desde los ecos (metadata.origin = business_app): cuántos, en cuántas conversaciones,
//    duplicados por meta_message_id (deben ser 0).
// 5. channel log de hoy: meta.echo.saved y meta.echo.skipped por motivo.
// 6. La canaria (#991): ningún saliente humano desde la publicación; si lo hubiera, ULTRON callaría ahí 24 h.
// 7. ERROR de hoy en laravel.log y trabajos fallidos desde la suscripción.
// No imprime tokens, secretos, textos, teléfonos ni mensajes de excepción (pueden llevar URL).
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-suscripcion-ecos-2.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarketingConversation;
use App\Models\MetaWebhookEvent;
use App\Models\WhatsappBusinessIntegration;
use App\Services\Marketing\Ultron\UltronScope;
use App\Services\Meta\MetaAuthService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const SUSCRITO = '2026-12-02 13:44:00';
const PUBLICADA = '2026-12-02 13:07:36';

echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
$base = rtrim((string) config('meta.graph_base'), '/').'/'.config('meta.graph_version');
$cola = static fn ($id) => '…'.substr((string) $id, -4);
$get = static function (string $url, string $token): array {
    try {
        $r = Http::timeout(20)->withHeaders(['Authorization' => 'Bearer '.$token])->acceptJson()->get($url);

        return [$r->status(), $r->json()];
    } catch (Throwable $e) {
        return [0, ['error' => class_basename($e)]];
    }
};

// 1. Suscripciones de la app del Embedded Signup (la asociada a la WABA el 02-12).
$id = (string) config('meta.embedded_signup.app_id');
$secreto = (string) config('meta.embedded_signup.app_secret');
if ($id === '' || $secreto === '') {
    echo "[1] sin id o secreto de la app del Embedded Signup en la configuración\n";
} else {
    [$st, $j] = $get("$base/$id/subscriptions", $id.'|'.$secreto);
    echo "[1] app {$cola($id)} · GET subscriptions → HTTP $st\n";
    foreach ((array) ($j['data'] ?? []) as $s) {
        $campos = [];
        foreach ((array) ($s['fields'] ?? []) as $f) {
            $campos[] = is_array($f) ? ($f['name'] ?? '?').'@'.($f['version'] ?? '?') : (string) $f;
        }
        sort($campos);
        $host = parse_url((string) ($s['callback_url'] ?? ''), PHP_URL_HOST) ?: '-';
        $ruta = parse_url((string) ($s['callback_url'] ?? ''), PHP_URL_PATH) ?: '-';
        echo '    objeto '.($s['object'] ?? '?').' · activo '.json_encode($s['active'] ?? null).' · callback '.$host.$ruta."\n";
        echo '    campos: '.implode(', ', $campos)."\n";
        if (($s['object'] ?? '') === 'whatsapp_business_account') {
            $eco = array_values(array_filter($campos, static fn ($c) => str_starts_with($c, 'smb_message_echoes@')));
            echo '    → smb_message_echoes: '.($eco === [] ? 'NO SUSCRITO' : 'SUSCRITO ('.implode(', ', $eco).')')."\n";
        }
    }
    if ($st !== 200) {
        echo '    (sin datos: '.json_encode(array_intersect_key((array) ($j['error'] ?? []), array_flip(['type', 'code', 'error_subcode']))).")\n";
    }
}

// 2. Apps suscritas a la WABA del canal.
$integ = WhatsappBusinessIntegration::query()->where('status', WhatsappBusinessIntegration::STATUS_CONNECTED)->orderByDesc('id')->first();
$waba = $integ?->waba_id ?: config('meta.waba_id');
$token = (string) app(MetaAuthService::class)->accessToken();
if ($waba && $token !== '') {
    [$st, $j] = $get("$base/$waba/subscribed_apps", $token);
    echo "[2] WABA {$cola($waba)} · GET subscribed_apps → HTTP $st\n";
    foreach ((array) ($j['data'] ?? []) as $a) {
        $d = (array) ($a['whatsapp_business_api_data'] ?? $a);
        echo '    app '.$cola((string) ($d['id'] ?? '?')).((string) ($d['id'] ?? '') === $id ? ' (= la del Embedded Signup)' : '').' · override_callback_uri '.json_encode(isset($a['override_callback_uri']))."\n";
    }
    if ($st !== 200) {
        echo '    (sin datos: '.json_encode(array_intersect_key((array) ($j['error'] ?? []), array_flip(['type', 'code', 'error_subcode']))).")\n";
    }
} else {
    echo "[2] sin WABA o sin token del canal\n";
}

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '60s'");
$paso = static function (string $n, callable $f): void {
    DB::statement('SAVEPOINT bloque');
    try {
        $f();
        DB::statement('RELEASE SAVEPOINT bloque');
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT bloque');
        echo "[$n] no se pudo leer: ".class_basename($e)."\n";
    }
};

$paso('3', function (): void {
    $n = 0;
    $lineas = [];
    MetaWebhookEvent::query()->where('created_at', '>=', SUSCRITO)->orderBy('id')->select(['id', 'payload', 'created_at'])
        ->chunkById(300, function ($filas) use (&$n, &$lineas): void {
            foreach ($filas as $f) {
                foreach ((array) (($f->payload['entry'] ?? [])) as $e) {
                    foreach ((array) ($e['changes'] ?? []) as $c) {
                        if (($c['field'] ?? null) !== 'smb_message_echoes') {
                            continue;
                        }
                        $n++;
                        $tipos = array_map(static fn ($m) => (string) ($m['type'] ?? '?'), (array) ($c['value']['message_echoes'] ?? []));
                        $lineas[] = '    evento #'.$f->id.' · '.$f->created_at?->format('H:i:s').' UTC · ecos '.count($tipos).' · tipos '.implode(',', $tipos);
                    }
                }
            }
        });
    echo "[3] eventos crudos con smb_message_echoes desde la suscripción (13:44 UTC): $n\n";
    foreach (array_slice($lineas, -10) as $l) {
        echo $l."\n";
    }
});

$paso('4', function (): void {
    $q = DB::table('marketing_messages')->where('created_at', '>=', SUSCRITO)->where('direction', 'outbound')->where('sender_type', 'human')
        ->whereRaw("metadata->>'origin' = 'business_app'");
    $total = (clone $q)->count();
    $conv = (clone $q)->distinct('conversation_id')->count('conversation_id');
    $tipos = (clone $q)->selectRaw("metadata->>'message_type' as t, count(*) as n")->groupBy('t')->pluck('n', 't')->toArray();
    $dup = DB::table('marketing_messages')->whereNotNull('meta_message_id')->where('created_at', '>=', SUSCRITO)
        ->select('meta_message_id')->groupBy('meta_message_id')->havingRaw('count(*) > 1')->get()->count();
    echo "[4] salientes humanos desde los ecos (origin business_app): $total en $conv conversaciones · por tipo ".json_encode($tipos)." · meta_message_id duplicados: $dup\n";
    foreach ((clone $q)->orderBy('id')->limit(10)->get(['id', 'conversation_id', 'created_at', 'status']) as $m) {
        echo '    msg #'.$m->id.' · conversación #'.$m->conversation_id.' · '.$m->created_at.' UTC · estado '.$m->status."\n";
    }
});

$paso('5', function (): void {
    $f = storage_path('logs/channel-'.now()->format('Y-m-d').'.log');
    if (! is_file($f)) {
        echo '[5] no existe '.basename($f)."\n";

        return;
    }
    $cuentas = [];
    foreach (new SplFileObject($f) as $l) {
        if (preg_match('/meta\.echo\.(saved|skipped|race_resolved)/', (string) $l, $m) === 1) {
            $motivo = preg_match('/"reason":"([a-z_]+)"/', (string) $l, $r) === 1 ? $r[1] : '-';
            $clave = $m[1].($m[1] === 'skipped' ? ' ('.$motivo.')' : '');
            $cuentas[$clave] = ($cuentas[$clave] ?? 0) + 1;
        }
    }
    echo '[5] '.basename($f).': '.json_encode($cuentas)."\n";
});

$paso('6', function (): void {
    $c = MarketingConversation::query()->find(991);
    $humanos = DB::table('marketing_messages')->where('conversation_id', 991)->where('created_at', '>=', PUBLICADA)
        ->where('direction', 'outbound')->where('sender_type', 'human')->count();
    $cortesia = $c ? app(UltronScope::class)->recentHumanIntervention($c, 1440) : null;
    echo "[6] canaria #991: salientes humanos desde la publicación: $humanos · intervención humana en la cortesía (1440 min): ".json_encode($cortesia)."\n";
});

$paso('7', function (): void {
    $hoy = now()->format('Y-m-d');
    $horas = [];
    foreach (new SplFileObject(storage_path('logs/laravel.log')) as $l) {
        if (preg_match('/^\[(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d:\d\d)[^\]]*\] \w+\.ERROR:/', (string) $l, $m) === 1 && $m[1] === $hoy) {
            $horas[] = $m[2];
        }
    }
    $fallidos = DB::table('failed_jobs')->where('failed_at', '>=', SUSCRITO)->count();
    echo '[7] ERROR de hoy en laravel.log: '.count($horas).' (últimos: '.implode(', ', array_slice($horas, -3)).") · trabajos fallidos desde la suscripción: $fallidos\n";
});

DB::rollBack();
echo "FIN (solo lectura)\n";
