<?php

// SOLO LECTURA (03-12-2026). Dos dudas de la verificación de permisos:
//  [1] ¿Cambió #26 su contraseña? Las vías que existen: Usuarios → «Restablecer contraseña» (auditoría Usuarios/usuario,
//      evento admin_user.password.updated, cierra las otras sesiones) y la orden de servidor `admin:password` (revoca las
//      sesiones con motivo `password_rotated`). Se miran las DOS, sin filtro de fecha la primera, y `admins.updated_at`.
//  [2] Qué llaves del rol Administrativo se tocaron HOY: filas de role_permissions actualizadas hoy (llave y si quedó
//      concedida) y la auditoría Roles/permiso de hoy (quién, cuándo y el cambio, sin nombres).
// Transacción READ ONLY explícita; SAVEPOINT por bloque. Sin nombres, correos, IPs ni tokens.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-clave-y-cambios-del-rol.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Admin;
use App\Models\AuditLog;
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
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";

$bloque('1', function (): void {
    foreach ([26, 27] as $id) {
        $ultimos = AuditLog::query()->where('module', 'Usuarios')->where('entity', 'usuario')->where('entity_id', (string) $id)
            ->orderByDesc('id')->limit(40)->get(['id', 'action', 'actor_id', 'actor_role', 'metadata', 'created_at'])
            ->filter(fn ($x) => (($x->metadata['event'] ?? null) === 'admin_user.password.updated'))->take(3);
        echo '[1] #'.$id.' · últimos cambios de contraseña por Usuarios (cualquier fecha): '.($ultimos->isEmpty() ? 'ninguno en sus 40 últimos registros' : '')."\n";
        foreach ($ultimos as $x) {
            echo '    '.$x->created_at?->format('Y-m-d H:i:s').' UTC · la cambió #'.$x->actor_id.' ('.$x->actor_role.') · modo '.($x->metadata['mode'] ?? '-')
                .' · sesiones cerradas '.json_encode($x->metadata['sessions_revoked'] ?? null)."\n";
        }
        $rot = DB::table('admin_sessions')->where('admin_id', $id)->where('revoked_reason', 'password_rotated')->selectRaw('max(revoked_at) as ultima, count(*) as n')->first();
        $a = Admin::query()->findOrFail($id);
        echo '    orden admin:password (sesiones revocadas con password_rotated): '.$rot->n.' · última '.($rot->ultima ? substr((string) $rot->ultima, 0, 19) : '-')
            .' · admins.updated_at '.$a->updated_at?->format('Y-m-d H:i:s')."\n";
        $hoy = AuditLog::query()->where('entity_id', (string) $id)->where('module', 'Usuarios')->where('created_at', '>=', '2026-12-03 00:00:00')->orderBy('id')
            ->get(['action', 'actor_id', 'metadata', 'created_at']);
        echo '    auditoría de Usuarios sobre #'.$id.' hoy: '.json_encode($hoy->map(fn ($x) => $x->created_at?->format('H:i:s').' '.$x->action.' por #'.$x->actor_id.' '.($x->metadata['event'] ?? ''))->all())."\n";
    }
});

$bloque('2', function (): void {
    $filas = DB::table('role_permissions')->where('role', Admin::ROLE_ADMINISTRATIVO)->where('updated_at', '>=', '2026-12-03 00:00:00')->orderBy('updated_at')
        ->get(['permission', 'granted', 'updated_by', 'updated_at']);
    echo '[2] filas del rol Administrativo actualizadas hoy: '.$filas->count()."\n";
    foreach ($filas as $f) {
        echo '    '.substr((string) $f->updated_at, 11, 8).' · '.str_pad($f->permission, 34).' '.($f->granted ? 'concedida' : 'QUITADA').' · por #'.$f->updated_by."\n";
    }
    $aud = AuditLog::query()->where('module', 'Roles')->where('entity', 'permiso')->where('created_at', '>=', '2026-12-03 00:00:00')->orderBy('id')
        ->get(['actor_id', 'changes', 'metadata', 'created_at']);
    echo '    auditoría Roles/permiso de hoy: '.$aud->count()." cambios\n";
    foreach ($aud as $x) {
        $c = json_encode($x->changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $m = json_encode($x->metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        echo '    '.$x->created_at?->format('H:i:s').' · por #'.$x->actor_id.' · '.mb_substr($c, 0, 150).' · '.mb_substr($m, 0, 120)."\n";
    }
});

DB::rollBack();
echo "FIN (solo lectura)\n";
