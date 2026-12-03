<?php

// SOLO LECTURA (03-12-2026). El primer entrante desde la activación del General no generó turno: ¿por qué?
// Para cada entrante desde las 15:42:25 UTC: id, hora, canal y remitente (sin texto); la conversación (estado, ia, plaza,
// pertenencia, relevo/asignación/revisión); y lo que decide el servidor AHORA con las MISMAS funciones: generalExclusion
// (atención humana → activación → recencia → presupuesto) y si hay evento de automatización. Más las líneas del log de la
// admisión de ULTRON de esa conversación (recortadas). Transacción READ ONLY explícita.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-entrante-sin-turno.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarketingAgentSetting;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingMessage;
use App\Services\Marketing\Ultron\UltronScope;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '30s'");
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
try {
    $ajustes = MarketingAgentSetting::query()->firstOrFail();
    $scope = app(UltronScope::class);
    $ents = MarketingMessage::query()->where('created_at', '>=', '2026-12-03 15:42:25')->where('direction', 'inbound')->orderBy('id')->get(['id', 'conversation_id', 'sender_type', 'created_at', 'metadata']);
    echo '[1] entrantes desde la activación: '.$ents->count()."\n";
    foreach ($ents as $m) {
        $c = MarketingConversation::query()->find($m->conversation_id);
        $a = $c?->getAttributes() ?? [];
        $flags = array_intersect_key($a, array_flip(['status', 'channel', 'ai_enabled', 'staff_review_pending', 'human_takeover', 'assigned_admin_id', 'assigned_to', 'assigned_user_id', 'handoff_active', 'lead_id']));
        echo '    #'.$m->id.' · '.$m->created_at?->format('H:i:s').' · conversación #'.$m->conversation_id.' · remitente '.$m->sender_type
            .' · conversación '.json_encode($flags).' · plaza '.json_encode($scope->activeSlot((int) $m->conversation_id)?->slot_no)
            .' · pertenencia '.json_encode($scope->membership((int) $m->conversation_id))
            .' · en General → '.json_encode($c ? $scope->generalExclusion($ajustes, $c, $m) : 'sin conversación')
            .' · eventos de automatización '.MarketingAutomationEvent::query()->where('message_id', $m->id)->count()."\n";
        $lineas = [];
        foreach (glob(storage_path('logs/*.log')) ?: [] as $f) {
            foreach (new SplFileObject($f) as $l) {
                $l = (string) $l;
                if (str_contains($l, '2026-12-03 15:') && (str_contains($l, '"conversation_id":'.$m->conversation_id) || str_contains($l, '"message_id":'.$m->id)) && preg_match('/ultron|admission|scope|decide|exclu/i', $l)) {
                    $lineas[] = basename($f).' · '.mb_substr(preg_replace(['/wamid\.[A-Za-z0-9=_\-]+/', '/\d{7,}/'], ['wamid.…', '…'], $l), 0, 260);
                }
            }
        }
        echo '    líneas del log de la admisión: '.count($lineas)."\n";
        foreach (array_slice($lineas, -6) as $x) {
            echo '      '.trim($x)."\n";
        }
    }
} catch (Throwable $e) {
    echo 'FALLO: '.get_class($e).' · '.mb_substr($e->getMessage(), 0, 200)."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
