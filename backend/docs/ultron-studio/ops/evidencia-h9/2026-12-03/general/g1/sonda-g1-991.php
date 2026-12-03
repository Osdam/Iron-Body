<?php

// SOLO LECTURA (03-12-2026). Evidencia técnica de la prueba G-1 que hizo el PROPIETARIO en la canaria #991 (validación
// funcional suya: «después de la intervención humana, ULTRON se abstuvo de responder»). No repite la prueba: solo lee.
//  [1] mensajes de #991 desde las 13:00 UTC: id, dirección, remitente, origen, estado y hora (SIN textos);
//  [2] ecos de Meta (`message_echoes`) desde las 13:00 UTC y si su destinatario es el contacto de #991 (sí/no, 4 últimos);
//  [3] eventos de automatización de #991: tipo, estado, desenlace del decide y hora (sin payload);
//  [4] el estado de atención de #991 con las MISMAS funciones del servidor: cortesía (recentHumanIntervention) y, para
//      cada entrante posterior al primer saliente humano, ineligibleReason; salientes de ULTRON después del humano;
//  [5] el log: `meta.echo.saved` y las abstenciones (`recent_human_intervention` / `human_replied`) desde las 13:00 UTC,
//      solo hora y canal, con dígitos largos tapados.
// Transacción READ ONLY explícita; SAVEPOINT por bloque. Sin textos, teléfonos ni ids de Meta.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-g1-991.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarketingAgentSetting;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingMessage;
use App\Models\MetaWebhookEvent;
use App\Services\Marketing\Ultron\UltronDecideService;
use App\Services\Marketing\Ultron\UltronScope;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '30s'");
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$cola = static fn ($v) => $v === null || $v === '' ? '-' : '…'.substr(preg_replace('/\D/', '', (string) $v), -4);
$bloque = static function (string $n, callable $f): void {
    DB::statement('SAVEPOINT b');
    try {
        $f();
        DB::statement('RELEASE SAVEPOINT b');
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT b');
        echo "[$n] no se pudo leer: ".class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
    }
};
$desde = '2026-12-03 13:00:00';
$conv = 991;
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC · ventana desde $desde UTC · conversación #$conv\n";

$bloque('1', function () use ($j, $desde, $conv): void {
    $msgs = MarketingMessage::query()->where('conversation_id', $conv)->where('created_at', '>=', $desde)->orderBy('id')
        ->get(['id', 'direction', 'sender_type', 'status', 'metadata', 'created_at']);
    echo '[1] mensajes: '.$msgs->count()."\n";
    foreach ($msgs as $m) {
        $meta = is_array($m->metadata) ? $m->metadata : [];
        echo '    #'.$m->id.' · '.$m->created_at?->format('H:i:s').' · '.$m->direction.'/'.$m->sender_type.' · estado '.($m->status ?? '-')
            .' · origen '.$j($meta['origin'] ?? null)."\n";
    }
});

$bloque('2', function () use ($j, $desde, $conv, $cola): void {
    $c = MarketingConversation::query()->findOrFail($conv);
    $tel = (string) ($c->lead?->phone ?? '');
    $ecos = MetaWebhookEvent::query()->where('created_at', '>=', $desde)->whereRaw('payload::text like ?', ['%message_echoes%'])->orderBy('id')->get(['id', 'payload', 'created_at']);
    echo '[2] ecos de Meta en la ventana: '.$ecos->count().' · contacto de #'.$conv.' '.$cola($tel)."\n";
    foreach ($ecos as $e) {
        $v = (array) ($e->payload['entry'][0]['changes'][0]['value'] ?? []);
        $m0 = (array) ($v['message_echoes'][0] ?? []);
        $para = (string) ($m0['to'] ?? '');
        echo '    evento #'.$e->id.' · '.$e->created_at?->format('H:i:s').' · tipo '.($m0['type'] ?? '-').' · destinatario '.$cola($para)
            .' · ¿es el contacto de #'.$conv.'? '.$j($tel !== '' && substr(preg_replace('/\D/', '', $para), -10) === substr(preg_replace('/\D/', '', $tel), -10))."\n";
    }
});

$bloque('3', function () use ($desde, $conv): void {
    $ev = MarketingAutomationEvent::query()->where('conversation_id', $conv)->where('created_at', '>=', $desde)->orderBy('id')
        ->get(['id', 'event_type', 'message_id', 'status', 'decide_outcome', 'processed_at', 'created_at']);
    echo '[3] eventos de automatización: '.$ev->count()."\n";
    foreach ($ev as $e) {
        echo '    #'.$e->id.' · '.$e->created_at?->format('H:i:s').' · '.$e->event_type.' · mensaje #'.($e->message_id ?? '-').' · estado '.($e->status ?? '-')
            .' · desenlace '.(is_scalar($e->decide_outcome) || $e->decide_outcome === null ? ($e->decide_outcome ?? '-') : mb_substr(json_encode($e->decide_outcome), 0, 120))
            .' · procesado '.($e->processed_at?->format('H:i:s') ?? '-')."\n";
    }
});

$bloque('4', function () use ($j, $desde, $conv): void {
    $c = MarketingConversation::query()->findOrFail($conv);
    $ajustes = MarketingAgentSetting::query()->first();
    $scope = app(UltronScope::class);
    echo '[4] cortesía: human_cooldown_minutes '.$j($ajustes?->human_cooldown_minutes).' · intervención humana reciente en #'.$conv.' AHORA: '
        .$j($scope->recentHumanIntervention($c, (int) ($ajustes?->human_cooldown_minutes ?? 0)))."\n";
    $humano = MarketingMessage::query()->where('conversation_id', $conv)->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
        ->where('sender_type', MarketingMessage::SENDER_HUMAN)->where('created_at', '>=', $desde)->orderBy('id')->first();
    if ($humano === null) {
        echo "    no hay saliente humano en la ventana\n";

        return;
    }
    echo '    primer saliente humano de la ventana: #'.$humano->id.' a las '.$humano->created_at?->format('H:i:s')."\n";
    $antes = MarketingMessage::query()->where('conversation_id', $conv)->where('direction', MarketingMessage::DIRECTION_INBOUND)->where('id', '<', $humano->id)->orderByDesc('id')->first();
    if ($antes !== null) {
        echo '    entrante anterior al humano #'.$antes->id.' ('.$antes->created_at?->format('H:i:s').'): ineligibleReason '.$j(app(UltronDecideService::class)->ineligibleReason($c, $antes))."\n";
    }
    foreach (MarketingMessage::query()->where('conversation_id', $conv)->where('direction', MarketingMessage::DIRECTION_INBOUND)->where('id', '>', $humano->id)->orderBy('id')->get() as $in) {
        echo '    entrante posterior #'.$in->id.' ('.$in->created_at?->format('H:i:s').'): ineligibleReason '.$j(app(UltronDecideService::class)->ineligibleReason($c, $in))
            .' · exclusión en General '.$j($scope->generalExclusion($ajustes, $c, $in))."\n";
    }
    $maquina = MarketingMessage::query()->where('conversation_id', $conv)->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
        ->where('sender_type', '<>', MarketingMessage::SENDER_HUMAN)->where('id', '>', $humano->id)->get(['id', 'sender_type', 'created_at']);
    echo '    salientes que NO son humanos después del humano: '.$maquina->count().($maquina->isEmpty() ? '' : ' · '.$maquina->map(fn ($m) => '#'.$m->id.' '.$m->sender_type.' '.$m->created_at?->format('H:i:s'))->implode(' | '))."\n";
});

$bloque('5', function () use ($desde): void {
    $lineas = [];
    foreach (glob(storage_path('logs/*.log')) ?: [] as $f) {
        foreach (new SplFileObject($f) as $l) {
            $l = (string) $l;
            if (! preg_match('/^\[(\d{4}-\d\d-\d\d) (\d\d:\d\d:\d\d)[^\]]*\] (\w+)\.(\w+): (.{0,70})/', $l, $m) || ($m[1].' '.$m[2]) < $desde) {
                continue;
            }
            if (str_contains($l, 'meta.echo.') || str_contains($l, 'recent_human_intervention') || str_contains($l, 'human_replied')) {
                $lineas[] = $m[2].' · '.basename($f).' · '.$m[4].' · '.preg_replace(['/wamid\.[A-Za-z0-9=_\-]+/', '/\d{6,}/'], ['wamid.…', '…'], $m[5]);
            }
        }
    }
    echo '[5] líneas del log (eco / abstención) en la ventana: '.count($lineas)."\n";
    foreach (array_slice($lineas, -12) as $x) {
        echo '    '.$x."\n";
    }
});

DB::rollBack();
echo "FIN (solo lectura)\n";
