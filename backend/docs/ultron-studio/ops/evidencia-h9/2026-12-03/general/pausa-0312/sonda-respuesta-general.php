<?php

// SOLO LECTURA (03-12-2026). La(s) respuesta(s) de ULTRON durante el General (15:42:25–17:44:19 UTC) y después de la pausa:
// hora, conversación, estado de envío, sello del Studio (estado/versión/paquete) y el texto de ULTRON (es nuestro mensaje;
// dígitos largos tapados). Del prospecto, solo el id de la conversación. Transacción READ ONLY explícita.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-respuesta-general.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarketingMessage;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
try {
    echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
    foreach (MarketingMessage::query()->where('created_at', '>=', '2026-12-03 15:42:25')->where('direction', 'outbound')->where('sender_type', 'ai')->orderBy('id')->get() as $m) {
        $meta = is_array($m->metadata) ? $m->metadata : [];
        $sello = $meta['studio'] ?? null;
        echo '[1] #'.$m->id.' · '.$m->created_at?->format('H:i:s').' UTC · conversación #'.$m->conversation_id.' · estado '.$m->status
            .' · origen '.json_encode($meta['origin'] ?? null).' · sello '.mb_substr(json_encode($sello), 0, 260)."\n";
        echo '    texto: «'.preg_replace('/\d{7,}/', '…', (string) $m->body)."»\n";
        $entrante = MarketingMessage::query()->where('conversation_id', $m->conversation_id)->where('direction', 'inbound')->where('id', '<', $m->id)->orderByDesc('id')->first(['id', 'created_at', 'body']);
        echo '    entrante que contesta: #'.($entrante?->id ?? '-').' · '.($entrante?->created_at?->format('H:i:s') ?? '-').' · «'.mb_substr(preg_replace('/\d{7,}/', '…', (string) $entrante?->body), 0, 160)."»\n";
    }
    echo '[2] salientes de ULTRON DESPUÉS de la pausa (17:44:19): '.MarketingMessage::query()->where('created_at', '>=', '2026-12-03 17:44:19')->where('direction', 'outbound')->where('sender_type', 'ai')->count()
        .' · entrantes después de la pausa: '.MarketingMessage::query()->where('created_at', '>=', '2026-12-03 17:44:19')->where('direction', 'inbound')->count()."\n";
} catch (Throwable $e) {
    echo 'no se pudo leer: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
