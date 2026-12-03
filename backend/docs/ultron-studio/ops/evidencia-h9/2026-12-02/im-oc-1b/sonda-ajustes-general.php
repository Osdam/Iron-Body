<?php

// SOLO LECTURA. El estado del General en la fila 1 de marketing_agent_settings: activación (fechas y quién, por id), los
// presupuestos y la HUELLA de los umbrales y las declaraciones (sin su texto). Transacción READ ONLY explícita.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-ajustes-general.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
try {
    $a = DB::table('marketing_agent_settings')->where('id', 1)->first();
    echo '[0] ', gmdate('Y-m-d H:i:s'), " UTC\n";
    echo '[1] scope ', $a->scope, ' · activado ', json_encode([$a->general_activated_at, $a->general_activated_by, $a->general_approved_by]), "\n";
    echo '[2] presupuestos ', json_encode([$a->general_budget_turns_per_hour, $a->general_budget_turns_per_day]), "\n";
    $umbrales = json_decode((string) $a->general_descent_thresholds, true);
    $declaraciones = json_decode((string) $a->general_declarations, true);
    echo '[3] umbrales (claves) ', json_encode(is_array($umbrales) ? array_keys($umbrales) : null), ' · declaraciones (claves) ', json_encode(is_array($declaraciones) ? array_keys($declaraciones) : null), "\n";
    echo '[4] huella ', substr(hash('sha256', (string) $a->general_descent_thresholds.'|'.(string) $a->general_declarations), 0, 16), "\n";
} catch (Throwable $e) {
    echo 'FALLO: ', get_class($e), "\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
