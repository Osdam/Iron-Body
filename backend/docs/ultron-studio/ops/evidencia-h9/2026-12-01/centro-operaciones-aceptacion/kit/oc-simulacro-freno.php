<?php

// SOLO LECTURA. Simulacro de freno (AU-5) del Centro de Operaciones: desde DESDE (UTC), en la conversación de la plaza 1,
// cuántos entrantes, eventos hacia n8n (`marketing_automation_events`), desenlaces (`marketing_ai_actions`) y salientes
// hubo; los frenos abiertos (`ultron_aborts` sin `released_at`) y las peticiones de soltarlo. Sin textos de mensajes ni
// nombres; sin secretos. Transacción READ ONLY explícita (en Laravel 12 el SET de sesión no protege).
// Uso: cd /var/www/api/backend && sudo -u www-data env DESDE='2026-12-01 20:32:00' php < oc-simulacro-freno.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$desde = (string) getenv('DESDE');
if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $desde) !== 1) {
    fwrite(STDERR, "DESDE debe tener la forma AAAA-MM-DD HH:MM:SS (UTC)\n");
    exit(2);
}

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");

$conv = (int) DB::table('ultron_canary_slots')->whereNull('released_at')->where('slot_no', 1)->value('conversation_id');
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC · desde {$desde} UTC · conversación de la plaza 1: #{$conv}\n";

$mensajes = DB::table('marketing_messages')->where('conversation_id', $conv)->where('created_at', '>=', $desde)
    ->selectRaw('direction, sender_type, count(*) as n, min(created_at) as primero, max(created_at) as ultimo')
    ->groupBy('direction', 'sender_type')->orderBy('direction')->get();
$entrantes = 0;
$salientes = 0;
foreach ($mensajes as $m) {
    echo "    mensajes {$m->direction} · {$m->sender_type}: {$m->n} (de {$m->primero} a {$m->ultimo})\n";
    $entrantes += $m->direction === 'inbound' ? (int) $m->n : 0;
    $salientes += $m->direction === 'outbound' ? (int) $m->n : 0;
}
$eventos = DB::table('marketing_automation_events')->where('conversation_id', $conv)->where('created_at', '>=', $desde)->count();
$acciones = DB::table('marketing_ai_actions')->where('conversation_id', $conv)->where('created_at', '>=', $desde)
    ->selectRaw('action_type, status, count(*) as n')->groupBy('action_type', 'status')->orderBy('action_type')->get();
echo "[1] entrantes: {$entrantes} · eventos hacia n8n: {$eventos} · salientes: {$salientes}\n";
foreach ($acciones as $a) {
    echo "    acción {$a->action_type} · {$a->status}: {$a->n}\n";
}

$frenos = DB::table('ultron_aborts')->whereNull('released_at')->orderBy('id')->get(['id', 'reason', 'engaged_at']);
echo '[2] frenos abiertos: '.$frenos->count()."\n";
foreach ($frenos as $f) {
    echo "    freno #{$f->id} · motivo {$f->reason} · echado {$f->engaged_at} UTC\n";
}
$soltados = DB::table('ultron_aborts')->where('released_at', '>=', $desde)->orderBy('id')->get(['id', 'engaged_at', 'released_at']);
foreach ($soltados as $f) {
    echo "    freno #{$f->id} · echado {$f->engaged_at} · soltado {$f->released_at} UTC\n";
}
$peticiones = DB::table('ultron_operation_approvals')->where('kind', 'brake_release')->where('created_at', '>=', $desde)
    ->orderBy('id')->get(['id', 'status', 'requested_by_admin_id', 'decided_by_admin_id', 'requested_at', 'decided_at']);
echo '[3] peticiones de soltar el freno desde entonces: '.$peticiones->count()."\n";
foreach ($peticiones as $p) {
    $distintas = $p->decided_by_admin_id === null ? 'sin decidir' : ((int) $p->decided_by_admin_id !== (int) $p->requested_by_admin_id ? 'dos personas distintas' : 'LA MISMA PERSONA');
    echo "    petición #{$p->id} · {$p->status} · pedida {$p->requested_at} · decidida ".($p->decided_at ?? '-')." · {$distintas}\n";
}

DB::rollBack();
echo "FIN (solo lectura)\n";
