<?php

// SOLO LECTURA. Complemento de sonda-pruebas-c98.php: el motivo de las filas `inbound_skipped` (#9345, #9347, #9349) y,
// del turno 3 (#9350), el borrador que descartó la política, la política aplicada, las herramientas pedidas y ejecutadas, la
// estrategia y el siguiente paso. Textos: solo los de la conversación de prueba del propietario (#991).
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-turno3-c98.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
try {
    foreach (DB::table('marketing_ai_actions')->whereIn('id', [9345, 9347, 9349, 9350])->where('conversation_id', 991)->orderBy('id')->get() as $f) {
        $m = json_decode((string) $f->metadata, true) ?: [];
        if ($f->action_type === 'inbound_skipped') {
            echo "[1] acción #{$f->id} inbound_skipped · motivo ".$j($m['reason'] ?? null)."\n";
            continue;
        }
        echo "[2] acción #{$f->id} (turno 3)\n";
        foreach (['policy', 'policy_violations', 'policy_discarded_draft', 'tools_requested', 'tools_executed', 'strategy', 'strategy_goal', 'next_best_action', 'next_phase', 'reference_resolution'] as $k) {
            if (array_key_exists($k, $m)) {
                echo "  $k = ".mb_substr($j($m[$k]), 0, 700)."\n";
            }
        }
    }
} catch (Throwable $e) {
    echo 'no se pudo leer: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 200)."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
