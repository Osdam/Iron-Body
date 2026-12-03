<?php

// SOLO LECTURA (03-12-2026). Los últimos sucesos del Centro de Operaciones (`ultron_operation_events`): tipo, cuenta que
// actuó, hora y, del detalle, solo claves de modo. Sirve para dejar constancia de QUIÉN reanudó el General. Sin datos
// personales. Transacción READ ONLY explícita.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-eventos-operacion.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
$cols = Schema::getColumnListing('ultron_operation_events');
echo '[C] columnas: '.implode(',', $cols)."\n";
$quiero = array_values(array_intersect(['id', 'type', 'kind', 'event', 'mode', 'actor_admin_id', 'admin_id', 'actor_type', 'reason', 'created_at'], $cols));
foreach (DB::table('ultron_operation_events')->orderByDesc('id')->limit(6)->get(array_merge($quiero, in_array('payload', $cols, true) ? ['payload'] : [])) as $e) {
    $p = json_decode((string) ($e->payload ?? 'null'), true);
    $modo = is_array($p) ? array_intersect_key($p, array_flip(['from', 'to', 'mode', 'previous', 'next', 'reason', 'source'])) : null;
    unset($e->payload);
    echo '[E] '.json_encode($e, JSON_UNESCAPED_UNICODE).' · '.json_encode($modo, JSON_UNESCAPED_UNICODE)."\n";
}
DB::rollBack();
echo "FIN (solo lectura)\n";
