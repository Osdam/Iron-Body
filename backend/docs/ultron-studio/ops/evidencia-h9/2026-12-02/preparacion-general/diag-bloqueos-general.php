<?php

/*
 * SONDA DE SOLO LECTURA (02-12-2026, lead). Bloqueos que quedan antes del General y estado de la seguridad
 * administrativa, para el plan del propietario (G-1 hoy con un contacto controlado; mañana promover, abstención en la #991
 * en Canarios y, con G-1 aceptado, la lista previa 11/11 y la petición del General a dos personas).
 *
 * 1. La lista previa (GeneralReadiness::evaluate), con la misma guarda de la caché que diag-readiness.php.
 * 2. Ajustes que hacen válidas las pruebas de G-1: capacidad, asignación automática, cortesía humana, presupuesto.
 * 3. Titulares de las llaves a cuatro ojos (réplica de RolePermissionPolicy::effectiveFor SIN su caché: Cache::remember
 *    escribiría): para `ultron.mode_general`, id, nombre y rol (la petición y la aprobación son de dos personas); para
 *    el resto, recuento e ids.
 * 4. El rol «Administrativo»: sus llaves `ultron.*` efectivas (de dónde vienen: defecto del código o fila de
 *    role_permissions) y sus cuentas activas.
 * 5. Las dos cuentas que enseña el bloque «Credenciales de prueba» del login: si existen, su rol, su estado y su último
 *    acceso. SIN comprobar contraseñas.
 * 6. El atajo de acceso de entrenadores sin segundo factor (`trainer.otp_dev_bypass`): solo el booleano.
 * Transacción READ ONLY explícita y comprobada; cada sección en su punto de guardado; sin secretos ni teléfonos.
 * Uso: ssh -o BatchMode=yes ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php" < diag-bloqueos-general.php
 */

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Admin;
use App\Models\MarketingAgentSetting;
use App\Models\RolePermission;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\Ultron\Operations\GeneralReadiness;
use App\Support\Access\CrmPermission;
use Illuminate\Support\Facades\DB;

$out = static function (string $linea): void {
    fwrite(STDOUT, $linea.PHP_EOL);
};
$j = static fn ($v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$seccion = static function (string $nombre, Closure $fn) use ($out): void {
    DB::beginTransaction();
    try {
        $fn();
        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();
        $out('SECCION_FALLIDA '.$nombre.' '.get_class($e));
    }
};

$porDefecto = DB::getDefaultConnection();
$conexionCache = config('cache.stores.database.connection') ?: $porDefecto;
if (config('cache.default') === 'database' && $conexionCache !== $porDefecto) {
    $out('ABORTO: la cache de base de datos usa otra conexion; evaluate() podria borrar entradas caducadas fuera de la transaccion.');
    exit(3);
}

DB::statement('SET default_transaction_read_only = on');
DB::beginTransaction();
DB::statement('SET TRANSACTION READ ONLY');
try {
    $ro = DB::selectOne('show transaction_read_only');
    if ((string) ($ro->transaction_read_only ?? '?') !== 'on') {
        $out('ABORTO: la transaccion no es de solo lectura.');
        DB::rollBack();
        exit(2);
    }
    $out('ahora_utc='.now()->utc()->toIso8601String());

    // 1) La lista previa.
    $seccion('readiness', function () use ($out) {
        $r = app(GeneralReadiness::class)->evaluate();
        $verdes = 0;
        foreach ($r['items'] as $i) {
            $verdes += $i['status'] === 'ok' ? 1 : 0;
            $out(sprintf('ITEM %-34s %-8s | %s | %s', $i['key'], $i['status'], $i['label'], mb_substr((string) $i['detail'], 0, 160)));
        }
        $out('LISTA_PREVIA '.$verdes.'/'.count($r['items']).' READY='.($r['ready'] ? 'true' : 'false'));
    });

    // 2) Ajustes.
    $seccion('ajustes', function () use ($out, $j) {
        $a = MarketingAgentSetting::query()->find(MarketingAgentSwitch::ROW_ID);
        $out('AJUSTES '.$j($a ? [
            'scope' => $a->scope, 'canary_capacity' => $a->canary_capacity, 'canary_auto_assign' => $a->canary_auto_assign,
            'human_cooldown_minutes' => $a->human_cooldown_minutes, 'general_budget_turns_per_hour' => $a->general_budget_turns_per_hour,
            'general_budget_turns_per_day' => $a->general_budget_turns_per_day, 'general_activated_at' => $a->general_activated_at,
        ] : null));
    });

    // 3) y 4) Llaves efectivas por rol, sin la caché.
    $overrides = [];
    foreach (RolePermission::query()->get(['role', 'permission', 'granted']) as $row) {
        $overrides[$row->role][CrmPermission::canonical($row->permission)] = (bool) $row->granted;
    }
    $efectivos = function (string $rol) use ($overrides): array {
        $e = [];
        foreach (CrmPermission::defaultsFor($rol) as $p) {
            $e[CrmPermission::canonical($p)] = 'defecto';
        }
        foreach ($overrides[$rol] ?? [] as $p => $g) {
            if ($g) {
                $e[$p] = 'fila';
            } else {
                unset($e[$p]);
            }
        }

        return $e;
    };
    $seccion('cuatro_ojos', function () use ($out, $efectivos) {
        $activas = Admin::query()->where('status', 'active')->orderBy('id')->get(['id', 'name', 'role']);
        foreach (['ultron.mode_general', 'ultron.brake_release', 'ultron.publish', 'ultron.rollback', 'ultron.approve'] as $k) {
            $titulares = $activas->filter(fn ($a) => isset($efectivos((string) $a->role)[CrmPermission::canonical($k)]));
            if ($k === 'ultron.mode_general') {
                $out('LLAVE '.$k.' ('.$titulares->count().'): '.$titulares->map(fn ($a) => '#'.$a->id.' '.$a->name.' ['.$a->role.']')->implode(' · '));
            } else {
                $out('LLAVE '.$k.' ('.$titulares->count().'): '.$titulares->map(fn ($a) => '#'.$a->id.' ['.$a->role.']')->implode(' · '));
            }
        }
    });
    $seccion('rol_administrativo', function () use ($out, $j, $efectivos) {
        $ultron = array_filter($efectivos('Administrativo'), fn ($o, $p) => str_starts_with($p, 'ultron.') || str_starts_with($p, 'commercial_automation.'), ARRAY_FILTER_USE_BOTH);
        ksort($ultron);
        $out('ROL Administrativo · llaves ultron./commercial_automation. efectivas (origen): '.$j($ultron));
        $cuentas = Admin::query()->where('status', 'active')->where('role', 'Administrativo')->orderBy('id')->pluck('id')->all();
        $out('ROL Administrativo · cuentas activas: '.count($cuentas).' '.$j($cuentas));
    });

    // 5) Las cuentas del bloque «Credenciales de prueba» (sin contraseñas).
    $seccion('cuentas_demo', function () use ($out) {
        foreach (['‹correo de la cuenta demo Super Admin›', '‹correo de la cuenta demo Admin›'] as $correo) { // copia versionada: correos tapados (03-12-2026); la original está en _checkpoints
            $a = Admin::query()->whereRaw('lower(email) = ?', [$correo])->first(['id', 'role', 'status', 'last_login_at', 'created_at']);
            $out('CUENTA_DEMO '.(str_starts_with($correo, 'superadmin') ? 'Super Admin' : 'Admin').': '.($a === null ? 'NO EXISTE'
                : 'EXISTE #'.$a->id.' rol '.$a->role.' estado '.$a->status.' último acceso '.($a->last_login_at?->toIso8601String() ?? 'nunca').' creada '.$a->created_at?->toDateString()));
        }
    });

    // 6) Acceso de entrenadores sin segundo factor.
    $out('TRAINER_OTP_DEV_BYPASS='.(config('trainer.otp_dev_bypass') ? 'true' : 'false'));
} catch (Throwable $e) {
    $out('EXCEPCION '.get_class($e));
} finally {
    DB::rollBack();
    $out('FIN rollBack hecho');
}
