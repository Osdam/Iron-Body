<?php

use App\Models\Admin;
use Illuminate\Contracts\Console\Kernel;

/**
 * Guardia de run.sh y canal.sh, ANTES de cualquier migrate:fresh.
 *
 * Comprueba dos cosas que las variables de entorno no garantizan:
 *  · que la app usará la base PG desechable pedida, en 127.0.0.1. Con la
 *    configuración cacheada (bootstrap/cache/config.php), Laravel ignora
 *    DB_DATABASE y migrate:fresh vaciaría la base que hubiera en la caché;
 *  · que carga App\ desde su propio árbol. Un vendor/ enlazado carga el código
 *    de la copia a la que apunta, y la prueba no probaría la versión pedida.
 *
 * Uso: php guardia.php <ruta_backend> <base>
 * Sale con 0 si todo cuadra; si no, con 2 y el motivo.
 */
[$_, $appPath, $base] = $argv + [null, null, null];

$no = function (string $porque): never {
    fwrite(STDERR, "guardia: {$porque}\n");
    exit(2);
};

$raiz = realpath((string) $appPath);
if ($raiz === false || ! is_file($raiz.'/vendor/autoload.php') || ! is_file($raiz.'/bootstrap/app.php')) {
    $no("{$appPath} no es un backend con su vendor/");
}
if (preg_match('/^(ultron_studio_|subs_bea_)[a-z0-9_]+$/', (string) $base) !== 1) {
    $no("base no permitida: {$base}");
}

require $raiz.'/vendor/autoload.php';
$app = require $raiz.'/bootstrap/app.php';
if ($app->configurationIsCached()) {
    $no("{$raiz} tiene la configuración cacheada (bootstrap/cache/config.php): ignoraría la base desechable");
}
// Si el arranque falla, el manejador de Laravel pinta la excepción y PHP sale
// con 0: sin este catch, quien llama seguiría hasta el migrate:fresh.
try {
    $app->make(Kernel::class)->bootstrap();
} catch (Throwable $e) {
    $no('la app no arranca: '.$e::class.': '.$e->getMessage());
}

$nombre = config('database.default');
$conexion = (array) config("database.connections.{$nombre}");
$destino = sprintf('%s://%s:%s/%s', $conexion['driver'] ?? '?', $conexion['host'] ?? '?', $conexion['port'] ?? '?', $conexion['database'] ?? '?');
if (($conexion['driver'] ?? null) !== 'pgsql' || ($conexion['database'] ?? null) !== $base
    || ! in_array($conexion['host'] ?? null, ['127.0.0.1', 'localhost'], true) || ! empty($conexion['url'])) {
    $no("la app apunta a {$destino} y no a la base desechable {$base} en 127.0.0.1");
}

$origen = (string) (new ReflectionClass(Admin::class))->getFileName();
if (! str_starts_with($origen, $raiz.'/app/')) {
    $no("App\\ se carga desde {$origen}, fuera de {$raiz} (¿vendor/ enlazado? clónalo con cp -cR)");
}

echo "ok {$destino}\n";
