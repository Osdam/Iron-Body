<?php

namespace App\Services\Marketing\Ultron\Operations;

use App\Models\MarketingAgentSetting;
use App\Models\MarketingAiAction;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingMessage;
use App\Models\UltronCanarySlot;
use App\Models\UltronOperationEvent;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\MarketingManualTakeoverService;
use App\Services\Marketing\Ultron\UltronSource;
use App\Services\Marketing\WhatsappOutboxService;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LAS PLAZAS CANARIAS (Centro de Operaciones, contrato §5.1). Una plaza pertenece temporalmente a una conversación;
 * liberar solo cierra la fila: la conversación, su memoria, sus mensajes y las acciones con su sello quedan intactos.
 *
 * Concurrencia, en capas:
 *  1. el cerrojo de la conversación (`marketing:conversation:{id}`), el mismo de la ingesta y del commit, en toda
 *     acción humana y en las del sistema que no corren ya bajo él (la admisión automática corre dentro de `emit()`,
 *     que ya lo tiene: tomarlo otra vez se bloquearía contra sí misma);
 *  2. la RESERVA: `pg_advisory_xact_lock` de una clave fija en PostgreSQL (en SQLite, la transacción: un solo
 *     escritor). Dentro se cuentan las activas, se compara con la capacidad y se toma el `slot_no` libre más bajo;
 *  3. los índices únicos parciales (`ucs_conversation_active`, `ucs_slot_no_active`): la última red.
 *
 * Idempotencia: asignar, por `client_request_id` (columna única); el resto de acciones fijan un ESTADO objetivo
 * (liberar lo liberado no hace nada) y además reconocen su `client_request_id` en el historial.
 *
 * Bajar la capacidad no expulsa a nadie: bloquea las asignaciones nuevas mientras haya más ocupadas que plazas.
 */
class CanarySlots
{
    /** La clave fija del cerrojo consultivo de la reserva de plazas («ULTRON-OPS-SLOTS»). */
    public const RESERVATION_LOCK_KEY = 7_711_840_201;

    /** El cerrojo de la conversación: el de la ingesta y el commit (30 s, se espera hasta 10 s). */
    public const CONVERSATION_LOCK_SECONDS = 30;

    public const CONVERSATION_LOCK_WAIT = 10;

    public const RELEASE_MANUAL = 'manual';

    public const RELEASE_IDLE = 'idle_timeout';

    public const SUSPEND_SILENT_TURN = 'silent_turn';

    public const SUSPEND_HANDOFF = 'human_handoff';

    public const SUSPEND_MANUAL = 'manual';

    /** Un turno «en vuelo» mira eventos de los últimos 30 minutos (contrato §5.2). */
    public const IN_FLIGHT_MINUTES = 30;

    /** Bloqueos de la asignación manual (contrato §6.3). */
    public const BLOCKERS = ['closed', 'do_not_contact', 'human_takeover', 'assigned_to_human', 'already_assigned', 'capacity_full', 'over_capacity'];

    /** Avisos (exigen motivo). */
    public const WARNINGS = ['staff_review_pending'];

    public function __construct(private readonly MarketingManualTakeoverService $takeover) {}

    // ── Lectura ─────────────────────────────────────────────────────────────

    /** La fila de ajustes (o null si no se puede leer: quien llama falla cerrado). */
    public static function settings(bool $lock = false): ?MarketingAgentSetting
    {
        $q = MarketingAgentSetting::query();
        if ($lock) {
            $q->lockForUpdate();
        }

        return $q->find(MarketingAgentSwitch::ROW_ID);
    }

    public static function occupied(): int
    {
        return UltronCanarySlot::query()->active()->count();
    }

    public function findByUuid(string $uuid): UltronCanarySlot
    {
        if (! Str::isUuid($uuid)) {
            throw OperationsException::notFound('La plaza');
        }
        $plaza = UltronCanarySlot::query()->where('uuid', strtolower($uuid))->first();
        if ($plaza === null) {
            throw OperationsException::notFound('La plaza');
        }

        return $plaza;
    }

    /**
     * La elegibilidad de una conversación para una asignación MANUAL (contrato §5.1 y §6.3), con sus bloqueos y avisos.
     *
     * @return array{eligible:bool, blockers:list<string>, warnings:list<string>}
     */
    public function eligibility(MarketingConversation $conversation, ?MarketingAgentSetting $settings = null, ?int $occupied = null, ?bool $hasSlot = null): array
    {
        $settings ??= self::settings();
        $occupied ??= self::occupied();
        $capacity = (int) ($settings?->canary_capacity ?? 1);
        $hasSlot ??= UltronCanarySlot::query()->active()->where('conversation_id', $conversation->id)->exists();

        $bloqueos = [];
        if ((string) $conversation->status !== 'open') {
            $bloqueos[] = 'closed';
        }
        if ((bool) $conversation->lead?->do_not_contact) {
            $bloqueos[] = 'do_not_contact';
        }
        if ((bool) $conversation->human_takeover) {
            $bloqueos[] = 'human_takeover';
        }
        if ($conversation->assigned_to_admin_id !== null) {
            $bloqueos[] = 'assigned_to_human';
        }
        if ($hasSlot) {
            $bloqueos[] = 'already_assigned';
        }
        if (! $hasSlot) {
            if ($occupied > $capacity) {
                $bloqueos[] = 'over_capacity';
            } elseif ($occupied >= $capacity) {
                $bloqueos[] = 'capacity_full';
            }
        }

        $avisos = (bool) $conversation->staff_review_pending ? ['staff_review_pending'] : [];

        return ['eligible' => $bloqueos === [], 'blockers' => $bloqueos, 'warnings' => $avisos];
    }

    // ── Asignar ─────────────────────────────────────────────────────────────

    /**
     * Asignación MANUAL: bajo el cerrojo de la conversación y la reserva. Idempotente por `client_request_id`.
     *
     * @return array{slot:UltronCanarySlot, replayed:bool}
     *
     * @throws OperationsException 404, 409
     */
    public function assign(OperationsActor $actor, int $conversationId, bool $pinned, string $reason, string $clientRequestId): array
    {
        $clientRequestId = strtolower($clientRequestId);
        if (($previa = $this->replayedAssignment($clientRequestId, $conversationId)) !== null) {
            return ['slot' => $previa, 'replayed' => true];
        }

        $conversation = MarketingConversation::query()->with('lead')->find($conversationId);
        if ($conversation === null) {
            throw OperationsException::notFound('La conversación');
        }
        if ((string) $conversation->channel !== 'whatsapp') {
            throw OperationsException::conflict('channel_not_supported', 'Solo las conversaciones de WhatsApp pueden tener plaza canaria.');
        }

        try {
            $plaza = $this->withConversationLock($conversationId, function () use ($actor, $conversationId, $pinned, $reason, $clientRequestId): UltronCanarySlot {
                return DB::transaction(function () use ($actor, $conversationId, $pinned, $reason, $clientRequestId): UltronCanarySlot {
                    $this->reservationLock();
                    $conversation = MarketingConversation::query()->with('lead')->findOrFail($conversationId);
                    $settings = self::settings() ?? throw OperationsException::conflict('scope_unavailable', 'No se pudo leer el estado de operación. Inténtalo de nuevo.');
                    $elegibilidad = $this->eligibility($conversation, $settings);
                    if (! $elegibilidad['eligible']) {
                        throw OperationsException::conflict('slot_not_eligible', 'Esta conversación no puede recibir plaza ahora.', $elegibilidad);
                    }

                    $plaza = $this->insertSlot($conversation, UltronCanarySlot::ORIGIN_MANUAL, $pinned, $actor, $reason, $clientRequestId, null);
                    $this->event('slot.assigned', $plaza, $actor, $reason, [
                        'slot_no' => $plaza->slot_no,
                        'pinned' => $pinned,
                        'warnings' => $elegibilidad['warnings'],
                        'client_request_id' => $clientRequestId,
                    ]);
                    $actor->audit(
                        'Asignó la plaza canaria '.$plaza->slot_no.' a la conversación #'.$conversationId,
                        'ultron_canary_slot', $plaza->uuid, 'slot.assigned',
                        [['field' => 'plaza', 'from' => null, 'to' => 'conversación #'.$conversationId]],
                        ['pinned' => $pinned, 'warnings' => $elegibilidad['warnings']],
                    );

                    return $plaza;
                });
            });
        } catch (UniqueConstraintViolationException) {
            // La última red: dos reservas que se cruzaron (o un reintento con el mismo `client_request_id`).
            if (($previa = $this->replayedAssignment($clientRequestId, $conversationId)) !== null) {
                return ['slot' => $previa, 'replayed' => true];
            }
            throw OperationsException::conflict('slot_conflict', 'Otra asignación se cruzó con esta. Vuelve a cargar las plazas e inténtalo de nuevo.');
        }

        return ['slot' => $plaza, 'replayed' => false];
    }

    /**
     * Asignación AUTOMÁTICA, llamada por {@see \App\Services\Marketing\Ultron\CanaryAutoAdmission} desde `emit()`, que ya
     * corre bajo el cerrojo de la conversación: aquí solo la reserva. `$underLock` vuelve a decidir DENTRO de la reserva
     * (capacidad y tope por hora exactos) y devuelve un motivo de rechazo o null.
     *
     * @param  array<string, mixed>  $admission
     * @param  Closure(MarketingAgentSetting): ?string  $underLock
     * @return array{slot:?UltronCanarySlot, rejected:?string}
     */
    public function admitAutomatically(MarketingConversation $conversation, string $clientRequestId, array $admission, Closure $underLock): array
    {
        try {
            return DB::transaction(function () use ($conversation, $clientRequestId, $admission, $underLock): array {
                $this->reservationLock();
                $existente = UltronCanarySlot::query()->where('client_request_id', $clientRequestId)->first();
                if ($existente !== null) {
                    return ['slot' => $existente->isActive() ? $existente : null, 'rejected' => null];
                }
                $settings = self::settings();
                if ($settings === null) {
                    return ['slot' => null, 'rejected' => 'scope_unavailable'];
                }
                if (UltronCanarySlot::query()->active()->where('conversation_id', $conversation->id)->exists()) {
                    return ['slot' => null, 'rejected' => 'already_assigned'];
                }
                $motivo = $underLock($settings);
                if ($motivo !== null) {
                    return ['slot' => null, 'rejected' => $motivo];
                }

                $actor = OperationsActor::system('auto-admission');
                $plaza = $this->insertSlot($conversation, UltronCanarySlot::ORIGIN_AUTO, false, $actor, 'Admisión automática', $clientRequestId, $admission);
                $this->event('slot.auto_admitted', $plaza, $actor, 'Admisión automática', [
                    'slot_no' => $plaza->slot_no,
                    'message_id' => (string) ($admission['message_id'] ?? ''),
                ]);

                return ['slot' => $plaza, 'rejected' => null];
            });
        } catch (UniqueConstraintViolationException) {
            $existente = UltronCanarySlot::query()->where('client_request_id', $clientRequestId)->first();

            return $existente !== null
                ? ['slot' => $existente->isActive() ? $existente : null, 'rejected' => null]
                : ['slot' => null, 'rejected' => 'slot_conflict'];
        }
    }

    // ── Acciones sobre una plaza ────────────────────────────────────────────

    /** @return array{slot:UltronCanarySlot, changed:bool} */
    public function release(OperationsActor $actor, string $uuid, string $reason, string $clientRequestId): array
    {
        $plaza = $this->findByUuid($uuid);

        return $this->mutate($actor, $plaza, 'slot.released', $reason, $clientRequestId, function (UltronCanarySlot $p) use ($actor, $reason): bool {
            if (! $p->isActive()) {
                return false;
            }
            $this->close($p, $actor, self::RELEASE_MANUAL, $reason);

            return true;
        }, 'Liberó la plaza canaria');
    }

    /** @return array{slot:UltronCanarySlot, changed:bool} */
    public function pin(OperationsActor $actor, string $uuid, bool $pinned, string $reason, string $clientRequestId): array
    {
        $plaza = $this->findByUuid($uuid);

        return $this->mutate($actor, $plaza, $pinned ? 'slot.pinned' : 'slot.unpinned', $reason, $clientRequestId, function (UltronCanarySlot $p) use ($pinned): bool {
            $this->requireActive($p);
            if ((bool) $p->pinned === $pinned) {
                return false;
            }
            $p->forceFill(['pinned' => $pinned, 'version' => (int) $p->version + 1])->save();

            return true;
        }, $pinned ? 'Fijó la plaza canaria' : 'Quitó la fijación de la plaza canaria');
    }

    /** @return array{slot:UltronCanarySlot, changed:bool} */
    public function suspend(OperationsActor $actor, string $uuid, string $reason, string $clientRequestId): array
    {
        $plaza = $this->findByUuid($uuid);

        return $this->mutate($actor, $plaza, 'slot.suspended', $reason, $clientRequestId, function (UltronCanarySlot $p): bool {
            $this->requireActive($p);
            if ($p->suspended_at !== null) {
                return false;
            }
            $p->forceFill(['suspended_at' => now(), 'suspend_reason' => self::SUSPEND_MANUAL, 'version' => (int) $p->version + 1])->save();

            return true;
        }, 'Suspendió la plaza canaria');
    }

    /**
     * Reanudar. Una plaza que suspendió el VIGÍA (`silent_turn`) no se reanuda mientras él siga viendo huérfanos de esa
     * conversación en su ventana: en su pasada siguiente la volvería a suspender (la misma regla que soltar el freno).
     *
     * @return array{slot:UltronCanarySlot, changed:bool}
     *
     * @throws OperationsException 409 `orphans_in_window`
     */
    public function resume(OperationsActor $actor, string $uuid, string $reason, string $clientRequestId): array
    {
        $plaza = $this->findByUuid($uuid);

        return $this->mutate($actor, $plaza, 'slot.resumed', $reason, $clientRequestId, function (UltronCanarySlot $p): bool {
            $this->requireActive($p);
            if ($p->suspended_at === null) {
                return false;
            }
            if ($p->suspend_reason === self::SUSPEND_SILENT_TURN) {
                // Resuelto al usarlo (no en el constructor): SilentTurns arrastra el motor de decisión.
                $huerfanos = app(SilentTurns::class)->inWatchdogWindow()->where('conversation_id', (int) $p->conversation_id);
                if ($huerfanos->isNotEmpty()) {
                    throw OperationsException::conflict('orphans_in_window', 'El vigía todavía ve turnos sin desenlace de esta conversación en su ventana: si se reanuda ahora, el vigía la volvería a suspender.', [
                        'orphans' => $huerfanos->count(),
                        'message_ids' => $huerfanos->pluck('message_id')->take(20)->values()->all(),
                    ]);
                }
            }
            $p->forceFill(['suspended_at' => null, 'suspend_reason' => null, 'version' => (int) $p->version + 1])->save();

            return true;
        }, 'Reanudó la plaza canaria');
    }

    /**
     * Derivar a una persona: el relevo EXISTENTE ({@see MarketingManualTakeoverService::takeover()}) y la plaza queda
     * suspendida con el motivo `human_handoff`. El relevo va primero y fuera del cerrojo de la conversación (el relevo
     * toma el suyo propio desde el bloque A): la atención humana es lo prioritario y, aunque la suspensión fallara,
     * con el relevo puesto ULTRON ya no atiende esa conversación.
     *
     * @return array{slot:UltronCanarySlot, changed:bool}
     */
    public function handoff(OperationsActor $actor, string $uuid, string $reason, string $clientRequestId): array
    {
        $plaza = $this->findByUuid($uuid);
        $this->requireActive($plaza);
        if (($previo = $this->replayedAction($plaza, 'slot.handoff', $clientRequestId)) !== null) {
            return ['slot' => $previo, 'changed' => false];
        }

        $conversation = MarketingConversation::query()->findOrFail($plaza->conversation_id);
        $yaEnRelevo = (bool) $conversation->human_takeover;
        if (! $yaEnRelevo) {
            $this->takeover->takeover($conversation, $actor->adminId(), mb_substr($reason, 0, 500));
        }

        return $this->mutate($actor, $plaza, 'slot.handoff', $reason, $clientRequestId, function (UltronCanarySlot $p) use ($yaEnRelevo): bool {
            $this->requireActive($p);
            $cambio = ! $yaEnRelevo;
            if ($p->suspended_at === null || $p->suspend_reason !== self::SUSPEND_HANDOFF) {
                $p->forceFill(['suspended_at' => $p->suspended_at ?? now(), 'suspend_reason' => self::SUSPEND_HANDOFF, 'version' => (int) $p->version + 1])->save();
                $cambio = true;
            }

            return $cambio;
        }, 'Derivó a una persona la conversación de la plaza canaria');
    }

    // ── Sistema: vigía e inactividad ────────────────────────────────────────

    /**
     * El vigía (contrato §5.3): un turno mudo SUSPENDE la plaza de su conversación (`silent_turn`). Idempotente: una
     * plaza ya suspendida no cambia. Bajo el cerrojo de la conversación; si está ocupado, lo intentará en la pasada
     * siguiente.
     *
     * @param  array<string, mixed>  $evidence  ids, nunca contenido
     */
    public function suspendForSilentTurn(int $conversationId, array $evidence): ?UltronCanarySlot
    {
        try {
            return $this->withConversationLock($conversationId, function () use ($conversationId, $evidence): ?UltronCanarySlot {
                return DB::transaction(function () use ($conversationId, $evidence): ?UltronCanarySlot {
                    $plaza = UltronCanarySlot::query()->active()->where('conversation_id', $conversationId)->lockForUpdate()->first();
                    if ($plaza === null || $plaza->suspended_at !== null) {
                        return null;
                    }
                    $plaza->forceFill(['suspended_at' => now(), 'suspend_reason' => self::SUSPEND_SILENT_TURN, 'version' => (int) $plaza->version + 1])->save();
                    $this->event('slot.suspended', $plaza, OperationsActor::system('ultron:turn-watchdog'), self::SUSPEND_SILENT_TURN, $evidence);

                    return $plaza;
                });
            }, 5);
        } catch (OperationsException) {
            // El cerrojo está ocupado (un turno en curso): la plaza se suspende en la pasada siguiente del vigía.
            return null;
        }
    }

    /**
     * ¿Hay un turno EN VUELO en esta conversación? Eventos `pending`/`processing`/`sent` sin desenlace en los últimos
     * 30 minutos, o salientes de la IA en cola o enviándose (contrato §5.2). Ante la duda, sí: no se libera.
     */
    public function turnInFlight(int $conversationId): bool
    {
        $eventos = MarketingAutomationEvent::query()
            ->where('event_type', MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED)
            ->where('conversation_id', $conversationId)
            ->whereIn('status', [MarketingAutomationEvent::STATUS_PENDING, 'processing', MarketingAutomationEvent::STATUS_SENT])
            ->where('created_at', '>=', now()->subMinutes(self::IN_FLIGHT_MINUTES))
            ->whereNotNull('message_id')
            ->pluck('message_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($eventos !== []) {
            $conDesenlace = MarketingAiAction::query()
                ->where('source_type', UltronSource::INBOUND_MESSAGE)
                ->whereIn('source_event_id', $eventos)
                ->pluck('source_event_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->all();
            if (array_diff($eventos, $conDesenlace) !== []) {
                return true;
            }
        }

        return MarketingMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->where('sender_type', MarketingMessage::SENDER_AI)
            ->whereIn('status', [WhatsappOutboxService::STATUS_QUEUED, WhatsappOutboxService::STATUS_FAILED])
            ->exists();
    }

    /** Desde cuándo cuenta la inactividad: `max(last_inbound_at, assigned_at)`. Los salientes no cuentan. */
    public static function idleSince(UltronCanarySlot $slot, ?MarketingConversation $conversation): \Carbon\CarbonInterface
    {
        $asignada = $slot->assigned_at ?? now();
        $entrante = $conversation?->last_inbound_at;

        return ($entrante !== null && $entrante->greaterThan($asignada)) ? $entrante : $asignada;
    }

    /**
     * Libera por inactividad (contrato §5.2), bajo el cerrojo de la conversación, volviendo a comprobarlo todo dentro:
     * nunca una fijada, nunca con un turno en vuelo. Devuelve si la liberó.
     */
    public function releaseIfIdle(int $slotId, int $idleMinutes): bool
    {
        $plaza = UltronCanarySlot::query()->find($slotId);
        if ($plaza === null || ! $plaza->isActive() || $plaza->pinned) {
            return false;
        }

        try {
            return $this->withConversationLock((int) $plaza->conversation_id, function () use ($slotId, $idleMinutes): bool {
                return DB::transaction(function () use ($slotId, $idleMinutes): bool {
                    $plaza = UltronCanarySlot::query()->whereKey($slotId)->lockForUpdate()->first();
                    if ($plaza === null || ! $plaza->isActive() || $plaza->pinned) {
                        return false;
                    }
                    $conversation = MarketingConversation::query()->find($plaza->conversation_id);
                    $desde = self::idleSince($plaza, $conversation);
                    if ($desde->greaterThan(now()->subMinutes(max(1, $idleMinutes)))) {
                        return false;
                    }
                    if ($this->turnInFlight((int) $plaza->conversation_id)) {
                        return false;
                    }

                    $sistema = OperationsActor::system('ultron:release-idle-slots');
                    $this->close($plaza, $sistema, self::RELEASE_IDLE, null);
                    $this->event('slot.released', $plaza, $sistema, self::RELEASE_IDLE, [
                        'idle_since' => $desde->toIso8601String(),
                        'idle_minutes' => $idleMinutes,
                    ]);

                    return true;
                });
            }, 2);
        } catch (OperationsException) {
            // Cerrojo ocupado: hay actividad en la conversación ahora mismo; se mira en la pasada siguiente.
            return false;
        }
    }

    /** Marca UNA vez la ocupación prolongada, con su evento. */
    public function warnLongOccupancy(int $slotId): bool
    {
        return DB::transaction(function () use ($slotId): bool {
            $plaza = UltronCanarySlot::query()->whereKey($slotId)->lockForUpdate()->first();
            if ($plaza === null || ! $plaza->isActive() || $plaza->long_occupancy_warned_at !== null) {
                return false;
            }
            $plaza->forceFill(['long_occupancy_warned_at' => now()])->save();
            $this->event('slot.long_occupancy', $plaza, OperationsActor::system('ultron:release-idle-slots'), 'long_occupancy', [
                'assigned_at' => $plaza->assigned_at?->toIso8601String(),
            ]);

            return true;
        });
    }

    // ── Internos ────────────────────────────────────────────────────────────

    /**
     * El cerrojo consultivo de la reserva, dentro de la transacción de quien llama. En SQLite no hay cerrojos
     * consultivos: la transacción ya serializa a los escritores.
     */
    public function reservationLock(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(?)', [self::RESERVATION_LOCK_KEY]);
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $fn
     * @return T
     *
     * @throws OperationsException 409 `conversation_busy` si el cerrojo no llega a tiempo
     */
    public function withConversationLock(int $conversationId, Closure $fn, int $wait = self::CONVERSATION_LOCK_WAIT): mixed
    {
        try {
            return Cache::lock('marketing:conversation:'.$conversationId, self::CONVERSATION_LOCK_SECONDS)->block($wait, $fn);
        } catch (LockTimeoutException) {
            throw OperationsException::conflict('conversation_busy', 'La conversación está procesando un turno ahora mismo. Inténtalo en unos segundos.');
        }
    }

    /** @param  array<string, mixed>|null  $admission */
    private function insertSlot(MarketingConversation $conversation, string $origin, bool $pinned, OperationsActor $actor, ?string $reason, string $clientRequestId, ?array $admission): UltronCanarySlot
    {
        $usados = UltronCanarySlot::query()->active()->pluck('slot_no')->map(fn ($n) => (int) $n)->all();
        $numero = null;
        for ($n = 1; $n <= UltronCanarySlot::MAX_SLOTS; $n++) {
            if (! in_array($n, $usados, true)) {
                $numero = $n;
                break;
            }
        }
        if ($numero === null) {
            throw OperationsException::conflict('capacity_full', 'No quedan plazas libres.');
        }

        return UltronCanarySlot::query()->create([
            'uuid' => (string) Str::uuid(),
            'slot_no' => $numero,
            'conversation_id' => (int) $conversation->id,
            'lead_id' => $conversation->lead_id,
            'origin' => $origin,
            'pinned' => $pinned,
            'assigned_by_type' => $actor->type,
            'assigned_by_admin_id' => $actor->adminId(),
            'assigned_by_name' => $actor->name,
            'assigned_at' => now(),
            'reason' => $reason === null ? null : mb_substr($reason, 0, 500),
            'admission' => $admission,
            'client_request_id' => $clientRequestId,
            'version' => 0,
        ]);
    }

    private function close(UltronCanarySlot $plaza, OperationsActor $actor, string $reason, ?string $note): void
    {
        $plaza->forceFill([
            'released_at' => now(),
            'released_by_type' => $actor->type,
            'released_by_admin_id' => $actor->adminId(),
            'released_by_name' => $actor->name,
            'release_reason' => $reason,
            'release_note' => $note === null ? null : mb_substr($note, 0, 500),
            'version' => (int) $plaza->version + 1,
        ])->save();
    }

    /**
     * Una acción humana sobre una plaza: cerrojo de la conversación, transacción con la fila bloqueada, el cambio, su
     * evento y su auditoría. Si el estado ya era el pedido, no escribe nada (`changed: false`).
     *
     * @param  Closure(UltronCanarySlot): bool  $change
     * @return array{slot:UltronCanarySlot, changed:bool}
     */
    private function mutate(OperationsActor $actor, UltronCanarySlot $plaza, string $event, string $reason, string $clientRequestId, Closure $change, string $summary): array
    {
        $clientRequestId = strtolower($clientRequestId);
        if (($previo = $this->replayedAction($plaza, $event, $clientRequestId)) !== null) {
            return ['slot' => $previo, 'changed' => false];
        }

        return $this->withConversationLock((int) $plaza->conversation_id, function () use ($actor, $plaza, $event, $reason, $clientRequestId, $change, $summary): array {
            return DB::transaction(function () use ($actor, $plaza, $event, $reason, $clientRequestId, $change, $summary): array {
                $fila = UltronCanarySlot::query()->whereKey($plaza->id)->lockForUpdate()->firstOrFail();
                if (! $change($fila)) {
                    return ['slot' => $fila, 'changed' => false];
                }
                $this->event($event, $fila, $actor, $reason, ['client_request_id' => $clientRequestId, 'slot_no' => (int) $fila->slot_no]);
                $actor->audit($summary.' '.$fila->slot_no.' (conversación #'.$fila->conversation_id.')', 'ultron_canary_slot', $fila->uuid, $event);

                return ['slot' => $fila, 'changed' => true];
            });
        });
    }

    private function requireActive(UltronCanarySlot $plaza): void
    {
        if (! $plaza->isActive()) {
            throw OperationsException::conflict('slot_released', 'La plaza ya está liberada.');
        }
    }

    /** @param  array<string, mixed>  $data */
    private function event(string $event, UltronCanarySlot $plaza, OperationsActor $actor, ?string $reason, array $data = []): void
    {
        UltronOperationEvent::record(
            $event,
            OperationsState::modeLabel(self::settings()),
            (int) $plaza->id,
            (int) $plaza->conversation_id,
            $actor->type,
            $actor->adminId(),
            $actor->name,
            $reason === null ? null : mb_substr($reason, 0, 500),
            $data,
        );
    }

    private function replayedAssignment(string $clientRequestId, int $conversationId): ?UltronCanarySlot
    {
        $previa = UltronCanarySlot::query()->where('client_request_id', $clientRequestId)->first();
        if ($previa === null) {
            return null;
        }
        if ((int) $previa->conversation_id !== $conversationId) {
            throw OperationsException::conflict('client_request_reused', 'Ese identificador de petición ya se usó para otra operación. Vuelve a intentarlo desde el CRM.');
        }

        return $previa;
    }

    /** El mismo `client_request_id` ya hizo esta acción sobre esta plaza: devuelve la plaza tal como está. */
    private function replayedAction(UltronCanarySlot $plaza, string $event, string $clientRequestId): ?UltronCanarySlot
    {
        $clientRequestId = strtolower($clientRequestId);
        $eventos = UltronOperationEvent::query()
            ->where('slot_id', $plaza->id)
            ->where('actor_type', OperationsActor::TYPE_ADMIN)
            ->get(['event', 'data']);
        foreach ($eventos as $e) {
            if (($e->data['client_request_id'] ?? null) === $clientRequestId) {
                if ($e->event !== $event) {
                    throw OperationsException::conflict('client_request_reused', 'Ese identificador de petición ya se usó para otra operación. Vuelve a intentarlo desde el CRM.');
                }

                return $plaza->fresh() ?? $plaza;
            }
        }

        return null;
    }
}
