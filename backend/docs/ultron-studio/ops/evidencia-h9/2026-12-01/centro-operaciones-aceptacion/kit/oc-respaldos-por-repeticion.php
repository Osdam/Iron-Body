<?php

// SOLO LECTURA. ¿El revisor (crítico) ya rechazaba por «repetición» y el turno acababa en el respaldo antes del
// despliegue del PASO 1 (17:32 UTC del 01-12)? Turnos de ULTRON con el crítico en «fail» y el respaldo seguro, desde el
// 01-11: id, conversación, fecha, intención, causas del crítico y el comienzo de lo que salió. Solo las conversaciones
// del contacto de prueba reciben ULTRON (comprobado el 01-12). Transacción READ ONLY explícita; sin secretos.
// Uso: cd /var/www/api/backend && sudo -u www-data php < oc-respaldos-por-repeticion.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
$filas = DB::table('marketing_ai_actions')
    ->where('created_at', '>=', '2026-11-01 00:00:00')
    ->where('action_type', 'reply')
    ->whereRaw("metadata->>'fallback_mode' = 'SAFE_CURATED_REPLY'")
    ->whereRaw("metadata->'critic'->>'verdict' = 'fail'")
    ->orderBy('id')->get(['id', 'conversation_id', 'created_at', 'metadata']);
$conRepeticion = 0;
foreach ($filas as $f) {
    $m = json_decode((string) $f->metadata, true) ?: [];
    $issues = (array) ($m['critic']['issues'] ?? []);
    $rep = in_array('repetition', $issues, true) || in_array('novelty', $issues, true);
    $conRepeticion += $rep ? 1 : 0;
    $sal = DB::table('marketing_messages')->where('id', $m['outbound']['message_id'] ?? 0)->value('body');
    echo sprintf("    #%d · conv %d · %s · %s · crítico %s · %s · salió: %s\n", $f->id, $f->conversation_id, $f->created_at, $m['intent'] ?? '-',
        $j($issues), $rep ? 'REPETICIÓN' : 'otra causa', mb_substr((string) $sal, 0, 70));
}
echo '[1] respaldos por crítico desde el 01-11: '.count($filas).' · con repetición/novedad: '.$conRepeticion."\n";
DB::rollBack();
echo "FIN (solo lectura)\n";
