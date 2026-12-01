<?php

namespace App\Services\Marketing\Ultron\Operations;

use App\Models\Admin;
use App\Services\Audit\AuditTrail;
use App\Support\Access\AdminActor;
use App\Support\Access\CrmPermission;
use Illuminate\Http\Request;

/**
 * Quién actúa en el Centro de Operaciones: una PERSONA (con su petición, para `AuditTrail`) o el SISTEMA (la admisión
 * automática, la liberación por inactividad, el vigía y la guarda). Cada evento lo firma uno de los dos; la auditoría
 * humana solo la escribe una persona.
 */
final class OperationsActor
{
    public const TYPE_ADMIN = 'admin';

    public const TYPE_SYSTEM = 'system';

    /** @var array<string, true>|null */
    private ?array $granted = null;

    private function __construct(
        public readonly string $type,
        public readonly ?Admin $admin,
        public readonly string $name,
        public readonly ?Request $request,
    ) {}

    /**
     * La persona de la petición. El token compartido no es nadie: 403.
     *
     * @throws OperationsException 403 `person_required`
     */
    public static function person(Request $request): self
    {
        $admin = AdminActor::from($request);
        if (! $admin instanceof Admin) {
            throw OperationsException::personRequired();
        }

        return new self(self::TYPE_ADMIN, $admin, mb_substr((string) $admin->name, 0, 120), $request);
    }

    /** Un proceso del servidor, con su nombre (`ultron:turn-watchdog`, `auto-admission`…). */
    public static function system(string $name): self
    {
        return new self(self::TYPE_SYSTEM, null, mb_substr($name, 0, 120), null);
    }

    public function adminId(): ?int
    {
        return $this->admin?->id === null ? null : (int) $this->admin->id;
    }

    public function isPerson(): bool
    {
        return $this->type === self::TYPE_ADMIN;
    }

    public function can(string $permission): bool
    {
        if ($this->admin === null) {
            return false;
        }
        if ($this->granted === null) {
            $this->granted = [];
            foreach (CrmPermission::forAdmin($this->admin) as $p) {
                $this->granted[CrmPermission::canonical($p)] = true;
            }
        }

        return isset($this->granted[CrmPermission::canonical($permission)]);
    }

    /**
     * Defensa en profundidad: la puerta (AuthorizationMap) ya lo comprobó; esto lo vuelve a exigir dentro del dominio.
     *
     * @throws OperationsException 403 `forbidden`
     */
    public function require(string $permission): void
    {
        if (! $this->can($permission)) {
            throw OperationsException::forbidden($permission);
        }
    }

    /**
     * La traza humana en `audit_logs`, en la transacción de quien llama (si no se puede escribir, no se confirma).
     * El sistema no firma trazas: su constancia es el evento de operaciones.
     *
     * @param  array<int, array<string, mixed>>|null  $changes
     * @param  array<string, mixed>  $metadata
     */
    public function audit(string $summary, string $entity, string|int|null $entityId, string $event, ?array $changes = null, array $metadata = []): void
    {
        if ($this->request === null || ! $this->isPerson()) {
            return;
        }

        app(AuditTrail::class)->record($this->request, [
            'action' => 'settings',
            'module' => 'ULTRON Operación',
            'entity' => $entity,
            'entity_id' => $entityId,
            'target_name' => 'ULTRON',
            'summary' => mb_substr($summary, 0, 250),
            'changes' => $changes,
            'metadata' => array_merge(['event' => $event], $metadata),
        ]);
    }
}
