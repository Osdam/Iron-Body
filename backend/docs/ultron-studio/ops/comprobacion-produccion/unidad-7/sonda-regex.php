<?php

// Compila con el PCRE de ESTE PHP todas las expresiones regulares literales de los ficheros PHP que hay bajo CLASES
// (cadenas con forma de expresión regular, también las que se arman concatenando literales). No carga ninguna clase ni
// toca la aplicación: solo lee ficheros y llama a preg_match con la cadena vacía. La salida es la misma en cualquier
// máquina si el motor acepta las mismas expresiones: se compara la HUELLA de local con la del servidor.
// Uso: CLASES=<carpeta> php u4-sonda-regex.php

$dir = rtrim((string) getenv('CLASES'), '/');
if ($dir === '' || ! is_dir($dir)) {
    fwrite(STDERR, "falta CLASES\n");
    exit(2);
}
$ficheros = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
    if (substr((string) $f, -4) === '.php' && basename((string) $f) !== 'sonda.php') {
        $ficheros[] = (string) $f;
    }
}
sort($ficheros);

$valor = static function (string $crudo): string {
    $c = $crudo[0];
    $cuerpo = substr($crudo, 1, -1);

    return $c === "'" ? str_replace(['\\\\', "\\'"], ['\\', "'"], $cuerpo) : stripcslashes($cuerpo);
};
$parece = static fn (string $s): bool => strlen($s) >= 4
    && preg_match('/^([\/~#%@!])(?s:.+)\1[imsxuADSUXJn]*$/', $s) === 1
    && preg_match('/[\\\\\[\]\(\)\^\$\|\?\*\+\{\}]/', substr($s, 1)) === 1;

$lineas = [];
$n = 0;
$malas = 0;
foreach ($ficheros as $f) {
    $rel = substr($f, strlen($dir) + 1);
    $tokens = token_get_all((string) file_get_contents($f));
    $grupo = '';
    $linea = 0;
    $cierra = static function () use (&$grupo, &$linea, &$lineas, &$n, &$malas, $parece, $rel): void {
        if ($grupo !== '' && $parece($grupo)) {
            $n++;
            set_error_handler(static fn () => true);
            $r = preg_match($grupo, '');
            restore_error_handler();
            $ok = $r !== false;
            if (! $ok) {
                $malas++;
            }
            $lineas[] = sprintf('%s:%d %s %s', $rel, $linea, $ok ? 'compila' : 'NO COMPILA', substr(hash('sha256', $grupo), 0, 12));
        }
        $grupo = '';
    };
    $pendientePunto = false;
    foreach ($tokens as $t) {
        if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
            if ($grupo === '' || ! $pendientePunto) {
                $cierra();
                $linea = $t[2];
            }
            $grupo .= $valor($t[1]);
            $pendientePunto = false;

            continue;
        }
        if ($t === '.' && $grupo !== '') {
            $pendientePunto = true;

            continue;
        }
        $cierra();
        $pendientePunto = false;
    }
    $cierra();
}
echo implode("\n", $lineas), "\n";
echo 'ficheros: '.count($ficheros)." · expresiones: {$n} · no compilan: {$malas}\n";
echo 'HUELLA '.substr(hash('sha256', implode("\n", $lineas)), 0, 16)."\n";
exit($malas === 0 ? 0 : 3);
