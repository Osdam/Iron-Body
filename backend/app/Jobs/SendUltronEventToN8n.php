<?php

namespace App\Jobs;

use App\Models\MarketingAutomationEvent;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\Ultron\UltronScope;
use App\Services\Observability\ChannelLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Entrega un evento comercial al webhook de ULTRON en n8n.
 *
 * Firma igual que el puente de bienestar que ya funciona —bearer + HMAC del
 * cuerpo + clave de idempotencia— porque n8n verifica lo mismo en los dos
 * sitios y tener dos esquemas de firma sería una forma elegante de equivocarse.
 *
 * NUNCA registra el secreto, la firma completa ni el cuerpo del mensaje.
 */
class SendUltronEventToN8n implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** Espera creciente: si n8n está caído, no se insiste cada veinte segundos. */
    public array $backoff = [20, 60, 180];

    /** Covers the bounded retries, including their backoff. */
    public int $uniqueFor = 600;

    public function __construct(public int $eventId)
    {
        // Carril del agente (02-12-2026, preparación del modo General): el turno de
        // ULTRON ocupa un worker mientras n8n redacta (9–27 s medidos), y en el
        // carril `commercial` solo hay 2 workers compartidos con los avisos a
        // socios y otros trabajos comerciales. `agent` tiene 4 workers propios y
        // hoy ociosos (`AnalyzeInboundMessage` está apagado), y no compite con la
        // ingesta de WhatsApp. Misma conexión `database` y misma tabla `jobs`.
        $lane = (array) config('queue.lanes.agent');
        $this->onQueue($lane['queue'] ?? 'agent');
    }

    /** Un evento se entrega una sola vez a la vez. */
    public function uniqueId(): string
    {
        return 'ultron-event:'.$this->eventId;
    }

    public function middleware(): array
    {
        // El cerrojo caduca a los 280 s: menos que los 360 s de `retry_after`
        // del carril `agent` (config/queue.php), para que el reintento de la
        // cola tras la muerte de un worker lo encuentre libre; y más que los
        // 240 s de `--timeout` de ese worker, para cubrir una ejecución viva.
        return [(new WithoutOverlapping($this->uniqueId()))->releaseAfter(10)->expireAfter(280)];
    }

    public function handle(MarketingAgentSwitch $agentSwitch): void
    {
        $event = MarketingAutomationEvent::find($this->eventId);

        if ($event === null || $event->status === MarketingAutomationEvent::STATUS_SENT) {
            return;
        }

        if ($event->correlation_id !== null) {
            Context::add('correlation_id', $event->correlation_id);
        }

        $url = trim((string) config('marketing.ultron.webhook_url'));
        $secret = (string) config('automation.webhook_secret');

        if (! (bool) config('marketing.ultron.enabled', false) || $url === '' || $secret === '') {
            // Apagado o sin configurar no es un fallo: es que no toca.
            $event->update([
                'status' => MarketingAutomationEvent::STATUS_SKIPPED,
                'last_error' => 'ultron deshabilitado o sin configuración',
            ]);

            return;
        }

        /*
         * La pausa del agente, también justo antes de salir hacia n8n: un evento
         * que ya estaba en la cola —o un reintento, o un `queue:retry` de IRON
         * GUARD— no sale si el agente se pausó después de que naciera. Queda
         * `skipped` con su motivo, y el vigía no lo cuenta como silencio.
         */
        if ($agentSwitch->pausedSince($event->created_at)) {
            $event->update([
                'status' => MarketingAutomationEvent::STATUS_SKIPPED,
                'last_error' => MarketingAgentSwitch::REASON,
            ]);

            ChannelLog::info('ultron.event.skipped', [
                'reason' => MarketingAgentSwitch::REASON,
                'event_id' => (int) $event->id,
            ]);

            return;
        }

        /*
         * EL FRENO Y EL ALCANCE, también justo antes de salir hacia n8n (H3):
         * {@see UltronScope::authorizes()} con el estado de AHORA. Un evento que
         * nació antes de echar el freno —o de liberar la plaza de su
         * conversación— no llega a n8n, y con él no se gasta modelo en un turno
         * que el commit iba a rechazar. Como la pausa: `skipped` con su motivo,
         * sin POST, y el vigía no lo cuenta como silencio.
         */
        $alcance = app(UltronScope::class)->authorizes((int) $event->conversation_id);
        if (! $alcance->allowed) {
            $event->update([
                'status' => MarketingAutomationEvent::STATUS_SKIPPED,
                'last_error' => $alcance->reason,
            ]);

            ChannelLog::info('ultron.event.skipped', [
                'reason' => $alcance->reason,
                'event_id' => (int) $event->id,
            ]);

            return;
        }

        $body = json_encode($event->payload_json ?? [], JSON_UNESCAPED_UNICODE) ?: '{}';
        $event->increment('attempts');

        try {
            $response = Http::timeout((int) config('marketing.ultron.timeout', 10))
                ->withHeaders([
                    'Authorization' => 'Bearer '.$secret,
                    'X-IronBody-Event' => $event->event_type,
                    'X-Idempotency-Key' => $event->idempotency_key,
                    'X-IronBody-Signature' => hash_hmac('sha256', $body, $secret),
                    'Content-Type' => 'application/json',
                ])
                ->withBody($body, 'application/json')
                ->post($url);

            if ($response->successful()) {
                $event->update([
                    'status' => MarketingAutomationEvent::STATUS_SENT,
                    'processed_at' => now(),
                    'last_error' => null,
                ]);

                ChannelLog::info('ultron.event.sent', [
                    'event_id' => $event->id,
                    'status_code' => $response->status(),
                    'attempts' => $event->attempts,
                ]);

                return;
            }

            // Sin el cuerpo de la respuesta: puede traer de vuelta el mensaje.
            $this->markFailed($event, 'http_'.$response->status());
        } catch (Throwable $e) {
            $this->markFailed($event, class_basename($e));
            throw $e; // deja que el job reintente con su backoff
        }
    }

    public function failed(Throwable $e): void
    {
        $event = MarketingAutomationEvent::find($this->eventId);

        if ($event !== null && $event->status !== MarketingAutomationEvent::STATUS_SENT) {
            $this->markFailed($event, 'job_failed:'.class_basename($e));
        }
    }

    private function markFailed(MarketingAutomationEvent $event, string $reason): void
    {
        $event->update([
            'status' => MarketingAutomationEvent::STATUS_FAILED,
            'last_error' => mb_substr($reason, 0, 250),
        ]);

        ChannelLog::warning('ultron.event.failed', [
            'event_id' => $event->id,
            'attempts' => $event->attempts,
            'reason' => $reason,
        ]);
    }
}
