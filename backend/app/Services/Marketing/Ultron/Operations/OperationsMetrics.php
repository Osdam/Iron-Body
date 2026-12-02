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
 *  - envíos bloqueados: turnos que el commit bloqueó (`metadata.blocked_reason`, salvo los de {@see NOT_A_BLOCK}) y
 *    salientes de la IA que el alcance retuvo antes de la red (bloque A: el outbox y el envío diferido los dejan en
 *    `dead` con el código en `last_error_message`, ver {@see BLOCKED_SEND_CODES});
 *  - errores de generación: eventos de entrante que no llegaron a n8n (`failed`);
 *  - errores de entrega: salientes de la IA en `failed` o `dead` que NO son un bloqueo del alcance ni un motivo de
 *    {@see NOT_A_BLOCK};
 *  - relevos humanos: acciones `human_takeover`.
 */
class OperationsMetrics
{
    /**
     * Los códigos con que el bloque A deja en `dead` un saliente de la IA retenido por el alcance justo antes de la
     * red (`last_error_message` y `metadata.failure.code`): los del outbox y, `not_canary`, el del envío diferido.
     */
    public const BLOCKED_SEND_CODES = [
        'ultron_disabled', 'ultron_aborted', 'agent_paused', 'not_canary_conversation', 'canary_slot_suspended',
        'scope_unavailable', 'not_canary',
    ];

    /**
     * Motivos que NO son ni un envío bloqueado ni un error de entrega, sino el comportamiento correcto (02-12-2026):
     *  - `superseded` (simulación de los límites del General con 30 días reales): la persona volvió a escribir antes de
     *    la respuesta; ese turno no sale y contesta el de su mensaje más reciente (`UltronCommitService`, `supersededBy`).
     *  - `human_replied` (G-1): una persona del equipo contestó después del entrante del turno (desde el CRM o, en
     *    coexistencia, desde la app WhatsApp Business); la respuesta de la máquina no sale a la vez que la suya.
     * Valen igual en el commit (`metadata.blocked_reason`) y en el envío diferido, que guarda el motivo en
     * `last_error_message`. Contarlos hacía que una ráfaga normal de mensajes, o el personal contestando, superara un
     * umbral y bajara sola el General a Canarios.
     */
    public const NOT_A_BLOCK = ['superseded', 'human_replied'];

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
            ->whereNotIn('metadata->blocked_reason', self::NOT_A_BLOCK)
            ->count();
        $salientes = MarketingMessage::query()
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->where('sender_type', MarketingMessage::SENDER_AI)
            ->where('status', WhatsappOutboxService::STATUS_DEAD)
            ->whereIn('last_error_message', self::BLOCKED_SEND_CODES)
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
            // Un bloqueo del alcance no es un error de entrega: se cuenta en los bloqueados, no aquí dos veces. Y lo de
            // NOT_A_BLOCK (un envío diferido cancelado por `superseded` o `human_replied`) no es ninguna de las dos cosas.
            ->where(fn ($q) => $q->whereNull('last_error_message')
                ->orWhereNotIn('last_error_message', array_merge(self::BLOCKED_SEND_CODES, self::NOT_A_BLOCK)))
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
