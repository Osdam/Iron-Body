<?php

/**
 * Carrera REAL del PUT/DELETE de «Acceso de empleado» frente a un registro, en
 * PostgreSQL (revisión de API: carrera PUT/DELETE; contrato §7.6.6).
 *
 * EL FALLO. PUT y DELETE leían la fila sin bloquear, elegían «heredada» o
 * «vinculada» con esa lectura y escribían sobre el modelo leído. Si un registro
 * (Miembros → «Registrar como empleado») la vinculaba entre medias, alguien con
 * solo `members.employee`:
 *   · con DELETE apagaba la puerta de un empleado ACTIVO sin su baja laboral (I3);
 *   · con PUT le escribía el cargo a mano a una puerta vinculada (I5).
 * LA CORRECCIÓN. Decidir y escribir con la fila BLOQUEADA (`FOR UPDATE`): si el
 * registro está en curso, la lectura bloqueada lo espera y devuelve la fila ya
 * vinculada (READ COMMITTED vuelve a leer la versión confirmada).
 *
 * Dos procesos: el director hace el PUT o el DELETE; justo después de su
 * primera lectura (DB::listen) lanza el registro REAL
 * (EmployeeRegistration::registerFromMember) en otro proceso, que bloquea la
 * fila del acceso, avisa («BLOQUEÉ») y la retiene 1 s antes de confirmar. El
 * director sigue entonces con la fila tomada por el registro en curso.
 *   · «código actual»: EmployeeAccessController::destroy() / store() reales.
 *   · «antes de la corrección»: la decisión y la escritura de entonces, copiadas
 *     aquí (sin traza ni respuesta): la rama se elegía con la primera lectura.
 *
 * Esperado (sale con 0 solo si pasa exactamente eso):
 *   · antes: el DELETE apaga la puerta del empleado activo y el PUT le pone «Gerente»;
 *   · hoy: el DELETE responde 403 `workforce.manage` y no apaga nada, y el PUT
 *     deja el cargo de Personal («Recepción»); en los dos, la lectura bloqueada
 *     esperó al registro.
 *
 * Uso (base DESECHABLE de pruebas: hace migrate:fresh y se niega con cualquier
 * base que no se llame ultron_studio_*_unit):
 *   cd Iron-Body/backend
 *   export APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
 *   APP_ENV=local DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55433 DB_DATABASE=ultron_studio_empleados_unit \
 *     DB_USERNAME=ironbody DB_PASSWORD= DB_URL= php ../docs/asistencia-laboral/repro/carrera_put_delete_pg.php
 * (Sin `.env`, APP_ENV vale `production` y la guarda se niega.)
 */

use App\Exceptions\WorkforceException;
use App\Http\Controllers\Api\Admin\EmployeeAccessController;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\EmployeeAccess;
use App\Models\Member;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\Workforce\EmployeeRegistration;
use App\Support\Access\RolePermissionPolicy;
use Illuminate\Contracts\Console\Kernel;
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
// Ninguna espera es infinita.
DB::statement("SET lock_timeout = '10s'");

/** Una petición del CRM con su administrador ya resuelto (lo que hace el middleware). */
$peticion = static function (Admin $admin, string $metodo, string $uri, array $cuerpo = []): Request {
    $request = Request::create($uri, $metodo, $cuerpo);
    $request->attributes->set('auth_admin', $admin);
    app()->instance('request', $request);

    return $request;
};

// ── Rol «registro»: el registro real, que retiene la fila del acceso 1 s ─────
if (($argv[1] ?? '') === 'registro') {
    DB::statement("SET lock_timeout = '10s'");
    $user = User::query()->findOrFail((int) $argv[2]);
    $avisado = false;
    DB::listen(function ($q) use (&$avisado): void {
        if (! $avisado && preg_match('/from "employee_accesses" where "user_id" = \? limit 1 for update$/i', $q->sql) === 1) {
            $avisado = true;
            echo "BLOQUEÉ\n";
            usleep(1_000_000);
        }
    });
    try {
        $out = app(EmployeeRegistration::class)->registerFromMember(
            $user, ['positions' => ['receptionist'], 'identity_id' => null], null,
            $peticion(Admin::query()->where('email', 'repro-dueno@ironbody.test')->firstOrFail(), 'POST', "/api/users/{$user->id}/employee-registration"),
        );
        echo 'OK '.$out['result']."\n";
    } catch (Throwable $e) {
        echo 'ERROR '.$e::class.': '.$e->getMessage()."\n";
    }
    exit(0);
}

// ── Director ─────────────────────────────────────────────────────────────────
Artisan::call('migrate:fresh', ['--force' => true]);

Admin::create(['name' => 'Dueño Repro', 'email' => 'repro-dueno@ironbody.test', 'password' => 'secret-password', 'role' => Admin::ROLE_SUPER_ADMIN, 'status' => 'active']);
// Quien solo tiene la llave de la puerta (members.employee), como en la revisión.
AdminRole::firstOrCreate(['name' => 'Repro-solo-puerta'], ['is_system' => false]);
RolePermission::updateOrCreate(['role' => 'Repro-solo-puerta', 'permission' => 'members.employee'], ['granted' => true]);
app(RolePermissionPolicy::class)->flush();
$puerta = Admin::create(['name' => 'Recepción Repro', 'email' => 'repro-puerta@ironbody.test', 'password' => 'secret-password', 'role' => 'Repro-solo-puerta', 'status' => 'active']);

/** Socia con su puerta HEREDADA activa (sin Personal todavía). */
$socia = static function (string $doc): User {
    $user = User::create(['name' => "Repro {$doc}", 'email' => "repro-{$doc}@ironbody.test", 'password' => 'secret-password', 'document' => $doc, 'status' => 'active']);
    Member::create(['user_id' => $user->id, 'full_name' => "Repro {$doc}", 'email' => $user->email, 'document_number' => $doc, 'phone' => '+57 300 000 0000', 'status' => Member::STATUS_ACTIVE]);
    EmployeeAccess::create(['user_id' => $user->id, 'position' => 'Asesor', 'source' => 'manual', 'active' => true, 'granted_by_name' => 'Repro']);

    return $user;
};

// Un único oyente (DB::listen no se puede quitar): lo arma cada caso.
$gancho = null;
DB::listen(function ($q) use (&$gancho): void {
    if ($gancho !== null) {
        $gancho($q);
    }
});

$antes = [
    // destroy() antes de la corrección: la rama con la primera lectura y
    // `update` sobre ese modelo.
    'DELETE' => function (User $user, Request $request): string {
        $empleo = EmployeeAccess::where('user_id', $user->id)->first();
        if (app(EmployeeRegistration::class)->isOffboarding($empleo)) {
            return '200 '.app(EmployeeRegistration::class)->offboardFromMember($user, $empleo, false, $request)['result'];
        }
        $empleo->update(['active' => false, 'revoked_at' => now(), 'revoked_by_name' => 'Recepción Repro']);

        return '200 revoked';
    },
    // store() antes de la corrección, rama heredada: `updateOrCreate` con lo
    // del formulario (la vinculada iba aparte, decidida con la misma lectura).
    'PUT' => function (User $user, Request $request): string {
        $existia = EmployeeAccess::where('user_id', $user->id)->first();
        if ($existia->identity_id !== null) {
            return 'rama vinculada';
        }
        EmployeeAccess::updateOrCreate(['user_id' => $user->id], [
            'position' => $request->input('position'), 'active' => true, 'starts_on' => null, 'ends_on' => null,
            'access_days' => null, 'access_windows' => null, 'note' => $request->input('note'),
            'granted_by' => $existia->granted_by, 'granted_by_name' => $existia->granted_by_name,
            'revoked_at' => null, 'revoked_by_name' => null,
        ]);

        return '200';
    },
];
$hoy = [
    'DELETE' => function (User $user, Request $request): string {
        $r = app(EmployeeAccessController::class)->destroy($request, $user);

        return $r->getStatusCode().' '.($r->getData(true)['result'] ?? '');
    },
    'PUT' => fn (User $user, Request $request): string => (string) app(EmployeeAccessController::class)->store($request, $user)->getStatusCode(),
];

$filas = [];
$doc = 1075009100;
foreach (['antes de la corrección' => $antes, 'código actual' => $hoy] as $variante => $operaciones) {
    foreach ($operaciones as $verbo => $operacion) {
        $user = $socia((string) ++$doc);
        $request = $peticion($puerta, $verbo, "/api/users/{$user->id}/employee-access", $verbo === 'PUT' ? ['position' => 'Gerente', 'note' => 'Turno de tarde'] : []);

        $hijo = null;
        $tubos = [];
        $espera = null;
        $gancho = function ($q) use (&$hijo, &$tubos, &$espera, &$gancho, $raiz, $user): void {
            if ($hijo === null && preg_match('/^select \* from "employee_accesses" where "user_id" = \? limit 1$/i', $q->sql) === 1) {
                // Primera lectura del PUT/DELETE: ahora entra el registro.
                $hijo = proc_open([PHP_BINARY, __FILE__, 'registro', (string) $user->id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos, $raiz);
                $linea = trim((string) fgets($tubos[1]));
                if ($linea !== 'BLOQUEÉ') {
                    fwrite(STDERR, "El registro no arrancó: {$linea}\n".stream_get_contents($tubos[2])."\n");
                    exit(1);
                }
            } elseif ($hijo !== null && $espera === null && preg_match('/^select \* from "employee_accesses" where "employee_accesses"\."id" = \? limit 1 for update$/i', $q->sql) === 1) {
                $espera = $q->time; // la lectura bloqueada, con su espera dentro
                $gancho = null;
            }
        };

        try {
            $respuesta = $operacion($user, $request);
        } catch (WorkforceException $e) {
            $respuesta = $e->status.' '.$e->code_.(isset($e->extra['required_permission']) ? ' ('.$e->extra['required_permission'].')' : '');
        }
        $gancho = null;
        $registro = $hijo === null ? 'no arrancó' : trim((string) stream_get_contents($tubos[1])).trim((string) stream_get_contents($tubos[2]));
        if ($hijo !== null) {
            proc_close($hijo);
        }
        $fila = EmployeeAccess::query()->where('user_id', $user->id)->firstOrFail();
        $filas[] = [
            'variante' => $variante, 'verbo' => $verbo, 'respuesta' => $respuesta, 'registro' => $registro,
            'activa' => $fila->active ? 'sí' : 'no', 'cargo' => (string) $fila->position,
            'vinculada' => $fila->identity_id !== null ? 'sí' : 'no',
            'espera' => $espera === null ? '—' : sprintf('%.0f ms', $espera),
        ];
    }
}

$ancho = static fn (string $s, int $n): string => $s.str_repeat(' ', max(0, $n - mb_strlen($s)));
printf("PUT/DELETE ⇄ registro (Miembros) — %s · base %s · puerto %s\n", strtok((string) DB::selectOne('select version() as v')->v, ','), $base, (string) DB::selectOne('select inet_server_port() as p')->p);
foreach ($filas as $f) {
    printf("%s | %-6s | respuesta: %-32s | registro: %-10s | puerta activa: %-2s | cargo: %-9s | vinculada: %-2s | la lectura bloqueada esperó: %s\n",
        $ancho($f['variante'], 22), $f['verbo'], $f['respuesta'], $f['registro'], $f['activa'], $f['cargo'], $f['vinculada'], $f['espera']);
}

$por = [];
foreach ($filas as $f) {
    $por[$f['variante']][$f['verbo']] = $f;
}
$a = $por['antes de la corrección'];
$h = $por['código actual'];
$antesRoto = $a['DELETE']['activa'] === 'no' && $a['DELETE']['vinculada'] === 'sí' && $a['PUT']['cargo'] === 'Gerente';
$hoyBien = str_starts_with($h['DELETE']['respuesta'], '403 forbidden (workforce.manage)') && $h['DELETE']['activa'] === 'sí'
    && $h['PUT']['respuesta'] === '200' && $h['PUT']['cargo'] === 'Recepción'
    && $h['DELETE']['espera'] !== '—' && $h['PUT']['espera'] !== '—'
    && $h['DELETE']['registro'] === 'OK created' && $h['PUT']['registro'] === 'OK created';
if ($antesRoto && $hoyBien) {
    echo "RESULTADO: OK — antes, el DELETE apagaba la puerta de un empleado activo y el PUT le ponía el cargo a mano; con el código actual, no.\n";
    exit(0);
}
echo "RESULTADO: FALLA — no es lo esperado (ver tabla).\n";
exit(1);
