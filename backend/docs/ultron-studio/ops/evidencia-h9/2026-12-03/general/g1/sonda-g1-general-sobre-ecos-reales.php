<?php

// SOLO LECTURA (03-12-2026). La regla G-1 evaluada sobre ecos REALES, sin repetir ninguna prueba: en las conversaciones
// donde el personal contestó desde la app y DESPUÉS el contacto volvió a escribir, ¿qué habría hecho el modo General con
// ese entrante? `UltronScope::generalExclusion()` aplica primero la atención humana (cortesía de 1440 min, relevo,
// asignación, revisión). Se evalúa AHORA, con el mismo código que la admisión. Solo ids, horas y motivos; sin textos.
// Transacción READ ONLY explícita; SAVEPOINT por conversación.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-g1-general-sobre-ecos-reales.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarketingAgentSetting;
use App\Models\MarketingConversation;
use App\Models\MarketingMessage;
use App\Services\Marketing\Ultron\UltronScope;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '30s'");
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
$ajustes = MarketingAgentSetting::query()->firstOrFail();
$scope = app(UltronScope::class);
$motivos = [];
foreach ([756, 677, 263, 772, 775, 1019, 786, 382] as $id) {
    DB::statement('SAVEPOINT b');
    try {
        $c = MarketingConversation::query()->findOrFail($id);
        $eco = MarketingMessage::query()->where('conversation_id', $id)->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->where('sender_type', MarketingMessage::SENDER_HUMAN)->where('created_at', '>=', '2026-12-02 13:40:00')
            ->whereRaw("metadata::jsonb ->> 'origin' = 'business_app'")->orderBy('id')->firstOrFail();
        $in = MarketingMessage::query()->where('conversation_id', $id)->where('direction', MarketingMessage::DIRECTION_INBOUND)->where('id', '>', $eco->id)->orderByDesc('id')->firstOrFail();
        $motivo = $scope->generalExclusion($ajustes, $c, $in);
        $motivos[] = $motivo;
        echo '[1] #'.$id.' · primer eco '.$eco->created_at?->format('m-d H:i').' · último entrante posterior #'.$in->id.' '.$in->created_at?->format('m-d H:i')
            .' · cortesía ahora '.json_encode($scope->recentHumanIntervention($c, (int) ($ajustes->human_cooldown_minutes ?? 0)))
            .' · en General → '.json_encode($motivo)."\n";
        DB::statement('RELEASE SAVEPOINT b');
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT b');
        echo '[1] #'.$id.' no se pudo leer: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 140)."\n";
    }
}
echo '[2] motivos: '.json_encode(array_count_values(array_map(fn ($m) => $m ?? 'null (ADMITIDO)', $motivos)))."\n";
DB::rollBack();
echo "FIN (solo lectura)\n";
