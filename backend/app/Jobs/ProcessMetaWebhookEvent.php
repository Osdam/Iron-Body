<?php

namespace App\Jobs;

use App\Models\MarketingMessage;
use App\Models\MetaWebhookEvent;
use App\Models\WhatsappBusinessIntegration;
use App\Services\Marketing\LeadAttributionService;
use App\Services\Marketing\MarketingInboundMessageRouter;
use App\Services\Marketing\MarketingMessageDispatcher;
use App\Services\Marketing\Ultron\UltronDecideService;
use App\Services\Meta\MetaAuthService;
use App\Services\Meta\MetaConversationService;
use App\Services\Meta\MetaLeadService;
use App\Services\Meta\MetaWebhookService;
use App\Services\Observability\ChannelLog;
use App\Services\Outreach\Run\OutreachWhatsappProviderIdentities;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Throwable;

/**
 * Procesa (en cola) un evento de Meta YA PERSISTIDO y verificado por firma.
 *
 * El job recibe el id de la fila en `meta_webhook_events`, no el payload: así el
 * cuerpo original vive en un solo sitio, un reintento lee exactamente lo mismo
 * que la primera vez, y el estado del procesamiento (attempts, último error)
 * queda en la misma fila que se puede consultar desde el panel.
 *
 * Aquí ocurre el trabajo pesado: filtrar eventos, crear/actualizar lead +
 * conversación, registrar el mensaje entrante (idempotente por meta_message_id),
 * encolar la descarga de adjuntos y enrutar el texto al cerebro comercial según
 * los flags. NUNCA activa membresías ni pagos.
 */
class ProcessMetaWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** Backoff creciente: si Meta o la BD tosen, no insistimos cada 20s. */
    public array $backoff = [20, 60, 180];

    public function __construct(public int $eventId)
    {
        // El carril P0. Se fija en el constructor y no en cada `dispatch`
        // porque este job se encola desde cuatro sitios —webhook, replay,
        // remediación y simulación— y una barrera que hay que acordarse de
        // poner en cuatro sitios es una barrera que algún día falta en uno.
        $lane = (array) config('queue.lanes.whatsapp');
        $this->onQueue($lane['queue'] ?? 'whatsapp-high');
    }

    /**
     * Un evento se procesa una sola vez a la vez. Sin esto, un reintento que se
     * solapa con la ejecución original puede duplicar acciones del agente.
     */
    public function uniqueId(): string
    {
        return 'meta-webhook-event:'.$this->eventId;
    }

    public function middleware(): array
    {
        // Exclude execution, not enqueue: a lost job must remain replayable
        // while an old enqueue lock still exists. Processed status and message
        // uniqueness deduplicate effects; this lease still excludes live jobs.
        //
        // El cerrojo caduca a los 100 s: menos que los 120 s de `retry_after`
        // del carril `whatsapp` (config/queue.php), para que el reintento de la
        // cola tras la muerte de un worker lo encuentre libre en vez de agotar
        // los intentos; y más que los 60 s de `--timeout` de ese worker, para
        // seguir cubriendo una ejecución viva.
        return [(new WithoutOverlapping($this->uniqueId()))->releaseAfter(10)->expireAfter(100)];
    }

    public function handle(
        MetaWebhookService $webhook,
        MetaLeadService $leads,
        MetaConversationService $conversations,
        MarketingInboundMessageRouter $router,
        MarketingMessageDispatcher $dispatcher,
    ): void {
        $event = MetaWebhookEvent::find($this->eventId);

        if ($event === null) {
            ChannelLog::warning('meta.event.missing', ['event_id' => $this->eventId]);

            return;
        }

        // El correlation_id del request original manda, incluso si este job se
        // ejecuta días después por un replay.
        Context::add('correlation_id', $event->correlation_id);

        if ($event->status === MetaWebhookEvent::STATUS_PROCESSED) {
            ChannelLog::info('meta.event.skipped', [
                'reason' => 'already_processed',
                'event_id' => $event->id,
            ]);

            return;
        }

        $event->markProcessing();

        try {
            $this->process($event, $webhook, $leads, $conversations, $router, $dispatcher);
            $event->markProcessed();
        } catch (Throwable $e) {
            // ¿Queda algún reintento por delante? Si no, el evento queda 'dead'
            // y visible: nadie tiene que descubrirlo leyendo failed_jobs.
            $exhausted = $this->attempts() >= $this->tries;
            $event->markFailed(class_basename($e), $e->getMessage(), $exhausted);

            ChannelLog::error('meta.event.failed', [
                'event_id' => $event->id,
                'attempt' => $this->attempts(),
                'exhausted' => $exhausted,
                'error_class' => class_basename($e),
                'error_message' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    private function process(
        MetaWebhookEvent $event,
        MetaWebhookService $webhook,
        MetaLeadService $leads,
        MetaConversationService $conversations,
        MarketingInboundMessageRouter $router,
        MarketingMessageDispatcher $dispatcher,
    ): void {
        if (! (bool) config('marketing.inbound.meta_enabled', true)) {
            ChannelLog::info('meta.event.skipped', [
                'reason' => 'inbound_meta_disabled',
                'event_id' => $event->id,
            ]);

            return; // procesamiento de entrantes deshabilitado (modo registro off).
        }

        // El número esperado sale del resolvedor, no del .env directo: si el
        // canal se conectó desde el CRM, el .env todavía apunta al número
        // anterior y este filtro descartaría TODOS los mensajes entrantes.
        $expectedPhoneId = (string) app(MetaAuthService::class)->phoneNumberId();
        $events = $webhook->parseEvents((array) $event->payload);

        ChannelLog::info('meta.event.started', [
            'event_id' => $event->id,
            'attempt' => $this->attempts(),
            'parsed_events' => count($events),
        ]);

        foreach ($events as $parsed) {
            $numeroEntrante = (string) ($parsed['phone_number_id'] ?? '');

            /*
             * Aislamiento de la DEMOSTRACIÓN de la revisión de Meta.
             *
             * La app de Meta está suscrita a un único endpoint, así que los
             * eventos de una WABA de prueba llegan exactamente por aquí, con la
             * misma firma válida que los reales. Se cortan antes de nada: sin
             * este filtro crearían leads y conversaciones en la bandeja del
             * negocio, dispararían al agente comercial y contarían como
             * actividad real en la analítica.
             *
             * Va ANTES de la comprobación de número esperado a propósito. Esa
             * depende de que haya un número configurado, y si algún día llegara
             * vacío dejaría pasar todo; esta no depende de nada más que de la
             * fila de la integración, así que decide siempre.
             */
            if ($numeroEntrante !== '' && WhatsappBusinessIntegration::isReviewPhoneNumberId($numeroEntrante)) {
                ChannelLog::info('meta.event.skipped', [
                    'reason' => 'review_integration',
                    'event_id' => $event->id,
                    'received_phone_number_id' => $numeroEntrante,
                ]);

                continue;
            }

            // Seguridad multi-número: si el número configurado no coincide, ignorar.
            if ($expectedPhoneId !== '' && $numeroEntrante !== ''
                && ! hash_equals($expectedPhoneId, $numeroEntrante)) {
                ChannelLog::warning('meta.event.skipped', [
                    'reason' => 'phone_number_mismatch',
                    'event_id' => $event->id,
                    'received_phone_number_id' => $numeroEntrante,
                ]);

                continue;
            }

            if (str_starts_with((string) $parsed['kind'], 'status:')) {
                $this->handleStatus($conversations, $parsed);

                continue;
            }

            if ($parsed['kind'] === 'echo') {
                $this->handleEcho($event, $parsed, $leads, $conversations, $dispatcher);

                continue;
            }

            // Solo mensajes con remitente identificable.
            if ($parsed['kind'] !== 'message' || (empty($parsed['meta_user_id']) && empty($parsed['provider_user_id']))) {
                ChannelLog::info('meta.event.skipped', [
                    'reason' => 'not_a_message_or_no_sender',
                    'kind' => $parsed['kind'] ?? null,
                ]);

                continue;
            }

            $this->handleMessage($event, $parsed, $leads, $conversations, $router, $dispatcher);
        }
    }

    /**
     * Status callback (sent/delivered/read/failed). Se reconcilian fuera de
     * orden: un 'sent' que llega después de un 'read' no puede retroceder el
     * estado del mensaje.
     */
    private function handleStatus(MetaConversationService $conversations, array $parsed): void
    {
        $status = substr((string) $parsed['kind'], 7);

        $applied = $conversations->recordStatus(
            $parsed['message_id'],
            $status,
            $parsed['status_error'] ?? null,
            $parsed['timestamp'] ?? null,
        );

        ChannelLog::info('meta.status.recorded', [
            'meta_message_id' => $parsed['message_id'] ?? null,
            'status' => $status,
            'applied' => $applied,
            'error_code' => $parsed['status_error']['code'] ?? null,
        ]);
    }

    /**
     * Coexistencia (G-1): lo que una persona del equipo escribió desde la app WhatsApp Business o WhatsApp Web
     * (`smb_message_echoes`). Se guarda como saliente HUMANO en la conversación del cliente, que se busca —y si no
     * existe, se crea— exactamente como la de un entrante, para que su próxima respuesta también quede protegida. Así
     * las reglas de atención humana de ULTRON (la cortesía de la admisión y la revalidación del turno en vuelo,
     * {@see UltronDecideService::ineligibleReason()}) ven también al personal que
     * contesta fuera del CRM.
     *
     * Un eco NO es un entrante: no suma no-leídos, no crea evento `marketing.message.received` ni turno de ULTRON y no
     * pasa por el enrutador. Un `id` que ya existe (un saliente nuestro por la Cloud API —de ULTRON o del CRM— o una
     * reentrega) no se registra. `edit` y `revoke` modifican un mensaje anterior, cuyo propio eco ya cuenta: se saltan.
     * Una forma inesperada se registra en el log y se salta; nunca rompe el job.
     */
    private function handleEcho(
        MetaWebhookEvent $event,
        array $parsed,
        MetaLeadService $leads,
        MetaConversationService $conversations,
        MarketingMessageDispatcher $dispatcher,
    ): void {
        $cliente = (string) ($parsed['meta_user_id'] ?? '');
        $id = (string) ($parsed['message_id'] ?? '');
        $type = (string) ($parsed['message_type'] ?? '');

        if ($cliente === '' || $id === '' || $type === '') {
            ChannelLog::warning('meta.echo.skipped', [
                'reason' => 'malformed_echo',
                'event_id' => $event->id,
                'has_recipient' => $cliente !== '',
                'has_id' => $id !== '',
                'has_type' => $type !== '',
            ]);

            return;
        }

        if (in_array($type, ['edit', 'revoke'], true)) {
            ChannelLog::info('meta.echo.skipped', ['reason' => 'edit_or_revoke', 'event_id' => $event->id, 'message_type' => $type]);

            return;
        }

        // Antes de tocar leads: el eco de un saliente nuestro no debe crear ni actualizar nada.
        if (MarketingMessage::query()->where('meta_message_id', $id)->exists()) {
            // Sin el wamid en el log: lleva el teléfono del cliente codificado. El event_id basta para trazarlo.
            ChannelLog::info('meta.echo.skipped', ['reason' => 'already_recorded', 'event_id' => $event->id]);

            return;
        }

        $lead = $leads->resolveLead('whatsapp', $cliente, null);

        // Asegura el teléfono del lead, igual que con un entrante.
        if (empty($lead->phone)) {
            $phone = $dispatcher->normalizePhone($cliente);
            if ($phone !== null) {
                $lead->forceFill(['phone' => $phone])->save();
            }
        }

        $conversation = $leads->ensureConversation($lead, 'whatsapp');
        Context::add('conversation_id', $conversation->id);

        // Bajo el cerrojo de la conversación, el mismo de la ingesta y del commit de ULTRON: el eco queda registrado
        // antes de que un commit en curso revalide, o después de que termine (y entonces lo ve el envío diferido).
        $message = Cache::lock('marketing:conversation:'.$conversation->id, 30)->block(
            10,
            fn () => $conversations->recordEcho($conversation, $id, $parsed['text'], $this->echoMetadata($event, $parsed)),
        );

        ChannelLog::info($message === null ? 'meta.echo.skipped' : 'meta.echo.saved', array_filter([
            'reason' => $message === null ? 'already_recorded' : null,
            'message_id' => $message?->id,
            'conversation_id' => $conversation->id,
            'lead_id' => $lead->id,
            'message_type' => $type,
        ], fn ($v) => $v !== null));
    }

    /** Metadatos saneados del eco: su origen y lo mismo que guarda un entrante, sin el cuerpo crudo salvo que se pida. */
    private function echoMetadata(MetaWebhookEvent $event, array $parsed): array
    {
        $meta = array_filter([
            'origin' => 'business_app',
            'wa_id' => $parsed['wa_id'] ?? null,
            'phone_number_id' => $parsed['phone_number_id'] ?? null,
            'display_phone_number' => $parsed['display_phone_number'] ?? null,
            'message_type' => $parsed['message_type'] ?? null,
            'timestamp' => $parsed['timestamp'] ?? null,
            'correlation_id' => $event->correlation_id,
            'webhook_event_id' => $event->id,
        ], fn ($v) => $v !== null && $v !== []);

        if ((bool) config('marketing.inbound.store_raw_payload', false)) {
            $meta['raw_event'] = $parsed['raw'] ?? null;
        }

        return $meta;
    }

    private function handleMessage(
        MetaWebhookEvent $event,
        array $parsed,
        MetaLeadService $leads,
        MetaConversationService $conversations,
        MarketingInboundMessageRouter $router,
        MarketingMessageDispatcher $dispatcher,
    ): void {
        $type = (string) ($parsed['message_type'] ?? 'text');

        $lead = $parsed['channel'] === 'whatsapp'
            ? $leads->resolveAuthenticatedWhatsapp($event, $parsed)
            : $leads->resolveLead($parsed['channel'], $parsed['meta_user_id'], $parsed['name']);
        if ($lead === null) {
            return;
        }

        // Asegura el teléfono del lead (WhatsApp) para envíos futuros.
        if ($parsed['channel'] === 'whatsapp' && empty($lead->phone) && ! empty($parsed['wa_id'])) {
            $phone = $dispatcher->normalizePhone((string) $parsed['wa_id']);
            if ($phone !== null) {
                $lead->forceFill(['phone' => $phone])->save();
            }
        }

        $conversation = $leads->ensureConversation($lead, $parsed['channel']);
        Context::add('conversation_id', $conversation->id);

        /*
         * Atribucion: de donde vino esta persona.
         *
         * Se registra AQUI, con el lead y la conversacion ya resueltos, y antes
         * de enrutar el mensaje. Hasta ahora el bloque `referral` -el que dice
         * que anuncio toco alguien antes de escribir- solo quedaba dentro del
         * metadata del mensaje: util para mirarlo de a uno e inservible para
         * agrupar por campana o saber que pauta trae ventas.
         *
         * Es best-effort a proposito: perder una atribucion es infinitamente
         * preferible a perder el mensaje de un prospecto.
         */
        app(LeadAttributionService::class)->record(
            leadId: $lead->id,
            referral: $parsed['referral'] ?? null,
            conversationId: $conversation->id,
            contactId: $parsed['wa_id'] ?? $parsed['meta_user_id'] ?? null,
        );

        // Mensajes de una misma conversación se procesan en orden y sin
        // solaparse: dos entregas casi simultáneas no pueden intercalar sus
        // efectos sobre el mismo hilo. Si en 10s no se consigue el turno, se
        // deja escapar LockTimeoutException y el job entero se reintenta, que
        // es preferible a procesar fuera de orden.
        $result = Cache::lock('marketing:conversation:'.$conversation->id, 30)->block(
            10,
            fn () => $this->recordAndRoute($event, $parsed, $type, $lead, $conversation, $conversations, $router),
        );

        /*
         * El agente se encola con el cerrojo YA SOLTADO.
         *
         * El job del agente pide este mismo cerrojo para no analizar dos
         * mensajes de la misma persona a la vez. Encolarlo desde dentro se
         * bloquea contra sí mismo en cuanto la cola es síncrona —la simulación,
         * `dispatchSync`, la suite—, y con una cola real solo funciona por
         * casualidad de que el job corra más tarde. Fuera del cerrojo es
         * correcto en los dos casos.
         */
        MarketingInboundMessageRouter::flushDeferred((array) $result);
    }

    private function recordAndRoute(
        MetaWebhookEvent $event,
        array $parsed,
        string $type,
        $lead,
        $conversation,
        MetaConversationService $conversations,
        MarketingInboundMessageRouter $router,
    ): array {
        $message = $conversations->recordInbound(
            $conversation,
            $parsed['message_id'],
            $parsed['text'],
            $this->messageMetadata($event, $parsed),
        );

        // Una identidad H9 ya observada conserva sus bajas incluso durante
        // backout de preparación. El ledger firmado acredita el origen; esto
        // solo puede retirar, nunca conceder una autorización.
        if ($message !== null && $parsed['channel'] === 'whatsapp') {
            app(OutreachWhatsappProviderIdentities::class)
                ->recordAuthenticatedOptOut($event, $parsed, $lead, $message);
        }

        // Idempotencia: si el mensaje ya existía, no re-analizar.
        if ($message === null || ! $message->wasRecentlyCreated) {
            ChannelLog::info('meta.message.skipped', [
                'reason' => 'duplicate_message',
                'conversation_id' => $conversation->id,
                'meta_message_id' => $parsed['message_id'] ?? null,
            ]);

            return [];
        }

        ChannelLog::info('meta.message.saved', [
            'message_id' => $message->id,
            'conversation_id' => $conversation->id,
            'lead_id' => $lead->id,
            'message_type' => $type,
            'has_media' => ! empty($parsed['media']),
        ]);

        // Adjuntos: la descarga va a su propia cola. El mensaje ya existe en el
        // inbox aunque el archivo tarde o falle; el humano ve que llegó algo.
        $router->attachMedia($message, $parsed);

        $result = $router->route($lead, $conversation, $message, $parsed);

        ChannelLog::info('meta.message.routed', [
            'channel' => $parsed['channel'],
            'conversation_id' => $conversation->id,
            'message_type' => $type,
            'skipped' => $result['skipped'] ?? false,
            'reason' => $result['reason'] ?? null,
            'agent_queued' => isset($result['analyze_async']),
        ]);

        return $result;
    }

    /** Metadatos saneados del mensaje (sin datos sensibles). */
    private function messageMetadata(MetaWebhookEvent $event, array $parsed): array
    {
        $meta = array_filter([
            'wa_id' => $parsed['wa_id'] ?? null,
            'phone_number_id' => $parsed['phone_number_id'] ?? null,
            'display_phone_number' => $parsed['display_phone_number'] ?? null,
            'message_type' => $parsed['message_type'] ?? null,
            'timestamp' => $parsed['timestamp'] ?? null,
            'correlation_id' => $event->correlation_id,
            'webhook_event_id' => $event->id,
            // Respuesta a un mensaje citado: el inbox lo dibuja como cita.
            'context' => $parsed['context'] ?? null,
            // Payload de botón/lista pulsado, ubicación, contactos, reacción…
            'interactive' => $parsed['interactive'] ?? null,
            'location' => $parsed['location'] ?? null,
            'contacts' => $parsed['contacts'] ?? null,
            'reaction' => $parsed['reaction'] ?? null,
            'referral' => $parsed['referral'] ?? null,
            'system' => $parsed['system'] ?? null,
            'errors' => $parsed['errors'] ?? null,
        ], fn ($v) => $v !== null && $v !== []);

        if (! empty($parsed['unsupported'])) {
            $meta['unsupported_message'] = true;
        }

        if ((bool) config('marketing.inbound.store_raw_payload', false)) {
            $meta['raw_event'] = $parsed['raw'] ?? null;
        }

        return $meta;
    }
}
