<?php

namespace App\Services\Marketing\Ultron;

use App\Models\Incident;
use App\Models\MarketingAgentSetting;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingMessage;
use App\Models\UltronCanarySlot;
use App\Services\IronGuard\IncidentRecorder;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Observability\ChannelLog;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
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
 *  - {@see authorizesMachineSend()}: un envío de máquina FUERA del commit (`send-message` como `ai`). Con plaza, lo
 *    mismo que `authorizes()`; en General sin plaza, además, solo donde ULTRON admitió un turno reciente y no atiende
 *    una persona.
 *
 * La atención humana manda también con plaza (D5/C.3, «igual para asignar y para responder»): el relevo, la persona
 * asignada y la intervención humana reciente deniegan el TURNO; la revisión pendiente, solo en plazas automáticas.
 *
 * La antigüedad de un entrante se mide por cuándo ESCRIBIÓ la persona ({@see inboundWrittenAt()}), no por cuándo lo
 * guardó el job: con la cola atascada, el General no contesta mensajes viejos.
 *
 * Un estado ilegible no es silencioso: deja un ERROR (uno por minuto y sitio) y un incidente de IRON GUARD
 * deduplicado, como el freno ilegible (H6). Sigue fallando cerrado.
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

    /** Envío de máquina en General sin conversación todavía: no hay turno de ULTRON que lo respalde. */
    public const REASON_NO_CONVERSATION = 'no_conversation';

    /** Envío de máquina en General a una conversación sin un turno de ULTRON admitido y reciente. */
    public const REASON_NO_ADMITTED_TURN = 'no_admitted_ultron_turn';

    /** El incidente de IRON GUARD de un alcance ilegible (deduplicado por clase). */
    public const INCIDENT_KIND = 'ultron.scope.unavailable';

    /** Como mucho un ERROR (y una ocurrencia del incidente) por minuto y sitio. */
    private const REPORT_EVERY_SECONDS = 60;

    /**
     * Respaldo del límite cuando la caché tampoco responde (con la caché en base de datos, la base caída se la lleva):
     * entonces el límite es por proceso.
     *
     * @var array<string,int>
     */
    private static array $reportedInProcess = [];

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
        } catch (Throwable $e) {
            $this->reportUnavailable('settings', $e);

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
        } catch (Throwable $e) {
            $this->reportUnavailable('membership', $e);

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
        } catch (Throwable $e) {
            $this->reportUnavailable('authorizes', $e);

            return ScopeDecision::deny(self::REASON_UNAVAILABLE, ScopeDecision::MODE_UNAVAILABLE);
        }
    }

    /**
     * ¿Puede salir un envío de MÁQUINA que no nace de un commit (`send-message` como `ai`, M2)? Con plaza, o fuera del
     * General, es exactamente {@see authorizes()}. En General sin plaza (parte `rest`), `authorizes()` admite cualquier
     * conversación, así que aquí se exige además lo que respalda que ULTRON está atendiendo ESA conversación: que exista
     * (si no, la crearía el despachador para nadie), que no la atienda una persona (relevo de cualquier origen,
     * persona asignada, revisión pendiente o intervención humana dentro de la cortesía) y que tenga un turno de ULTRON
     * admitido (un `marketing.message.received` no `skipped`) posterior a la activación del General y dentro de
     * `general_recency_minutes`.
     *
     * El camino propio de ULTRON (commit y outbox) sigue con `authorizes()`: su aviso de derivación debe poder salir.
     */
    public function authorizesMachineSend(?MarketingConversation $conversation): ScopeDecision
    {
        $alcance = $this->authorizes($conversation ?? 0);
        if (! $alcance->allowed || $alcance->part !== ScopeDecision::PART_REST) {
            return $alcance;
        }
        if ($conversation === null) {
            return ScopeDecision::deny(self::REASON_NO_CONVERSATION, ScopeDecision::MODE_GENERAL);
        }

        try {
            $ajustes = $this->settings();
            if ($ajustes === null) {
                return ScopeDecision::deny(self::REASON_UNAVAILABLE, ScopeDecision::MODE_UNAVAILABLE);
            }
            $exclusion = $this->humanAttentionExclusion($ajustes, $conversation, reviewBlocks: true);
            if ($exclusion !== null) {
                return ScopeDecision::deny($exclusion, ScopeDecision::MODE_GENERAL);
            }
            if (! $this->hasRecentAdmittedTurn($ajustes, $conversation)) {
                return ScopeDecision::deny(self::REASON_NO_ADMITTED_TURN, ScopeDecision::MODE_GENERAL);
            }

            return $alcance;
        } catch (Throwable $e) {
            $this->reportUnavailable('machine_send', $e);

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
                if ($plaza->isSuspended()) {
                    return ScopeDecision::deny(self::REASON_SLOT_SUSPENDED, $this->modeOf($ajustes));
                }
                $exclusion = $this->slotExclusion($ajustes, $conversation, $plaza);
                if ($exclusion !== null) {
                    return ScopeDecision::deny($exclusion, $this->modeOf($ajustes));
                }

                return ScopeDecision::allow(self::REASON_ADMITTED_SLOT, $this->modeOf($ajustes), (int) $plaza->id, ScopeDecision::PART_CANARY);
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
        } catch (Throwable $e) {
            $this->reportUnavailable('admits_turn', $e);

            return ScopeDecision::deny(self::REASON_UNAVAILABLE, ScopeDecision::MODE_UNAVAILABLE);
        }
    }

    /**
     * Las reglas que el modo General aplica a una conversación SIN plaza antes de admitir su turno. Devuelve el
     * motivo de exclusión o null. Fijas (no configurables): la atención humana nunca compite con ULTRON.
     */
    public function generalExclusion(MarketingAgentSetting $ajustes, MarketingConversation $conversation, MarketingMessage $inbound): ?string
    {
        $humana = $this->humanAttentionExclusion($ajustes, $conversation, reviewBlocks: true);
        if ($humana !== null) {
            return $humana;
        }

        $activado = $ajustes->general_activated_at;
        $creado = self::inboundWrittenAt($inbound);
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

    /**
     * Las reglas de atención humana que una conversación CON plaza activa aplica a su turno (R2, D5/C.3): el relevo de
     * cualquier origen, la persona asignada y la intervención humana reciente. La revisión pendiente, solo en plazas
     * de origen `auto`: una plaza `manual` o `migrated` se asignó aceptando ese aviso y sigue atendiendo.
     */
    public function slotExclusion(MarketingAgentSetting $ajustes, MarketingConversation $conversation, UltronCanarySlot $plaza): ?string
    {
        return $this->humanAttentionExclusion($ajustes, $conversation, reviewBlocks: $plaza->origin === UltronCanarySlot::ORIGIN_AUTO);
    }

    /**
     * Cuándo ESCRIBIÓ la persona: el mínimo entre `created_at` (cuándo lo guardó el job) y `metadata.timestamp` (los
     * segundos Unix que manda Meta, {@see \App\Jobs\ProcessMetaWebhookEvent}). Con la cola atascada, `created_at` es
     * reciente aunque el mensaje no lo sea. La marca de Meta se ignora si falta, no es numérica, no es positiva o está
     * en el futuro; sin ninguna de las dos, null (los llamantes lo tratan como no admisible).
     */
    public static function inboundWrittenAt(MarketingMessage $inbound): ?CarbonInterface
    {
        $guardado = $inbound->created_at;
        $meta = is_array($inbound->metadata) ? $inbound->metadata : [];
        $marca = $meta['timestamp'] ?? null;
        if (! is_numeric($marca) || (int) $marca <= 0) {
            return $guardado;
        }
        $escrito = Carbon::createFromTimestamp((int) $marca, (string) config('app.timezone', 'UTC'));
        if ($escrito->isFuture()) {
            return $guardado;
        }

        return $guardado === null || $escrito->lt($guardado) ? $escrito : $guardado;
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

    /**
     * La atención humana nunca compite con ULTRON: relevo (cualquier origen), persona asignada, revisión pendiente (si
     * `reviewBlocks`) e intervención humana dentro de `human_cooldown_minutes`. El motivo de exclusión o null.
     */
    private function humanAttentionExclusion(MarketingAgentSetting $ajustes, MarketingConversation $conversation, bool $reviewBlocks): ?string
    {
        if ((bool) $conversation->human_takeover) {
            return 'human_takeover';
        }
        if ($conversation->assigned_to_admin_id !== null) {
            return 'assigned_to_human';
        }
        if ($reviewBlocks && (bool) $conversation->staff_review_pending) {
            return 'staff_review_pending';
        }
        if ($this->recentHumanIntervention($conversation, (int) $ajustes->human_cooldown_minutes)) {
            return 'recent_human_intervention';
        }

        return null;
    }

    /** ¿Admitió ULTRON un turno de esta conversación después de activar el General y dentro de la ventana de recencia? */
    private function hasRecentAdmittedTurn(MarketingAgentSetting $ajustes, MarketingConversation $conversation): bool
    {
        $activado = $ajustes->general_activated_at;
        if ($activado === null) {
            return false;
        }

        return MarketingAutomationEvent::query()
            ->where('conversation_id', $conversation->id)
            ->where('event_type', MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED)
            ->where('status', '!=', MarketingAutomationEvent::STATUS_SKIPPED)
            ->where('created_at', '>', $activado)
            ->where('created_at', '>=', now()->subMinutes(max(1, (int) $ajustes->general_recency_minutes)))
            ->exists();
    }

    /**
     * Un estado ilegible deja ruido (R5), sin dejar de fallar cerrado: un ERROR con la clase del fallo (nunca su
     * mensaje, que puede llevar SQL o el host) y el incidente de IRON GUARD deduplicado por clase, como mucho una vez
     * por minuto y sitio para no inundar el registro en la ruta caliente. Si el incidente tampoco se puede abrir —con
     * la base caída es lo esperable—, queda el ERROR.
     */
    private function reportUnavailable(string $site, Throwable $e): void
    {
        if (! $this->firstReportThisMinute($site)) {
            return;
        }

        ChannelLog::error('ultron.scope.unavailable', ['site' => $site, 'error_class' => class_basename($e)]);

        try {
            app(IncidentRecorder::class)->record([
                'source' => 'ultron',
                'kind' => self::INCIDENT_KIND,
                'title' => 'No se pudo leer el alcance de ULTRON: deniega hasta que se pueda leer',
                'severity' => Incident::SEVERITY_HIGH,
                'evidence' => ['site' => $site, 'error_class' => class_basename($e)],
            ]);
        } catch (Throwable $incidente) {
            // Tragado a propósito: el ERROR de arriba ya avisa y el alcance ya falla cerrado.
            ChannelLog::error('ultron.scope.unavailable_incident_failed', ['site' => $site, 'error_class' => class_basename($incidente)]);
        }
    }

    private function firstReportThisMinute(string $site): bool
    {
        try {
            return Cache::add('ultron:scope:unavailable:'.$site, 1, self::REPORT_EVERY_SECONDS);
        } catch (Throwable) {
            // Sin caché (la de base de datos cae con la base): el límite pasa a ser por proceso, nunca el silencio.
            $ahora = time();
            $ultimo = self::$reportedInProcess[$site] ?? null;
            if ($ultimo !== null && $ahora - $ultimo < self::REPORT_EVERY_SECONDS) {
                return false;
            }
            self::$reportedInProcess[$site] = $ahora;

            return true;
        }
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
