<?php

// SOLO LECTURA. Por qué el revisor rechazó por «repetición» el turno de las 18:14 y no el de las 04:10 (misma pregunta,
// misma conversación de prueba del propietario): regeneraciones, similitud con lo ya dicho, comprobación del borrador
// descartado y lo que la memoria de la conversación da por entregado. Transacción READ ONLY explícita; sin secretos.
// Uso: cd /var/www/api/backend && sudo -u www-data env ACCIONES='9246,9270' php < oc-diagnostico-repeticion.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$ids = array_values(array_filter(array_map('intval', explode(',', (string) getenv('ACCIONES')))));
echo '[0] '.gmdate('Y-m-d H:i:s').' UTC · acciones '.implode(', ', $ids)."\n";

foreach (DB::table('marketing_ai_actions')->whereIn('id', $ids)->orderBy('id')->get() as $f) {
    $m = json_decode((string) $f->metadata, true) ?: [];
    echo "\n== acción #{$f->id} · {$f->created_at} UTC\n";
    foreach (['regeneration', 'novelty_max_similarity', 'discarded_draft_check', 'strategy_goal', 'next_best_action', 'needs_staff_review',
        'knowledge_version', 'plans_mentioned', 'reference_resolution', 'recommended_plan_id'] as $k) {
        if (array_key_exists($k, $m)) { echo "  $k = ".mb_substr($j($m[$k]), 0, 600)."\n"; }
    }
}

$id = (int) config('marketing.ultron.canary_conversation_id');
$mem = json_decode((string) DB::table('marketing_conversations')->where('id', $id)->value('memory'), true);
echo "\n== memoria de la conversación #{$id} (lo que da por entregado y respondido)\n";
foreach (['benefits_delivered', 'facts_delivered', 'prices_delivered', 'plans_discussed', 'questions_answered', 'last_user_question',
    'unresolved_question', 'last_agent_question', 'greeted', 'initial_welcome_delivered', 'updated_at'] as $k) {
    if (is_array($mem) && array_key_exists($k, $mem)) { echo "  $k = ".mb_substr($j($mem[$k]), 0, 600)."\n"; }
}
DB::rollBack();
echo "FIN (solo lectura)\n";
