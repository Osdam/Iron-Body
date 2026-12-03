<?php

// SOLO LECTURA (03-12-2026). La configuración de registro EFECTIVA (la de la caché que se sirve): canal por defecto, canales
// del stack y nivel de cada uno. Sirve para saber si una pasada correcta del monitor (que registra en `info`) deja línea.
// Además, la última ejecución conocida del monitor según el mutex o la caché del programador, si existe. Sin secretos.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-config-log.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";
$def = config('logging.default');
echo '[L] default='.$j($def).' · stack='.$j(config('logging.channels.stack.channels')).' · single.level='.$j(config('logging.channels.single.level'))
    .' · daily.level='.$j(config('logging.channels.daily.level'))."\n";
foreach ((array) config('logging.channels') as $n => $c) {
    if (is_array($c) && isset($c['path']) && str_contains((string) $c['path'], 'laravel')) {
        echo '[L] canal '.$n.' → '.basename((string) $c['path']).' · nivel '.$j($c['level'] ?? null)."\n";
    }
}
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
$schedule = app(Illuminate\Console\Scheduling\Schedule::class);
foreach ($schedule->events() as $e) {
    $cmd = (string) $e->command;
    if (str_contains($cmd, 'ultron-studio:monitor')) {
        echo '[S] '.mb_substr(preg_replace('/^.*artisan.? /', '', $cmd), 0, 80).' · '.$e->expression.' · sin solapar '.$j($e->withoutOverlapping)
            .' · mutex ahora '.$j(method_exists($e, 'mutexName') ? cache()->has($e->mutexName()) : null)."\n";
    }
}
DB::rollBack();
echo "FIN (solo lectura)\n";
