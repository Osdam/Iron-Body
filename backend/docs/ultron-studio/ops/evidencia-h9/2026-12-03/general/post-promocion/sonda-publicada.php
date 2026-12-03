<?php

// SOLO LECTURA. Verificación del PASO 5 (02-12-2026): ¿quedó d11d7485 revertida y 5c6acd6c publicada en canario?
// - la cadena (últimas entradas: acción, versión, quién por id, hora) y el estado de las dos versiones;
// - el estado de la publicación como lo lee el motor (firma, deriva, sello) y la oferta de prompts a la canaria con sus
//   últimos turnos;
// - el modo, el freno y las plazas activas;
// - la evidencia del canario de 5c6acd6c con el MISMO cálculo que la promoción (evidenceFor, por reflexión: solo lee),
//   que fija el inicio de las 24 h («since»);
// - los ERROR del log de hoy y los trabajos fallidos desde la publicación (solo cuentas y horas).
// Transacción READ ONLY explícita (en Laravel 12 el SET de la sesión no protege); cada bloque en try/catch para no dejar
// ningún ERROR en el log. Sin nombres de personas (solo ids) ni textos de conversaciones.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-publicada.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\UltronCanarySlot;
use App\Models\UltronStudio\StudioPublication;
use App\Models\UltronStudio\StudioVersion;
use App\Services\Marketing\Ultron\UltronScope;
use App\Services\UltronStudio\StudioPublications;
use App\Services\UltronStudio\StudioPublishing;
use App\Services\UltronStudio\StudioVersions;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '30s'");
$j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$paso = static function (string $n, callable $f): void {
    DB::statement('SAVEPOINT bloque');
    try {
        $f();
        DB::statement('RELEASE SAVEPOINT bloque');
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT bloque');
        echo "[$n] no se pudo leer: ".class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
    }
};
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";

$paso('1', function () use ($j): void {
    echo '[1] llaves: studio_config='.$j(config('marketing.ultron.studio_config')).' · studio_prompts='.$j(config('marketing.ultron.studio_prompts'))
        .' · engineScope='.StudioPublishing::engineScope().' · canaria del motor='.$j(config('marketing.ultron.canary_conversation_id'))."\n";
});

$paso('2', function () use ($j): void {
    foreach (['d11d7485', '5c6acd6c'] as $p) {
        $v = StudioVersion::query()->where('uuid', 'like', $p.'%')->first();
        if ($v === null) {
            echo "[2] $p: no existe\n";
            continue;
        }
        $a = $v->getAttributes();
        echo "[2] $p «".$v->label.'» · estado '.$v->statusEnum()->value.' · íntegra '.$j(StudioVersions::integrityOk($v))
            .' · cambio de estado '.($a['status_changed_at'] ?? '-')."\n";
    }
});

$paso('3', function (): void {
    foreach (StudioPublication::query()->orderByDesc('seq')->limit(4)->get() as $f) {
        $ver = $f->version_id ? StudioVersion::query()->find($f->version_id) : null;
        echo '[3] cadena seq '.$f->seq.' · '.$f->action.' · versión '.($ver ? substr((string) $ver->uuid, 0, 8) : '—')
            .' · por #'.$f->actor_admin_id.' ('.($f->actor_role ?? '-').') · '.$f->created_at?->toIso8601String()."\n";
    }
});

$paso('4', function () use ($j): void {
    $pub = app(StudioPublications::class);
    $s = $pub->state();
    echo '[4] lo que lee el motor: envScope '.$s['envScope'].' · cabeza seq '.($s['head']['seq'] ?? '-').' ('.($s['head']['action'] ?? '-')
        .', firma '.$j($s['head']['signatureOk'] ?? null).') · canario '.$j($s['canary']).' · resto '.$j($s['rest']).' · deriva '.$j($s['drift']).' · sello '.$s['state']."\n";
    $t = $pub->promptsTrace();
    echo '[5] prompts: llave '.$t['key'].' · oferta actual '.$j($t['current'])."\n";
    foreach (array_slice($t['lastTurns'] ?? [], -5) as $turno) {
        echo '    turno '.$j($turno)."\n";
    }
});

$paso('6', function () use ($j): void {
    $scope = app(UltronScope::class);
    echo '[6] operación: techo '.$j($scope->ceilingEnabled()).' · freno '.$j($scope->brakeEngaged()).' · modo efectivo '.$scope->effectiveMode()."\n";
    $plazas = UltronCanarySlot::query()->active()->orderBy('slot_no')->get(['slot_no', 'conversation_id', 'pinned', 'suspended_at']);
    echo '    plazas activas: '.$j($plazas->toArray())."\n";
});

$paso('7', function () use ($j): void {
    $v = StudioVersion::query()->where('uuid', 'like', '5c6acd6c%')->firstOrFail();
    $pub = app(StudioPublications::class);
    $m = new ReflectionMethod($pub, 'evidenceFor');
    $m->setAccessible(true);
    $ev = $m->invoke($pub, $v);
    $eva = $ev['evaluation'];
    echo '[7] evidencia de 5c6acd6c: horas '.$j($eva['hours'] ?? null).' · pasa '.$j($eva['passes'] ?? null).' · falla en '.$j($eva['failing'] ?? null)."\n";
    echo '    medidas: '.mb_substr($j($ev['dto'] ?? null), 0, 1600)."\n";
});

// 03-12: toda la ventana del canario (desde la publicación), en la zona del log; mensaje recortado, sin dígitos largos ni wamid.
$paso('8', function (): void {
    $tz = (string) config('app.timezone');
    $desde = \Illuminate\Support\Carbon::parse('2026-12-02T13:07:36Z')->setTimezone($tz)->format('Y-m-d H:i:s');
    $errores = [];
    foreach (glob(storage_path('logs/laravel*.log')) ?: [] as $f) {
        foreach (new SplFileObject($f) as $linea) {
            if (preg_match('/^\[(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d:\d\d)[^\]]*\] (\w+)\.ERROR: (.{0,90})/', (string) $linea, $m) && ($m[1].' '.$m[2]) >= $desde) {
                $errores[] = $m[1].' '.$m[2].' · '.basename($f).' · '.preg_replace(['/wamid\.[A-Za-z0-9=_\-]+/', '/\d{7,}/'], ['wamid.…', '…'], $m[4]);
            }
        }
    }
    echo '[8] ERROR desde la publicación ('.$desde.' '.$tz.'): '.count($errores)."\n";
    foreach (array_slice($errores, -15) as $e) {
        echo '    '.$e."\n";
    }
});

$paso('9', function () use ($j): void {
    $desde = StudioPublication::query()->where('action', 'publish')->orderByDesc('seq')->value('created_at');
    $fallidos = DB::table('failed_jobs')->where('failed_at', '>=', $desde)->selectRaw('queue, count(*) as n')->groupBy('queue')->get();
    echo '[9] trabajos fallidos desde la publicación ('.$desde.'): '.$j($fallidos->toArray())."\n";
});

DB::rollBack();
echo "FIN (solo lectura)\n";
