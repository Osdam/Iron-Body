<?php

namespace App\Services\Trainer;

use App\Models\MemberTrainerAssignment;
use App\Models\Trainer;
use App\Models\TrainerAuditLog;
use App\Models\TrainerTask;
use App\Support\Access\AdminActor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Entrega de las tareas de seguimiento abiertas de un entrenador tras una
 * transferencia de socios o una baja. Reutiliza `trainer_tasks`: no borra nada,
 * no marca nada como «hecho» y deja en cada tarea de dónde viene y por qué.
 *
 * Para cada tarea ABIERTA (pendiente o vista) del entrenador:
 *  - Si el socio ya es de OTRO entrenador activo (se transfirió), la tarea más
 *    reciente de cada tipo pasa a ese entrenador (`reassign`): es el
 *    seguimiento vigente. Las anteriores del mismo tipo son avisos diarios ya
 *    superados y se descartan con ese motivo (`superseded`). Si el nuevo
 *    entrenador ya tiene una abierta igual, no se duplica: se descarta.
 *  - Si el entrenador está dado de baja y el socio sigue a su nombre (o sin
 *    entrenador), nadie va a atenderla: se descarta con el motivo (`retired`).
 *  - Si el entrenador está activo y el socio sigue con él, no se toca.
 * Nunca toca `receivable_due`: es una deuda (financiero), no un seguimiento.
 *
 * Primero la vista previa (solo lee); ejecutarla exige motivo y un
 * `operation_id`, y es idempotente: repetirla devuelve el mismo comprobante.
 */
class TrainerTaskHandover
{
    public const EVENT = 'trainer.tasks_handover';

    /** Tipos que no son seguimiento operativo y no se tocan aquí. */
    private const EXCLUDED_TYPES = ['receivable_due'];

    public function __construct(private readonly TrainerAuditService $audit) {}

    /** @return array<string, mixed> */
    public function preview(Trainer $trainer): array
    {
        $plan = $this->plan($trainer);

        return [
            'trainer' => ['id' => (int) $trainer->getKey(), 'full_name' => $trainer->full_name, 'active' => $trainer->isActive()],
            'open_tasks' => $plan['open'],
            'reassign' => $this->summarize($plan['reassign'], true),
            'superseded' => $this->summarize($plan['superseded']),
            'retired' => $this->summarize($plan['retired']),
            'untouched' => $plan['untouched'],
        ];
    }

    /** @return array<string, mixed> comprobante */
    public function execute(Trainer $trainer, string $reason, string $operationId, Request $request): array
    {
        return DB::transaction(function () use ($trainer, $reason, $operationId, $request): array {
            $trainer = Trainer::query()->whereKey($trainer->getKey())->lockForUpdate()->firstOrFail();

            $previous = TrainerAuditLog::query()
                ->where('event', self::EVENT)
                ->where('metadata->operation_id', $operationId)
                ->first();
            if ($previous !== null) {
                return [...($previous->metadata['receipt'] ?? []), 'replayed' => true];
            }

            $plan = $this->plan($trainer, lock: true);
            $now = now();
            $by = AdminActor::label($request);
            $stamp = fn (TrainerTask $t, array $extra) => array_filter([...($t->metadata ?? []), ...$extra], fn ($v) => $v !== null);

            foreach ($plan['reassign'] as [$task, $toId]) {
                $task->update([
                    'trainer_id' => $toId,
                    // El nuevo entrenador no la ha visto: vuelve a pendiente.
                    'status' => TrainerTask::STATUS_PENDING,
                    'seen_at' => null,
                    'metadata' => $stamp($task, [
                        'reassigned_from' => (int) $trainer->getKey(),
                        'reassigned_at' => $now->toIso8601String(),
                        'reassigned_by' => $by,
                        'handover_operation' => $operationId,
                        'handover_reason' => $reason,
                    ]),
                ]);
            }
            foreach (['superseded' => $plan['superseded'], 'retired' => $plan['retired']] as $kind => $tasks) {
                $why = $kind === 'superseded'
                    ? 'Aviso superado por uno más reciente al entregar el seguimiento. '.$reason
                    : 'El entrenador está dado de baja y el socio no tiene quien lo atienda. '.$reason;
                foreach ($tasks as $task) {
                    $task->update([
                        'status' => TrainerTask::STATUS_DISMISSED,
                        'seen_at' => $task->seen_at ?? $now,
                        'metadata' => $stamp($task, [
                            'dismiss_reason' => mb_substr($why, 0, 500),
                            'dismissed_by' => $by,
                            'dismissed_at' => $now->toIso8601String(),
                            'handover_operation' => $operationId,
                            'handover_kind' => $kind,
                        ]),
                    ]);
                }
            }

            $receipt = [
                'operation_id' => $operationId,
                'trainer' => ['id' => (int) $trainer->getKey(), 'full_name' => $trainer->full_name],
                'reason' => $reason,
                'executed_at' => $now->toIso8601String(),
                'admin' => ['id' => AdminActor::id($request), 'name' => $by],
                'reassigned' => count($plan['reassign']),
                'superseded' => count($plan['superseded']),
                'retired' => count($plan['retired']),
                'untouched' => $plan['untouched'],
                'reassigned_to' => collect($plan['reassign'])->countBy(fn ($pair) => $pair[1])->all(),
            ];
            $this->audit->record(self::EVENT, $trainer, TrainerAuditLog::ACTOR_ADMIN, AdminActor::id($request), [
                'operation_id' => $operationId,
                'receipt' => $receipt,
            ], $request);

            return [...$receipt, 'replayed' => false];
        });
    }

    /**
     * @return array{open:int, untouched:int, reassign:list<array{0:TrainerTask,1:int}>, superseded:list<TrainerTask>, retired:list<TrainerTask>}
     */
    private function plan(Trainer $trainer, bool $lock = false): array
    {
        $tasks = TrainerTask::query()
            ->where('trainer_id', $trainer->getKey())
            ->whereIn('status', TrainerTask::OPEN_STATUSES)
            ->whereNotIn('type', self::EXCLUDED_TYPES)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get();

        $memberIds = $tasks->pluck('member_id')->filter()->unique()->values();
        $current = MemberTrainerAssignment::query()
            ->whereIn('member_id', $memberIds)
            ->where('status', MemberTrainerAssignment::STATUS_ACTIVE)
            ->pluck('trainer_id', 'member_id');
        $activeTrainers = Trainer::query()
            ->whereIn('id', $current->values()->unique())
            ->get()
            ->filter(fn (Trainer $t) => $t->isActive())
            ->keyBy('id');
        // Lo que ya tiene abierto el entrenador actual, para no duplicar.
        $alreadyOpen = TrainerTask::query()
            ->whereIn('member_id', $memberIds)
            ->whereIn('status', TrainerTask::OPEN_STATUSES)
            ->where('trainer_id', '!=', $trainer->getKey())
            ->get(['trainer_id', 'member_id', 'type'])
            ->map(fn (TrainerTask $t) => $t->trainer_id.':'.$t->member_id.':'.$t->type)
            ->flip();

        $reassign = [];
        $superseded = [];
        $retired = [];
        $untouched = 0;
        $taken = [];
        foreach ($tasks as $task) {
            $to = $task->member_id !== null ? $current->get($task->member_id) : null;
            if ($to !== null && (int) $to !== (int) $trainer->getKey() && $activeTrainers->has($to)) {
                $key = $to.':'.$task->member_id.':'.$task->type;
                if (! isset($taken[$key]) && ! $alreadyOpen->has($key)) {
                    $reassign[] = [$task, (int) $to];   // la más reciente de su tipo
                    $taken[$key] = true;
                } else {
                    $superseded[] = $task;
                }
            } elseif (! $trainer->isActive()) {
                $retired[] = $task;
            } else {
                $untouched++;
            }
        }

        return ['open' => $tasks->count(), 'untouched' => $untouched, 'reassign' => $reassign, 'superseded' => $superseded, 'retired' => $retired];
    }

    /** @param  list<mixed>  $items @return array<string, mixed> */
    private function summarize(array $items, bool $pairs = false): array
    {
        $tasks = collect($items)->map(fn ($i) => $pairs ? $i[0] : $i);
        $out = [
            'count' => $tasks->count(),
            'by_type' => $tasks->countBy('type')->sortDesc()->all(),
            'members' => $tasks->pluck('member_id')->filter()->unique()->count(),
        ];
        if ($pairs) {
            $names = Trainer::query()->whereIn('id', collect($items)->pluck(1)->unique())->pluck('full_name', 'id');
            $out['to'] = collect($items)->countBy(fn ($i) => $i[1])
                ->map(fn (int $n, int $id) => ['id' => $id, 'full_name' => $names[$id] ?? null, 'count' => $n])
                ->values()->all();
        }

        return $out;
    }
}
