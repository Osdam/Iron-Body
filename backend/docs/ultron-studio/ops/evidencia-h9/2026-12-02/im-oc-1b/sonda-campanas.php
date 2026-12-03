<?php

// SOLO LECTURA. Antes y después del despliegue de IM-OC-1 (b): las campañas (marketing_campaigns y notification_campaigns)
// por estado, con la última actualización, y las versiones del Studio por estado. Solo recuentos y horas: sin nombres,
// textos ni destinatarios. Transacción READ ONLY explícita; cada bloque en try/catch para no dejar ningún ERROR.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-campanas.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
echo '[0] ', gmdate('Y-m-d H:i:s'), " UTC\n";
foreach (['marketing_campaigns', 'notification_campaigns', 'ultron_studio_versions'] as $i => $tabla) {
    DB::statement('SAVEPOINT b'.$i);
    try {
        if (! Schema::hasTable($tabla)) {
            echo "[1] {$tabla}: no existe\n";
            continue;
        }
        $col = Schema::hasColumn($tabla, 'status') ? 'status' : null;
        $total = DB::table($tabla)->count();
        $ultima = Schema::hasColumn($tabla, 'updated_at') ? DB::table($tabla)->max('updated_at') : null;
        $porEstado = $col === null ? [] : DB::table($tabla)->selectRaw("{$col} as e, count(*) as n")->groupBy($col)->orderBy($col)->pluck('n', 'e')->all();
        echo "[1] {$tabla}: {$total} filas · por estado ".json_encode($porEstado, JSON_UNESCAPED_UNICODE).' · última actualización '.($ultima ?? '-')."\n";
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT b'.$i);
        echo "[1] {$tabla}: FALLO ".get_class($e)."\n";
    }
}
DB::rollBack();
echo "FIN (solo lectura)\n";
