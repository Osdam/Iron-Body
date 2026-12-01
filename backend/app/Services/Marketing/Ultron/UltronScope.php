<?php

namespace App\Services\Marketing\Ultron;

use App\Models\MarketingAgentSetting;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingMessage;
use App\Models\UltronCanarySlot;
use App\Services\Marketing\MarketingAgentSwitch;
use Carbon\CarbonInterface;
use Throwable;

/**
 * EL ÚNICO CRITERIO de «¿ULTRON atiende esta conversación?» (Centro de Operaciones, 01-12-2026).
 *
 * Sustituye a las seis comparaciones `(int) $canario !== (int) $conversation->id` repartidas por el motor. El estado
 * sale SOLO de la base (`marketing_agent_settings` y `ultron_canary_slots`), sin caché: un cambio surte efecto en el
 * siguiente turno. La variable `MARKETING_ULTRON_CANARY_CONVERSATION_ID` NO se lee aquí (solo la migración de
 * transición la convirtió en la plaza 1); una variable vacía jamás autoriza a nadie.
 *
 * Precedencia (de mayor a menor): techo del servidor (`marketing.ultron.enabled`, solo puede apagar) → freno de
 * emergencia → Desactivado (la pausa de Mercadeo) → alcance (Canarios: solo con plaza activa; General: toda
 * conversación elegible) → la elegibilidad particular de la conversación, que siguen aplicando los llamantes.
 *
 * Falla CERRADO: si el estado no se puede leer, deniega con `scope_unavailable`.
 *
 * Tres preguntas distintas:
 *  - {@see admitsTurn()}: ¿nace un turno nuevo con este entrante? Aquí van las reglas de admisión: la admisión
 *    automática de plazas, las exclusiones del modo General (persona asignada, revisión, relevo, intervención humana
 *    reciente), la no retroactividad y el presupuesto.
 *  - {@see authorizes()}: ¿se puede seguir o enviar en esta conversación? Techo, freno, pausa y pertenencia. NO aplica
 *    las exclusiones de admisión: el aviso de derivación que la propia IA envía al escalar debe poder salir.
 *  - {@see membership()}: ¿qué parte de la publicación del Studio le corresponde? `canary` con plaza activa; `rest` en
 *    modo General sin plaza; `null` fuera de alcance. No mira el freno ni la pausa (es pertenencia, no permiso).
 *
 * No importa nada del Studio (frontera de `UltronPublishedConfig`).
 */
class UltronScope
{
    public const REASON_UNAVAILABLE = 'scope_unavailable';

    public const REASON_NOT_IN_SCOPE = 'not_canary_conversation';

    public const REASON_SLOT_SUSPENDED = 'canary_slot_suspended';

    public const REASON_GENERAL_NOT_ACTIVE = 'general_not_active';

    public const REASON_ADMITTED_SLOT = 'admitted_canary_slot';

    public const REASON_ADMITTED_GENERAL = 'admitted_general';

    public function __construct(
        private readonly UltronAbortLatch $latch,
        private readonly MarketingAgentSwitch $agentSwitch,
        private readonly CanaryAutoAdmission $autoAdmission,
    ) {}

    /** El techo del servidor: solo puede apagar. */
    public function ceilingEnabled(): bool
    {
        return (bool) config('marketing.ultron.enabled', false);
    }

    /** El freno de emergencia (el cerrojo falla cerrado). */
    public function brakeEngaged(): bool
    {
        return $this->latch->engaged();
    }

    /**
     * La fila única de ajustes, o null si no se puede leer (el llamante falla cerrado).
     */
    public function settings(): ?MarketingAgentSetting
    {
        try {
            return MarketingAgentSetting::query()->find(MarketingAgentSwitch::ROW_ID);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * La plaza activa (no liberada) de la conversación, o null. Lanza si la base falla: los llamantes lo capturan.
     */
    public function activeSlot(int $conversationId): ?UltronCanarySlot
    {
        return UltronCanarySlot::query()->active()->where('conversation_id', $conversationId)->first();
    }

    /**
     * Modo efectivo para mostrar: ceiling_off · brake · off · canary · general · unavailable.
     */
    public function effectiveMode(): string
    {
        if (! $this->ceilingEnabled()) {
            return ScopeDecision::MODE_CEILING_OFF;
        }
        if ($this->brakeEngaged()) {
            return ScopeDecision::MODE_BRAKE;
        }
        $ajustes = $this->settings();
        if ($ajustes === null) {
            return ScopeDecision::MODE_UNAVAILABLE;
        }
        if ($ajustes->paused) {
            return ScopeDecision::MODE_OFF;
        }

        return $this->generalActive($ajustes) ? ScopeDecision::MODE_GENERAL : ScopeDecision::MODE_CANARY;
    }

    /**
     * La parte de la publicación que corresponde a la conversación (`canary`, `rest`) o null si está fuera de alcance.
     * Pertenencia pura: no mira el freno ni la pausa.
     */
    public function membership(MarketingConversation|int $conversation): ?string
    {
        $id = $conversation instanceof MarketingConversation ? (int) $conversation->id : (int) $conversation;
        try {
            $ajustes = $this->settings();
            if ($ajustes === null) {
                return null;
            }
            $plaza = $this->activeSlot($id);
            if ($plaza !== null) {
                return $plaza->isSuspended() ? null : ScopeDecision::PART_CANARY;
            }

            return $this->generalActive($ajustes) ? ScopeDecision::PART_REST : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * ¿Se puede seguir o enviar en esta conversación? Techo, freno, pausa (estado actual) y pertenencia.
     */
    public function authorizes(MarketingConversation|int $conversation): ScopeDecision
    {
        if (! $this->ceilingEnabled()) {
            return ScopeDecision::deny('ultron_disabled', ScopeDecision::MODE_CEILING_OFF);
        }
        if ($this->brakeEngaged()) {
            return ScopeDecision::deny('ultron_aborted', ScopeDecision::MODE_BRAKE);
        }

        $id = $conversation instanceof MarketingConversation ? (int) $conversation->id : (int) $conversation;
        try {
            $ajustes = $this->settings();
            if ($ajustes === null) {
                return ScopeDecision::deny(self::REASON_UNAVAILABLE, ScopeDecision::MODE_UNAVAILABLE);
            }
            if ($ajustes->paused) {
                return ScopeDecision::deny(MarketingAgentSwitch::REASON, ScopeDecision::MODE_OFF);
            }

            return $this->membershipDecision($ajustes, $id);
        } catch (Throwable) {
            return ScopeDecision::deny(self::REASON_UNAVAILABLE, ScopeDecision::MODE_UNAVAILABLE);
        }
    }

    /**
     * ¿Nace un turno nuevo con este entrante? Mismo orden que el emisor: techo → freno → pausa (desde la creación del
     * mensaje, como hoy) → alcance. En Canarios sin plaza, intenta la admisión automática. En General sin plaza, aplica
     * las exclusiones, la no retroactividad y el presupuesto.
     */
    public function admitsTurn(MarketingConversation $conversation, MarketingMessage $inbound): ScopeDecision
    {
        if (! $this->ceilingEnabled()) {
            return ScopeDecision::deny('ultron_disabled', ScopeDecision::MODE_CEILING_OFF);
        }
        if ($this->brakeEngaged()) {
            return ScopeDecision::deny('ultron_aborted', ScopeDecision::MODE_BRAKE);
        }
        if ($this->agentSwitch->pausedSince($inbound->created_at)) {
            return ScopeDecision::deny(MarketingAgentSwitch::REASON, ScopeDecision::MODE_OFF);
        }

        try {
            $ajustes = $this->settings();
            if ($ajustes === null) {
                return ScopeDecision::deny(self::REASON_UNAVAILABLE, ScopeDecision::MODE_UNAVAILABLE);
            }

            $plaza = $this->activeSlot((int) $conversation->id);
            if ($plaza !== null) {
                return $plaza->isSuspended()
                    ? ScopeDecision::deny(self::REASON_SLOT_SUSPENDED, $this->modeOf($ajustes))
                    : ScopeDecision::allow(self::REASON_ADMITTED_SLOT, $this->modeOf($ajustes), (int) $plaza->id, ScopeDecision::PART_CANARY);
            }

            if (! $this->generalActive($ajustes)) {
                $nueva = $this->autoAdmission->consider($conversation, $inbound, $ajustes);
                if ($nueva !== null) {
                    return ScopeDecision::allow(self::REASON_ADMITTED_SLOT, ScopeDecision::MODE_CANARY, (int) $nueva->id, ScopeDecision::PART_CANARY);
                }

                return ScopeDecision::deny(self::REASON_NOT_IN_SCOPE, ScopeDecision::MODE_CANARY);
            }

            $exclusion = $this->generalExclusion($ajustes, $conversation, $inbound);
            if ($exclusion !== null) {
                return ScopeDecision::deny($exclusion, ScopeDecision::MODE_GENERAL);
            }

            return ScopeDecision::allow(self::REASON_ADMITTED_GENERAL, ScopeDecision::MODE_GENERAL, null, ScopeDecision::PART_REST);
        } catch (Throwable) {
            return ScopeDecision::deny(self::REASON_UNAVAILABLE, ScopeDecision::MODE_UNAVAILABLE);
        }
    }

    /**
     * Las reglas que el modo General aplica a una conversación SIN plaza antes de admitir su turno. Devuelve el
     * motivo de exclusión o null. Fijas (no configurables): la atención humana nunca compite con ULTRON.
     */
    public function generalExclusion(MarketingAgentSetting $ajustes, MarketingConversation $conversation, MarketingMessage $inbound): ?string
    {
        if ($conversation->human_takeover) {
            return 'human_takeover';
        }
        if ($conversation->assigned_to_admin_id !== null) {
            return 'assigned_to_human';
        }
        if ($conversation->staff_review_pending) {
            return 'staff_review_pending';
        }
        if ($this->recentHumanIntervention($conversation, (int) $ajustes->human_cooldown_minutes)) {
            return 'recent_human_intervention';
        }

        $activado = $ajustes->general_activated_at;
        $creado = $inbound->created_at;
        if ($activado === null || $creado === null || $creado->lt($activado)) {
            return 'before_general_activation';
        }
        if ($creado->lt(now()->subMinutes(max(1, (int) $ajustes->general_recency_minutes)))) {
            return 'stale_inbound';
        }

        $porHora = $ajustes->general_budget_turns_per_hour;
        $porDia = $ajustes->general_budget_turns_per_day;
        if ($porHora === null || $porDia === null) {
            return 'general_budget_unset';
        }
        if ($this->admittedTurnsSince(now()->subHour()) >= $porHora || $this->admittedTurnsSince(now()->subDay()) >= $porDia) {
            return 'general_budget_exhausted';
        }

        return null;
    }

    /** ¿Escribió una persona en esta conversación dentro de la ventana de cortesía? */
    public function recentHumanIntervention(MarketingConversation $conversation, int $minutes): bool
    {
        if ($minutes <= 0) {
            return false;
        }

        return MarketingMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->where('sender_type', MarketingMessage::SENDER_HUMAN)
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->exists();
    }

    /** Turnos admitidos (eventos de entrante creados) desde un instante: la medida del presupuesto. */
    public function admittedTurnsSince(CarbonInterface $since): int
    {
        return MarketingAutomationEvent::query()
            ->where('event_type', MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED)
            ->where('created_at', '>=', $since)
            ->count();
    }

    public function generalActive(MarketingAgentSetting $ajustes): bool
    {
        return $ajustes->scope === MarketingAgentSetting::SCOPE_GENERAL && $ajustes->general_activated_at !== null;
    }

    private function modeOf(MarketingAgentSetting $ajustes): string
    {
        return $this->generalActive($ajustes) ? ScopeDecision::MODE_GENERAL : ScopeDecision::MODE_CANARY;
    }

    private function membershipDecision(MarketingAgentSetting $ajustes, int $conversationId): ScopeDecision
    {
        $plaza = $this->activeSlot($conversationId);
        if ($plaza !== null) {
            return $plaza->isSuspended()
                ? ScopeDecision::deny(self::REASON_SLOT_SUSPENDED, $this->modeOf($ajustes))
                : ScopeDecision::allow(self::REASON_ADMITTED_SLOT, $this->modeOf($ajustes), (int) $plaza->id, ScopeDecision::PART_CANARY);
        }
        if ($this->generalActive($ajustes)) {
            return ScopeDecision::allow(self::REASON_ADMITTED_GENERAL, ScopeDecision::MODE_GENERAL, null, ScopeDecision::PART_REST);
        }

        return ScopeDecision::deny(self::REASON_NOT_IN_SCOPE, ScopeDecision::MODE_CANARY);
    }
}
