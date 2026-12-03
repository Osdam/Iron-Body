<?php

// SOLO LECTURA (03-12-2026). ¿Está todo listo para que #27 pida el General y #26 lo apruebe en persona?
//  [1] filas de role_permissions del rol Administrativo para las llaves en juego: concedida/quitada, quién (id) y cuándo;
//  [2] permisos EFECTIVOS de #26 y de #27 (CrmPermission::allows, el mismo cálculo que el servidor), estado y rol;
//  [3] cuentas activas con rol Administrativo y titulares activos de ultron.mode_general (ids y roles);
//  [4] el cambio de contraseña de #26 en la auditoría de Usuarios (quién lo hizo, modo, sesiones cerradas; sin nombres)
//      y las sesiones de #26 y #27 (vivas, cerradas hoy y por qué);
//  [5] el estado operativo: modo, General activado o no, aprobaciones pendientes.
// Transacción READ ONLY explícita; SAVEPOINT por bloque. Sin nombres, correos, IPs ni tokens.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-permisos-general.php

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
$hoy = '2026-12-03 00:00:00';
$deben = ['ultron.operations_view', 'ultron.mode_general', 'ultron.view', 'ultron.publish', 'ultron.rollback', 'ultron.brake_release'];
$noDeben = ['users.manage', 'roles.manage', 'security.manage', 'ultron.brake_engage',
    'ultron.approve', 'ultron.campaigns_manage', 'ultron.canary_authorize', 'ultron.canary_manage', 'ultron.edit_draft', 'ultron.integrations_manage',
    'ultron.lab_manage', 'ultron.lab_run', 'ultron.manage_rules', 'ultron.meta_templates_submit', 'ultron.person_bindings_manage',
    'ultron.strategies_edit', 'ultron.strategies_publish', 'ultron.strategies_rollback', 'ultron.voice_lab_run', 'ultron.voice_manage', 'ultron.voice_publish'];
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";

$bloque('1', function () use ($deben, $noDeben): void {
    $filas = DB::table('role_permissions')->where('role', Admin::ROLE_ADMINISTRATIVO)->whereIn('permission', array_merge($deben, $noDeben))
        ->get(['permission', 'granted', 'updated_by', 'updated_at'])->keyBy('permission');
    echo "[1] role_permissions de Administrativo (sin fila = base del código, que no incluye ninguna de estas):\n";
    foreach (['DEBE TENER' => $deben, 'NO DEBE TENER' => $noDeben] as $titulo => $llaves) {
        echo "    $titulo\n";
        foreach ($llaves as $k) {
            $f = $filas->get($k);
            echo '      '.str_pad($k, 32).' '.($f === null ? 'sin fila' : (($f->granted ? 'CONCEDIDA' : 'quitada').' · por #'.$f->updated_by.' · '.substr((string) $f->updated_at, 0, 16)))."\n";
        }
    }
    $hoyCambios = DB::table('role_permissions')->where('role', Admin::ROLE_ADMINISTRATIVO)->where('updated_at', '>=', '2026-12-03 00:00:00')
        ->selectRaw('updated_by, granted, count(*) as n, min(updated_at) as primero, max(updated_at) as ultimo')->groupBy('updated_by', 'granted')->get();
    echo '    cambios de hoy en el rol: '.json_encode($hoyCambios->map(fn ($x) => ['por' => '#'.$x->updated_by, 'concedida' => (bool) $x->granted, 'n' => $x->n,
        'primero' => substr((string) $x->primero, 11, 8), 'ultimo' => substr((string) $x->ultimo, 11, 8)])->all())."\n";
});

$bloque('2', function () use ($deben, $noDeben): void {
    foreach ([26, 27] as $id) {
        $a = Admin::query()->findOrFail($id);
        $si = array_values(array_filter(array_merge($deben, $noDeben), fn ($k) => CrmPermission::allows($a, $k)));
        echo '[2] #'.$id.' · rol '.$a->role.' · estado '.$a->status.' · efectivas de las llaves en juego: '.implode(' ', $si)."\n";
        if ($id === 26) {
            echo '    faltan de las que DEBE tener: '.json_encode(array_values(array_diff($deben, $si))).' · sobran de las que NO debe tener: '.json_encode(array_values(array_intersect($noDeben, $si)))."\n";
        }
    }
});

$bloque('3', function (): void {
    $activas = Admin::query()->where('status', 'active')->orderBy('id')->get();
    echo '[3] cuentas activas con rol Administrativo: '.json_encode($activas->where('role', Admin::ROLE_ADMINISTRATIVO)->pluck('id')->map(fn ($i) => '#'.$i)->values()->all())."\n";
    foreach (['ultron.mode_general', 'ultron.operations_view', 'ultron.brake_release', 'users.manage'] as $k) {
        echo '    titulares activos de '.str_pad($k, 24).' '.json_encode($activas->filter(fn ($a) => CrmPermission::allows($a, $k))->map(fn ($a) => '#'.$a->id.' ('.$a->role.')')->values()->all(), JSON_UNESCAPED_UNICODE)."\n";
    }
});

$bloque('4', function () use ($hoy): void {
    $claves = AuditLog::query()->where('module', 'Usuarios')->where('entity', 'usuario')->whereIn('entity_id', ['26', '27'])->where('created_at', '>=', $hoy)
        ->orderBy('id')->get(['id', 'entity_id', 'actor_id', 'actor_role', 'metadata', 'created_at']);
    echo '[4] cambios de contraseña de #26/#27 hoy (auditoría de Usuarios): '.$claves->filter(fn ($x) => (($x->metadata['event'] ?? null) === 'admin_user.password.updated'))->count()."\n";
    foreach ($claves as $x) {
        $m = is_array($x->metadata) ? $x->metadata : [];
        if (($m['event'] ?? null) !== 'admin_user.password.updated') {
            continue;
        }
        echo '    cuenta #'.$x->entity_id.' · '.$x->created_at?->format('H:i:s').' UTC · la cambió #'.$x->actor_id.' ('.$x->actor_role.') · modo '.($m['mode'] ?? '-')
            .' · sesiones cerradas '.json_encode($m['sessions_revoked'] ?? null)."\n";
    }
    foreach ([26, 27] as $id) {
        $q = DB::table('admin_sessions')->where('admin_id', $id);
        $vivas = (clone $q)->whereNull('revoked_at')->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderBy('created_at')->get(['created_at', 'last_seen_at']);
        $cerradas = (clone $q)->where('revoked_at', '>=', $hoy)->selectRaw("coalesce(revoked_reason, '-') as r, count(*) as n")->groupBy('r')->pluck('n', 'r')->all();
        echo '    sesiones de #'.$id.': vivas '.$vivas->count().' (iniciadas '.json_encode($vivas->map(fn ($s) => substr((string) $s->created_at, 11, 5))->all())
            .') · cerradas hoy '.json_encode($cerradas)."\n";
    }
});

$bloque('5', function (): void {
    $s = MarketingAgentSetting::query()->firstOrFail();
    echo '[5] modo: scope '.$s->scope.' · general_activated_at '.json_encode($s->general_activated_at?->toIso8601String()).' · pausado '.json_encode((bool) $s->paused)."\n";
    $pend = UltronOperationApproval::query()->where('status', UltronOperationApproval::STATUS_PENDING)->get(['kind', 'requested_by_admin_id', 'created_at', 'expires_at']);
    echo '    aprobaciones pendientes: '.json_encode($pend->map(fn ($p) => ['tipo' => $p->kind, 'pidio' => '#'.$p->requested_by_admin_id, 'caduca' => $p->expires_at?->toIso8601String()])->all())."\n";
});

DB::rollBack();
echo "FIN (solo lectura)\n";
