<?php

// SOLO LECTURA. IM-OC-1 · los turnos reales de la conversación de la plaza 1 (la #991, la de prueba del propietario) desde
// una hora dada, para la prueba real tras el despliegue: entrante, saliente, versión y paquete aplicados, flujo de n8n
// observado, el revisor (crítico), si se levantó un rechazo solo de estilo (`critic_override`), la comprobación del
// servidor del borrador descartado, la regeneración, la longitud y el trato. Transacción READ ONLY explícita (en Laravel 12
// el SET de la sesión no protege). Textos: solo los de la conversación de prueba del propietario; ningún secreto.
// Copia adaptada de operaciones-studio-20261201/kit-despliegue/oc-diagnostico-turno.php.
// Uso: cd /var/www/api/backend && sudo -u www-data env DESDE='2026-12-01 22:32:00' php < imoc1-turnos.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Marketing\Ultron\UltronReplyFitter;
use Illuminate\Support\Facades\DB;

$desde = (string) getenv('DESDE');
if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $desde) !== 1) {
    fwrite(STDERR, "DESDE debe tener la forma AAAA-MM-DD HH:MM:SS (UTC)\n");
    exit(2);
}

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");

$id = (int) DB::table('ultron_canary_slots')->whereNull('released_at')->where('slot_no', 1)->value('conversation_id');
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo '[0] '.gmdate('Y-m-d H:i:s').' UTC · conversación de la plaza 1: #'.$id.' · desde '.$desde." UTC\n";

// [1] Entrantes y salientes, en orden.
foreach (DB::table('marketing_messages')->where('conversation_id', $id)->where('created_at', '>=', $desde)->orderBy('id')->get() as $msg) {
    $meta = json_decode((string) $msg->metadata, true) ?: [];
    echo sprintf("    msg #%d · %s · %s · %s · estado %s · tipo %s · %d car.: %s\n", $msg->id, $msg->created_at, $msg->direction, $msg->sender_type,
        $msg->status, $meta['kind'] ?? '-', mb_strlen((string) $msg->body), mb_substr((string) $msg->body, 0, 400));
}

// [2] Eventos de automatización (turnos).
foreach (DB::table('marketing_automation_events')->where('conversation_id', $id)->where('created_at', '>=', $desde)->orderBy('id')->get() as $e) {
    echo sprintf("    evento #%d · %s · %s · estado %s · intentos %s · mensaje %s\n", $e->id, $e->created_at, $e->event_type, $e->status,
        $e->attempts ?? '-', $e->message_id ?? '-');
}

// [3] Las acciones de ULTRON (turnos), con lo que pide A1–A8 y lo propio de IM-OC-1.
$filas = DB::table('marketing_ai_actions')->where('conversation_id', $id)->where('created_at', '>=', $desde)->orderBy('id')->get();
echo '[3] acciones de ULTRON: '.count($filas)."\n";
foreach ($filas as $f) {
    $m = json_decode((string) $f->metadata, true) ?: [];
    $ent = DB::table('marketing_messages')->where('id', $m['message_id'] ?? 0)->first();
    $sal = DB::table('marketing_messages')->where('id', $m['outbound']['message_id'] ?? 0)->first();
    $ts = $sal ? (string) $sal->body : '';
    echo "\n================ acción #{$f->id} · {$f->action_type} · {$f->created_at} UTC · estado {$f->status} ================\n";
    echo 'ENTRANTE: '.($ent ? (string) $ent->body : '-')."\n";
    echo 'SALIENTE ('.mb_strlen($ts).' car.; medida sin URL: '.UltronReplyFitter::measure($ts).'): '.$ts."\n";
    foreach (['intent', 'origin', 'source', 'fallback_mode', 'policy_violations', 'tools_requested', 'risk_flags', 'critic_override',
        'discarded_draft_check', 'register', 'length', 'novelty_max_similarity'] as $k) {
        if (array_key_exists($k, $m)) { echo "  $k = ".mb_substr($j($m[$k]), 0, 400)."\n"; }
    }
    if (isset($m['regeneration'])) {
        $r = (array) $m['regeneration'];
        echo '  regeneration = '.mb_substr($j(array_intersect_key($r, array_flip(['drafts', 'checks', 'critics', 'rewrites', 'consistent', 'check_errors']))), 0, 500)."\n";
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
    if (! empty($m['discarded_draft'])) { echo '  discarded_draft ('.mb_strlen((string) $m['discarded_draft']).'): '.mb_substr((string) $m['discarded_draft'], 0, 400)."\n"; }
    echo '  claves de metadata: '.implode(',', array_keys($m))."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
