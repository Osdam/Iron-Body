<?php

// SOLO LECTURA (03-12-2026, tras el aviso del propietario). Los dos pendientes antes de pedir el General:
//  [1] el cambio de contraseña de #26 desde las 15:00 UTC (auditoría Usuarios/usuario): quién lo hizo (id), modo, sesiones
//      cerradas; y la línea de tiempo de sesiones de #26 y #27 desde las 14:00 UTC (inicio, cierre y motivo; navegador y red
//      solo como «igual o distinto» a la sesión con la que se hizo el cambio, sin mostrarlos);
//  [2] users.manage, roles.manage y security.manage del rol Administrativo (fila y auditoría Roles/permiso desde las 15:00);
//  [3] permisos efectivos de #26 y #27 para el General; cuentas activas con rol Administrativo; titulares de mode_general;
//  [4] modo operativo y aprobaciones pendientes.
// Transacción READ ONLY explícita; SAVEPOINT por bloque. Sin nombres, correos, IPs, agentes ni tokens.
// Uso: ssh ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < sonda-pendientes-26.php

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
$desde = '2026-12-03 15:00:00';
echo '[0] '.gmdate('Y-m-d H:i:s')." UTC\n";

$bloque('1', function () use ($desde): void {
    $ev = AuditLog::query()->where('module', 'Usuarios')->where('entity', 'usuario')->where('entity_id', '26')->where('created_at', '>=', $desde)->orderBy('id')
        ->get(['id', 'action', 'actor_id', 'actor_role', 'metadata', 'created_at']);
    $claves = $ev->filter(fn ($x) => (($x->metadata['event'] ?? null) === 'admin_user.password.updated'));
    echo '[1] cambios de contraseña de #26 desde las 15:00 UTC: '.$claves->count()."\n";
    foreach ($claves as $x) {
        echo '    '.$x->created_at?->format('H:i:s').' UTC · lo hizo #'.$x->actor_id.' ('.$x->actor_role.') · modo '.($x->metadata['mode'] ?? '-')
            .' · sesiones cerradas '.json_encode($x->metadata['sessions_revoked'] ?? null)."\n";
    }
    echo '    otros registros de Usuarios sobre #26 desde las 15:00: '.json_encode($ev->reject(fn ($x) => (($x->metadata['event'] ?? null) === 'admin_user.password.updated'))
        ->map(fn ($x) => $x->created_at?->format('H:i:s').' '.$x->action.' por #'.$x->actor_id.' '.($x->metadata['event'] ?? ''))->values()->all())."\n";
    $huella = static fn ($s) => [md5((string) $s->user_agent), implode('.', array_slice(explode('.', (string) $s->ip_address), 0, 3))];
    $sesiones = DB::table('admin_sessions')->whereIn('admin_id', [26, 27])->where(fn ($q) => $q->where('created_at', '>=', '2026-12-03 14:00:00')->orWhere('revoked_at', '>=', '2026-12-03 14:00:00'))
        ->orderBy('created_at')->get(['admin_id', 'user_agent', 'ip_address', 'created_at', 'last_seen_at', 'revoked_at', 'revoked_reason', 'expires_at']);
    $refCambio = null;
    if (($c = $claves->last()) !== null) {
        $refCambio = $sesiones->filter(fn ($s) => (int) $s->admin_id === 26 && $s->created_at <= $c->created_at->format('Y-m-d H:i:s')
            && ($s->revoked_at === null || $s->revoked_at >= $c->created_at->format('Y-m-d H:i:s')))->sortByDesc('created_at')->first();
    }
    echo '    sesiones de #26 y #27 desde las 14:00 UTC (navegador/red comparados con la sesión de #26 desde la que se cambió la contraseña):'."\n";
    foreach ($sesiones as $s) {
        [$nav, $red] = $huella($s);
        $igual = $refCambio === null ? '-' : (($nav === md5((string) $refCambio->user_agent) ? 'mismo navegador' : 'otro navegador').' · '
            .($red === implode('.', array_slice(explode('.', (string) $refCambio->ip_address), 0, 3)) ? 'misma red' : 'otra red'));
        echo '      #'.$s->admin_id.' · inicio '.substr((string) $s->created_at, 11, 8).' · último uso '.substr((string) $s->last_seen_at, 11, 8)
            .' · cierre '.($s->revoked_at ? substr((string) $s->revoked_at, 11, 8).' ('.$s->revoked_reason.')' : 'VIVA')
            .' · '.$igual.($refCambio !== null && $s->created_at === $refCambio->created_at && (int) $s->admin_id === 26 ? ' ← la del cambio' : '')."\n";
    }
});

$bloque('2', function () use ($desde): void {
    $f = DB::table('role_permissions')->where('role', Admin::ROLE_ADMINISTRATIVO)->whereIn('permission', ['users.manage', 'roles.manage', 'security.manage'])
        ->get(['permission', 'granted', 'updated_by', 'updated_at'])->keyBy('permission');
    foreach (['users.manage', 'roles.manage', 'security.manage'] as $k) {
        $x = $f->get($k);
        echo '[2] '.str_pad($k, 16).' '.($x === null ? 'sin fila (retirada)' : (($x->granted ? 'CONCEDIDA' : 'quitada').' · por #'.$x->updated_by.' · '.substr((string) $x->updated_at, 0, 19)))."\n";
    }
    $aud = AuditLog::query()->where('module', 'Roles')->where('entity', 'permiso')->where('created_at', '>=', $desde)->orderBy('id')->get(['actor_id', 'metadata', 'created_at']);
    echo '    auditoría Roles/permiso desde las 15:00 UTC: '.$aud->count()."\n";
    foreach ($aud as $x) {
        $m = is_array($x->metadata) ? $x->metadata : [];
        echo '      '.$x->created_at?->format('H:i:s').' · por #'.$x->actor_id.' · '.($m['role'] ?? '-').' · '.($m['permission'] ?? '-').' → '.json_encode($m['granted'] ?? null)."\n";
    }
});

$bloque('3', function (): void {
    $necesarias = ['ultron.operations_view', 'ultron.mode_general', 'ultron.view', 'ultron.publish', 'ultron.rollback', 'ultron.brake_release'];
    $prohibidas = ['users.manage', 'roles.manage', 'security.manage', 'ultron.brake_engage'];
    foreach ([26, 27] as $id) {
        $a = Admin::query()->findOrFail($id);
        $tiene = fn (array $ks) => array_values(array_filter($ks, fn ($k) => CrmPermission::allows($a, $k)));
        echo '[3] #'.$id.' · '.$a->role.' · '.$a->status.' · de las necesarias tiene '.json_encode($tiene($necesarias)).' · de las prohibidas para #26 tiene '.json_encode($tiene($prohibidas))."\n";
    }
    $activas = Admin::query()->where('status', 'active')->orderBy('id')->get();
    echo '    cuentas activas con rol Administrativo: '.json_encode($activas->where('role', Admin::ROLE_ADMINISTRATIVO)->pluck('id')->map(fn ($i) => '#'.$i)->values()->all())."\n";
    foreach (['ultron.mode_general', 'users.manage'] as $k) {
        echo '    titulares activos de '.str_pad($k, 20).' '.json_encode($activas->filter(fn ($a) => CrmPermission::allows($a, $k))->map(fn ($a) => '#'.$a->id.' ('.$a->role.')')->values()->all(), JSON_UNESCAPED_UNICODE)."\n";
    }
});

$bloque('4', function (): void {
    $s = MarketingAgentSetting::query()->firstOrFail();
    $pend = UltronOperationApproval::query()->where('status', UltronOperationApproval::STATUS_PENDING)->count();
    echo '[4] modo: scope '.$s->scope.' · general_activated_at '.json_encode($s->general_activated_at?->toIso8601String()).' · pausado '.json_encode((bool) $s->paused).' · aprobaciones pendientes '.$pend."\n";
});

DB::rollBack();
echo "FIN (solo lectura)\n";
