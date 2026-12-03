<?php

// SOLO LECTURA. Tras desplegar IM-OC-1 (b) (22f655d5): el código DESPLEGADO clasifica en el PHP y el PCRE de producción
// como en las pruebas. Llama a esComoEmpezar() del servicio real (por reflexión; lee el catálogo, no escribe nada), en las
// dos ramas, con frases de ejemplo inventadas (ningún dato de clientes). Transacción READ ONLY explícita; cualquier
// aviso de PHP se convierte en FALLO visible y no llega al log de Laravel.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-reconocimiento-desplegado.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Marketing\Ultron\ConversationMemory;
use App\Services\Marketing\Ultron\ConversationMemoryService;
use App\Services\Marketing\Ultron\ReferenceResolver;
use App\Services\Marketing\Ultron\UltronCommitService;
use Illuminate\Support\Facades\DB;

$avisos = [];
set_error_handler(function (int $n, string $m) use (&$avisos): bool {
    $avisos[] = $m;

    return true;
});
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '20s'");
try {
    echo '[0] ', gmdate('Y-m-d H:i:s'), ' UTC · PHP ', PHP_VERSION, ' · PCRE ', PCRE_VERSION, "\n";
    $svc = app(UltronCommitService::class);
    $r = app(ReferenceResolver::class);
    $es = (new ReflectionClass($svc))->getMethod('esComoEmpezar');
    echo '[1] firma: esComoEmpezar(', implode(', ', array_map(fn ($p) => '$'.$p->getName(), $es->getParameters())), ")\n";
    $planes = app(ConversationMemoryService::class)->sellablePlansForMemory();
    $casos = [
        '¿Cómo puedo inscribirme si es mi primera vez en Iron Body?' => [true, true],
        '¿Cómo me inscribo?' => [true, true],
        'Quiero registrarme.' => [true, true],
        'Quiero comenzar a entrenar.' => [true, true],
        '¿Qué necesito para inscribirme?' => [true, true],
        '¿Cuánto cuesta inscribirme?' => [false, false],
        'Quiero empezar, ¿qué horario tienen?' => [false, false],
        '¿Cómo puedo pagar?' => [false, false],
        '¿Qué planes tienen?' => [false, false],
        'Quiero cancelar mi inscripción.' => [false, false],
        '¿Cómo me inscribo por WhatsApp?' => [true, false],
    ];
    $mal = 0;
    foreach ($casos as $f => [$respaldo, $politica]) {
        $res = $r->resolve($f, ConversationMemory::fromArray(null), $planes);
        $a = $es->invoke($svc, $f, $res, false);
        $b = $es->invoke($svc, $f, $res, true);
        $ok = $a === $respaldo && $b === $politica;
        $mal += $ok ? 0 : 1;
        printf("    %s respaldo %-5s política %-5s · %s\n", $ok ? '✓' : '✗', $a ? 'sí' : 'no', $b ? 'sí' : 'no', $f);
    }
    echo '[2] casos como en las pruebas: ', count($casos) - $mal, ' de ', count($casos), "\n";
} catch (Throwable $e) {
    echo 'FALLO: ', get_class($e), ' · ', mb_substr($e->getMessage(), 0, 160), "\n";
}
DB::rollBack();
restore_error_handler();
echo '[3] avisos de PHP: ', count($avisos), $avisos === [] ? '' : ' · '.mb_substr($avisos[0], 0, 160), "\n";
echo "FIN (solo lectura)\n";
