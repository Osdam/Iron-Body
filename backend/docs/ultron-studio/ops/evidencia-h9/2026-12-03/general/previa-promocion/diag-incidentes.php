<?php

// SOLO LECTURA. Los incidentes altos o críticos ABIERTOS de IRON GUARD que impiden el ítem `no_serious_incidents` de la
// lista previa del General: tipo, gravedad, estado, ocurrencias, primera y última vez, y el resumen (recortado; sin datos de
// personas). Transacción READ ONLY explícita; sin secretos.
// Uso: cd /var/www/api/backend && sudo -u www-data php < diag-incidentes.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Incident;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
$cols = (new Incident)->getConnection()->getSchemaBuilder()->getColumnListing((new Incident)->getTable());
echo '[1] columnas: '.implode(',', $cols)."\n";
foreach (Incident::query()->whereIn('id', [4, 8, 9, 10])->orderBy('id')->get() as $i) {
    $a = $i->getAttributes();
    $fila = [];
    foreach (['id', 'kind', 'severity', 'status', 'occurrences', 'first_seen_at', 'last_seen_at', 'created_at', 'updated_at', 'resolved_at', 'title', 'summary'] as $k) {
        if (array_key_exists($k, $a)) {
            $fila[$k] = is_string($a[$k]) ? mb_substr(preg_replace('/\d{10,}/', '…', $a[$k]), 0, 220) : $a[$k];
        }
    }
    echo '  '.$j($fila)."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
