<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateTrainerProfessionalRequest;
use App\Http\Resources\TrainerProfessionalResource;
use App\Models\Identity;
use App\Models\Member;
use App\Models\Trainer;
use App\Models\TrainerAuditLog;
use App\Models\TrainerDeviceSession;
use App\Services\Identity\IdentityLinkService;
use App\Services\Trainer\MemberAssignmentService;
use App\Services\Trainer\TrainerMemberTransfer;
use App\Services\Trainer\TrainerOffboarding;
use App\Services\Trainer\TransferRejected;
use App\Services\Trainer\TrainerAuditService;
use App\Services\Trainer\TrainerSessionService;
use App\Services\Workforce\FaceReferenceService;
use App\Services\Workforce\WorkforceEvents;
use App\Support\Access\AdminActor;
use App\Support\Access\CrmPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Administración del perfil PROFESIONAL de los entrenadores desde el CRM. Es
 * aditivo al CRUD existente (`TrainerController`): aquí viven roles, sede,
 * enlace de identidad, activación/desactivación y auditoría. Sigue el patrón
 * `/admin/*` del CRM (sin auth a nivel de ruta; el acceso se controla en la capa
 * del CRM). Cada mutación queda auditada.
 *
 * Desactivar un entrenador corta su acceso profesional (status inactivo ⇒ sin
 * permisos ⇒ rechazado por `auth.trainer`) pero CONSERVA su cuenta de miembro,
 * su membresía y sus valoraciones históricas. No se elimina evidencia.
 */
class TrainerAdminController extends Controller
{
    public function __construct(
        private readonly IdentityLinkService $identities,
        private readonly TrainerAuditService $audit,
        private readonly TrainerSessionService $sessions,
        private readonly MemberAssignmentService $assignments,
    ) {}

    // ── Miembros asignados (para el CRM Angular) ─────────────────────────────

    /** Miembros activos asignados a este entrenador. */
    public function members(Trainer $trainer): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $this->assignedMembersData($trainer)]);
    }

    /**
     * Busca miembros ACTIVOS para asignar (por nombre, documento, teléfono o
     * correo), excluyendo los ya asignados a este entrenador.
     */
    public function searchMembers(Request $request, Trainer $trainer): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));
        if ($term === '') {
            return response()->json(['ok' => true, 'data' => []]);
        }

        $assigned = $this->assignments->assignedMembers($trainer)->pluck('id');
        $like = '%'.$term.'%';

        $data = Member::query()
            ->where('status', Member::STATUS_ACTIVE)
            ->whereNotIn('id', $assigned)
            ->where(function ($q) use ($like) {
                $q->where('full_name', 'like', $like)
                    ->orWhere('document_number', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('email', 'like', $like);
            })
            ->orderBy('full_name')
            ->limit(15)
            ->get(['id', 'full_name', 'document_number', 'phone', 'email']);

        return response()->json(['ok' => true, 'data' => $data]);
    }

    /** Asigna uno o varios miembros activos a este entrenador. */
    public function assignMembers(Request $request, Trainer $trainer): JsonResponse
    {
        $data = $request->validate([
            'member_ids' => ['required', 'array', 'min:1'],
            'member_ids.*' => ['integer', 'exists:members,id'],
            'admin_id' => ['nullable', 'integer'],
        ]);

        if (! $trainer->isActive()) {
            return response()->json(['ok' => false, 'code' => 'trainer_inactive', 'message' => Trainer::INACTIVE_ASSIGNMENT_MESSAGE], 422);
        }

        $assigned = 0;
        foreach (Member::whereIn('id', $data['member_ids'])->get() as $member) {
            if ($this->assignments->assign($trainer, $member, 'crm_admin')) {
                $assigned++;
            }
        }

        return response()->json([
            'ok' => true,
            'assigned' => $assigned,
            'data' => $this->assignedMembersData($trainer),
        ]);
    }

    /** Quita un miembro asignado de este entrenador. */
    public function unassignMember(Trainer $trainer, Member $member): JsonResponse
    {
        $this->assignments->unassign($trainer, $member);

        return response()->json(['ok' => true, 'data' => $this->assignedMembersData($trainer)]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function assignedMembersData(Trainer $trainer)
    {
        $ids = $this->assignments->assignedMembers($trainer)->pluck('id');

        return Member::query()
            ->whereIn('id', $ids)
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'document_number', 'phone', 'email'])
            ->map(fn (Member $m): array => [
                'id' => $m->id,
                'full_name' => $m->full_name,
                'document_number' => $m->document_number,
                'phone' => $m->phone,
                'email' => $m->email,
            ]);
    }

    public function show(Trainer $trainer): JsonResponse
    {
        $trainer->load('roleAssignments');

        return response()->json([
            'ok' => true,
            'data' => new TrainerProfessionalResource($trainer),
        ]);
    }

    /**
     * «Borrar rostro» de la ficha del entrenador = REVOCAR su biometría: se
     * borra la plantilla y queda la traza (quién, cuándo, por qué). Exige
     * `biometrics.manage` (ver AuthorizationMap). El motivo es opcional para
     * no romper pestañas del CRM anterior; el CRM nuevo siempre lo pide.
     */
    public function deleteFace(Request $request, Trainer $trainer): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $faces = app(FaceReferenceService::class);
        $ref = $faces->referenceForTrainer($trainer);
        $reason = trim((string) ($data['reason'] ?? '')) ?: 'Eliminado desde la ficha del entrenador';

        $revoked = $ref !== null && $faces->revoke($ref, $reason, AdminActor::id($request), AdminActor::label($request), WorkforceEvents::SOURCE_CRM, $request);

        $this->audit->record(
            TrainerAuditLog::EVENT_PROFILE_UPDATED,
            $trainer,
            actorType: TrainerAuditLog::ACTOR_ADMIN,
            actorId: AdminActor::id($request),
            metadata: ['face_deleted' => $revoked, 'reason' => $reason],
            request: $request,
        );

        $after = $faces->referenceForTrainer($trainer);

        return response()->json([
            'ok' => true,
            'face_enrolled' => false,
            'message' => $revoked
                ? 'Biometría revocada: la plantilla se borró. Para registrar un rostro nuevo hace falta la autorización de un administrador.'
                : 'El entrenador no tenía rostro registrado.',
            'biometric' => ['status' => $faces->status($after), 'verifiable' => $faces->verifiable($after)],
        ]);
    }

    public function updateProfessional(UpdateTrainerProfessionalRequest $request, Trainer $trainer): JsonResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($trainer, $data): void {
            $attributes = collect($data)
                ->only(['location', 'contract_type', 'main_specialty', 'specialties'])
                ->all();

            if ($attributes !== []) {
                $trainer->fill($attributes)->save();
            }

            if (array_key_exists('roles', $data)) {
                $trainer->syncRoles($data['roles']);
            }
        });

        $trainer->refresh()->load('roleAssignments');

        if (array_key_exists('roles', $data)) {
            $this->audit->record(
                TrainerAuditLog::EVENT_ROLES_UPDATED,
                $trainer,
                actorType: TrainerAuditLog::ACTOR_ADMIN,
                actorId: $data['admin_id'] ?? null,
                metadata: ['roles' => $trainer->roleNames()],
                request: $request,
            );
        }

        $this->audit->record(
            TrainerAuditLog::EVENT_PROFILE_UPDATED,
            $trainer,
            actorType: TrainerAuditLog::ACTOR_ADMIN,
            actorId: $data['admin_id'] ?? null,
            metadata: ['fields' => array_keys(collect($data)->except(['admin_id', 'roles'])->all())],
            request: $request,
        );

        return response()->json([
            'ok' => true,
            'message' => 'Perfil profesional actualizado.',
            'data' => new TrainerProfessionalResource($trainer),
        ]);
    }

    /**
     * Enlaza el entrenador a una identidad. El CRM es autoridad: el enlace por
     * documento aquí es administrativo (no es el flujo self-service que exige
     * OTP). Si se pasa `document`, se resuelve/crea la identidad; si se pasa
     * `identity_id`, se usa la existente.
     */
    public function linkIdentity(Request $request, Trainer $trainer): JsonResponse
    {
        $data = $request->validate([
            'identity_id' => ['required_without:document', 'nullable', 'integer', 'exists:identities,id'],
            'document' => ['required_without:identity_id', 'nullable', 'string', 'max:50'],
            'admin_id' => ['nullable', 'integer'],
        ]);

        $identity = isset($data['identity_id'])
            ? Identity::findOrFail($data['identity_id'])
            : $this->identities->ensureIdentity($data['document'] ?? null, $trainer->phone);

        $this->identities->attachTrainer($trainer, $identity, ownershipVerified: true);
        $trainer->refresh()->load('roleAssignments');

        $this->audit->record(
            TrainerAuditLog::EVENT_IDENTITY_LINKED,
            $trainer,
            actorType: TrainerAuditLog::ACTOR_ADMIN,
            actorId: $data['admin_id'] ?? null,
            metadata: ['identity_id' => $identity->getKey()],
            request: $request,
        );

        return response()->json([
            'ok' => true,
            'message' => 'Identidad vinculada.',
            'data' => new TrainerProfessionalResource($trainer),
        ]);
    }

    public function activate(Request $request, Trainer $trainer): JsonResponse
    {
        return $this->setActive($request, $trainer, true);
    }

    public function deactivate(Request $request, Trainer $trainer): JsonResponse
    {
        return $this->setActive($request, $trainer, false);
    }

    private function setActive(Request $request, Trainer $trainer, bool $active): JsonResponse
    {
        $data = $request->validate([
            'admin_id' => ['nullable', 'integer'],
            'confirm_deactivation' => ['sometimes', 'boolean'],
            'deactivation_reason' => ['nullable', 'string', 'max:500'],
        ]);

        // Dar de baja borra rostro y PIN (retención) y no se deshace: sin la
        // confirmación explícita no se toca nada (incidente del 30-11). Se
        // decide bajo cerrojo de la fila para que dos clics no se crucen.
        $wasActive = false;
        $rechazo = DB::transaction(function () use ($trainer, $active, $data, &$wasActive): ?JsonResponse {
            $fila = Trainer::query()->whereKey($trainer->getKey())->lockForUpdate()->firstOrFail();
            $wasActive = $fila->isActive();
            if (! $active && $wasActive && ! ($data['confirm_deactivation'] ?? false)) {
                return self::confirmationRequired($fila);
            }
            $fila->forceFill(['status' => $active ? 'active' : 'inactive'])->save();

            return null;
        });
        if ($rechazo !== null) {
            return $rechazo;
        }

        // Desactivar corta el acceso profesional de inmediato: además del status
        // (que ya lo rechaza), se revocan las sesiones de dispositivo activas.
        $revoked = 0;
        if (! $active) {
            $revoked = $this->sessions->revokeAll($trainer, 'trainer_deactivated');
        }

        $trainer->refresh()->load('roleAssignments');

        $this->audit->record(
            $active ? TrainerAuditLog::EVENT_ACTIVATED : TrainerAuditLog::EVENT_DEACTIVATED,
            $trainer,
            actorType: TrainerAuditLog::ACTOR_ADMIN,
            actorId: AdminActor::id($request) ?? ($data['admin_id'] ?? null),
            metadata: $active ? [] : array_filter([
                'revoked_sessions' => $revoked,
                // Solo si de verdad se dio de baja con confirmación: un
                // /deactivate sobre alguien ya inactivo no confirma nada.
                'confirmed' => $wasActive ? true : null,
                'reason' => isset($data['deactivation_reason']) ? Str::limit(trim((string) $data['deactivation_reason']), 500, '') : null,
                'by' => AdminActor::label($request),
            ], fn ($v) => $v !== null && $v !== ''),
            request: $request,
        );

        return response()->json([
            'ok' => true,
            'message' => $active ? 'Entrenador activado.' : 'Entrenador desactivado.',
            'data' => new TrainerProfessionalResource($trainer),
        ]);
    }

    /**
     * 409 común a las dos vías de desactivación (PATCH /trainers y
     * /admin/trainers/{id}/deactivate) cuando falta `confirm_deactivation`.
     */
    public static function confirmationRequired(Trainer $trainer): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'code' => 'deactivation_requires_confirmation',
            'message' => "Dar de baja a {$trainer->full_name} borra su rostro y su PIN y no se puede deshacer. Confírmalo para continuar.",
            'data' => app(TrainerOffboarding::class)->summary($trainer),
        ], 409);
    }

    /** Qué arrastra dar de baja a este entrenador (para la confirmación del CRM). */
    public function offboarding(Trainer $trainer, TrainerOffboarding $offboarding): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $offboarding->summary($trainer)]);
    }

    /** Vista previa de la transferencia de socios de este entrenador. */
    public function transferPreview(Request $request, Trainer $trainer, TrainerMemberTransfer $transfers): JsonResponse
    {
        $data = $request->validate(['to_trainer_id' => ['nullable', 'integer', 'exists:trainers,id']]);
        $to = isset($data['to_trainer_id']) ? Trainer::query()->with('roleAssignments')->find($data['to_trainer_id']) : null;

        return response()->json(['ok' => true, 'data' => $transfers->preview($trainer, $to)]);
    }

    /** Transfiere socios de este entrenador a otro: todo o nada, idempotente por operation_id. */
    public function transfer(Request $request, Trainer $trainer, TrainerMemberTransfer $transfers): JsonResponse
    {
        $data = $request->validate([
            'to_trainer_id' => ['required', 'integer', 'exists:trainers,id'],
            'member_ids' => ['required', 'array', 'min:1', 'max:500'],
            'member_ids.*' => ['integer', 'distinct'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'operation_id' => ['required', 'uuid'],
        ]);

        try {
            $receipt = $transfers->execute(
                $trainer,
                Trainer::query()->findOrFail($data['to_trainer_id']),
                $data['member_ids'],
                trim($data['reason']),
                Str::lower($data['operation_id']),
                $request,
            );
        } catch (TransferRejected $e) {
            return response()->json(array_filter([
                'ok' => false,
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
                'data' => $e->items !== [] ? ['items' => $e->items] : null,
            ], fn ($v) => $v !== null), $e->status);
        }

        return response()->json(['ok' => true, 'data' => $receipt]);
    }

    /** Comprobantes de las transferencias donde este entrenador fue origen o destino. */
    public function transfers(Trainer $trainer, TrainerMemberTransfer $transfers): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $transfers->history($trainer)]);
    }

    /** Dispositivos con sesión profesional activa (para el CRM). */
    public function devices(Trainer $trainer): JsonResponse
    {
        $devices = $this->sessions->activeSessions($trainer)
            ->map(fn ($session) => $session->toPublicArray());

        return response()->json([
            'ok' => true,
            'data' => $devices,
        ]);
    }

    /** Revoca una sesión profesional concreta (cierre remoto desde el CRM). */
    public function revokeDevice(Request $request, Trainer $trainer, string $uuid): JsonResponse
    {
        $data = $request->validate(['admin_id' => ['nullable', 'integer']]);

        $session = TrainerDeviceSession::query()
            ->where('trainer_id', $trainer->getKey())
            ->where('uuid', $uuid)
            ->active()
            ->first();

        if (! $session) {
            return response()->json(['ok' => false, 'code' => 'not_found', 'message' => 'Sesión no encontrada.'], 404);
        }

        $this->sessions->revoke($session, 'revoked_by_admin');

        $this->audit->record(
            TrainerAuditLog::EVENT_SESSION_REVOKED,
            $trainer,
            actorType: TrainerAuditLog::ACTOR_ADMIN,
            actorId: $data['admin_id'] ?? null,
            metadata: ['session' => $uuid, 'scope' => 'one'],
            request: $request,
        );

        return response()->json(['ok' => true, 'message' => 'Sesión revocada.']);
    }

    /** Revoca TODAS las sesiones profesionales del entrenador. */
    public function revokeAllSessions(Request $request, Trainer $trainer): JsonResponse
    {
        $data = $request->validate(['admin_id' => ['nullable', 'integer']]);

        $count = $this->sessions->revokeAll($trainer, 'revoked_by_admin');

        $this->audit->record(
            TrainerAuditLog::EVENT_SESSION_REVOKED,
            $trainer,
            actorType: TrainerAuditLog::ACTOR_ADMIN,
            actorId: $data['admin_id'] ?? null,
            metadata: ['scope' => 'all', 'revoked' => $count],
            request: $request,
        );

        return response()->json(['ok' => true, 'message' => 'Sesiones revocadas.', 'revoked' => $count]);
    }

    public function audit(Request $request, Trainer $trainer): JsonResponse
    {
        // El metadata va en crudo: los eventos biométricos (distancias, PIN
        // fallidos, parecidos) solo para quien puede ver la biometría
        // (revisión de seguridad 2026-10-27, B-4).
        $biometrics = CrmPermission::allows(AdminActor::from($request), 'biometrics.view');
        $logs = TrainerAuditLog::query()
            ->where('trainer_id', $trainer->getKey())
            ->when(! $biometrics, fn ($q) => $q->where('event', 'not like', 'biometric.%'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit((int) min(200, max(1, $request->integer('limit', 50))))
            ->get(['id', 'actor_type', 'actor_id', 'event', 'metadata', 'created_at']);

        return response()->json([
            'ok' => true,
            'data' => $logs,
        ]);
    }
}
