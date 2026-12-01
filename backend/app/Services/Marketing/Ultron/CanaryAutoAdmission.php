<?php

namespace App\Services\Marketing\Ultron;

use App\Models\MarketingAgentSetting;
use App\Models\MarketingConversation;
use App\Models\MarketingMessage;
use App\Models\UltronCanarySlot;
use App\Models\UltronOperationEvent;
use App\Services\Marketing\Ultron\Operations\CanarySlots;
use App\Services\Marketing\Ultron\Operations\OperationsActor;
use App\Services\Marketing\Ultron\Operations\OperationsState;
use App\Services\MembershipService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Admisión automática de plazas canarias (Centro de Operaciones, 01-12-2026; contrato §5.1).
 *
 * La llama {@see UltronScope::admitsTurn()} cuando el modo es Canarios y la conversación no tiene plaza. Devuelve la
 * plaza nueva o null. Apagada por defecto (`canary_auto_assign = false`): con la bandera apagada no hace nada, ni
 * siquiera escribe un evento.
 *
 * Distingue admisión automática (dar una plaza) de respuesta automática (que la decide el motor después, con todas
 * sus puertas). Nunca admite por haber encendido la bandera: solo ante un entrante NUEVO (menos de 15 minutos), así
 * que no es retroactiva.
 *
 * Exige, en este orden (el primer motivo que falla es el del rechazo): WhatsApp, conversación abierta, sin «no
 * contactar», `ai_enabled`, sin relevo, sin persona asignada, sin revisión pendiente, sin intervención humana reciente
 * (`human_cooldown_minutes`), que no sea el canario de cobro, un prospecto sin membresía vigente, actividad reciente
 * (el primer entrante de la conversación dentro de `canary_auto_recent_hours`) y el entrante con menos de 15 minutos,
 * contados desde que lo ESCRIBIÓ la persona ({@see UltronScope::inboundWrittenAt()}), no desde que lo guardó el job.
 * Después, DENTRO de la reserva de plazas ({@see CanarySlots::admitAutomatically()}): el tope por hora
 * (`canary_auto_max_per_hour`) y la capacidad.
 *
 * Idempotente por mensaje entrante: la plaza nace con un `client_request_id` derivado del id del mensaje (columna
 * única) y el rechazo con un uuid de evento derivado del mismo id (`insertOrIgnore`). Un evento por admisión
 * (`slot.auto_admitted`) o por rechazo (`slot.auto_rejected`), con el motivo y sin duplicar.
 *
 * Corre dentro de `emit()`, que ya tiene el cerrojo de la conversación: aquí no se vuelve a tomar.
 */
class CanaryAutoAdmission
{
    /** Espacio de nombres de los uuid v5 de la admisión automática. */
    private const NAMESPACE = '6f1d5e4a-2b8c-5d3e-9a70-0c1b2d3e4f50';

    /** Un entrante con más edad que esto no abre plaza (no retroactividad). */
    public const MAX_INBOUND_AGE_MINUTES = 15;

    public function __construct(
        private readonly CanarySlots $slots,
        private readonly MembershipService $memberships,
    ) {}

    public function consider(MarketingConversation $conversation, MarketingMessage $inbound, MarketingAgentSetting $settings): ?UltronCanarySlot
    {
        if (! $settings->canary_auto_assign) {
            return null;
        }
        // Solo lo que el emisor convertiría en turno puede gastar una plaza: `admitsTurn()` corre ANTES de sus
        // comprobaciones de forma. Lo demás no es una admisión ni un rechazo: null, sin evento.
        if (! self::opensATurn($conversation, $inbound)) {
            return null;
        }

        $mensaje = (int) $inbound->id;
        $peticion = self::requestIdFor($mensaje);
        $previa = UltronCanarySlot::query()->where('client_request_id', $peticion)->first();
        if ($previa !== null) {
            return $previa->isActive() && (int) $previa->conversation_id === (int) $conversation->id ? $previa : null;
        }
        if (UltronOperationEvent::query()->where('uuid', self::rejectionUuidFor($mensaje))->exists()) {
            return null;
        }

        $motivo = $this->rejection($conversation, $inbound, $settings);
        if ($motivo !== null) {
            $this->reject($conversation, $mensaje, $motivo);

            return null;
        }

        $resultado = $this->slots->admitAutomatically($conversation, $peticion, [
            'message_id' => $mensaje,
            'inbound_at' => $inbound->created_at?->toIso8601String(),
            'rules' => 'contract-5.1',
        ], fn (MarketingAgentSetting $ajustes): ?string => $this->underReservation($ajustes));

        if ($resultado['slot'] === null && $resultado['rejected'] !== null) {
            $this->reject($conversation, $mensaje, $resultado['rejected']);
        }

        return $resultado['slot'];
    }

    /**
     * ¿Abriría este entrante un turno? Las comprobaciones de FORMA del emisor (`UltronEventEmitter`, tras la puerta de
     * alcance): un entrante de la persona, de esta conversación, que no sea una reacción ni un tipo no soportado y
     * con texto legible. La reacción se lee de lo que guardó la ingesta (`metadata.message_type` y `reaction`).
     */
    public static function opensATurn(MarketingConversation $conversation, MarketingMessage $inbound): bool
    {
        if ((string) $inbound->direction !== MarketingMessage::DIRECTION_INBOUND
            || (string) $inbound->sender_type !== MarketingMessage::SENDER_LEAD
            || (int) $inbound->conversation_id !== (int) $conversation->id) {
            return false;
        }
        $meta = is_array($inbound->metadata) ? $inbound->metadata : [];
        if (($meta['message_type'] ?? null) === 'reaction' || ! empty($meta['reaction']) || ! empty($meta['unsupported_message'])) {
            return false;
        }

        return trim((string) $inbound->body) !== '';
    }

    /** El motivo de rechazo previo a la reserva, o null si la conversación es admisible. */
    public function rejection(MarketingConversation $conversation, MarketingMessage $inbound, MarketingAgentSetting $settings): ?string
    {
        if ((string) $conversation->channel !== 'whatsapp') {
            return 'channel_not_supported';
        }
        if ((string) $conversation->status !== 'open') {
            return 'closed';
        }
        $lead = $conversation->lead;
        // El mismo criterio que el emisor: no contactar o un consentimiento negado.
        if ($lead === null || ! $lead->canReplyReactively()) {
            return 'do_not_contact';
        }
        if (! (bool) $conversation->ai_enabled) {
            return 'ai_disabled';
        }
        if ((bool) $conversation->human_takeover) {
            return 'human_takeover';
        }
        if ($conversation->assigned_to_admin_id !== null) {
            return 'assigned_to_human';
        }
        if ((bool) $conversation->staff_review_pending) {
            return 'staff_review_pending';
        }
        $cortesia = (int) $settings->human_cooldown_minutes;
        if ($cortesia > 0 && MarketingMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->where('sender_type', MarketingMessage::SENDER_HUMAN)
            ->where('created_at', '>=', now()->subMinutes($cortesia))
            ->exists()) {
            return 'recent_human_intervention';
        }
        $canarioCobro = (int) config('marketing.ultron.payment_canary_conversation_id', 0);
        if ($canarioCobro > 0 && $canarioCobro === (int) $conversation->id) {
            return 'payment_canary';
        }
        $usuario = $lead->member?->user;
        if ($usuario !== null && $this->memberships->isActive($usuario)) {
            return 'not_prospect';
        }
        $primero = MarketingMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MarketingMessage::DIRECTION_INBOUND)
            ->min('created_at');
        $desde = $primero !== null ? Carbon::parse((string) $primero) : $conversation->created_at;
        if ($desde === null || $desde->lt(now()->subHours(max(1, (int) $settings->canary_auto_recent_hours)))) {
            return 'not_recent_activity';
        }
        // Cuándo ESCRIBIÓ la persona, no cuándo lo guardó el job (R1): con la cola atascada, un mensaje viejo no abre plaza.
        $creado = UltronScope::inboundWrittenAt($inbound);
        if ($creado === null || $creado->lt(now()->subMinutes(self::MAX_INBOUND_AGE_MINUTES))) {
            return 'stale_inbound';
        }

        return null;
    }

    /** Dentro de la reserva: el tope por hora y la capacidad, exactos frente a otras admisiones simultáneas. */
    private function underReservation(MarketingAgentSetting $ajustes): ?string
    {
        if (! $ajustes->canary_auto_assign) {
            return 'auto_assign_disabled';
        }
        if ($ajustes->paused) {
            return 'agent_paused';
        }
        $ultimaHora = UltronCanarySlot::query()
            ->where('origin', UltronCanarySlot::ORIGIN_AUTO)
            ->where('assigned_at', '>=', now()->subHour())
            ->count();
        if ($ultimaHora >= max(1, (int) $ajustes->canary_auto_max_per_hour)) {
            return 'hourly_cap_reached';
        }
        $ocupadas = CanarySlots::occupied();
        $capacidad = (int) $ajustes->canary_capacity;
        if ($ocupadas > $capacidad) {
            return 'over_capacity';
        }
        if ($ocupadas >= $capacidad) {
            return 'capacity_full';
        }

        return null;
    }

    private function reject(MarketingConversation $conversation, int $messageId, string $reason): void
    {
        DB::table('ultron_operation_events')->insertOrIgnore([
            'uuid' => self::rejectionUuidFor($messageId),
            'event' => 'slot.auto_rejected',
            'mode' => OperationsState::modeLabel(CanarySlots::settings()),
            'slot_id' => null,
            'conversation_id' => (int) $conversation->id,
            'actor_type' => OperationsActor::TYPE_SYSTEM,
            'actor_admin_id' => null,
            'actor_name' => 'auto-admission',
            'reason' => $reason,
            'data' => json_encode(['message_id' => (string) $messageId], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    public static function requestIdFor(int $messageId): string
    {
        return strtolower(Uuid::uuid5(self::NAMESPACE, 'ultron-auto-admission:'.$messageId)->toString());
    }

    public static function rejectionUuidFor(int $messageId): string
    {
        return strtolower(Uuid::uuid5(self::NAMESPACE, 'ultron-auto-rejection:'.$messageId)->toString());
    }
}
