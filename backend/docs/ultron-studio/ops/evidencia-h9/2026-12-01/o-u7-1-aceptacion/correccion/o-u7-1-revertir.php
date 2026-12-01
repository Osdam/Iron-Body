<?php

// O-U7-1 · VUELTA ATRÁS de la corrección AU-12: devuelve `benefits` y `updated_at` de los planes #2 y #4 a sus valores
// EXACTOS anteriores (en base64 abajo; sha1 comprobada). ESCRIBE EN PRODUCCIÓN: solo con autorización expresa del
// propietario (O_U7_1_VUELTA_ATRAS=si). Con O_U7_1_VUELTA_SOLO_COMPROBAR=si solo comprueba, sin escribir, si se puede hacer.
// Falla cerrado, en UNA transacción: solo actúa si el `benefits` actual es EXACTAMENTE el de la corrección (sha1); después
// comprueba que lo restaurado tiene la sha1 original y que ninguna otra columna cambió. Cualquier fallo → ROLLBACK.
// Uso: cd /var/www/api/backend && sudo -u www-data env O_U7_1_VUELTA_ATRAS=si php < o-u7-1-revertir.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Plan;
use Illuminate\Support\Facades\DB;

$plan = [
    2 => ['sha1_antes' => '60d4c7bcf553a25fa4ef5dfe706acee24e0651f4', 'crudo_antes_b64' => 'IkFjY2VzbyBpbGltaXRhZG8gYWwgZ2ltbmFzaW8iLCAiWm9uYSBkZSBwZXNhcyB5IG1hcXVpbmFyaWEi', 'updated_at_antes' => '2026-11-03 17:22:50',
        'nuevo' => '["Acceso ilimitado al gimnasio","Zona de pesas y maquinaria"]', 'sha1_nuevo' => 'b7b3f86fd2f0a263919d8d9439d9b2032eafd7c4', 'n' => 2],
    4 => ['sha1_antes' => 'b59c520515862654d85074a8c765bd6133274d45', 'crudo_antes_b64' => 'WyJBY2Nlc28gaWxpbWl0YWRvIGFsIGdpbW5hc2lvIiwiWm9uYSBkZSBwZXNhcyB5IG1hcXVpbmFyaWEiLCJBc2Vzb3LDrWEgc2VtaSBwZXJzb25hbGl6YWRhIGNvbiBlbnRyZW5hZG9yIGRlIHBsYW50YSIsIlNlZ3VpbWllbnRvIGVuIGVqZWN1Y2nDs24gZGUgZWplcmNpY2lvcyIsIlZhbG9yYWNpw7NuIGluaWNpYWwiLCJBY2Nlc28gYsOhc2ljbyBjb21wbGV0byBhIGxhIGFwcCIsIlBlcmZpbCBkZSB1c3VhcmlvIiwiVmlzdWFsaXphY2nDs24gZGUgcGxhbiBhY3Rpdm8iLCJIaXN0b3JpYWwgZGUgcGFnb3MgeSBkb2N1bWVudG9zIiwiUnV0aW5hcyBnZW5lcmFsZXMgYsOhc2ljYXMiLCJSZWdpc3RybyBiw6FzaWNvIGRlIElNQywgcGVzbyB5IHJhY2hhIiwiQWNjZXNvIGEgcmVlbHMsIHN0b3JpZXMgeSBldmVudG9zIGdlbmVyYWxlcyIs', 'updated_at_antes' => '2026-11-03 17:21:44',
        'nuevo' => '["Acceso ilimitado al gimnasio","Zona de pesas y maquinaria","Asesoría semi personalizada con entrenador de planta","Seguimiento en ejecución de ejercicios","Valoración inicial","Acceso básico completo a la app","Perfil de usuario","Visualización de plan activo","Historial de pagos y documentos","Rutinas generales básicas","Registro básico de IMC, peso y racha","Acceso a reels, stories y eventos generales"]', 'sha1_nuevo' => 'da01170790fdd635ff9b6ac4518f8fd7444635dd', 'n' => 12],
];
// Iguales salvo `benefits` y `updated_at`.
$sinCambio = static function (array $a, array $b): bool {
    unset($a['benefits'], $a['updated_at'], $b['benefits'], $b['updated_at']);

    return $a === $b;
};
$solo = getenv('O_U7_1_VUELTA_SOLO_COMPROBAR') === 'si';
if (! $solo && getenv('O_U7_1_VUELTA_ATRAS') !== 'si') {
    fwrite(STDERR, "falta O_U7_1_VUELTA_ATRAS=si (o O_U7_1_VUELTA_SOLO_COMPROBAR=si): no se hace nada\n");
    exit(2);
}
echo '[0] '.gmdate('Y-m-d H:i:s').' UTC · O-U7-1 · vuelta atrás '.($solo ? '(SOLO COMPROBAR)' : '(ESCRIBE)')."\n";
try {
    DB::beginTransaction();
    if ($solo) {
        DB::statement('SET TRANSACTION READ ONLY');
    }
    $antes = [];
    foreach ($plan as $id => $p) {
        $crudo = base64_decode($p['crudo_antes_b64'], true);
        if ($crudo === false || sha1($crudo) !== $p['sha1_antes']) {
            throw new RuntimeException("el valor original guardado del plan #{$id} no tiene su sha1");
        }
        $q = DB::table('plans')->where('id', $id);
        $fila = (array) ($solo ? $q->first() : $q->lockForUpdate()->first());
        $actual = sha1((string) ($fila['benefits'] ?? ''));
        if ($actual !== $p['sha1_nuevo']) {
            throw new RuntimeException("plan #{$id}: el benefits actual (sha1 {$actual}) no es el de la corrección; la vuelta atrás no aplica");
        }
        $antes[$id] = $fila;
        echo "  plan #{$id} · actual = la corrección ({$actual}) · se puede devolver a {$p['sha1_antes']}\n";
    }
    if ($solo) {
        DB::rollBack();
        echo "VUELTA ATRÁS VALIDADA (no se ha escrito nada)\n";
        exit(0);
    }
    foreach ($plan as $id => $p) {
        $crudo = base64_decode($p['crudo_antes_b64'], true);
        $n = DB::table('plans')->where('id', $id)->where('benefits', $antes[$id]['benefits'])
            ->update(['benefits' => $crudo, 'updated_at' => $p['updated_at_antes']]);
        if ($n !== 1) {
            throw new RuntimeException("plan #{$id}: {$n} filas actualizadas (se esperaba 1)");
        }
        $despues = (array) DB::table('plans')->where('id', $id)->first();
        if (sha1((string) $despues['benefits']) !== $p['sha1_antes'] || ! $sinCambio($antes[$id], $despues)) {
            throw new RuntimeException("plan #{$id}: lo restaurado no es el original o cambió otra columna");
        }
        echo "  plan #{$id} · restaurado a {$p['sha1_antes']} · updated_at {$p['updated_at_antes']}\n";
    }
    DB::commit();
    echo "O-U7-1: VUELTA ATRÁS HECHA (planes #2 y #4 como antes de la corrección)\n";
} catch (Throwable $e) {
    DB::rollBack();
    echo 'O-U7-1: VUELTA ATRÁS NO HECHA (ROLLBACK): '.$e->getMessage()."\n";
    exit(1);
}
