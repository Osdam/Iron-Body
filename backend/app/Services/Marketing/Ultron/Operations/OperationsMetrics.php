<?php

namespace App\Services\Marketing\Ultron\Operations;

use App\Models\MarketingAiAction;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingMessage;
use App\Models\UltronOperationEvent;
use App\Services\Marketing\Ultron\UltronSource;
use App\Services\Marketing\WhatsappOutboxService;
use Carbon\CarbonInterface;

/**
 * Las cifras REALES del Centro de Operaciones: los contadores de 24 horas de `GET ultron/operations` y las medidas
 * por hora que la guarda compara con los umbrales del General. Solo lecturas acotadas por fecha.
 *
 * Qué cuenta cada una (sin inventar nada):
 *  - turnos: eventos de entrante (`marketing.message.received`) que no quedaron `skipped`;
 *  - admisiones, rechazos automáticos, liberaciones, derivaciones y suspensiones: el historial de operaciones;
 *  - envíos bloqueados: turnos que el commit bloqueó (`metadata.blocked_reason`) y salientes de la IA en estado
 *    `blocked` (el estado final del outbox del bloque A);
 *  - errores de generación: eventos de entrante que no llegaron a n8n (`failed`);
 *  - errores de entrega: salientes de la IA en `failed` o `dead`;
 *  - relevos humanos: acciones `human_takeover`.
 */
class OperationsMetrics
{
    /** El estado final del outbox para un saliente de la IA denegado por el alcance (bloque A). */
    public const OUTBOX_BLOCKED = 'blocked';

    /** @return array{turns:int, admissions:int, auto_rejections:int, releases:int, handoffs:int, blocked_sends:int, generation_errors:int, delivery_errors:int, suspensions:int} */
    public function counters(CarbonInterface $since): array
    {
        $eventos = UltronOperationEvent::query()
            ->where('created_at', '>=', $since)
            ->whereIn('event', ['slot.assigned', 'slot.auto_admitted', 'slot.auto_rejected', 'slot.released', 'slot.handoff', 'slot.suspended'])
            ->selectRaw('event, count(*) as total')
            ->groupBy('event')
            ->pluck('total', 'event')
            ->map(fn ($n) => (int) $n)
            ->all();

        return [
            'turns' => $this->turns($since),
            'admissions' => ($eventos['slot.assigned'] ?? 0) + ($eventos['slot.auto_admitted'] ?? 0),
            'auto_rejections' => $eventos['slot.auto_rejected'] ?? 0,
            'releases' => $eventos['slot.released'] ?? 0,
            'handoffs' => $eventos['slot.handoff'] ?? 0,
            'blocked_sends' => $this->blockedSends($since),
            'generation_errors' => $this->generationErrors($since),
            'delivery_errors' => $this->deliveryErrors($since),
            'suspensions' => $eventos['slot.suspended'] ?? 0,
        ];
    }

    public function turns(CarbonInterface $since): int
    {
        return MarketingAutomationEvent::query()
            ->where('event_type', MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED)
            ->where('status', '!=', MarketingAutomationEvent::STATUS_SKIPPED)
            ->where('created_at', '>=', $since)
            ->count();
    }

    public function blockedSends(CarbonInterface $since): int
    {
        $commits = MarketingAiAction::query()
            ->where('source_type', UltronSource::INBOUND_MESSAGE)
            ->where('created_at', '>=', $since)
            ->whereNotNull('metadata->blocked_reason')
            ->count();
        $salientes = MarketingMessage::query()
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->where('sender_type', MarketingMessage::SENDER_AI)
            ->where('status', self::OUTBOX_BLOCKED)
            ->where('updated_at', '>=', $since)
            ->count();

        return $commits + $salientes;
    }

    public function generationErrors(CarbonInterface $since): int
    {
        return MarketingAutomationEvent::query()
            ->where('event_type', MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED)
            ->where('status', MarketingAutomationEvent::STATUS_FAILED)
            ->where('created_at', '>=', $since)
            ->count();
    }

    public function deliveryErrors(CarbonInterface $since): int
    {
        return MarketingMessage::query()
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->where('sender_type', MarketingMessage::SENDER_AI)
            ->whereIn('status', [WhatsappOutboxService::STATUS_FAILED, WhatsappOutboxService::STATUS_DEAD])
            ->where('updated_at', '>=', $since)
            ->count();
    }

    public function humanHandoffs(CarbonInterface $since): int
    {
        return MarketingAiAction::query()
            ->where('action_type', 'human_takeover')
            ->where('created_at', '>=', $since)
            ->count();
    }
}
