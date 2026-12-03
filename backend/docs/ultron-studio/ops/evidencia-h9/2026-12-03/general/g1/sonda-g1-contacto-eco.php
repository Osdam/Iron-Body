<?php

// SOLO LECTURA (03-12-2026). La conversación del ÚNICO eco de hoy (evento #11778, 13:45:32 UTC), que no es la #991:
//  [1] qué conversación es (por el número del destinatario: solo ids y 4 últimos), si el eco la creó y si tiene plaza;
//  [2] sus mensajes desde las 13:00 UTC (id, hora, dirección, remitente, origen; SIN textos) y sus eventos de automatización;
//  [3] con las MISMAS funciones del servidor: pertenencia (membership), cortesía (recentHumanIntervention) y, para cada
//      entrante posterior al primer saliente humano, qué haría el modo General (generalExclusion: la atención humana es su
//      primera regla) y el turno en vuelo (ineligibleReason). Salientes de ULTRON después del humano.
// No llama a admitsTurn (ante un fallo informa al log). Transacción READ ONLY explícita; SAVEPOINT por bloque.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-g1-contacto-eco.php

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
$dig = static fn ($v) => preg_replace('/\D/', '', (string) $v);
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
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
$convs = collect();

$bloque('1', function () use (&$convs, $j, $dig): void {
    $e = MetaWebhookEvent::query()->findOrFail(11778);
    $m0 = (array) (($e->payload['entry'][0]['changes'][0]['value']['message_echoes'][0] ?? []));
    $ult10 = substr($dig($m0['to'] ?? ''), -10);
    $convs = MarketingConversation::query()->whereHas('lead', fn ($q) => $q->whereRaw("right(regexp_replace(coalesce(phone, ''), '\\D', '', 'g'), 10) = ?", [$ult10]))
        ->orderBy('id')->get();
    echo '[1] eco #11778 a las '.$e->created_at?->format('H:i:s').' UTC · destinatario …'.substr($ult10, -4).' · conversaciones de ese contacto: '.$convs->count()."\n";
    $scope = app(UltronScope::class);
    foreach ($convs as $c) {
        echo '    #'.$c->id.' · creada '.$c->created_at?->format('Y-m-d H:i:s').' · lead #'.($c->lead?->id ?? '-').' creado '.($c->lead?->created_at?->format('Y-m-d H:i:s') ?? '-')
            .' · canal '.$c->channel.' · estado '.$c->status.' · ai_enabled '.$j($c->ai_enabled).' · plaza '.$j($scope->activeSlot((int) $c->id)?->slot_no)
            .' · pertenencia '.$j($scope->membership($c))."\n";
    }
});

$bloque('2', function () use (&$convs, $j, $desde): void {
    foreach ($convs as $c) {
        $msgs = MarketingMessage::query()->where('conversation_id', $c->id)->where('created_at', '>=', $desde)->orderBy('id')
            ->get(['id', 'direction', 'sender_type', 'status', 'metadata', 'created_at']);
        echo '[2] #'.$c->id.' · mensajes desde '.$desde.' UTC: '.$msgs->count()."\n";
        foreach ($msgs as $m) {
            $meta = is_array($m->metadata) ? $m->metadata : [];
            echo '    #'.$m->id.' · '.$m->created_at?->format('H:i:s').' · '.$m->direction.'/'.$m->sender_type.' · estado '.($m->status ?? '-').' · origen '.$j($meta['origin'] ?? null)."\n";
        }
        foreach (MarketingAutomationEvent::query()->where('conversation_id', $c->id)->where('created_at', '>=', $desde)->orderBy('id')
            ->get(['id', 'event_type', 'message_id', 'status', 'decide_outcome', 'created_at']) as $ev) {
            echo '    evento #'.$ev->id.' · '.$ev->created_at?->format('H:i:s').' · '.$ev->event_type.' · mensaje #'.($ev->message_id ?? '-').' · estado '.($ev->status ?? '-')
                .' · desenlace '.(is_scalar($ev->decide_outcome) || $ev->decide_outcome === null ? ($ev->decide_outcome ?? '-') : mb_substr(json_encode($ev->decide_outcome), 0, 140))."\n";
        }
    }
});

$bloque('3', function () use (&$convs, $j, $desde): void {
    $ajustes = MarketingAgentSetting::query()->firstOrFail();
    $scope = app(UltronScope::class);
    $decide = app(UltronDecideService::class);
    foreach ($convs as $c) {
        echo '[3] #'.$c->id.' · cortesía (1440 min): intervención humana reciente AHORA '.$j($scope->recentHumanIntervention($c, (int) ($ajustes->human_cooldown_minutes ?? 0)))."\n";
        $humano = MarketingMessage::query()->where('conversation_id', $c->id)->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->where('sender_type', MarketingMessage::SENDER_HUMAN)->where('created_at', '>=', $desde)->orderBy('id')->first();
        if ($humano === null) {
            echo "    sin saliente humano en la ventana\n";
            continue;
        }
        echo '    primer saliente humano: #'.$humano->id.' a las '.$humano->created_at?->format('H:i:s')."\n";
        $posteriores = MarketingMessage::query()->where('conversation_id', $c->id)->where('direction', MarketingMessage::DIRECTION_INBOUND)->where('id', '>', $humano->id)->orderBy('id')->get();
        if ($posteriores->isEmpty()) {
            echo "    ningún entrante después del saliente humano\n";
        }
        foreach ($posteriores as $in) {
            echo '    entrante posterior #'.$in->id.' ('.$in->created_at?->format('H:i:s').'): en General → '.$j($scope->generalExclusion($ajustes, $c, $in))
                .' · turno en vuelo → '.$j($decide->ineligibleReason($c, $in))."\n";
        }
        $maquina = MarketingMessage::query()->where('conversation_id', $c->id)->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->where('sender_type', '<>', MarketingMessage::SENDER_HUMAN)->where('id', '>', $humano->id)->count();
        echo '    salientes que NO son humanos después del humano: '.$maquina."\n";
    }
});

DB::rollBack();
echo "FIN (solo lectura)\n";
