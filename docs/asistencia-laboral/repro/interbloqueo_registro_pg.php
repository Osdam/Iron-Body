<?php

/**
 * Interbloqueo REAL del registro de empleados frente a la baja en Personal, en
 * PostgreSQL (contrato §7.6, revisión de BD del 2026-12-08).
 *
 * EL CICLO. El registro (Miembros → «Registrar como empleado») bloquea la fila
 * de la identidad y después la del perfil de personal. A la vez, un PATCH de
 * Personal a `inactive` actualiza el perfil (fila bloqueada) y su observer marca
 * la jornada abierta como incidencia: inserta un `workday_event` con FK a la
 * identidad, y esa comprobación de FK pide `FOR KEY SHARE` sobre la identidad.
 *   · con `FOR UPDATE` en la identidad, el INSERT espera al registro y el
 *     registro espera al perfil: interbloqueo, 40P01;
 *   · con `FOR NO KEY UPDATE` (EmployeeRegistration::ROW_MUTEX) el INSERT no
 *     espera: la baja confirma y el registro sigue después con lo confirmado.
 *
 * Las dos variantes corren el MISMO código real: el registro es
 * EmployeeRegistration::registerFromMember() y la baja es el guardado del perfil
 * con sus observers, como en WorkforceStaffController::update(). La variante
 * «antes» solo cambia lo que emite la gramática de PostgreSQL en el proceso del
 * registro: `for no key update` → `for update`, que es lo que emitía
 * `lockForUpdate()` antes de este cambio.
 *
 * Orquestación (dos procesos, como docs/iron-ia/repro/concurrencia_recuperacion_pg.php):
 *   1. el director entra en el registro real y, justo después de bloquear la
 *      identidad (DB::listen), lanza la baja en otro proceso;
 *   2. la baja guarda el perfil a `inactive`, avisa («ACTUALICE <pid>») y su
 *      observer inserta el `workday_event`;
 *   3. el director mira en pg_stat_activity, desde otra conexión, si esa baja
 *      queda esperando un cerrojo del registro (pg_blocking_pids) o confirma
 *      sin esperar; sin pausas fijas, así que no depende de la carga;
 *   4. el registro sigue: bloquea el perfil.
 *
 * Esperado (sale con 0 solo si pasa exactamente eso):
 *   · «antes»: la baja espera al registro y uno de los dos muere con 40P01;
 *   · «hoy»: la baja no espera y confirma (jornada en incidencia), y el
 *     registro termina sin error y deja la puerta vinculada.
 *
 * Uso (base DESECHABLE de pruebas: el script hace migrate:fresh y se niega con
 * cualquier base que no se llame ultron_studio_*_unit):
 *   cd Iron-Body/backend
 *   export APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
 *   APP_ENV=local DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55433 DB_DATABASE=ultron_studio_empleados_unit \
 *     DB_USERNAME=ironbody DB_PASSWORD= DB_URL= php ../docs/asistencia-laboral/repro/interbloqueo_registro_pg.php
 * (Sin `.env`, APP_ENV vale `production` y la guarda se niega.)
 */

use App\Models\EmployeeAccess;
use App\Models\Member;
use App\Models\StaffProfile;
use App\Models\User;
use App\Models\Workday;
use App\Services\Identity\IdentityLinkService;
use App\Services\Workforce\EmployeeRegistration;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$raiz = dirname(__DIR__, 3).'/backend';
require $raiz.'/vendor/autoload.php';
$app = require $raiz.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// La guarda mira la base a la que está CONECTADO de verdad, no la de la
// configuración. Este script hace migrate:fresh: contra otra base sería borrarla.
if ((string) getenv('DB_URL') !== '' || app()->environment('production') || config('database.default') !== 'pgsql') {
    fwrite(STDERR, "Se niega: sin DB_URL, fuera de producción y solo con pgsql.\n");
    exit(2);
}
$base = (string) (DB::selectOne('select current_database() as db')->db ?? '');
if (! preg_match('/^ultron_studio_[a-z0-9_]+_unit$/', $base)) {
    fwrite(STDERR, "Solo contra la base desechable de pruebas ultron_studio_*_unit. Conectado a: {$base}\n");
    exit(2);
}

// Ninguna espera es infinita: si algo no sale como se espera, falla en 10 s.
// (El detector de interbloqueos de PostgreSQL actúa al segundo: antes.)
DB::statement("SET lock_timeout = '10s'");

/** El SQLSTATE de un fallo de base de datos, o la clase si no lo es. */
$estado = static function (Throwable $e): string {
    $previa = $e instanceof QueryException ? $e : $e->getPrevious();

    return $previa instanceof QueryException
        ? 'ERROR '.($previa->errorInfo[0] ?? $previa->getCode())
        : 'ERROR '.$e::class.': '.$e->getMessage();
};

// ── Rol «baja»: el PATCH de Personal a `inactive` ────────────────────────────
if (($argv[1] ?? '') === 'baja') {
    $pid = (int) DB::selectOne('select pg_backend_pid() as p')->p;
    $avisado = false;
    DB::listen(function ($q) use (&$avisado, $pid): void {
        if (! $avisado && preg_match('/^update "staff_profiles"/i', $q->sql) === 1) {
            $avisado = true;
            echo "ACTUALICE {$pid}\n";
        }
    });
    try {
        // Lo mismo que WorkforceStaffController::update(): en una transacción, y
        // el observer de retención marca la jornada abierta como incidencia.
        DB::transaction(function () use ($argv): void {
            StaffProfile::query()->findOrFail((int) $argv[2])
                ->fill(['status' => StaffProfile::STATUS_INACTIVE, 'deactivated_at' => now()])
                ->save();
        });
        echo "OK\n";
    } catch (Throwable $e) {
        echo $estado($e)."\n";
    }
    exit(0);
}

// ── Director ─────────────────────────────────────────────────────────────────
Artisan::call('migrate:fresh', ['--force' => true]);

$director = (int) DB::selectOne('select pg_backend_pid() as p')->p;
config(['database.connections.observador' => config('database.connections.pgsql')]);

/**
 * ¿La baja (backend $pid) queda esperando un cerrojo del registro, o confirma
 * sin esperar? Mira hasta 10 s desde otra conexión, sin pausas fijas.
 */
$esperaDe = static function (int $pid) use ($director): string {
    $limite = microtime(true) + 10;
    do {
        $fila = DB::connection('observador')->selectOne(
            'select state, wait_event_type, wait_event, ? = any(pg_blocking_pids(pid)) as por_el_registro from pg_stat_activity where pid = ?',
            [$director, $pid],
        );
        if ($fila === null || $fila->state === 'idle') {
            return 'no';
        }
        if ($fila->wait_event_type === 'Lock') {
            return $fila->por_el_registro ? "sí ({$fila->wait_event})" : "otro ({$fila->wait_event})";
        }
        usleep(20_000);
    } while (microtime(true) < $limite);

    return 'indeterminado';
};

/** Ya en Personal (perfil activo, jornada abierta) y con su puerta heredada en Miembros. */
$persona = static function (string $doc): array {
    $identity = app(IdentityLinkService::class)->ensureIdentity($doc);
    $perfil = StaffProfile::create([
        'identity_id' => $identity->id, 'full_name' => "Repro {$doc}", 'positions' => ['receptionist'],
        'status' => StaffProfile::STATUS_ACTIVE,
    ]);
    Workday::create([
        'identity_id' => $identity->id, 'position' => 'receptionist', 'status' => Workday::STATUS_OPEN,
        'business_date' => now('America/Bogota')->toDateString(), 'clock_in_at' => now(), 'clock_in_method' => 'face',
    ]);
    $user = User::create([
        'name' => "repro {$doc}", 'email' => "repro-{$doc}@ironbody.test", 'password' => 'secret-password',
        'document' => $doc, 'status' => 'active',
    ]);
    Member::create([
        'user_id' => $user->id, 'full_name' => "Repro {$doc}", 'email' => $user->email, 'document_number' => $doc,
        'phone' => '+57 300 000 0000', 'status' => Member::STATUS_ACTIVE,
    ]);
    EmployeeAccess::create([
        'user_id' => $user->id, 'position' => 'Asesor', 'source' => 'manual', 'active' => true, 'granted_by_name' => 'Repro',
    ]);

    return [$user, $perfil];
};

// Un único oyente (DB::listen no se puede quitar): lo arma cada variante.
$gancho = null;
DB::listen(function ($q) use (&$gancho): void {
    if ($gancho !== null) {
        $gancho($q->sql);
    }
});

$conexion = DB::connection();
$gramatica = $conexion->getQueryGrammar();
$filas = [];
foreach ([
    ['antes (forzado a FOR UPDATE)', true, '1075009001'],
    ['código actual', false, '1075009002'],
] as [$nombre, $comoAntes, $doc]) {
    [$user, $perfil] = $persona($doc);

    $conexion->setQueryGrammar($comoAntes
        ? new class($conexion) extends PostgresGrammar
        {
            protected function compileLock(Builder $query, $value)
            {
                $sql = parent::compileLock($query, $value);

                return $sql === EmployeeRegistration::ROW_MUTEX ? 'for update' : $sql;
            }
        }
        : $gramatica);

    $hijo = null;
    $tubos = [];
    $cerrojo = null;
    $espera = null;
    $gancho = function (string $sql) use (&$hijo, &$tubos, &$cerrojo, &$espera, &$gancho, $esperaDe, $raiz, $perfil): void {
        if (preg_match('/from "identities" .* for (no key )?update$/i', $sql) !== 1) {
            return;
        }
        $gancho = null;
        $cerrojo = preg_replace('/^.* (for (no key )?update)$/i', '$1', $sql);
        $hijo = proc_open([PHP_BINARY, __FILE__, 'baja', (string) $perfil->id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos, $raiz);
        $linea = trim((string) fgets($tubos[1]));
        if (preg_match('/^ACTUALICE (\d+)$/', $linea, $m) !== 1) {
            fwrite(STDERR, "La baja no arrancó: {$linea}\n".stream_get_contents($tubos[2])."\n");
            exit(1);
        }
        $espera = $esperaDe((int) $m[1]);
    };

    $t = microtime(true);
    try {
        $registro = app(EmployeeRegistration::class)->registerFromMember($user->fresh(), [], null, Request::create('/'))['result'];
    } catch (Throwable $e) {
        $registro = $estado($e);
    }
    $ms = (microtime(true) - $t) * 1000;
    $gancho = null;
    $conexion->setQueryGrammar($gramatica);

    if ($hijo === null) {
        fwrite(STDERR, "{$nombre}: el registro no llegó a bloquear la identidad.\n");
        exit(1);
    }
    $baja = trim((string) stream_get_contents($tubos[1]));
    $errores = trim((string) stream_get_contents($tubos[2]));
    proc_close($hijo);

    $filas[] = [
        'variante' => $nombre,
        'cerrojo' => (string) $cerrojo,
        'espera' => (string) $espera,
        'baja' => $baja !== '' ? $baja : 'sin salida: '.$errores,
        'registro' => $registro,
        'perfil' => (string) StaffProfile::query()->whereKey($perfil->id)->value('status'),
        'jornada' => (string) Workday::query()->where('identity_id', $perfil->identity_id)->value('status'),
        'vinculado' => EmployeeAccess::query()->where('user_id', $user->id)->whereNotNull('identity_id')->exists() ? 'sí' : 'no',
        'ms' => $ms,
    ];
}

$pg = (string) (DB::selectOne('select version() as v')->v ?? '');
$puerto = (string) (DB::selectOne('select inet_server_port() as p')->p ?? '');
printf("Registro (Miembros) ⇄ baja en Personal — %s · base %s · puerto %s\n", strtok($pg, ','), $base, $puerto);
$ancho = static fn (string $s, int $n): string => $s.str_repeat(' ', max(0, $n - mb_strlen($s)));
foreach ($filas as $f) {
    printf("%s | identidad: %-17s | la baja espera al registro: %-18s | baja: %-11s | registro: %-11s | perfil: %-8s | jornada: %-8s | acceso vinculado: %-2s | %5.0f ms\n",
        $ancho($f['variante'], 28), $f['cerrojo'], $f['espera'], $f['baja'], $f['registro'], $f['perfil'], $f['jornada'], $f['vinculado'], $f['ms']);
}

[$antes, $hoy] = $filas;
$antesOk = $antes['cerrojo'] === 'for update'
    && str_starts_with($antes['espera'], 'sí')
    && str_contains($antes['baja'].$antes['registro'], '40P01');
$hoyOk = $hoy['cerrojo'] === EmployeeRegistration::ROW_MUTEX
    && $hoy['espera'] === 'no'
    && $hoy['baja'] === 'OK'
    && $hoy['jornada'] === Workday::STATUS_INCIDENT
    && ! str_starts_with($hoy['registro'], 'ERROR')
    && $hoy['vinculado'] === 'sí';
if ($antesOk && $hoyOk) {
    echo "RESULTADO: OK — con FOR UPDATE la baja espera al registro y se interbloquean (40P01); con el código actual, no.\n";
    exit(0);
}
echo "RESULTADO: FALLA — no es lo esperado (ver tabla).\n";
exit(1);
