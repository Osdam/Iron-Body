<?php

namespace App\Services\Marketing\Ultron\Operations;

use App\Models\MarketingAgentSetting;
use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\UltronAbort;
use App\Models\UltronCanarySlot;
use App\Models\UltronOperationApproval;
use App\Models\UltronOperationEvent;
use App\Services\Marketing\Ultron\ScopeDecision;
use App\Services\Marketing\Ultron\UltronScope;
use App\Services\Marketing\Ultron\UltronSource;
use App\Services\Observability\ChannelLog;
use App\Services\UltronOperations\StudioReadingsBridge;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * LO QUE VE EL CRM del Centro de Operaciones (contrato §6.1–§6.4), con datos REALES. Un indicador que no se puede
 * leer va a `health.unavailable` y su valor queda en null: nunca se inventa. Sin teléfonos completos ni textos de
 * mensajes: el nombre de pila con la inicial del apellido y las 4 últimas cifras.
 */
class OperationsReadModel
{
    public const SLOTS_PER_PAGE = 20;

    public const EVENTS_PER_PAGE = 50;

    public const CANDIDATES_LIMIT = 20;

    /** Los tipos de búsqueda de candidatas ({@see candidateSearchType()}): lo único que se registra de una búsqueda. */
    public const SEARCH_ID = 'id';

    public const SEARCH_LAST4 = 'last4';

    public const SEARCH_NAME = 'name';

    /** «Por vencer»: menos de una hora para su liberación por inactividad. */
    public const EXPIRING_SOON_MINUTES = 60;

    public function __construct(
        private readonly UltronScope $scope,
        private readonly SilentTurns $silentTurns,
        private readonly OperationsMetrics $metrics,
        private readonly CanarySlots $slots,
        private readonly StudioReadingsBridge $studio,
    ) {}

    // ── §6.1 ────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function overview(OperationsActor $actor): array
    {
        $noDisponible = [];
        $ajustes = null;
        try {
            $ajustes = CanarySlots::settings();
        } catch (Throwable) {
            $noDisponible[] = 'settings';
        }
        if ($ajustes === null && ! in_array('settings', $noDisponible, true)) {
            $noDisponible[] = 'settings';
        }

        $efectivo = $this->safe(fn () => $this->scope->effectiveMode(), ScopeDecision::MODE_UNAVAILABLE, 'mode', $noDisponible);

        return [
            'mode' => [
                'effective' => $efectivo,
                'scope' => $ajustes?->scope ?? MarketingAgentSetting::SCOPE_CANARY,
                'paused' => (bool) $ajustes?->paused,
                'ceiling_enabled' => $this->scope->ceilingEnabled(),
                'general_active' => $ajustes !== null && OperationsState::generalActive($ajustes),
            ],
            'brake' => $this->safe(fn () => $this->brake($actor), ['engaged' => null, 'reason' => null, 'engaged_at' => null, 'engaged_by' => null, 'pending_release' => null], 'brake', $noDisponible),
            'versions' => $this->versions(),
            'settings' => $this->settings($ajustes),
            'slots' => $this->safe(fn () => $this->slotSummary($ajustes), null, 'slots', $noDisponible),
            'counters_24h' => $this->safe(fn () => $this->metrics->counters(now()->subDay()), null, 'counters_24h', $noDisponible),
            'health' => $this->health($noDisponible),
            'can' => [
                'view' => $actor->can('ultron.operations_view'),
                'manage' => $actor->can('ultron.operations_manage'),
                'brake_engage' => $actor->can('ultron.brake_engage'),
                'brake_release' => $actor->can('ultron.brake_release'),
                'mode_general' => $actor->can('ultron.mode_general'),
                'pause' => $actor->can('ultron.operations_manage') || $actor->can('marketing.agent.manage'),
                'me_admin_id' => $actor->adminId(),
            ],
            'generated_at' => now()->utc()->toIso8601ZuluString(),
        ];
    }

    /** @return array<string, mixed> */
    public function settings(?MarketingAgentSetting $ajustes): array
    {
        return [
            'operations_version' => (int) ($ajustes?->operations_version ?? 0),
            'canary_capacity' => (int) ($ajustes?->canary_capacity ?? 1),
            'canary_auto_assign' => (bool) $ajustes?->canary_auto_assign,
            'canary_auto_max_per_hour' => (int) ($ajustes?->canary_auto_max_per_hour ?? 5),
            'canary_auto_recent_hours' => (int) ($ajustes?->canary_auto_recent_hours ?? 72),
            'canary_idle_minutes' => (int) ($ajustes?->canary_idle_minutes ?? 1440),
            'canary_long_occupancy_minutes' => (int) ($ajustes?->canary_long_occupancy_minutes ?? 4320),
            'human_cooldown_minutes' => (int) ($ajustes?->human_cooldown_minutes ?? 1440),
            'general_recency_minutes' => (int) ($ajustes?->general_recency_minutes ?? 15),
            'general_budget_turns_per_hour' => $ajustes?->general_budget_turns_per_hour,
            'general_budget_turns_per_day' => $ajustes?->general_budget_turns_per_day,
            'general_descent_thresholds' => is_array($ajustes?->general_descent_thresholds) ? OperationsState::normalizeThresholds($ajustes->general_descent_thresholds) : null,
        ];
    }

    /**
     * `pending_release` tiene EXACTAMENTE la forma de cada elemento de `GET approvals` ({@see presentApproval()}): el
     * CRM la decide con los mismos datos (clase, estado, quién pidió, si esta persona puede decidir o cancelar).
     *
     * @return array<string, mixed>
     */
    private function brake(OperationsActor $actor): array
    {
        // A la tabla y no por `UltronAbortLatch::current()`, que se traga el fallo de lectura y devuelve null: aquí eso
        // se enseñaría como «suelto». Si no se puede leer, que falle: `safe()` lo lleva a `health.unavailable` con
        // `engaged: null`. (Las puertas preguntan a `engaged()`, que con el mismo fallo da «echado».)
        $parada = UltronAbort::open()->latest('id')->first();
        $pendiente = UltronOperationApproval::query()
            ->where('kind', UltronOperationApproval::KIND_BRAKE_RELEASE)
            ->where('status', UltronOperationApproval::STATUS_PENDING)
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();
        // Solo la petición que habla del freno ECHADO: una de otro freno anterior está obsoleta y no se puede aprobar.
        if ($pendiente !== null && ($parada === null || (int) ($pendiente->evidence['abort_id'] ?? 0) !== (int) $parada->id)) {
            $pendiente = null;
        }

        return [
            'engaged' => $parada !== null,
            'reason' => $parada?->reason,
            'engaged_at' => $parada?->engaged_at?->toIso8601String(),
            'engaged_by' => $parada?->engaged_by,
            'pending_release' => $pendiente === null ? null : self::presentApproval($pendiente, $actor),
        ];
    }

    /** @return array<string, mixed> */
    private function versions(): array
    {
        try {
            return $this->studio->versions();
        } catch (Throwable $e) {
            ChannelLog::warning('ultron.operations.versions_unavailable', ['error_class' => class_basename($e)]);

            return ['canary' => null, 'published' => null, 'head_seq' => null, 'compiler_ok' => null, 'unavailable_reason' => 'read_failed'];
        }
    }

    /** @return array<string, mixed> */
    private function slotSummary(?MarketingAgentSetting $ajustes): array
    {
        $capacidad = (int) ($ajustes?->canary_capacity ?? 1);
        $inactividad = (int) ($ajustes?->canary_idle_minutes ?? 1440);
        $prolongada = (int) ($ajustes?->canary_long_occupancy_minutes ?? 4320);
        $activas = UltronCanarySlot::query()->active()->with('conversation:id,last_inbound_at')->get();
        $porVencer = 0;
        $vencidas = 0;
        foreach ($activas as $plaza) {
            $vence = $this->idleExpiresAt($plaza, $inactividad);
            if ($vence === null) {
                continue;
            }
            if ($vence->lessThanOrEqualTo(now())) {
                $vencidas++;
            } elseif ($vence->lessThanOrEqualTo(now()->addMinutes(self::EXPIRING_SOON_MINUTES))) {
                $porVencer++;
            }
        }
        $ocupadas = $activas->count();

        return [
            'capacity' => $capacidad,
            'occupied' => $ocupadas,
            'available' => max(0, $capacidad - $ocupadas),
            'pinned' => $activas->where('pinned', true)->count(),
            'suspended' => $activas->filter(fn (UltronCanarySlot $p) => $p->suspended_at !== null)->count(),
            'expiring_soon' => $porVencer,
            'overdue' => $vencidas,
            'long_occupancy' => $activas->filter(fn (UltronCanarySlot $p) => $this->isLongOccupancy($p, $prolongada))->count(),
            'over_capacity' => $ocupadas > $capacidad,
        ];
    }

    /** @param  list<string>  $noDisponible */
    private function health(array &$noDisponible): array
    {
        $vigia = $this->safe(fn () => Cache::get(GeneralReadiness::WATCHDOG_LAST_RUN_KEY), null, 'watchdog_last_run_at', $noDisponible);
        $huerfanos = $this->safe(fn () => $this->silentTurns->inWatchdogWindow()->count(), null, 'orphans_in_window', $noDisponible);
        $cola = $this->safe(function () {
            if (config('queue.default') !== 'database') {
                throw new \RuntimeException('queue_not_database');
            }

            return (int) DB::table((string) config('queue.connections.database.table', 'jobs'))->count();
        }, null, 'queue_pending', $noDisponible);
        $fallidos = $this->safe(fn () => (int) DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count(), null, 'failed_jobs_24h', $noDisponible);

        return [
            'watchdog_last_run_at' => is_string($vigia) ? $vigia : null,
            'orphans_in_window' => $huerfanos,
            'queue_pending' => $cola,
            'failed_jobs_24h' => $fallidos,
            'unavailable' => array_values(array_unique($noDisponible)),
        ];
    }

    // ── §6.2 ────────────────────────────────────────────────────────────────

    /** @return array{data:list<array<string,mixed>>, meta:array<string,int>} */
    public function slotsPage(string $status, int $page): array
    {
        $q = UltronCanarySlot::query()->with(['conversation.lead']);
        match ($status) {
            'active' => $q->whereNull('released_at')->orderBy('slot_no'),
            'released' => $q->whereNotNull('released_at')->orderByDesc('released_at')->orderByDesc('id'),
            default => $q->orderByRaw('CASE WHEN released_at IS NULL THEN 0 ELSE 1 END')->orderBy('slot_no')->orderByDesc('id'),
        };
        $pagina = $q->paginate(self::SLOTS_PER_PAGE, ['*'], 'page', max(1, $page));
        $plazas = collect($pagina->items());

        return [
            'data' => $this->presentSlots($plazas),
            'meta' => self::meta($pagina),
        ];
    }

    /**
     * @param  Collection<int, UltronCanarySlot>  $plazas
     * @return list<array<string,mixed>>
     */
    public function presentSlots(Collection $plazas): array
    {
        $ajustes = CanarySlots::settings();
        $inactividad = (int) ($ajustes?->canary_idle_minutes ?? 1440);
        $prolongada = (int) ($ajustes?->canary_long_occupancy_minutes ?? 4320);
        $ultimas = $this->lastActions($plazas->pluck('conversation_id')->map(fn ($id) => (int) $id)->unique()->values()->all());

        return $plazas->map(function (UltronCanarySlot $p) use ($inactividad, $prolongada, $ultimas): array {
            $c = $p->conversation;
            $accion = $ultimas->get((int) $p->conversation_id);
            $vence = $p->isActive() ? $this->idleExpiresAt($p, $inactividad) : null;

            return [
                'uuid' => (string) $p->uuid,
                'slot_no' => (int) $p->slot_no,
                'status' => ! $p->isActive() ? 'released' : ($p->suspended_at !== null ? 'suspended' : 'active'),
                'pinned' => (bool) $p->pinned,
                'origin' => (string) $p->origin,
                'conversation' => $c === null ? null : [
                    'id' => (int) $c->id,
                    'lead_name' => self::leadName($c->lead?->name),
                    'phone_last4' => self::phoneLast4($c->lead?->phone),
                    'status' => (string) $c->status,
                    'last_inbound_at' => $c->last_inbound_at?->toIso8601String(),
                    'last_outbound_at' => $c->last_outbound_at?->toIso8601String(),
                    'human_takeover' => (bool) $c->human_takeover,
                    'assigned_to_human' => $c->assigned_to_admin_id !== null,
                    'staff_review_pending' => (bool) $c->staff_review_pending,
                ],
                'assigned_at' => $p->assigned_at?->toIso8601String(),
                'assigned_by' => $p->assigned_by_type === OperationsActor::TYPE_SYSTEM ? 'Sistema' : (string) ($p->assigned_by_name ?? 'Sistema'),
                'reason' => $p->reason,
                'idle_expires_at' => $vence?->toIso8601String(),
                'long_occupancy' => $p->isActive() && $this->isLongOccupancy($p, $prolongada),
                'suspended_at' => $p->suspended_at?->toIso8601String(),
                'suspend_reason' => $p->suspend_reason,
                'released_at' => $p->released_at?->toIso8601String(),
                'release_reason' => $p->release_reason,
                'served' => $accion === null ? null : self::served($accion),
                'last_turn' => $accion === null ? null : [
                    'at' => $accion->created_at?->toIso8601String(),
                    'outcome' => self::outcome($accion),
                ],
            ];
        })->values()->all();
    }

    /** @return array<string, mixed> */
    public function presentSlot(UltronCanarySlot $plaza): array
    {
        return $this->presentSlots(collect([$plaza->fresh(['conversation.lead']) ?? $plaza]))[0];
    }

    /**
     * La última acción de ULTRON de cada conversación, en DOS consultas (sin N+1).
     *
     * @param  list<int>  $conversationIds
     * @return Collection<int, MarketingAiAction>
     */
    private function lastActions(array $conversationIds): Collection
    {
        if ($conversationIds === []) {
            return collect();
        }
        $ids = MarketingAiAction::query()
            ->where('source_type', UltronSource::INBOUND_MESSAGE)
            ->whereIn('conversation_id', $conversationIds)
            ->groupBy('conversation_id')
            ->selectRaw('max(id) as id')
            ->pluck('id')
            ->all();
        if ($ids === []) {
            return collect();
        }

        return MarketingAiAction::query()->whereIn('id', $ids)->get(['id', 'conversation_id', 'status', 'metadata', 'created_at'])
            ->keyBy(fn (MarketingAiAction $a) => (int) $a->conversation_id);
    }

    /** @return array{version8:?string, part:?string, mode:string, at:?string} */
    private static function served(MarketingAiAction $accion): array
    {
        $studio = data_get($accion->metadata, 'studio');
        $version = is_array($studio) && is_string($studio['version'] ?? null) ? $studio['version'] : null;
        $modo = data_get($accion->metadata, 'studio_prompts.offered.mode');

        return [
            'version8' => $version === null ? null : substr($version, 0, 8),
            'part' => is_array($studio) && is_string($studio['part'] ?? null) ? $studio['part'] : null,
            'mode' => is_string($modo) ? $modo : ($version !== null && ($studio['state'] ?? null) === 'applied' ? 'studio' : 'legacy'),
            'at' => $accion->created_at?->toIso8601String(),
        ];
    }

    private static function outcome(MarketingAiAction $accion): string
    {
        $estado = (string) $accion->status;
        if ($estado === 'skipped' && data_get($accion->metadata, 'blocked_reason') !== null) {
            return 'blocked';
        }
        if ($estado === 'executed' && data_get($accion->metadata, 'outbound.message_id') !== null) {
            return 'sent';
        }

        return $estado;
    }

    public function idleExpiresAt(UltronCanarySlot $plaza, int $idleMinutes): ?CarbonInterface
    {
        if ($plaza->pinned || ! $plaza->isActive()) {
            return null;
        }

        return CanarySlots::idleSince($plaza, $plaza->conversation)->copy()->addMinutes(max(1, $idleMinutes));
    }

    private function isLongOccupancy(UltronCanarySlot $plaza, int $minutes): bool
    {
        return $plaza->long_occupancy_warned_at !== null
            || ($plaza->assigned_at !== null && $plaza->assigned_at->lessThanOrEqualTo(now()->subMinutes(max(1, $minutes))));
    }

    // ── §6.3 ────────────────────────────────────────────────────────────────

    /**
     * El TIPO de una búsqueda de candidatas, o null si no vale (el controlador responde 422): `last4` (EXACTAMENTE 4
     * cifras: las 4 últimas del teléfono, o un id), `id` (solo cifras) o `name` (letras con espacios, apóstrofos,
     * guiones o puntos, y al menos 3 letras). Nada más: ni teléfonos con prefijo, ni comodines, ni sueltos de 1–2 letras.
     */
    public static function candidateSearchType(string $q): ?string
    {
        $q = trim($q);
        if (preg_match('/^\d{4}$/D', $q) === 1) {
            return self::SEARCH_LAST4;
        }
        if (preg_match('/^\d{1,18}$/D', $q) === 1) {
            return self::SEARCH_ID;
        }
        if (preg_match('/^[\p{L}\p{M}][\p{L}\p{M}\s\'.\-]*$/uD', $q) === 1 && preg_match_all('/\p{L}/u', $q) >= 3) {
            return self::SEARCH_NAME;
        }

        return null;
    }

    /** @return list<array<string,mixed>> */
    public function candidates(string $q): array
    {
        $q = trim($q);
        $tipo = self::candidateSearchType($q);
        if ($tipo === null) {
            return [];
        }
        $query = MarketingConversation::query()->with('lead')->where('channel', 'whatsapp');
        if ($tipo === self::SEARCH_NAME) {
            $nombre = str_replace(['%', '_', '\\'], '', mb_substr($q, 0, 60));
            $operador = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->whereHas('lead', fn ($l) => $l->where('name', $operador, '%'.$nombre.'%'));
        } else {
            $query->where(function ($w) use ($q, $tipo) {
                $w->where('id', (int) $q);
                if ($tipo === self::SEARCH_LAST4) {
                    $w->orWhereHas('lead', fn ($l) => $l->where('phone', 'like', '%'.$q));
                }
            });
        }
        $conversaciones = $query->orderByDesc('last_inbound_at')->orderByDesc('id')->limit(self::CANDIDATES_LIMIT)->get();
        if ($conversaciones->isEmpty()) {
            return [];
        }

        $ajustes = CanarySlots::settings();
        $ocupadas = CanarySlots::occupied();
        $conPlaza = UltronCanarySlot::query()->active()->whereIn('conversation_id', $conversaciones->pluck('id'))->pluck('conversation_id')
            ->map(fn ($id) => (int) $id)->flip();

        return $conversaciones->map(function (MarketingConversation $c) use ($ajustes, $ocupadas, $conPlaza): array {
            $tiene = $conPlaza->has((int) $c->id);

            return [
                'id' => (int) $c->id,
                'lead_name' => self::leadName($c->lead?->name),
                'phone_last4' => self::phoneLast4($c->lead?->phone),
                'status' => (string) $c->status,
                'last_inbound_at' => $c->last_inbound_at?->toIso8601String(),
                'has_slot' => $tiene,
                'eligibility' => $this->slots->eligibility($c, $ajustes, $ocupadas, $tiene),
            ];
        })->values()->all();
    }

    // ── §6.4 ────────────────────────────────────────────────────────────────

    /**
     * @param  array{event?:?string, conversation_id?:?int, from?:?string, to?:?string}  $filtros
     * @return array{data:list<array<string,mixed>>, meta:array<string,int>}
     */
    public function eventsPage(array $filtros, int $page): array
    {
        $q = UltronOperationEvent::query()->orderByDesc('id');
        if (! empty($filtros['event'])) {
            $q->where('event', $filtros['event']);
        }
        if (! empty($filtros['conversation_id'])) {
            $q->where('conversation_id', (int) $filtros['conversation_id']);
        }
        if (! empty($filtros['from'])) {
            $q->where('created_at', '>=', $filtros['from']);
        }
        if (! empty($filtros['to'])) {
            $q->where('created_at', '<=', $filtros['to']);
        }
        $pagina = $q->paginate(self::EVENTS_PER_PAGE, ['*'], 'page', max(1, $page));

        return [
            'data' => collect($pagina->items())->map(fn (UltronOperationEvent $e) => self::presentEvent($e))->values()->all(),
            'meta' => self::meta($pagina),
        ];
    }

    /** @return array<string, mixed> */
    public static function presentEvent(UltronOperationEvent $e): array
    {
        return [
            'uuid' => (string) $e->uuid,
            'event' => (string) $e->event,
            'mode' => $e->mode,
            'slot_id' => $e->slot_id === null ? null : (int) $e->slot_id,
            'conversation_id' => $e->conversation_id === null ? null : (int) $e->conversation_id,
            'actor' => ['type' => (string) $e->actor_type, 'name' => $e->actor_type === OperationsActor::TYPE_SYSTEM ? ($e->actor_name ?? 'Sistema') : (string) ($e->actor_name ?? '')],
            'reason' => $e->reason,
            'data' => (object) ($e->data ?? []),
            'created_at' => $e->created_at?->toIso8601String(),
        ];
    }

    // ── Aprobaciones ────────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> */
    public function approvals(string $status, OperationsActor $actor): array
    {
        $q = UltronOperationApproval::query()->orderByDesc('id');
        if ($status === 'pending') {
            $q->where('status', UltronOperationApproval::STATUS_PENDING);
        }

        return $q->limit(100)->get()->map(fn (UltronOperationApproval $a) => self::presentApproval($a, $actor))->values()->all();
    }

    /** @return array<string, mixed> */
    public static function presentApproval(UltronOperationApproval $a, OperationsActor $actor): array
    {
        $llave = $a->kind === UltronOperationApproval::KIND_MODE_GENERAL ? 'ultron.mode_general' : 'ultron.brake_release';
        $pendiente = $a->status === UltronOperationApproval::STATUS_PENDING && ($a->expires_at === null || $a->expires_at->isFuture());
        $esQuienPide = (int) $a->requested_by_admin_id === $actor->adminId();

        return [
            'uuid' => (string) $a->uuid,
            'kind' => (string) $a->kind,
            'status' => (string) $a->status,
            'reason' => (string) $a->reason,
            'requested_by' => ['admin_id' => (int) $a->requested_by_admin_id, 'name' => $a->requested_by_name],
            'requested_at' => $a->requested_at?->toIso8601String(),
            'expires_at' => $a->expires_at?->toIso8601String(),
            'decided_by' => $a->decided_by_admin_id === null ? null : ['admin_id' => (int) $a->decided_by_admin_id, 'name' => $a->decided_by_name],
            'decided_at' => $a->decided_at?->toIso8601String(),
            'decision_note' => $a->decision_note,
            'evidence_hash' => $a->evidence_hash,
            'can_decide' => $pendiente && ! $esQuienPide && $actor->can($llave),
            'can_cancel' => $pendiente && $esQuienPide,
        ];
    }

    // ── Utilidades ──────────────────────────────────────────────────────────

    /**
     * «Prospecto Sintético Uno» → «Prospecto S.». Nunca el nombre completo ni el teléfono: un nombre de perfil con 5
     * cifras o más seguidas (también separadas por espacios, puntos, guiones, paréntesis o «+», como se escribe un
     * teléfono) no se enseña: null.
     */
    public static function leadName(?string $nombre): ?string
    {
        if (preg_match('/\p{Nd}(?:[\s().+\-]*\p{Nd}){4,}/u', (string) $nombre) === 1) {
            return null;
        }
        $partes = preg_split('/\s+/u', trim((string) $nombre), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($partes === []) {
            return null;
        }
        $pila = mb_substr($partes[0], 0, 40);

        return count($partes) > 1 ? $pila.' '.mb_strtoupper(mb_substr($partes[1], 0, 1)).'.' : $pila;
    }

    public static function phoneLast4(?string $telefono): ?string
    {
        $digitos = preg_replace('/\D+/', '', (string) $telefono) ?? '';

        return strlen($digitos) >= 4 ? substr($digitos, -4) : null;
    }

    /** @return array{current_page:int, per_page:int, total:int, last_page:int} */
    private static function meta(\Illuminate\Contracts\Pagination\LengthAwarePaginator $p): array
    {
        return ['current_page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(), 'last_page' => $p->lastPage()];
    }

    /**
     * Lee un indicador; si falla, lo anota en `unavailable` y devuelve el valor neutro (nunca inventado).
     *
     * @param  list<string>  $noDisponible
     */
    private function safe(callable $leer, mixed $siFalla, string $clave, array &$noDisponible): mixed
    {
        try {
            return $leer();
        } catch (Throwable $e) {
            ChannelLog::warning('ultron.operations.read_unavailable', ['indicator' => $clave, 'error_class' => class_basename($e)]);
            $noDisponible[] = $clave;

            return $siFalla;
        }
    }
}
