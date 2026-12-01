<?php

// SOLO LECTURA. Diagnóstico del turno real tras el PASO 1 en la conversación canaria (la del propietario), frente al
// turno equivalente aceptado de la unidad 7: entrante, saliente, versión y paquete aplicados, flujo de n8n observado,
// crítico, infracciones de la política, borrador descartado, el Plan Mensual en el catálogo de hoy y la memoria de
// planes de la conversación. Todo dentro de una transacción READ ONLY explícita. Textos: los de la propia conversación
// de prueba del propietario; ningún otro dato de personas; ningún secreto.
// Uso: cd /var/www/api/backend && sudo -u www-data env DESDE='2026-12-01 04:00:00' php < oc-diagnostico-turno.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Plan;
use App\Services\Marketing\Ultron\UltronReplyFitter;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");

$id = (int) config('marketing.ultron.canary_conversation_id');
$desde = getenv('DESDE') ?: '2026-12-01 04:00:00';
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo '[0] '.gmdate('Y-m-d H:i:s').' UTC · conversación #'.$id.' · desde '.$desde." UTC\n";

// [1] Los entrantes y salientes de la conversación (con su remitente y estado), en orden.
foreach (DB::table('marketing_messages')->where('conversation_id', $id)->where('created_at', '>=', $desde)->orderBy('id')->get() as $msg) {
    $meta = json_decode((string) $msg->metadata, true) ?: [];
    echo sprintf("    msg #%d · %s · %s · %s · estado %s · tipo %s · %d car.: %s\n", $msg->id, $msg->created_at, $msg->direction, $msg->sender_type,
        $msg->status, $meta['kind'] ?? '-', mb_strlen((string) $msg->body), mb_substr((string) $msg->body, 0, 400));
}

// [2] Los eventos de automatización (turnos) de la conversación.
foreach (DB::table('marketing_automation_events')->where('conversation_id', $id)->where('created_at', '>=', $desde)->orderBy('id')->get() as $e) {
    echo sprintf("    evento #%d · %s · %s · estado %s · intentos %s · mensaje %s · actualizado %s\n", $e->id, $e->created_at, $e->event_type, $e->status,
        $e->attempts ?? '-', $e->message_id ?? '-', $e->updated_at);
}

// [3] Las acciones de ULTRON (turnos), con lo que pide A1–A8.
$filas = DB::table('marketing_ai_actions')->where('conversation_id', $id)->where('created_at', '>=', $desde)->orderBy('id')->get();
echo '[3] acciones de ULTRON: '.count($filas)."\n";
foreach ($filas as $f) {
    $m = json_decode((string) $f->metadata, true) ?: [];
    $ent = DB::table('marketing_messages')->where('id', $m['message_id'] ?? 0)->first();
    $sal = DB::table('marketing_messages')->where('id', $m['outbound']['message_id'] ?? 0)->first();
    $ts = $sal ? (string) $sal->body : '';
    echo "\n================ acción #{$f->id} · {$f->action_type} · {$f->created_at} UTC · estado {$f->status} · actualizada {$f->updated_at} ================\n";
    echo 'ENTRANTE: '.($ent ? (string) $ent->body : '-')."\n";
    echo 'SALIENTE ('.mb_strlen($ts).' car.; medida sin URL: '.UltronReplyFitter::measure($ts).'): '.$ts."\n";
    foreach (['intent', 'origin', 'source', 'fallback_mode', 'previous_phase', 'next_phase', 'policy_violations', 'tools_requested', 'risk_flags',
        'price_source', 'recovered_reply', 'plans_overview', 'commercial_turn', 'register', 'length', 'attempts', 'latency_ms', 'duration_ms'] as $k) {
        if (array_key_exists($k, $m)) { echo "  $k = ".mb_substr($j($m[$k]), 0, 400)."\n"; }
    }
    echo '  studio = '.$j(array_intersect_key((array) ($m['studio'] ?? []), array_flip(['state', 'seq', 'part', 'version', 'reason', 'mode'])))."\n";
    $sp = (array) ($m['studio_prompts'] ?? []);
    $of = (array) ($sp['offered'] ?? []);
    $ob = (array) ($sp['observed'] ?? []);
    echo '  studio_prompts: state='.($sp['state'] ?? '-').' · ofrecida: '.($of['mode'] ?? '-').' '.substr((string) ($of['version'] ?? ''), 0, 8).' '.substr((string) ($of['bundleHash'] ?? ''), 0, 8)
        .' · observada: '.($ob['mode'] ?? '-').' '.substr((string) ($ob['bundleHash'] ?? ''), 0, 8).' flujo '.($ob['flowRev'] ?? '-').' ejecución '.($ob['execution'] ?? '-')."\n";
    if (isset($m['critic'])) {
        $c = (array) $m['critic'];
        echo '  CRITIC: verdict='.($c['verdict'] ?? '?').' · score='.$j($c['score'] ?? null).' · attempt='.$j($c['attempt'] ?? null).' · hard_fail='.$j($c['hard_fail'] ?? null).' · issues='.mb_substr($j($c['issues'] ?? null), 0, 300)."\n";
    }
    foreach (['discarded_draft', 'policy_discarded_draft'] as $k) {
        if (! empty($m[$k])) { echo "  $k (".mb_strlen((string) $m[$k]).'): '.mb_substr((string) $m[$k], 0, 400)."\n"; }
    }
    if (isset($m['policy'])) {
        $p = (array) $m['policy'];
        echo '  policy = '.mb_substr($j(array_intersect_key($p, array_flip(['intent', 'reception_mode', 'memory_mode', 'answer_first', 'greet_required', 'welcome_required',
            'commercial_phase', 'required_plan_id', 'forbidden_plan_ids', 'needs_fact', 'facts_required', 'plan_id', 'subject_plan_id']))), 0, 500)."\n";
    }
    if (isset($m['strategy'])) {
        echo '  strategy = '.mb_substr($j(array_intersect_key((array) $m['strategy'], array_flip(['goal', 'next_best_action', 'required_plan_id', 'recommended_plan_id', 'plan_strategy', 'answer_first', 'tone']))), 0, 400)."\n";
    }
    echo '  claves de metadata: '.implode(',', array_keys($m))."\n";
}

// [4] El Plan Mensual en el catálogo de HOY: datos comerciales y si sus beneficios se leen (O-U7-1).
echo "\n[4] planes con «Mensual» en el nombre:\n";
foreach (Plan::query()->where('name', 'ilike', '%mensual%')->orderBy('id')->get() as $p) {
    $crudo = (string) ($p->getRawOriginal('benefits') ?? '');
    json_decode($crudo, true);
    echo sprintf("    #%d %s · \$%s · %d días · activo %s · vendible %s · beneficios JSON válido: %s · %d beneficios leídos: %s · actualizado %s\n", $p->id, $p->name,
        number_format((float) $p->price, 0, ',', '.'), $p->duration_days, $p->active ? 'sí' : 'no', ($p->sellable ?? null) ? 'sí' : 'no',
        json_last_error() === JSON_ERROR_NONE ? 'sí' : 'NO ('.json_last_error_msg().')', count($p->benefitsArray()), mb_substr($j(array_slice($p->benefitsArray(), 0, 6)), 0, 300), $p->updated_at);
}

// [5] La memoria de la conversación: solo claves y valores cortos que hablan de planes y de la fase.
$conv = DB::table('marketing_conversations')->where('id', $id)->first();
$mem = json_decode((string) ($conv->memory ?? 'null'), true);
echo "\n[5] memoria de la conversación: ".(is_array($mem) ? 'claves '.implode(',', array_keys($mem)) : 'vacía')."\n";
if (is_array($mem)) {
    array_walk_recursive($mem, static function ($v, $k) use ($j) {
        if (preg_match('/plan|phase|fase|pending|reference|topic|subject|last_/i', (string) $k) === 1) {
            echo "    $k = ".mb_substr($j($v), 0, 120)."\n";
        }
    });
}
echo '    conversación actualizada: '.($conv->updated_at ?? '-').' · último mensaje: '.($conv->last_message_at ?? '-')."\n";
DB::rollBack();
echo "FIN (solo lectura)\n";
