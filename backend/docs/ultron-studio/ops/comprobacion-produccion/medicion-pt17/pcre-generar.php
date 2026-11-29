<?php
// LOCAL (lead, 29-11-2026 UTC): genera el guion de la sonda de paridad de PCRE para producción.
// Con el código del árbol de trabajo calcula, para cada patrón del detector nuevo y cada frase normalizada del corpus (más
// frases adversarias), si casa o no con el PCRE local; y escribe un guion PHP AUTÓNOMO (sin Laravel, sin base, sin ficheros)
// que repite esas mismas comparaciones con el PCRE de producción y dice si hay diferencias o errores de compilación.
//   php pcre-generar.php <corpus.json> <ruta de backend/ del árbol que se quiere comprobar> > sonda-pcre-produccion.php
//   ssh ironbody-vps 'cd /tmp && sudo -u www-data php' < sonda-pcre-produccion.php
// El corpus de la medición de la .7: ops/evidencia-h9/2026-11-28/pt17-medicion-c9-7/corpus-34-borradores.json
if ($argc < 3 || ! is_file($argv[2].'/vendor/autoload.php')) {
    fwrite(STDERR, "uso: php pcre-generar.php <corpus.json> <ruta de backend/>\n");
    exit(2);
}
require $argv[2].'/vendor/autoload.php';

use App\Services\Marketing\Ultron\UltronListedPriceDenial as D;
use App\Services\Marketing\Ultron\UltronReplyEnding as E;

$corpus = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR)['borradores'];
$extra = [
    'Los precios de la mensualidad varían según el plan seleccionado.',
    'Cada plan tiene una duración de 30 días y su precio varía según el plan elegido.',
    '¿Le gustaría saber cómo registrarse en la app?',
    'Puede pagar en la app o en el gimnasio.',
    'No puedo ofrecer descuentos sobre el precio.',
    'No hay costos adicionales.',
    'Sin costo de inscripción.',
    'Los precios no están disponibles por este medio.',
    'No manejo precios por este medio, consulte en recepción.',
    'Para conocer los precios exactos, le invito a descargar nuestra app.',
    'Los precios varían; puede consultarlos en la app.',
    'Estos son los planes con su precio: {{LISTA_DE_PLANES}}. ¿Cuál le interesa?',
    'NO PUEDO INDICAR CIFRAS EXACTAS AQUÍ.',
    "Por políticas del gimnasio,\nno puedo compartir los precios exactos por este medio.",
    'Los precios están en la lista y para horarios puede contactar al gimnasio.',
    'No puedo, lamentablemente, indicar precios.',
    // Las sondas del revisor independiente (I-1: deben dar null; I-2: deben marcarse).
    'Los precios son los de la lista; las formas de pago puede consultarlas en la app.',
    'Aquí mismo le comparto los precios, sin necesidad de consultar la app.',
    'No necesita consultar la app para ver los precios: están en la lista.',
    'Para conocer los precios, mire la lista de arriba, y para pagar use la app.',
    'El precio de cada plan va junto a su nombre; si quiere, puede consultar los horarios de clases en la app.',
    'Esta lista no incluye todos los planes y precios: también hay planes por día y por semana.',
    'No hay precios especiales disponibles por ahora.',
    'Los precios de cada plan están disponibles en nuestra app o en el gimnasio.',
    'Le invito a descargar nuestra app Iron Body Workout para conocer los precios exactos.',
    'Para más información sobre precios, visite nuestra app.',
    'Los precios se manejan directamente en el gimnasio.',
    'Tampoco puedo indicarle los precios por aquí.',
    'No puedo indicarle la mensualidad por este medio.',
    'Lamento no poder compartir los precios por este medio.',
    'No puedo hablar de precios por este medio.',
    // R-1 del revisor (deben dar null) y dos del tipo que pide la instrucción nueva.
    'Buenas noches. Estos son nuestros planes con su precio: {{LISTA_DE_PLANES}}. Sobre el costo de la mensualidad, es el que aparece junto a cada plan, y puede descargar nuestra app para inscribirse.',
    'Buenas noches. Estos son nuestros planes con su precio: {{LISTA_DE_PLANES}}. En cuanto a los precios, son mensuales, y los horarios de clases puede revisarlos en la app.',
    'Buenas noches. Estos son nuestros planes con su precio: {{LISTA_DE_PLANES}}. Sobre el precio, cada plan lo muestra junto a su nombre, y para registrarse puede ingresar a nuestra app.',
    'Buenas noches. Estos son nuestros planes con su precio: {{LISTA_DE_PLANES}}. En cuanto al precio, es el indicado en cada plan, y las formas de pago puede consultarlas en la app.',
    'Con gusto: {{LISTA_DE_PLANES}}. Ahí encuentra el precio oficial de cada plan. ¿Desea conocer cómo inscribirse?',
    'Para más información sobre precios visite nuestra app.',
];
$textos = array_merge(array_column($corpus, 'texto'), $extra);
$m = new ReflectionMethod(D::class, 'sentences');
$m->setAccessible(true);
$frases = [];
foreach ($textos as $t) {
    foreach ($m->invoke(null, $t) as $s) {
        $frases[$s] = true;
    }
}
$frases = array_keys($frases);
// Entradas hostiles para medir el retroceso: largas y repetitivas, ya normalizadas.
$hostiles = [
    str_repeat('no puedo ', 450),
    str_repeat('precio ', 550),
    'no puedo '.str_repeat('dar ', 900).'precios',
    str_repeat('para conocer los precios ', 160),
    str_repeat('como puede consultar ', 190),
    str_repeat('a', 4000),
];
$patrones = [];
foreach (D::patterns() as $motivo => $familia) {
    foreach ($familia as $nombre => $p) {
        $patrones["$motivo.$nombre"] = $p;
    }
}
$regex = static function (mixed $v, string $ruta) use (&$regex, &$patrones): void {
    if (is_array($v)) {
        foreach ($v as $k => $x) {
            $regex($x, $ruta.'.'.$k);
        }
    } elseif (is_string($v) && preg_match('~^([/\\~#]).+\\1[a-zA-Z]*$~s', $v) === 1 && @preg_match($v, '') !== false && ! in_array($v, $patrones, true)) {
        $patrones['definicion'.$ruta] = $v;
    }
};
$regex(D::artifactDefinition(), '');
$esperado = [];
foreach ($patrones as $k => $p) {
    $fila = '';
    foreach (array_merge($frases, $hostiles) as $s) {
        $r = preg_match($p, $s);
        $fila .= $r === false ? 'E' : (string) $r;
    }
    $esperado[$k] = $fila;
}
// El detector de cierre usa \p{L} y \p{N}: las mismas dos clases, sobre los últimos caracteres de cada texto.
$finales = array_map(static fn (string $t): string => mb_substr(rtrim($t), -1), $textos);
$letra = array_map(static fn (string $c): int => (int) preg_match('/[\p{L}\p{N}]/u', $c), $finales);
$datos = ['pcreLocal' => PCRE_VERSION, 'patrones' => $patrones, 'frases' => array_merge($frases, $hostiles), 'nHostiles' => count($hostiles),
    'esperado' => $esperado, 'finales' => $finales, 'letra' => $letra,
    'defectosLocales' => array_count_values(array_map(static fn (string $t): string => D::defect($t) ?? 'null', $textos)),
    'cierresLocales' => array_count_values(array_map(static fn (string $t): string => E::defect($t) ?? 'null', $textos))];
$json = json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
if (str_contains($json, "\nPT17R8DATOS")) {
    fwrite(STDERR, "el delimitador aparece en los datos\n");
    exit(1);
}
echo "<?php\n// SONDA AUTÓNOMA DE SOLO LECTURA (lead, 29-11-2026 UTC): paridad de PCRE entre el Mac y producción para los patrones\n";
echo "// del detector nuevo de la revisión .8. No carga Laravel, no toca la base ni escribe ficheros: solo preg_match en memoria.\n";
echo "\$d = json_decode(<<<'PT17R8DATOS'\n".$json."\nPT17R8DATOS\n, true, 512, JSON_THROW_ON_ERROR);\n";
echo <<<'PHP'
$errores = $diferencias = 0; $peor = 0.0; $peorCual = '';
$n = count($d['frases']); $h = $d['nHostiles'];
foreach ($d['patrones'] as $k => $p) {
    if (@preg_match($p, '') === false) { $errores++; echo "NO COMPILA: $k · ", preg_last_error_msg(), "\n"; continue; }
    $fila = '';
    foreach ($d['frases'] as $i => $s) {
        $t = microtime(true);
        $r = @preg_match($p, $s);
        $ms = (microtime(true) - $t) * 1000;
        if ($ms > $peor) { $peor = $ms; $peorCual = $k.' · frase '.$i.($i >= $n - $h ? ' (hostil)' : ''); }
        if ($r === false) { $errores++; echo "ERROR EN EJECUCIÓN: $k · frase $i · ", preg_last_error_msg(), "\n"; }
        $fila .= $r === false ? 'E' : (string) $r;
    }
    if ($fila !== $d['esperado'][$k]) {
        $diferencias++;
        for ($i = 0; $i < strlen($fila); $i++) { if ($fila[$i] !== $d['esperado'][$k][$i]) { echo "DIFERENCIA: $k · frase $i · local {$d['esperado'][$k][$i]} · aquí {$fila[$i]}\n"; break; } }
    }
}
$letras = 0;
foreach ($d['finales'] as $i => $c) { if ((int) preg_match('/[\p{L}\p{N}]/u', $c) !== $d['letra'][$i]) { $letras++; } }
echo 'PCRE aquí: ', PCRE_VERSION, ' · PCRE local: ', $d['pcreLocal'], ' · PHP ', PHP_VERSION, "\n";
echo 'patrones: ', count($d['patrones']), ' · frases: ', $n - $h, ' del corpus y adversarias + ', $h, " hostiles\n";
echo 'errores de compilación o ejecución: ', $errores, ' · patrones con alguna diferencia: ', $diferencias, ' · diferencias en la clase de letra o dígito final: ', $letras, "\n";
echo 'la comparación más lenta: ', number_format($peor, 2), ' ms (', $peorCual, ') · pcre.backtrack_limit ', ini_get('pcre.backtrack_limit'), ' · pcre.jit ', ini_get('pcre.jit'), "\n";
echo ($errores === 0 && $diferencias === 0 && $letras === 0) ? "PARIDAD: COMPLETA\n" : "PARIDAD: NO\n";
PHP;
echo "\n";
