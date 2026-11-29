<?php

// Mide qué frases corrientes de un borrador de forma B da la regla 6 (I1-a) por `name_written`
// con el catálogo vendible de producción (A4 §2.1) y la lista [3, 4, 8]. Sin base de datos.
// Los planes que conoce el servidor (`knownPlans()`: los no archivados) son, aquí, los mismos 13:
// en producción pueden ser más (los no archivados que no se venden), y esos sí contarían.
// En cada frase que salta, qué planes nombra (`plansNamedIn`), si se venden y si son de la lista.
// Uso: php falsos-positivos.php <ruta del backend>

require $argv[1].'/vendor/autoload.php';

use App\Services\Marketing\Ultron\CommercialTurnPolicy;
use App\Services\Marketing\Ultron\UltronPlansOverview as O;

$catalogo = [];
foreach ([[25, 'PLAN DÍA', 1], [2, 'Plan Semana', 7], [3, 'Plan Valera', 30], [4, 'Plan Mensual', 30], [5, 'Trimestre', 90], [6, 'Semestre', 180], [7, 'Anualidad', 365], [8, 'Élite', 30], [9, 'Pro', 90], [10, 'Prime', 180], [11, 'Evolution', 365], [14, 'PROMO X4', 30], [16, 'INGRESO EMPLEADOS', 360]] as [$id, $nombre, $dias]) {
    $catalogo[] = ['id' => $id, 'name' => $nombre, 'duration_days' => $dias];
}
$conocidos = array_map(static fn (array $p): array => ['id' => $p['id'], 'name' => $p['name']], $catalogo);
$po = [3, 4, 8];
$frases = [
    'Claro, con gusto. Estos son nuestros planes: {{LISTA_DE_PLANES}}. ¿Cuál le interesa más?',
    'Claro. Si prefiere pagar por trimestre, también tenemos opciones: {{LISTA_DE_PLANES}}. ¿Cuál le interesa?',
    'Claro. Cada semestre renovamos las máquinas. Estos son: {{LISTA_DE_PLANES}}. ¿Cuál le interesa?',
    'Claro. Un entrenamiento de élite está a su alcance: {{LISTA_DE_PLANES}}. ¿Cuál le interesa?',
    'Claro. En Semana Santa abrimos en horario especial. Estos son: {{LISTA_DE_PLANES}}. ¿Cuál le interesa?',
    'Claro. Día a día le acompañamos. Estos son: {{LISTA_DE_PLANES}}. ¿Cuál le interesa?',
    'Claro, para que entrene como un pro: {{LISTA_DE_PLANES}}. ¿Cuál le interesa?',
    'Claro. Toda la semana puede venir. Estos son: {{LISTA_DE_PLANES}}. ¿Cuál le interesa?',
    'Claro. El pago mensual es sencillo. Estos son: {{LISTA_DE_PLANES}}. ¿Cuál le interesa?',
    'Claro. Puede pagar la anualidad en cuotas. Estos son: {{LISTA_DE_PLANES}}. ¿Cuál le interesa?',
    'Claro. También tenemos el Trimestre. Estos son: {{LISTA_DE_PLANES}}. ¿Cuál le interesa?',
];
$porId = array_column($catalogo, 'name', 'id');
foreach ($frases as $f) {
    $detalle = O::verify($f, $po, $catalogo, true, $conocidos);
    $porque = '';
    if ($detalle === O::NAME_WRITTEN) {
        $nombrados = array_map(static fn (int $id): string => $id.' «'.$porId[$id].'» '.(in_array($id, $po, true) ? 'de la lista' : 'fuera de la lista').', se vende', CommercialTurnPolicy::plansNamedIn($f, $catalogo));
        $porque = '   ← nombra: '.implode('; ', $nombrados);
    }
    printf("%-14s %s%s\n", $detalle ?? 'null', $f, $porque);
}
