<?php

// SOLO LECTURA (03-12-2026). Por qué ULTRON no respondió a los entrantes desde la reanudación del General (20:40:04 UTC):
// para cada acción `inbound_skipped` / `unsupported_message`, el motivo que dejó el motor en su metadata (solo claves de
// motivo y de admisión, nunca textos) y el estado de atención de la conversación (asignada, relevo, revisión, último
// mensaje humano). Además, qué diría HOY la admisión del General para esas conversaciones (UltronScope::decide, sin
// escribir). Sin teléfonos, nombres ni textos. Transacción READ ONLY explícita.
// Uso: ssh ironbody-vps "cd /var/www/api/backend && sudo -u www-data env DESDE='2026-12-03 20:40:04' php" < sonda-motivos-abstencion.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$desde = getenv('DESDE') ?: '2026-12-03 20:40:04';
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC · desde {$desde}\n";
$cols = Schema::getColumnListing('marketing_ai_actions');
$sel = array_values(array_intersect(['id', 'created_at', 'conversation_id', 'action_type', 'status', 'metadata'], $cols));
$acciones = DB::table('marketing_ai_actions')->where('created_at', '>=', $desde)->orderBy('id')->get($sel);
$convs = [];
foreach ($acciones as $a) {
    $m = json_decode((string) ($a->metadata ?? 'null'), true) ?: [];
    $motivo = [];
    foreach ($m as $k => $v) {
        if (preg_match('/(reason|motivo|skip|scope|admission|decision|mode|part|why|code|excluded|human)/i', (string) $k) === 1 && (is_scalar($v) || $v === null || (is_array($v) && count($v) <= 6))) {
            $motivo[$k] = is_string($v) ? mb_substr($v, 0, 60) : $v;
        }
    }
    echo '[A] #'.$a->id.' · '.substr((string) $a->created_at, 11, 8).' · conv '.$a->conversation_id.' · '.($a->action_type ?? '-').' · '.mb_substr($j($motivo), 0, 260)."\n";
    $convs[(int) $a->conversation_id] = true;
}
$cc = Schema::getColumnListing('marketing_conversations');
$campos = array_values(array_intersect(['id', 'status', 'assigned_to', 'assigned_admin_id', 'handoff_at', 'human_takeover_at', 'needs_review', 'review_status', 'last_human_message_at', 'lead_id', 'contact_type', 'is_member', 'channel'], $cc));
foreach (array_keys($convs) as $id) {
    $c = DB::table('marketing_conversations')->where('id', $id)->first($campos);
    $ultimoHumano = DB::table('marketing_messages')->where('conversation_id', $id)->where('direction', 'outbound')->where('sender_type', '!=', 'ai')->max('created_at');
    echo '[C] conv '.$id.' · '.mb_substr($j($c), 0, 240).' · último saliente humano '.$j($ultimoHumano)."\n";
    DB::statement('SAVEPOINT c');
    try {
        $d = app(App\Services\Marketing\Ultron\UltronScope::class)->authorizes($id);
        echo '    admisión ahora (authorizes): '.($d->allowed ? 'ADMITIDA' : 'no admitida').' · '.$d->reason.' · modo '.$d->mode.' · parte '.$j($d->part)."\n";
        if (Schema::hasTable('marketing_automation_events')) {
            $ce = Schema::getColumnListing('marketing_automation_events');
            $ev = DB::table('marketing_automation_events')->where('created_at', '>=', $desde)
                ->when(in_array('conversation_id', $ce, true), fn ($q) => $q->where('conversation_id', $id))
                ->get(array_values(array_intersect(['id', 'event_type', 'type', 'status', 'created_at'], $ce)));
            echo '    eventos atendibles de ULTRON desde '.$desde.': '.$ev->count().' '.mb_substr($j($ev->map(fn ($r) => (array) $r)->all()), 0, 200)."\n";
        }
        DB::statement('RELEASE SAVEPOINT c');
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT c');
        echo '    admisión ahora: no se pudo leer ('.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 120).')'."\n";
    }
}
DB::rollBack();
echo "FIN (solo lectura)\n";
