<?php

// SOLO LECTURA (03-12-2026). La llamada de AUT-VOZ-3C mientras ocurre: filas de voice_calls de hoy (estado, tiempos,
// sello, costes; sin números ni ids de proveedor completos) y sus eventos (tipo y hora, sin contenido).
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-llamada-en-curso.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
try {
    $quiero = ['id', 'status', 'direction', 'target_source', 'remote_last4', 'policy_reason', 'requested_by_admin_id', 'attempt', 'voice_publication_seq', 'part',
        'stamp_state', 'seal_verified', 'budget_day', 'reserved_micros', 'provider_cost_micros', 'carrier_cost_micros', 'duration_seconds', 'answered_at', 'ended_at',
        'end_reason', 'created_at', 'updated_at'];
    $cols = array_values(array_intersect($quiero, Schema::getColumnListing('voice_calls')));
    $filas = DB::table('voice_calls')->where('created_at', '>=', '2026-12-03 00:00:00')->orderBy('id')->get($cols);
    echo gmdate('H:i:s').' · llamadas de hoy: '.$filas->count()."\n";
    foreach ($filas as $f) {
        echo '  '.json_encode((array) $f)."\n";
        $ec = Schema::getColumnListing('voice_call_events');
        $fk = in_array('voice_call_id', $ec, true) ? 'voice_call_id' : (in_array('call_id', $ec, true) ? 'call_id' : null);
        $tipo = in_array('type', $ec, true) ? 'type' : (in_array('event', $ec, true) ? 'event' : (in_array('kind', $ec, true) ? 'kind' : null));
        if ($fk === null || $tipo === null) {
            echo '    eventos: columnas '.implode(',', array_filter($ec, fn ($c) => ! preg_match('/(payload|phone|encrypted|text)/', $c)))."\n";
        } else {
            $ev = DB::table('voice_call_events')->where($fk, $f->id)->orderBy('id')->get(['id', $tipo, 'created_at']);
            echo '    eventos: '.json_encode($ev->map(fn ($e) => substr((string) $e->created_at, 11, 8).' '.$e->{$tipo})->all())."\n";
        }
    }
} catch (Throwable $e) {
    echo 'no se pudo leer: '.class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
}
DB::rollBack();
