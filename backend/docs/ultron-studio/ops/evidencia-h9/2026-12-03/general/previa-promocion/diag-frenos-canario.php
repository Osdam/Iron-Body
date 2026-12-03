<?php

// SOLO LECTURA. Las paradas de ULTRON (ultron_aborts) desde que 5c6acd6c entró en canario (02-12 13:07:36 UTC): son las que
// cuenta la evidencia de promoción (StudioCanaryMeasures::measure → brakes.count). Por fila: id, cuándo se echó y se soltó,
// y el motivo recortado y sin dígitos largos (sin nombres: de quien la echó/soltó, solo si hay id). Transacción READ ONLY.
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\UltronAbort;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
$desde = '2026-12-02 13:07:36'; // 03-12: entrada en canario de 5c6acd6c (UTC)
$filas = UltronAbort::query()->where('engaged_at', '>=', $desde)->orderBy('id')->get(['id', 'reason', 'engaged_by', 'engaged_at', 'released_at', 'released_by']);
echo '[1] paradas desde '.$desde.' UTC: '.$filas->count()."\n";
foreach ($filas as $f) {
    $motivo = mb_substr(preg_replace('/\d{7,}/', '…', (string) $f->reason), 0, 120);
    echo '  #'.$f->id.' · echada '.$f->engaged_at?->format('Y-m-d H:i:s').' · soltada '.($f->released_at?->format('Y-m-d H:i:s') ?? 'ABIERTA')
        .' · por '.($f->engaged_by !== null ? 'persona' : 'sistema').' · motivo «'.$motivo."»\n";
}
echo '[2] abiertas ahora: '.UltronAbort::query()->open()->count()."\n";
DB::rollBack();
echo "FIN (solo lectura)\n";
