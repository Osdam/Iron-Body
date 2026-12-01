<?php

namespace App\Services\Marketing\Ultron\Operations;

use App\Models\MarketingAiAction;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingMessage;
use App\Models\UltronAbort;
use App\Models\UltronOperationEvent;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\Ultron\UltronDecideService;
use App\Services\Marketing\Ultron\UltronSource;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * LOS TURNOS MUDOS: quién preguntó y no recibió nada. Es la detección de {@see \App\Console\Commands\Marketing\UltronTurnWatchdog},
 * sacada a un servicio sin cambiar su criterio para que la usen también soltar el freno (409 si hay huérfanos en la
 * ventana del vigía), la salud del Centro de Operaciones y la guarda del modo General.
 *
 * Un evento atendible (`marketing_automation_events`) sin desenlace (`marketing_ai_actions`) es un turno HUÉRFANO, salvo
 * que la conversación recibiera después una respuesta (de la máquina o de una persona) o que dejara de ser atendible
 * entre medias (la pausa solo excusa con constancia). De solo lectura.
 */
class SilentTurns
{
    /** El motivo con que el commit bloquea un turno relevado por un mensaje más nuevo. */
    private const BLOQUEO_POR_RELEVO = 'superseded';

    /** Gracia y ventana por defecto del vigía (las de su programación: `--minutes=10`, `--window=360`). */
    public const DEFAULT_GRACE_MINUTES = 10;

    public const DEFAULT_WINDOW_MINUTES = 360;

    public function __construct(private readonly UltronDecideService $decide) {}

    /**
     * Huérfanos en la ventana por defecto del vigía, contados hasta ahora menos la gracia.
     *
     * @return Collection<int,array{message_id:int,conversation_id:int,event_id:int,event_status:string,event_at:?string,waited_minutes:int}>
     */
    public function inWatchdogWindow(int $limit = 200): Collection
    {
        return $this->orphans(
            now()->subMinutes(self::DEFAULT_GRACE_MINUTES),
            now()->subMinutes(self::DEFAULT_WINDOW_MINUTES),
            null,
            $limit,
        );
    }

    /**
     * Turnos atendibles sin desenlace y sin respuesta posterior.
     *
     * @return Collection<int,array{message_id:int,conversation_id:int,event_id:int,event_status:string,event_at:?string,waited_minutes:int}>
     */
    public function orphans(DateTimeInterface $corte, DateTimeInterface $ventana, mixed $desde = null, int $limit = 200, int $graceMinutes = self::DEFAULT_GRACE_MINUTES): Collection
    {
        $eventos = MarketingAutomationEvent::query()
            ->where('event_type', MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED)
            ->whereNotNull('message_id')
            ->where('created_at', '<', $corte)
            ->where('created_at', '>=', $ventana)
            // `skipped` significa que ni se intentó (flag apagado): no prometió
            // ningún turno, así que tampoco puede haberlo perdido.
            ->where('status', '!=', MarketingAutomationEvent::STATUS_SKIPPED)
            ->when($desde, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get(['id', 'message_id', 'conversation_id', 'status', 'decide_outcome', 'created_at']);

        return $eventos
            ->filter(fn (MarketingAutomationEvent $e) => ! $this->tuvoDesenlace($e)
                && ! $this->respondidaDespues($e)
                && ! $this->yaNoEraAtendible($e)
                && ! $this->loCortoElFrenoOElAlcance($e, $graceMinutes))
            ->map(fn (MarketingAutomationEvent $e) => [
                'message_id' => (int) $e->message_id,
                'conversation_id' => (int) $e->conversation_id,
                'event_id' => (int) $e->id,
                'event_status' => (string) $e->status,
                'event_at' => optional($e->created_at)->toIso8601String(),
                'waited_minutes' => (int) ($e->created_at?->diffInMinutes(now()) ?? 0),
            ])
            ->values();
    }

    /**
     * ¿Merece el freno o la suspensión? Solo los que SÍ llegaron a n8n (`sent`) o murieron intentándolo (`failed`):
     * un `pending` atascado es un evento que todavía no salió de la cola (ocurre en cada despliegue).
     *
     * @param  array{event_status:string}  $huerfano
     */
    public static function actionable(array $huerfano): bool
    {
        return $huerfano['event_status'] !== MarketingAutomationEvent::STATUS_PENDING;
    }

    /**
     * ¿Existe la fila que dice que ese turno terminó en algo? Un `skipped` sin saliente NO es desenlace: es el turno
     * que se rindió sin mandar nada.
     */
    public function tuvoDesenlace(MarketingAutomationEvent $e): bool
    {
        $accion = MarketingAiAction::query()
            ->where('source_type', UltronSource::INBOUND_MESSAGE)
            ->where('source_event_id', (int) $e->message_id)
            ->latest('id')
            ->first(['id', 'status', 'metadata']);

        if ($accion === null) {
            return false;
        }

        if ((string) $accion->status !== 'skipped') {
            return true;
        }

        // Rendido: sólo cuenta si algo salió de verdad.
        return data_get($accion->metadata, 'outbound.message_id') !== null;
    }

    /** ¿Le contestamos después por otra vía (de la máquina o de una persona)? */
    private function respondidaDespues(MarketingAutomationEvent $e): bool
    {
        return MarketingMessage::query()
            ->where('conversation_id', (int) $e->conversation_id)
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->where('id', '>', (int) $e->message_id)
            ->exists();
    }

    /** ¿Dejó de ser atendible entre medias? No contestar entonces es lo correcto, no un silencio. */
    private function yaNoEraAtendible(MarketingAutomationEvent $e): bool
    {
        $conversation = MarketingConversation::with('lead')->find((int) $e->conversation_id);
        $message = MarketingMessage::find((int) $e->message_id);

        if ($conversation === null || $message === null) {
            return true; // ya no hay a quién contestar
        }

        $motivo = $this->decide->ineligibleReason($conversation, $message);
        if ($motivo !== MarketingAgentSwitch::REASON) {
            return $motivo !== null;
        }

        // La pausa es el ÚNICO motivo (va la última en ineligibleReason): solo
        // excusa el turno si consta que lo cortó ella.
        return $this->laPausaLoCorto($e);
    }

    /**
     * ¿Lo cortó el FRENO o un cambio de ALCANCE mientras podía estar en vuelo? Desde el bloque A, `decide` y el commit
     * responden 423/403 con el freno echado o fuera de alcance SIN dejar `decide_outcome` ni acción: la única
     * constancia es el propio freno (`ultron_aborts.engaged_at`) o el evento de operaciones (plaza liberada,
     * suspendida o derivada en esa conversación; bajada del General a Canarios), echado DENTRO de la vida posible del
     * turno: entre su nacimiento y la gracia del vigía.
     *
     * Acotado así a propósito: un turno que ya estaba mudo cuando llegó el freno (más viejo que la gracia) NO se
     * absuelve. Por eso los huérfanos que hicieron que el vigía echara el freno siguen contando, y siguen impidiendo
     * soltarlo. La pausa conserva su regla propia, con constancia ({@see laPausaLoCorto()}).
     */
    private function loCortoElFrenoOElAlcance(MarketingAutomationEvent $e, int $graceMinutes): bool
    {
        $nacio = $e->created_at;
        if ($nacio === null) {
            return false;
        }
        $hasta = $nacio->copy()->addMinutes(max(1, $graceMinutes));

        if (UltronAbort::query()->where('engaged_at', '>=', $nacio)->where('engaged_at', '<=', $hasta)->exists()) {
            return true;
        }

        return UltronOperationEvent::query()
            ->where('created_at', '>=', $nacio)
            ->where('created_at', '<=', $hasta)
            ->where(fn ($q) => $q
                ->where(fn ($c) => $c->where('conversation_id', (int) $e->conversation_id)->whereIn('event', ['slot.released', 'slot.suspended', 'slot.handoff']))
                ->orWhere('event', 'general.auto_descent')
                ->orWhere(fn ($m) => $m->where('event', 'mode.changed')->where('data->from', 'general')->where('data->to', 'canary')))
            ->exists();
    }

    /** ¿Consta que fue la pausa del agente la que dejó este turno sin respuesta? Solo con constancia, nunca por cercanía. */
    private function laPausaLoCorto(MarketingAutomationEvent $e): bool
    {
        $mensaje = (int) $e->message_id;

        if ($e->decide_outcome === MarketingAutomationEvent::OUTCOME_AGENT_PAUSED
            || $this->accionCortadaPorLaPausa([$mensaje])) {
            return true;
        }

        $relevado = $e->decide_outcome === MarketingAutomationEvent::OUTCOME_SUPERSEDED
            || $this->accionesDe([$mensaje])->contains(
                fn (MarketingAiAction $a) => data_get($a->metadata, 'blocked_reason') === self::BLOQUEO_POR_RELEVO
            );
        if (! $relevado) {
            return false;
        }

        $posteriores = MarketingAutomationEvent::query()
            ->where('event_type', MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED)
            ->where('conversation_id', (int) $e->conversation_id)
            ->where('message_id', '>', $mensaje)
            ->get(['message_id', 'status', 'last_error', 'decide_outcome']);

        return $posteriores->contains(
            fn (MarketingAutomationEvent $p) => $p->decide_outcome === MarketingAutomationEvent::OUTCOME_AGENT_PAUSED
                || ($p->status === MarketingAutomationEvent::STATUS_SKIPPED && $p->last_error === MarketingAgentSwitch::REASON)
        ) || $this->accionCortadaPorLaPausa($posteriores->pluck('message_id')->map(fn ($id) => (int) $id)->all());
    }

    /** @param  list<int>  $mensajes */
    private function accionCortadaPorLaPausa(array $mensajes): bool
    {
        return $this->accionesDe($mensajes)->contains(
            fn (MarketingAiAction $a) => data_get($a->metadata, 'blocked_reason') === MarketingAgentSwitch::REASON
                || data_get($a->metadata, 'outbound.reason') === MarketingAgentSwitch::REASON
        );
    }

    /**
     * @param  list<int>  $mensajes
     * @return Collection<int,MarketingAiAction>
     */
    private function accionesDe(array $mensajes): Collection
    {
        if ($mensajes === []) {
            return collect();
        }

        return MarketingAiAction::query()
            ->where('source_type', UltronSource::INBOUND_MESSAGE)
            ->whereIn('source_event_id', $mensajes)
            ->get(['metadata']);
    }
}
