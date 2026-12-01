<?php

// O-U7-1 · AU-12 · ESCRIBE EN PRODUCCIÓN: SOLO `benefits` (y `updated_at`) de los planes #2 y #4. Lead, 01-12-2026.
// Autorización del propietario: AU-12 («corregir los datos comerciales de estos dos planes») y, para el #4, la lista de 12
// beneficios sin «IRON IA limitada» (respuesta del 01-12-2026). Exige O_U7_1_AUTORIZADO=si.
// Falla cerrado, en UNA transacción: bloquea las dos filas (FOR UPDATE), comprueba que su `benefits` es EXACTAMENTE el
// diagnosticado (sha1) y que el valor nuevo es JSON válido con su sha1; actualiza cada fila solo si sigue teniendo el valor
// leído; después, en la misma transacción, comprueba que el valor guardado es el nuevo, que benefitsArray() lee la lista
// exacta y que ninguna otra columna cambió. Cualquier fallo → ROLLBACK y no queda nada escrito.
// Uso: cd /var/www/api/backend && sudo -u www-data env O_U7_1_AUTORIZADO=si php < o-u7-1-corregir.php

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
if (getenv('O_U7_1_AUTORIZADO') !== 'si') {
    fwrite(STDERR, "falta O_U7_1_AUTORIZADO=si: no se hace nada\n");
    exit(2);
}
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC · O-U7-1 · corrección de benefits de los planes #2 y #4\n";
try {
    DB::beginTransaction();
    $antes = [];
    foreach ($plan as $id => $p) {
        $fila = (array) DB::table('plans')->where('id', $id)->lockForUpdate()->first();
        if ($fila === []) {
            throw new RuntimeException("el plan #{$id} no existe");
        }
        if (sha1((string) $fila['benefits']) !== $p['sha1_antes']) {
            throw new RuntimeException("el benefits del plan #{$id} no es el diagnosticado (sha1 ".sha1((string) $fila['benefits']).'): alguien lo cambió');
        }
        json_decode($p['nuevo'], true);
        if (json_last_error() !== JSON_ERROR_NONE || sha1($p['nuevo']) !== $p['sha1_nuevo']) {
            throw new RuntimeException("el valor nuevo del plan #{$id} no es el preparado");
        }
        $antes[$id] = $fila;
    }
    foreach ($plan as $id => $p) {
        $n = DB::table('plans')->where('id', $id)->where('benefits', $antes[$id]['benefits'])
            ->update(['benefits' => $p['nuevo'], 'updated_at' => now()]);
        if ($n !== 1) {
            throw new RuntimeException("plan #{$id}: {$n} filas actualizadas (se esperaba 1)");
        }
    }
    foreach ($plan as $id => $p) {
        $despues = (array) DB::table('plans')->where('id', $id)->first();
        if ($despues['benefits'] !== $p['nuevo']) {
            throw new RuntimeException("plan #{$id}: lo guardado no es el valor nuevo");
        }
        if (! $sinCambio($antes[$id], $despues)) {
            throw new RuntimeException("plan #{$id}: cambió otra columna además de benefits y updated_at");
        }
        $lee = Plan::query()->find($id)->benefitsArray();
        if ($lee !== json_decode($p['nuevo'], true) || count($lee) !== $p['n']) {
            throw new RuntimeException("plan #{$id}: benefitsArray() no lee la lista exacta");
        }
        echo "  plan #{$id} · sha1 {$p['sha1_antes']} → ".sha1($despues['benefits']).' · JSON válido · benefitsArray() lee '.count($lee)
            .' · updated_at '.$antes[$id]['updated_at'].' → '.$despues['updated_at']." · las demás columnas, iguales\n";
    }
    DB::commit();
    echo "O-U7-1: CORRECCIÓN APLICADA (planes #2 y #4; solo benefits y updated_at)\n";
} catch (Throwable $e) {
    DB::rollBack();
    echo 'O-U7-1: NO SE APLICÓ NADA (ROLLBACK): '.$e->getMessage()."\n";
    exit(1);
}
