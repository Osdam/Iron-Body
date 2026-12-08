<?php

namespace App\Services\Trainer;

use App\Models\EmployeeAccess;
use App\Models\Identity;
use App\Models\Member;
use App\Models\MemberTrainerAssignment;
use App\Models\StaffProfile;
use App\Models\Trainer;
use App\Models\TrainerCommissionAgreement;
use App\Models\TrainerTask;
use App\Models\ValuationAppointment;
use App\Models\Workday;
use App\Models\WorkforcePin;
use App\Services\Workforce\FaceReferenceService;
use App\Services\Workforce\WorkforcePins;
use Illuminate\Support\Carbon;

/**
 * Qué arrastra dar de baja a un entrenador: socios, acuerdos, citas abiertas y
 * credenciales que la retención borrará. Solo lee. Lo usa el CRM para la
 * confirmación de la baja y el backend para el 409 cuando falta confirmarla.
 *
 * La baja en sí es la desactivación de siempre (status inactive): corta el
 * portal y las sesiones, y WorkforceProfileObserver retira rostro y PIN y deja
 * la jornada abierta como incidencia. Nada de esto se borra del historial.
 */
class TrainerOffboarding
{
    public function __construct(
        private readonly FaceReferenceService $faces,
        private readonly WorkforcePins $pins,
        private readonly TrainerSessionService $sessions,
    ) {}

    /** ¿La membresía de este fin de plan sigue vigente hoy, en la hora del gimnasio? */
    public static function membershipValid(mixed $endDate): bool
    {
        if ($endDate === null || $endDate === '') {
            return false;
        }

        return Carbon::parse($endDate, Member::BUSINESS_TZ)->endOfDay()->isFuture();
    }

    /** @return array<string, mixed> */
    public function summary(Trainer $trainer): array
    {
        $trainer->loadMissing('roleAssignments');

        $memberIds = MemberTrainerAssignment::query()
            ->where('trainer_id', $trainer->getKey())
            ->where('status', MemberTrainerAssignment::STATUS_ACTIVE)
            ->pluck('member_id');
        $validMemberships = Member::query()
            ->whereIn('id', $memberIds)
            ->with('user:id,membership_end_date')
            ->get(['id', 'user_id'])
            ->filter(fn (Member $m): bool => self::membershipValid($m->user?->getRawOriginal('membership_end_date')))
            ->count();

        $agreements = $this->activeAgreements($trainer);
        $valuations = $this->openValuations($trainer);

        $identity = $trainer->identity_id ? Identity::query()->find($trainer->identity_id) : null;
        $ref = $this->faces->referenceForTrainer($trainer);
        $face = match ($this->faces->status($ref)) {
            FaceReferenceService::STATUS_ACTIVE => 'active',
            FaceReferenceService::STATUS_RENEWAL_PENDING => 'pending',
            FaceReferenceService::STATUS_REVOKED => 'revoked',
            default => 'none',
        };
        $pin = $identity ? $this->pins->status((int) $identity->getKey()) : WorkforcePin::STATUS_NOT_SET;
        // Bloqueado = vivo para la baja. No se distingue: revelaría intentos
        // fallidos a quien solo ve entrenadores (los eventos biométricos son
        // de `biometrics.view`; revisión B-4).
        if ($pin === WorkforcePin::STATUS_LOCKED) {
            $pin = WorkforcePin::STATUS_ACTIVE;
        }
        $sessions = $this->sessions->activeSessions($trainer)->count();
        $workdayOpen = $identity !== null
            && Workday::query()->open()->where('identity_id', $identity->getKey())->exists();
        $openTasks = TrainerTask::query()
            ->where('trainer_id', $trainer->getKey())
            ->whereIn('status', TrainerTask::OPEN_STATUSES)
            ->where('type', '!=', 'receivable_due')
            ->count();
        $access = $this->employeeAccess($trainer, $identity);

        return [
            'trainer' => [
                'id' => $trainer->getKey(),
                'full_name' => $trainer->full_name,
                'status' => $trainer->status,
                'active' => $trainer->isActive(),
                'roles' => $trainer->roleNames(),
            ],
            'members' => [
                'active_assignments' => $memberIds->count(),
                'with_valid_membership' => $validMemberships,
            ],
            'agreements' => $agreements,
            'open_valuations' => $valuations,
            'credentials' => [
                'face' => $face,
                'face_verifiable' => $this->faces->verifiable($ref),
                'pin' => $pin,
                'portal_sessions' => $sessions,
            ],
            'workday' => ['open' => $workdayOpen],
            'open_tasks' => $openTasks,
            'employee_access' => $access,
            'consequences' => $this->consequences($memberIds->count(), count($agreements), count($valuations), $face, $pin, $sessions, $workdayOpen, $openTasks, (bool) ($access['active'] ?? false)),
        ];
    }

    /**
     * Su acceso de empleado VINCULADO (contrato §7.6.6), si la baja lo
     * retiraría: es manual y la identidad no conserva otro perfil laboral
     * activo. Las filas heredadas y las de comisiones no las toca la baja.
     *
     * @return array{linked: true, active: bool}|null
     */
    private function employeeAccess(Trainer $trainer, ?Identity $identity): ?array
    {
        if ($identity === null) {
            return null;
        }
        $row = EmployeeAccess::query()
            ->where('identity_id', $identity->getKey())
            ->where('source', 'manual')
            ->first(['id', 'active']);
        if ($row === null) {
            return null;
        }
        $keepsProfile = Trainer::query()
            ->where('identity_id', $identity->getKey())
            ->whereKeyNot($trainer->getKey())
            ->whereIn('status', ['active', 'activo'])
            ->exists()
            || StaffProfile::query()
                ->where('identity_id', $identity->getKey())
                ->where('status', StaffProfile::STATUS_ACTIVE)
                ->exists();

        return $keepsProfile ? null : ['linked' => true, 'active' => (bool) $row->active];
    }

    /** @return list<array<string, mixed>> */
    public function activeAgreements(Trainer $trainer): array
    {
        return TrainerCommissionAgreement::query()
            ->where('trainer_id', $trainer->getKey())
            ->where('active', true)
            ->with('member:id,full_name')
            ->orderBy('id')
            ->get()
            ->map(fn (TrainerCommissionAgreement $a): array => [
                'id' => $a->getKey(),
                'member_id' => $a->member_id,
                'member_name' => $a->member?->full_name,
                'payer' => $a->payer,
                'payer_label' => $a->payerLabel(),
                'starts_on' => $a->starts_on?->toDateString(),
                'ends_on' => $a->ends_on?->toDateString(),
            ])
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    public function openValuations(Trainer $trainer, ?array $memberIds = null): array
    {
        return ValuationAppointment::query()
            ->where('trainer_id', $trainer->getKey())
            ->whereIn('status', ValuationAppointment::ACTIVE_STATUSES)
            ->when($memberIds !== null, fn ($q) => $q->whereIn('member_id', $memberIds))
            ->with('member:id,full_name')
            ->orderBy('starts_at')
            ->get()
            ->map(fn (ValuationAppointment $c): array => [
                'id' => $c->getKey(),
                'member_id' => $c->member_id,
                'member_name' => $c->member?->full_name,
                'status' => $c->status,
                'starts_at' => $c->starts_at?->toIso8601String(),
                'overdue' => $c->starts_at !== null && $c->starts_at->isPast(),
            ])
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function consequences(int $members, int $agreements, int $valuations, string $face, string $pin, int $sessions, bool $workdayOpen, int $openTasks = 0, bool $revokesAccess = false): array
    {
        $out = ['Pierde el acceso al portal de entrenadores'.($sessions > 0 ? " y se cierran sus {$sessions} sesiones abiertas." : '.')];
        if ($face === 'active' || $face === 'pending') {
            $out[] = 'Se borra su rostro registrado. No se puede recuperar: para volver necesitará un registro nuevo con autorización.';
        }
        if ($pin === WorkforcePin::STATUS_ACTIVE || $pin === WorkforcePin::STATUS_LOCKED) {
            $out[] = 'Se anula su PIN de la tablet.';
        }
        if ($workdayOpen) {
            $out[] = 'Su jornada abierta queda como incidencia para que un administrador registre la salida.';
        }
        if ($revokesAccess) {
            $out[] = 'Se retira su acceso de empleado al gimnasio.';
        }
        if ($members > 0) {
            $out[] = "Sus {$members} socios asignados siguen a su nombre hasta que los transfieras a otro entrenador.";
        }
        if ($agreements > 0) {
            $out[] = "Tiene {$agreements} acuerdos de personalizados activos: revísalos en Comisiones; no cambian solos.";
        }
        if ($valuations > 0) {
            $out[] = "Tiene {$valuations} valoraciones abiertas en la agenda: reprográmalas o ciérralas.";
        }
        if ($openTasks > 0) {
            $out[] = "Tiene {$openTasks} tareas de seguimiento abiertas: después de transferir sus socios, entrégalas desde «Tareas del entrenador» (las vigentes pasan al nuevo entrenador; el resto se cierra con motivo). No recibirá tareas nuevas.";
        }
        $out[] = 'Reactivarlo más tarde no recupera el rostro ni el PIN. Su historial (valoraciones, cobros, jornadas) se conserva.';

        return $out;
    }
}
