<?php

// SOLO LECTURA. El primer eco (evento #11534 → saliente humano #9562, conversación #999, 13:44:30 UTC): ¿respuesta real
// desde la app WhatsApp Business o el evento de PRUEBA del panel de Meta (datos de muestra)? Y el estado de atención de #999
// según las MISMAS funciones del servidor (cortesía de la admisión y `human_replied` del turno en vuelo).
// No imprime textos, teléfonos ni ids de Meta: fechas, recuentos, comparaciones (sí/no) y los 4 últimos dígitos.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-eco-999.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarketingAgentSetting;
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
$cola = static fn ($v) => $v === null || $v === '' ? '-' : '…'.substr((string) $v, -4);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
try {
    $ev = MetaWebhookEvent::query()->findOrFail(11534);
    $eco = (array) (($ev->payload['entry'][0]['changes'][0]['value'] ?? []));
    $m0 = (array) (($eco['message_echoes'][0] ?? []));
    $meta = (array) ($eco['metadata'] ?? []);
    $nuestro = (string) config('meta.phone_number_id');
    $texto = (string) ($m0['text']['body'] ?? '');
    echo '[1] evento #11534: phone_number_id '.$cola($meta['phone_number_id'] ?? null).' (el del canal: '.$cola($nuestro).', coincide '.$j((string) ($meta['phone_number_id'] ?? '') === $nuestro)
        .') · número del negocio '.$cola($meta['display_phone_number'] ?? null).' · destinatario '.$cola($m0['to'] ?? null).' · tipo '.($m0['type'] ?? '-').' · '.mb_strlen($texto).' car.'
        .' · ¿texto de muestra de Meta? '.$j(in_array(mb_strtolower(trim($texto)), ['this is a text message', 'this is a test message'], true))."\n";

    $c = MarketingConversation::query()->findOrFail(999);
    $lead = $c->lead;
    echo '[2] conversación #999: creada '.$c->created_at?->format('Y-m-d H:i:s').' UTC · canal '.$c->channel.' · estado '.$c->status.' · ai_enabled '.$j($c->ai_enabled)
        .' · lead #'.($lead?->id ?? '-').' creado '.($lead?->created_at?->format('Y-m-d H:i:s') ?? '-').' · teléfono '.$cola($lead?->phone).' · ¿la creó este eco? '.$j($c->created_at?->format('Y-m-d H:i') === '2026-12-02 13:44')."\n";
    $msgs = MarketingMessage::query()->where('conversation_id', 999)->orderBy('id')->get(['id', 'direction', 'sender_type', 'created_at']);
    echo '[3] mensajes de #999: '.$msgs->count().' · '.$msgs->map(fn ($m) => '#'.$m->id.' '.$m->direction.'/'.$m->sender_type.' '.$m->created_at?->format('m-d H:i'))->implode(' | ')."\n";

    $ajustes = MarketingAgentSetting::query()->first();
    $scope = app(UltronScope::class);
    echo '[4] cortesía de la admisión: human_cooldown_minutes '.$j($ajustes?->human_cooldown_minutes).' · intervención humana reciente en #999 '.$j($scope->recentHumanIntervention($c, (int) ($ajustes?->human_cooldown_minutes ?? 0))).' · plaza activa '.$j($scope->activeSlot(999) !== null)."\n";
    $ultimoEntrante = MarketingMessage::query()->where('conversation_id', 999)->where('direction', 'inbound')->where('id', '<', 9562)->orderByDesc('id')->first();
    if ($ultimoEntrante !== null) {
        echo '[5] turno en vuelo sobre el último entrante anterior al eco (#'.$ultimoEntrante->id.'): ineligibleReason = '.$j(app(UltronDecideService::class)->ineligibleReason($c, $ultimoEntrante))."\n";
        echo '    si estuviera en General: generalExclusion = '.$j($scope->generalExclusion($ajustes, $c, $ultimoEntrante))."\n";
    } else {
        echo "[5] #999 no tiene ningún entrante anterior al eco: no hay turno en vuelo que comprobar\n";
    }
} catch (Throwable $e) {
    echo 'no se pudo leer: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
