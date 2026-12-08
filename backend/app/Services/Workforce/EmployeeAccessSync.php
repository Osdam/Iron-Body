<?php

namespace App\Services\Workforce;

use App\Models\EmployeeAccess;
use App\Models\Identity;
use App\Models\StaffProfile;
use App\Models\Trainer;
use App\Models\User;
use App\Observers\WorkforceAccessObserver;
use App\Services\Audit\AuditTrail;
use App\Services\Commissions\TrainerCommissionAccess;
use App\Support\Access\AdminActor;
use App\Support\Workforce\Positions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * La puerta VINCULADA sigue al perfil laboral (contrato §7.6, I3 e I5).
 *
 * Un acceso de empleado con `identity_id` es «el acceso laboral de esta
 * persona»: si deja de trabajar aquí se apaga, si vuelve se enciende, y su
 * cargo dice lo que dice Personal. Lo llama {@see WorkforceAccessObserver}
 * —venga el cambio de la pantalla que venga: Personal, la ficha del
 * entrenador, activar/desactivar, borrar— y el registro unificado.
 *
 * SOLO toca filas `manual` con `identity_id` = la identidad del perfil. Las
 * heredadas (sin vínculo) se comportan como siempre y las de comisiones las
 * gobierna {@see TrainerCommissionAccess}: ninguna de las dos pasa por aquí.
 *
 * NO ESCRIBE AL CREAR un perfil (el reclasificador de pagos crea entrenadores
 * bajo una lista blanca de escrituras) y no comparte nada con la retención
 * biométrica, que sigue en {@see BiometricRetention}.
 */
final class EmployeeAccessSync
{
    public const SOURCE_MANUAL = 'manual';

    /** Separador de las etiquetas del catálogo en `position` (I5). */
    public const SEPARATOR = ' · ';

    /** El largo de `employee_accesses.position`. */
    public const POSITION_MAX = 60;

    /** Firma de una revocación sin persona detrás (consola, token compartido). */
    public const REVOKED_BY_DEFAULT = 'Baja laboral';

    /**
     * Mientras el registro unificado escribe el perfil y la puerta juntos,
     * el observer no repite su trabajo ni su traza. Contador y no booleano:
     * se puede anidar. Por eso este servicio es uno por petición.
     */
    private int $muted = 0;

    public function __construct(
        private readonly EmployeeDirectory $directory,
        private readonly AuditTrail $auditTrail,
    ) {}

    /**
     * `position` de una fila vinculada: las etiquetas del catálogo, en su
     * orden, unidas por « · » (I5).
     *
     * @param  list<string>  $positionKeys
     */
    public static function labelFor(array $positionKeys): string
    {
        $labels = [];
        foreach (array_keys(Positions::catalog()) as $key) {
            if (in_array($key, $positionKeys, true)) {
                $labels[] = Positions::label($key);
            }
        }

        return mb_substr(implode(self::SEPARATOR, $labels), 0, self::POSITION_MAX);
    }

    /**
     * La fila vinculada `manual` de una identidad, bloqueada si se pide. Nunca
     * devuelve una heredada ni una de comisiones.
     */
    public function linkedAccess(int $identityId, bool $lock = false): ?EmployeeAccess
    {
        $query = EmployeeAccess::query()
            ->where('identity_id', $identityId)
            ->where('source', self::SOURCE_MANUAL);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function muted(callable $callback): mixed
    {
        $this->muted++;
        try {
            return $callback();
        } finally {
            $this->muted--;
        }
    }

    /** El perfil de personal cambió de estado o de cargos (ya guardado). */
    public function afterStaffChanged(StaffProfile $staff): void
    {
        if ($this->muted > 0) {
            return;
        }
        $statusChanged = $staff->wasChanged('status');
        $positionsChanged = $staff->wasChanged('positions');
        if (! $statusChanged && ! $positionsChanged) {
            return;
        }

        $row = $this->linkedAccess((int) $staff->identity_id, lock: true);
        if ($row === null) {
            return;
        }

        $changes = [];
        $summary = null;
        if ($positionsChanged) {
            $label = self::labelFor($staff->positionKeys());
            if ($label !== '' && $label !== $row->position) {
                $changes['position'] = $label;
                $summary = 'Cambió el cargo del acceso de empleado';
            }
        }
        if ($statusChanged && $staff->isActive()) {
            if (! $row->active || $row->revoked_at !== null) {
                $changes += ['active' => true, 'revoked_at' => null, 'revoked_by_name' => null];
                $summary = 'Reactivó el acceso de empleado';
            }
        } elseif ($statusChanged && $row->active && ! $this->stillWorksHere((int) $staff->identity_id)) {
            $changes += $this->revocation();
            $summary = 'Retiró el acceso de empleado por baja laboral';
        }

        $this->save($row, $changes, $summary);
    }

    /** Un perfil de personal que se borra (no es el camino normal: se desactiva). */
    public function afterStaffDeleted(StaffProfile $staff): void
    {
        $this->revokeIfGone((int) $staff->identity_id);
    }

    /**
     * El entrenador dejó de estar activo o se borró. Reactivarlo no devuelve la
     * puerta: para un entrenador es opcional (se da en Miembros).
     */
    public function afterTrainerDeactivated(Trainer $trainer): void
    {
        if ($trainer->identity_id !== null) {
            $this->revokeIfGone((int) $trainer->identity_id);
        }
    }

    /**
     * La traza de Miembros de los eventos NUEVOS de un acceso de empleado
     * (registro, vínculo, reactivación, cargo desde Personal, baja, retirada y
     * devolución automáticas): los campos de la puerta y nada de documentos ni
     * teléfonos. De la nota, solo si la hay (`note_set`), nunca su texto: es
     * libre, puede ser sensible y la traza es permanente (revisión de
     * seguridad M-4; la misma regla que AuditTrail::changesOf). La traza del
     * PUT y del DELETE de siempre es otra, EmployeeAccessController::audit, y
     * no cambia.
     */
    public function trace(Request $request, User $user, EmployeeAccess $row, string $action, string $summary): void
    {
        $this->auditTrail->record($request, [
            'action' => $action,
            'module' => 'Miembros',
            'entity' => 'acceso de empleado',
            'entity_id' => (string) $user->id,
            'target_name' => $user->name,
            'summary' => $summary,
            'metadata' => array_filter([
                'position' => $row->position,
                'active' => $row->active,
                'starts_on' => $row->starts_on?->toDateString(),
                'ends_on' => $row->ends_on?->toDateString(),
                'days' => $row->access_days,
                'windows' => $row->access_windows,
                'note_set' => $row->note !== null && $row->note !== '',
            ], fn ($v) => $v !== null && $v !== []),
        ]);
    }

    /**
     * Apagar y firmar. Las fechas no se tocan: `ends_on` es la vigencia de la
     * puerta, no la baja laboral.
     *
     * @return array{active: false, revoked_at: Carbon, revoked_by_name: string}
     */
    public function revocation(): array
    {
        $request = request();

        return [
            'active' => false,
            'revoked_at' => now(),
            'revoked_by_name' => ($request ? AdminActor::name($request) : null) ?? self::REVOKED_BY_DEFAULT,
        ];
    }

    /** ¿Conserva la identidad algún perfil laboral activo? (criterio de la retención) */
    private function stillWorksHere(int $identityId): bool
    {
        $identity = Identity::query()->find($identityId);

        return $identity !== null && $this->directory->profile($identity)->isActive();
    }

    private function revokeIfGone(int $identityId): void
    {
        if ($this->muted > 0) {
            return;
        }
        $row = $this->linkedAccess($identityId, lock: true);
        if ($row === null || ! $row->active || $this->stillWorksHere($identityId)) {
            return;
        }

        $this->save($row, $this->revocation(), 'Retiró el acceso de empleado por baja laboral');
    }

    /** @param  array<string, mixed>  $changes */
    private function save(EmployeeAccess $row, array $changes, ?string $summary): void
    {
        if ($changes === [] || $summary === null) {
            return;
        }
        $row->fill($changes)->save();

        $request = request();
        $user = $row->user()->first();
        if ($request !== null && $user !== null) {
            $this->trace($request, $user, $row, 'update', $summary);
        }
    }
}
