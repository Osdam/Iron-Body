<?php
// SOLO LECTURA (03-12-2026). Incidentes de IRON GUARD tocados desde las 15:30 UTC (abiertos o actualizados), para ver si el
// monitor del H7 abrió alguno por la deriva de la publicación con el General activo. Sin resúmenes ni evidencias.
// Protegida: cualquier fallo se imprime y NO deja error en el log. Transacción READ ONLY explícita.
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\Incident;
use Illuminate\Support\Facades\DB;
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
try {
    echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
    $f = Incident::query()->where(fn ($q) => $q->where('last_seen_at', '>=', '2026-12-03 15:30:00')->orWhere('updated_at', '>=', '2026-12-03 15:30:00'))->orderBy('id')
        ->get(['id', 'kind', 'severity', 'status', 'occurrences', 'first_seen_at', 'last_seen_at', 'source']);
    echo '[1] incidentes tocados desde las 15:30 UTC: '.$f->count()."\n";
    foreach ($f as $i) {
        echo '    '.json_encode($i->only(['id', 'kind', 'severity', 'status', 'occurrences', 'source']) + ['first' => (string) $i->first_seen_at, 'last' => (string) $i->last_seen_at])."\n";
    }
    echo '[2] abiertos altos o críticos ahora: '.json_encode(Incident::query()->whereIn('status', ['open', 'acknowledged'])->whereIn('severity', ['high', 'critical'])->pluck('kind', 'id')->all())."\n";
} catch (Throwable $e) {
    echo 'no se pudo leer: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
