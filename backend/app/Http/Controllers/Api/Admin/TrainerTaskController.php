<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\RoutineCompletion;
use App\Models\Trainer;
use App\Models\TrainerTask;
use App\Services\Trainer\TrainerTaskHandover;
use App\Services\TrainerTaskService;
use App\Support\Access\AdminActor;
use Illuminate\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Tareas/alertas del entrenador humano para el CRM (Angular).
 *
 * NOTA DE SEGURIDAD: sigue el patrón actual del CRM, donde las rutas /admin/*
 * NO llevan middleware de auth propio (lo protege la capa de red/front del CRM).
 * Los entrenadores TODAVÍA no tienen login propio en el backend, por eso el
 * consumo principal es el CRM/admin (no la app). Cuando exista auth de
 * entrenador, estos endpoints pueden reutilizarse scoping por trainer_id.
 */
class TrainerTaskController extends Controller
{
    public function __construct(private readonly TrainerTaskService $service) {}

    /** GET /api/admin/trainers/{trainer}/tasks?status=&priority=&per_page= */
    public function index(Request $request, Trainer $trainer): JsonResponse
    {
        $status = $request->query('status');     // pending|seen|done|dismissed
        $priority = $request->query('priority');  // low|normal|high
        $origin = $request->query('origin');      // generated|transferred (vacío = todas)
        $perPage = (int) $request->query('per_page', 20);
        $perPage = max(1, min($perPage, 100));

        $query = TrainerTask::query()
            ->with('member:id,full_name')
            ->where('trainer_id', $trainer->id);

        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }
        if (is_string($priority) && $priority !== '') {
            $query->where('priority', $priority);
        }
        // Procedencia VERIFICABLE: solo es «transferida» la que guarda de quién
        // venía (la entrega de tareas lo escribe en la propia tarea).
        if ($origin === 'transferred') {
            $query->whereNotNull('metadata->reassigned_from');
        } elseif ($origin === 'generated') {
            $query->whereNull('metadata->reassigned_from');
        }

        // Orden: prioridad (high→low) y luego más recientes.
        $page = $query
            ->orderByRaw("CASE priority WHEN 'high' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END")
            ->latest('created_at')
            ->paginate($perPage);

        return response()->json([
            'ok' => true,
            'data' => $this->withContext(collect($page->items()), $trainer),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Añade a cada tarea lo que el CRM necesita para leerla bien, sin inventar:
     *  - `origin` y `transfer`: de quién venía, cuándo, quién y por qué, SOLO si
     *    la tarea lo guarda (`reassigned_from`); si no, es generada y sin anterior.
     *  - `last_workout_at` (en «sin entrenamientos»): el último entrenamiento
     *    REGISTRADO en la app (routine_completions, lo mismo que mira el
     *    detector), o null si no hay ninguno. No es la asistencia al gimnasio.
     *
     * @param  \Illuminate\Support\Collection<int, TrainerTask>  $tasks
     * @return list<array<string, mixed>>
     */
    private function withContext(\Illuminate\Support\Collection $tasks, Trainer $trainer): array
    {
        $fromIds = $tasks->map(fn (TrainerTask $t) => $t->metadata['reassigned_from'] ?? null)->filter()->unique();
        $names = Trainer::query()->whereIn('id', $fromIds->push($trainer->id)->all())->pluck('full_name', 'id');
        $workoutMembers = $tasks->where('type', 'workout.missed')->pluck('member_id')->filter()->unique()->values();
        $lastWorkout = $workoutMembers->isEmpty() ? collect() : RoutineCompletion::query()
            ->whereIn('member_id', $workoutMembers)
            ->groupBy('member_id')
            ->selectRaw('member_id, MAX(completed_at) AS last_at')
            ->pluck('last_at', 'member_id');

        return $tasks->map(function (TrainerTask $t) use ($names, $lastWorkout, $trainer): array {
            $meta = $t->metadata ?? [];
            $from = isset($meta['reassigned_from']) ? (int) $meta['reassigned_from'] : null;
            $out = [
                ...$t->toPublicArray(),
                'origin' => $from !== null ? 'transferred' : 'generated',
                'transfer' => $from !== null ? [
                    'from' => ['id' => $from, 'name' => $names[$from] ?? null],
                    'to' => ['id' => (int) $t->trainer_id, 'name' => $names[$t->trainer_id] ?? $trainer->full_name],
                    'at' => $meta['reassigned_at'] ?? null,
                    'by' => $meta['reassigned_by'] ?? null,
                    'reason' => $meta['handover_reason'] ?? null,
                    'operation' => $meta['handover_operation'] ?? null,
                ] : null,
            ];
            if ($t->type === 'workout.missed') {
                $last = $lastWorkout[$t->member_id] ?? null;
                $out['last_workout_at'] = $last ? Carbon::parse($last)->toIso8601String() : null;
            }

            return $out;
        })->values()->all();
    }

    /** GET /api/admin/trainers/{trainer}/tasks/unread-count */
    public function unreadCount(Trainer $trainer): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'pending' => $this->service->pendingCountForTrainer($trainer->id),
        ]);
    }

    /** POST /api/admin/trainer-tasks/{id}/seen */
    public function seen(int $id): JsonResponse
    {
        return $this->respond($this->service->markSeen($id));
    }

    /** POST /api/admin/trainer-tasks/{id}/complete */
    public function complete(int $id): JsonResponse
    {
        return $this->respond($this->service->markDone($id));
    }

    /** POST /api/admin/trainer-tasks/{id}/dismiss — motivo opcional («ya no aplica porque…»). */
    public function dismiss(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        return $this->respond($this->service->markDismissed($id, null, $data['reason'] ?? null, AdminActor::label($request)));
    }

    /** GET /api/admin/trainers/{trainer}/tasks/handover — qué pasaría con sus tareas abiertas (solo lee). */
    public function handoverPreview(Trainer $trainer, TrainerTaskHandover $handover): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $handover->preview($trainer)]);
    }

    /** POST /api/admin/trainers/{trainer}/tasks/handover — reasigna o cierra con motivo; idempotente. */
    public function handover(Request $request, Trainer $trainer, TrainerTaskHandover $handover): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:300'],
            'operation_id' => ['required', 'uuid'],
        ]);

        return response()->json(['ok' => true, 'data' => $handover->execute(
            $trainer,
            trim($data['reason']),
            Str::lower($data['operation_id']),
            $request,
        )]);
    }

    /** GET /api/admin/members/{member}/coach-timeline — historial coach del miembro. */
    public function memberTimeline(Member $member): JsonResponse
    {
        $tasks = TrainerTask::query()
            ->where('member_id', $member->id)
            ->latest('created_at')
            ->limit(100)
            ->get()
            ->map(fn (TrainerTask $t) => $t->toPublicArray())
            ->all();

        return response()->json([
            'ok' => true,
            'member_id' => $member->id,
            'data' => $tasks,
        ]);
    }

    private function respond(?TrainerTask $task): JsonResponse
    {
        if ($task === null) {
            return response()->json(['ok' => false, 'message' => 'Tarea no encontrada.'], 404);
        }

        return response()->json(['ok' => true, 'data' => $task->toPublicArray()]);
    }
}
