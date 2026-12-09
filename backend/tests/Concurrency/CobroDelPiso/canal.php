<?php

/**
 * Apoyo de canal.sh: el canal de dinero en tiempo real con el cobro del piso
 * (T4; ver README.md, «Canal de dinero en tiempo real»).
 *
 *   php canal.php preparar <ruta_backend> <salida.json>
 *       Sobre la base ya migrada: la caja del gimnasio abierta, un acuerdo de
 *       50.000 pagado por el entrenador (por los endpoints reales) y cuatro
 *       sesiones de administrador, con roles hechos como
 *       TestCase::adminWithPermissions:
 *         · super       solo para preparar (y para CANAL_VISOR=super);
 *         · ver_cobrar  SOLO commissions.view + commissions.charge;
 *         · solo_ver    SOLO commissions.view;
 *         · sin_dinero  SOLO members.view: ninguno de los 6 permisos del canal.
 *       Antes de escribir la salida comprueba que cada rol concede lo que dice
 *       y nada más de lo que mira el canal.
 *
 *   php canal.php firma <ruta_backend>
 *       Imprime EarningsController::financialSignature(): la firma que el canal
 *       toma como línea base al conectar y que NO envía.
 */

use App\Enums\CashShiftType;
use App\Http\Controllers\Api\Admin\EarningsController;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Member;
use App\Models\RolePermission;
use App\Models\Trainer;
use App\Models\User;
use App\Services\Admin\AdminSessionService;
use App\Services\Caja\CashShiftService;
use App\Support\Access\CrmPermission;
use App\Support\Access\RolePermissionPolicy;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

[$_, $accion, $appPath, $out] = $argv + [null, null, null, null];
if (! in_array($accion, ['preparar', 'firma'], true) || $appPath === null || ($accion === 'preparar' && $out === null)) {
    fwrite(STDERR, "uso: canal.php preparar <backend> <salida.json> | canal.php firma <backend>\n");
    exit(2);
}

$no = function (string $porque): never {
    fwrite(STDERR, "canal: {$porque}\n");
    exit(2);
};

require $appPath.'/vendor/autoload.php';
$app = require $appPath.'/bootstrap/app.php';
try {
    $app->make(ConsoleKernel::class)->bootstrap();
} catch (Throwable $e) {
    $no('la app no arranca: '.$e::class.': '.$e->getMessage());
}

$base = (string) DB::connection()->getDatabaseName();
if (DB::connection()->getDriverName() !== 'pgsql' || ! (str_starts_with($base, 'ultron_studio_') || str_starts_with($base, 'subs_bea_'))) {
    $no('solo contra una base PG desechable ultron_studio_* o subs_bea_*');
}

if ($accion === 'firma') {
    echo EarningsController::financialSignature()."\n";
    exit(0);
}

/** Los permisos que abren GET api/admin/earnings/stream (AuthorizationMap, con P3). */
$delCanal = ['earnings.view', 'receivables.view', 'payments.view', 'cash.gym.view', 'cash.products.view', 'commissions.view'];

$sesion = fn (Admin $a): string => app(AdminSessionService::class)->issueSession($a)['token'];

/** Un rol con EXACTAMENTE estos permisos y un admin activo con ese rol. */
$conPermisos = function (string $rol, array $permisos): Admin {
    AdminRole::firstOrCreate(['name' => $rol], ['is_system' => false]);
    foreach ($permisos as $p) {
        RolePermission::updateOrCreate(['role' => $rol, 'permission' => $p], ['granted' => true]);
    }
    app(RolePermissionPolicy::class)->flush();

    return Admin::create([
        'name' => $rol, 'email' => 'canal-'.uniqid().'@ironbody.test',
        'password' => 'secret-password', 'role' => $rol, 'status' => 'active',
    ]);
};

$super = Admin::create([
    'name' => 'Canal Mostrador', 'email' => 'canal-super-'.uniqid().'@ironbody.test',
    'password' => 'secret-password', 'role' => Admin::ROLE_SUPER_ADMIN, 'status' => 'active',
]);
$verCobrar = $conPermisos('QA canal: ver y cobrar comisiones', ['commissions.view', 'commissions.charge']);
$soloVer = $conPermisos('QA canal: solo ver comisiones', ['commissions.view']);
$sinDinero = $conPermisos('QA canal: sin pantallas de dinero', ['members.view']);

// Que cada rol sea lo que dice, mirado con la misma política que usa la API.
$esperado = [
    'ver_cobrar' => [$verCobrar, ['commissions.view', 'commissions.charge']],
    'solo_ver' => [$soloVer, ['commissions.view']],
    'sin_dinero' => [$sinDinero, []],
];
foreach ($esperado as $quien => [$admin, $concedidos]) {
    foreach (array_unique([...$delCanal, 'commissions.charge']) as $permiso) {
        if (CrmPermission::allows($admin, $permiso) !== in_array($permiso, $concedidos, true)) {
            $no("el rol de {$quien} ".(in_array($permiso, $concedidos, true) ? 'no concede' : 'concede')." {$permiso}");
        }
    }
}

$token = $sesion($super);
/** Una petición por el kernel HTTP real, con la sesión del mostrador. */
$http = function (string $method, string $uri, array $body) use ($app, $token, $no): array {
    $res = $app->make(HttpKernel::class)->handle(Request::create($uri, $method, [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1',
    ], json_encode($body)));
    if ($res->getStatusCode() >= 300) {
        $no("{$method} {$uri} → {$res->getStatusCode()} ".substr((string) $res->getContent(), 0, 300));
    }

    return json_decode((string) $res->getContent(), true);
};

$turno = app(CashShiftService::class)->open($super, CashShiftType::GYM);
$entrenador = Trainer::create(['full_name' => 'Entrenador Canal', 'document' => (string) random_int(10000000, 99999999),
    'email' => 'entrenador-canal-'.uniqid().'@ironbody.test', 'status' => 'active']);
$user = User::create(['name' => 'Clienta Canal', 'email' => 'clienta-canal-'.uniqid().'@ironbody.test',
    'password' => 'secret', 'status' => 'active']);
$cliente = Member::create(['user_id' => $user->id, 'full_name' => 'Clienta Canal',
    'document_number' => (string) random_int(10000000, 99999999), 'status' => Member::STATUS_ACTIVE]);
$acuerdo = (int) $http('POST', '/api/admin/commissions/agreements', [
    'trainer_id' => $entrenador->id, 'member_id' => $cliente->id, 'amount' => 50000, 'payer' => 'trainer',
])['id'];

file_put_contents($out, json_encode([
    'tokens' => [
        'super' => $token,
        'ver_cobrar' => $sesion($verCobrar),
        'solo_ver' => $sesion($soloVer),
        'sin_dinero' => $sesion($sinDinero),
    ],
    'agreement_id' => $acuerdo,
    'shift_id' => (int) $turno->id,
    'period' => now()->format('Y-m'),
    'amount' => 50000,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "ok\n";
