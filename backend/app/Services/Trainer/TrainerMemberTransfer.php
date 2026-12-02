<?php

namespace App\Services\Trainer;

use App\Models\Member;
use App\Models\MemberTrainerAssignment;
use App\Models\Trainer;
use App\Models\TrainerAuditLog;
use App\Services\NotificationService;
use App\Support\Access\AdminActor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Transferencia de socios de un entrenador a otro (baja laboral o reparto).
 *
 * Reutiliza `member_trainer_assignments` con su regla de siempre: un socio
 * tiene UN entrenador vigente. Transferir es cerrar la asignación activa con
 * el origen (queda como historial: inactive + ended_at) y abrir otra con el
 * destino. No toca valoraciones, rutinas, pagos ni acuerdos: la autoría de lo
 * pasado no cambia.
 *
 * TODO O NADA. Si algún socio pedido ya no está activo con el origen, no es
 * elegible (membresía no vigente) o el destino no vale, no se transfiere
 * ninguno y se dice quién y por qué. Nada de resultados parciales silenciosos.
 *
 * IDEMPOTENTE por `operation_id`: el comprobante se guarda en la bitácora del
 * entrenador de origen; repetir la misma operación devuelve ese comprobante.
 * Los dos entrenadores se bloquean en orden de id, así que dos transferencias
 * a la vez sobre el mismo origen (o cruzadas) se hacen en serie y la segunda
 * ve lo que dejó la primera.
 */
class TrainerMemberTransfer
{
    public const EVENT = 'trainer.members_transferred';

    public function __construct(
        private readonly TrainerOffboarding $offboarding,
        private readonly TrainerAuditService $audit,
    ) {}

    /** @return array<string, mixed> */
    public function preview(Trainer $from, ?Trainer $to): array
    {
        $assignments = MemberTrainerAssignment::query()
            ->where('trainer_id', $from->getKey())
            ->where('status', MemberTrainerAssignment::STATUS_ACTIVE)
            ->get()
            ->keyBy('member_id');
        $members = Member::query()
            ->whereIn('id', $assignments->keys())
            ->with('user:id,membership_end_date')
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'status', 'user_id']);
        $valuations = collect($this->offboarding->openValuations($from, $assignments->keys()->all()))->groupBy('member_id');
        $agreements = collect($this->offboarding->activeAgreements($from))->keyBy('member_id');

        $rows = $members->map(function (Member $m) use ($assignments, $valuations, $agreements): array {
            $end = $m->user?->getRawOriginal('membership_end_date');
            $problem = $this->memberProblem($m);
            $agreement = $agreements->get($m->getKey());

            return [
                'member_id' => $m->getKey(),
                'full_name' => $m->full_name,
                'assignment_id' => $assignments[$m->getKey()]->getKey(),
                'assigned_at' => $assignments[$m->getKey()]->assigned_at?->toIso8601String(),
                'membership_end_date' => $end ? substr((string) $end, 0, 10) : null,
                'membership_valid' => TrainerOffboarding::membershipValid($end),
                'eligible' => $problem === null,
                'ineligible_reason' => $problem,
                'open_valuations' => collect($valuations->get($m->getKey(), []))
                    ->map(fn (array $v): array => ['id' => $v['id'], 'starts_at' => $v['starts_at'], 'status' => $v['status'], 'overdue' => $v['overdue']])
                    ->values()->all(),
                'agreement' => $agreement ? ['id' => $agreement['id'], 'payer' => $agreement['payer'], 'payer_label' => $agreement['payer_label']] : null,
            ];
        })->values();

        $problem = $to ? $this->destinationProblem($from, $to) : null;

        return [
            'from' => $this->brief($from),
            'to' => $to ? [...$this->brief($to), 'eligible' => $problem === null, 'reason' => $problem] : null,
            'candidates' => $this->candidates($from),
            'members' => $rows->all(),
            'agreements' => $agreements->values()->all(),
            'summary' => [
                'assigned' => $rows->count(),
                'eligible' => $rows->where('eligible', true)->count(),
            ],
        ];
    }

    /**
     * @param  list<int>  $memberIds
     * @return array<string, mixed> el comprobante
     */
    public function execute(Trainer $from, Trainer $to, array $memberIds, string $reason, string $operationId, Request $request): array
    {
        $result = DB::transaction(function () use ($from, $to, $memberIds, $reason, $operationId, $request): array {
            // Orden fijo de cerrojos: dos transferencias cruzadas no se bloquean entre sí.
            $locked = Trainer::query()
                ->whereIn('id', [$from->getKey(), $to->getKey()])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $previous = $this->receipt($operationId);
            if ($previous !== null) {
                if ((int) $previous['from']['id'] !== (int) $from->getKey() || (int) $previous['to']['id'] !== (int) $to->getKey()) {
                    throw new TransferRejected('operation_id_reused', 'Ese identificador de operación ya se usó para otra transferencia. Vuelve a cargar la vista previa.', 422);
                }

                return ['receipt' => [...$previous, 'replayed' => true], 'notify' => []];
            }

            $from = $locked->get($from->getKey());
            $to = $locked->get($to->getKey());
            if ($from === null || $to === null) {
                throw new TransferRejected('destination_invalid', 'Uno de los dos entrenadores ya no existe.', 422);
            }
            $to->load('roleAssignments');
            if (($problem = $this->destinationProblem($from, $to)) !== null) {
                throw new TransferRejected('destination_invalid', $problem, 422);
            }

            $ids = array_values(array_map('intval', $memberIds));
            $rows = MemberTrainerAssignment::query()
                ->where('trainer_id', $from->getKey())
                ->where('status', MemberTrainerAssignment::STATUS_ACTIVE)
                ->whereIn('member_id', $ids)
                ->lockForUpdate()
                ->get()
                ->keyBy('member_id');
            $members = Member::query()->whereIn('id', $ids)->with('user:id,membership_end_date')->get()->keyBy('id');
            // Un socio con otra asignación activa con alguien que no es el
            // origen rompería «un entrenador vigente»: se rechaza, no se pisa.
            $elsewhere = MemberTrainerAssignment::query()
                ->whereIn('member_id', $ids)
                ->where('status', MemberTrainerAssignment::STATUS_ACTIVE)
                ->where('trainer_id', '!=', $from->getKey())
                ->pluck('member_id')
                ->flip();

            $rejected = [];
            foreach ($ids as $id) {
                $member = $members->get($id);
                $reasonFor = match (true) {
                    $member === null => 'El socio no existe.',
                    ! $rows->has($id) => "Ya no está asignado a {$from->full_name}.",
                    $elsewhere->has($id) => 'Tiene además otra asignación activa con otro entrenador.',
                    default => $this->memberProblem($member),
                };
                if ($reasonFor !== null) {
                    $rejected[] = ['member_id' => $id, 'full_name' => $member?->full_name, 'reason' => $reasonFor];
                }
            }
            if ($rejected !== []) {
                throw new TransferRejected(
                    'transfer_conflict',
                    'No se transfirió ningún socio: '.count($rejected).' ya no se pueden transferir. Vuelve a cargar la vista previa.',
                    409,
                    $rejected,
                );
            }

            $now = now();
            $adminId = AdminActor::id($request);
            $adminName = AdminActor::label($request);
            $items = [];
            foreach ($ids as $id) {
                $old = $rows->get($id);
                // Todas las activas del socio con el origen (si una carrera
                // antigua dejó dos, no queda ninguna colgando con el origen).
                MemberTrainerAssignment::query()
                    ->where('member_id', $id)
                    ->where('trainer_id', $from->getKey())
                    ->where('status', MemberTrainerAssignment::STATUS_ACTIVE)
                    ->update(['status' => MemberTrainerAssignment::STATUS_INACTIVE, 'ended_at' => $now, 'updated_at' => $now]);
                $new = MemberTrainerAssignment::create([
                    'member_id' => $id,
                    'trainer_id' => $to->getKey(),
                    'assigned_by' => 'transfer:'.$operationId,
                    'status' => MemberTrainerAssignment::STATUS_ACTIVE,
                    'notes' => "Transferido desde {$from->full_name}. Motivo: {$reason}",
                    'assigned_at' => $now,
                ]);
                $items[] = [
                    'member_id' => $id,
                    'full_name' => $members->get($id)->full_name,
                    'previous_assignment_id' => $old->getKey(),
                    'new_assignment_id' => $new->getKey(),
                    'result' => 'transferred',
                ];
                $context = ['member_id' => $id, 'source' => 'transfer', 'operation_id' => $operationId];
                $this->audit->record(TrainerAuditLog::EVENT_MEMBER_UNASSIGNED, $from, TrainerAuditLog::ACTOR_ADMIN, $adminId, [...$context, 'to_trainer_id' => $to->getKey()], $request);
                $this->audit->record(TrainerAuditLog::EVENT_MEMBER_ASSIGNED, $to, TrainerAuditLog::ACTOR_ADMIN, $adminId, [...$context, 'from_trainer_id' => $from->getKey()], $request);
            }

            $receipt = [
                'operation_id' => $operationId,
                'from' => ['id' => $from->getKey(), 'full_name' => $from->full_name],
                'to' => ['id' => $to->getKey(), 'full_name' => $to->full_name],
                'effective_at' => $now->toIso8601String(),
                'admin' => ['id' => $adminId, 'name' => $adminName],
                'reason' => $reason,
                'transferred' => count($items),
                'items' => $items,
            ];
            // Comprobante: en la bitácora del origen. `operation_id` y
            // `to_trainer_id` van en texto para poder buscarlos igual en
            // PostgreSQL y en SQLite.
            $this->audit->record(self::EVENT, $from, TrainerAuditLog::ACTOR_ADMIN, $adminId, [
                'operation_id' => $operationId,
                'to_trainer_id' => (string) $to->getKey(),
                'receipt' => $receipt,
            ], $request);

            return ['receipt' => [...$receipt, 'replayed' => false], 'notify' => [$from, $to, $members->only($ids)->values()]];
        });

        if ($result['notify'] !== []) {
            [$from, $to, $members] = $result['notify'];
            // Fuera de la transacción: un aviso que falla no deshace la
            // transferencia, y la transferencia que falla no deja avisos.
            foreach ($members as $member) {
                app(NotificationService::class)->notifyTrainerAssigned($member, $to);
            }
            TrainerRealtimeEvents::membersChanged((int) $from->getKey());
            TrainerRealtimeEvents::membersChanged((int) $to->getKey());
        }

        return $result['receipt'];
    }

    /** @return list<array<string, mixed>> comprobantes donde el entrenador fue origen o destino */
    public function history(Trainer $trainer): array
    {
        return TrainerAuditLog::query()
            ->where('event', self::EVENT)
            ->where(fn ($q) => $q->where('trainer_id', $trainer->getKey())
                ->orWhere('metadata->to_trainer_id', (string) $trainer->getKey()))
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (TrainerAuditLog $l): array => [...($l->metadata['receipt'] ?? []), 'replayed' => false])
            ->values()
            ->all();
    }

    /** @return array<string, mixed>|null */
    private function receipt(string $operationId): ?array
    {
        $log = TrainerAuditLog::query()
            ->where('event', self::EVENT)
            ->where('metadata->operation_id', $operationId)
            ->first();

        return $log?->metadata['receipt'] ?? null;
    }

    private function destinationProblem(Trainer $from, Trainer $to): ?string
    {
        if ((int) $from->getKey() === (int) $to->getKey()) {
            return 'Elige un entrenador distinto al de origen.';
        }
        if (! $to->isActive()) {
            return "{$to->full_name} está dado de baja: no puede recibir socios.";
        }
        if (! $to->hasPermission('members.view_assigned')) {
            return "{$to->full_name} no tiene el rol de planta, que es el que atiende socios asignados. Añádeselo en su ficha antes de transferir.";
        }

        return null;
    }

    private function memberProblem(Member $member): ?string
    {
        if ($member->status !== Member::STATUS_ACTIVE) {
            return 'El socio no está activo.';
        }
        if (! TrainerOffboarding::membershipValid($member->user?->getRawOriginal('membership_end_date'))) {
            return 'Sin membresía vigente.';
        }

        return null;
    }

    /** @return list<array{id: int, full_name: string}> */
    private function candidates(Trainer $from): array
    {
        return Trainer::query()
            ->whereKeyNot($from->getKey())
            ->with('roleAssignments')
            ->orderBy('full_name')
            ->get()
            ->filter(fn (Trainer $t): bool => $t->isActive() && $t->hasPermission('members.view_assigned'))
            ->map(fn (Trainer $t): array => ['id' => (int) $t->getKey(), 'full_name' => (string) $t->full_name])
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function brief(Trainer $t): array
    {
        return ['id' => (int) $t->getKey(), 'full_name' => (string) $t->full_name, 'status' => $t->status, 'active' => $t->isActive()];
    }
}
