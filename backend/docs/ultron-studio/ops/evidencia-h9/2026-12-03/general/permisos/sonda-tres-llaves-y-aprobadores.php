<?php

// SOLO LECTURA (03-12-2026). Tras el aviso del propietario («aparecen desactivados los controles de Administrar en
// Seguridad, Usuarios administrativos y Roles y permisos»):
//  [1] users.manage, roles.manage y security.manage del rol Administrativo: fila y auditoría Roles/permiso desde 15:09 UTC;
//  [2] permisos efectivos de #26 (necesarias para General presentes, prohibidas ausentes) y de #27 (la que pide);
//  [3] ¿pueden #31 y #39 aprobar en persona una petición de #27? Lo que exige OperationsState::decide: cuenta activa con
//      `ultron.mode_general` y distinta de quien pidió; para ver la petición en el CRM, `ultron.operations_view`.
//      Más su último acceso y sesiones vivas (solo fechas y recuentos);
//  [4] cuentas activas con rol Administrativo, titulares de mode_general, modo y aprobaciones pendientes.
// Transacción READ ONLY explícita; SAVEPOINT por bloque. Sin nombres, correos, IPs ni tokens.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-tres-llaves-y-aprobadores.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\MarketingAgentSetting;
use App\Models\UltronOperationApproval;
use App\Support\Access\CrmPermission;
use Illuminate\Support\Facades\DB;

DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
DB::statement("SET LOCAL statement_timeout = '30s'");
$bloque = static function (string $n, callable $f): void {
    DB::statement('SAVEPOINT b');
    try {
        $f();
        DB::statement('RELEASE SAVEPOINT b');
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT b');
        echo "[$n] no se pudo leer: ".class_basename($e).' · '.mb_substr($e->getMessage(), 0, 160)."\n";
    }
};
$tres = ['users.manage', 'roles.manage', 'security.manage'];
$general = ['ultron.operations_view', 'ultron.mode_general', 'ultron.view', 'ultron.publish', 'ultron.rollback', 'ultron.brake_release'];
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";

$bloque('1', function () use ($tres): void {
    $f = DB::table('role_permissions')->where('role', Admin::ROLE_ADMINISTRATIVO)->whereIn('permission', $tres)->get(['permission', 'granted', 'updated_by', 'updated_at'])->keyBy('permission');
    foreach ($tres as $k) {
        $x = $f->get($k);
        echo '[1] '.str_pad($k, 16).' '.($x === null ? 'sin fila → NO concedida (la base de Administrativo no la incluye)' : (($x->granted ? 'CONCEDIDA' : 'quitada').' · por #'.$x->updated_by.' · '.substr((string) $x->updated_at, 0, 19)))."\n";
    }
    $aud = AuditLog::query()->where('module', 'Roles')->where('entity', 'permiso')->where('created_at', '>=', '2026-12-03 15:09:00')->orderBy('id')->get(['actor_id', 'metadata', 'created_at']);
    echo '    auditoría Roles/permiso desde 15:09 UTC: '.$aud->count()."\n";
    foreach ($aud as $x) {
        $m = is_array($x->metadata) ? $x->metadata : [];
        echo '      '.$x->created_at?->format('H:i:s').' · por #'.$x->actor_id.' · '.($m['role'] ?? '-').' · '.($m['permission'] ?? '-').' → '.json_encode($m['granted'] ?? null)."\n";
    }
});

$bloque('2', function () use ($tres, $general): void {
    foreach ([26, 27] as $id) {
        $a = Admin::query()->findOrFail($id);
        $tiene = fn (array $ks) => array_values(array_filter($ks, fn ($k) => CrmPermission::allows($a, $k)));
        echo '[2] #'.$id.' · '.$a->role.' · '.$a->status.' · para General tiene '.json_encode($tiene($general)).' · de las tres tiene '.json_encode($tiene($tres))."\n";
    }
});

$bloque('3', function (): void {
    foreach ([31, 39] as $id) {
        $a = Admin::query()->find($id);
        if ($a === null) {
            echo "[3] #$id no existe\n";
            continue;
        }
        $mg = CrmPermission::allows($a, 'ultron.mode_general');
        $ov = CrmPermission::allows($a, 'ultron.operations_view');
        $vivas = DB::table('admin_sessions')->where('admin_id', $id)->whereNull('revoked_at')->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count();
        $ultimaSesion = DB::table('admin_sessions')->where('admin_id', $id)->max('created_at');
        echo '[3] #'.$id.' · rol '.$a->role.' · estado '.$a->status.' · ultron.mode_general '.json_encode($mg).' · ultron.operations_view '.json_encode($ov)
            .' · distinta de #27 '.json_encode($id !== 27).' → '.($a->isActive() && $mg && $ov ? 'PUEDE aprobar una petición de #27' : 'NO puede aprobar')
            ."\n    último acceso (last_login_at) ".($a->last_login_at?->format('Y-m-d H:i') ?? '-').' UTC · última sesión creada '.substr((string) $ultimaSesion, 0, 16).' UTC · sesiones vivas '.$vivas."\n";
    }
});

$bloque('4', function (): void {
    $activas = Admin::query()->where('status', 'active')->orderBy('id')->get();
    echo '[4] cuentas activas con rol Administrativo: '.json_encode($activas->where('role', Admin::ROLE_ADMINISTRATIVO)->pluck('id')->map(fn ($i) => '#'.$i)->values()->all())."\n";
    foreach (['ultron.mode_general', 'users.manage', 'roles.manage', 'security.manage'] as $k) {
        echo '    titulares activos de '.str_pad($k, 20).' '.json_encode($activas->filter(fn ($a) => CrmPermission::allows($a, $k))->map(fn ($a) => '#'.$a->id.' ('.$a->role.')')->values()->all(), JSON_UNESCAPED_UNICODE)."\n";
    }
    $s = MarketingAgentSetting::query()->firstOrFail();
    $pend = UltronOperationApproval::query()->where('status', UltronOperationApproval::STATUS_PENDING)->get(['kind', 'requested_by_admin_id', 'expires_at']);
    echo '    modo: scope '.$s->scope.' · general_activated_at '.json_encode($s->general_activated_at?->toIso8601String()).' · aprobaciones pendientes '.json_encode($pend->map(fn ($p) => $p->kind.' por #'.$p->requested_by_admin_id)->all())."\n";
});

DB::rollBack();
echo "FIN (solo lectura)\n";
