<?php

// SOLO LECTURA. ¿Por qué carril corre el turno de ULTRON? El latido que deja cada worker al terminar un trabajo
// (QueueHealthService: queue:heartbeat:<cola>) de los carriles `agent` y `commercial`, los trabajos que esperan en cada
// cola (SendUltronEventToN8n aparte) y los fallidos de la última hora. Tras desplegar el cambio de carril, el primer turno
// real en la #991 tiene que mover el latido de `agent`. Transacción READ ONLY; sin secretos ni datos de personas.
// Uso: cd /var/www/api/backend && sudo -u www-data php < carril-latido.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
foreach (['agent', 'commercial'] as $carril) {
    $cola = (string) (config("queue.lanes.$carril.queue") ?? $carril);
    $latido = Cache::get('queue:heartbeat:'.$cola);
    $hace = is_numeric($latido) ? (time() - (int) $latido).' s' : 'sin latido';
    $espera = DB::table('jobs')->where('queue', $cola)->count();
    $turnos = DB::table('jobs')->where('queue', $cola)->where('payload', 'like', '%SendUltronEventToN8n%')->count();
    echo "[1] carril $carril (cola $cola) · último latido ".(is_numeric($latido) ? gmdate('H:i:s', (int) $latido).' UTC, hace '.$hace : $hace)
        ." · en cola $espera (de ellos, turnos de ULTRON: $turnos)\n";
}
$fallidos = DB::table('failed_jobs')->where('failed_at', '>=', now()->subHour())->where('payload', 'like', '%SendUltronEventToN8n%')->count();
echo "[2] SendUltronEventToN8n fallidos en la última hora: $fallidos\n";
DB::rollBack();
echo "FIN (solo lectura)\n";
