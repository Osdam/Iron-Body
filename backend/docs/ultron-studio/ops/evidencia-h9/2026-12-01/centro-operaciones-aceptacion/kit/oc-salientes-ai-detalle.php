<?php

// SOLO LECTURA. Las respuestas `ai` de los últimos 30 días que NO fueron a la canaria actual: ¿a qué conversaciones,
// cuándo, quién las mandó (ULTRON por su commit o el agente anterior) y si esas conversaciones son del MISMO contacto
// que la canaria (canarias anteriores)? Sin datos de personas: ids de conversación, fechas y booleanos.
// Uso: cd /var/www/api/backend && sudo -u www-data php < oc-salientes-ai-detalle.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

// Solo lectura DE VERDAD: dentro de una transacción READ ONLY explícita. «SET default_transaction_read_only» solo no
// basta en Laravel 12: un 25006 lo toma por conexión perdida y repite la orden en una sesión nueva que sí escribe.
DB::statement('SET default_transaction_read_only = on');
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
$canaria = (int) config('marketing.ultron.canary_conversation_id');
$leadCanaria = DB::table('marketing_conversations')->where('id', $canaria)->value('lead_id');
$telCanaria = $leadCanaria === null ? null : preg_replace('/\D+/', '', (string) DB::table('marketing_leads')->where('id', $leadCanaria)->value('phone'));
echo '[0] '.gmdate('Y-m-d H:i:s').' UTC · canaria '.$canaria."\n";

$filas = DB::table('marketing_messages as m')
    ->join('marketing_conversations as c', 'c.id', '=', 'm.conversation_id')
    ->join('marketing_leads as l', 'l.id', '=', 'c.lead_id')
    ->where('m.direction', 'outbound')->where('m.sender_type', 'ai')
    ->where('m.created_at', '>=', now()->subDays(30))
    ->where('m.conversation_id', '!=', $canaria)
    ->groupBy('m.conversation_id', 'c.lead_id', 'l.phone', 'c.status')
    ->selectRaw('m.conversation_id, c.lead_id, l.phone, c.status, count(*) AS n, min(m.created_at) AS desde, max(m.created_at) AS hasta')
    ->selectRaw("count(*) FILTER (WHERE m.metadata->'studio' IS NOT NULL) AS con_sello_studio")
    ->selectRaw("count(*) FILTER (WHERE m.metadata->>'origin' = 'ultron') AS origen_ultron")
    ->orderBy('desde')
    ->get();
foreach ($filas as $f) {
    $mismoLead = $leadCanaria !== null && (int) $f->lead_id === (int) $leadCanaria;
    $mismoTel = $telCanaria !== null && $telCanaria !== '' && preg_replace('/\D+/', '', (string) $f->phone) === $telCanaria;
    echo "    conversación {$f->conversation_id} ({$f->status}) · {$f->n} respuestas · {$f->desde} → {$f->hasta} UTC"
        .' · mismo contacto que la canaria: '.($mismoLead ? 'sí (mismo lead)' : ($mismoTel ? 'sí (mismo teléfono)' : 'NO'))
        ." · con sello del Studio: {$f->con_sello_studio} · origen ultron: {$f->origen_ultron}\n";
}
echo '    conversaciones distintas de la canaria con respuestas ai en 30 días: '.$filas->count()."\n";

DB::rollBack();
