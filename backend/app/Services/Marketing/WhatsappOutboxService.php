<?php

namespace App\Services\Marketing;

use App\Models\MarketingAiAction;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\MarketingMessageAttachment;
use App\Services\Marketing\Ultron\UltronCommercialDeliveryReceipt;
use App\Services\Marketing\Ultron\UltronScope;
use App\Services\Meta\MetaMediaService;
use App\Services\Meta\MetaMessagingService;
use App\Services\Observability\ChannelLog;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Run\Campaigns\CampaignSendAuthorization;
use App\Services\Outreach\Run\Campaigns\CampaignSendDenied;
use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use App\Services\Outreach\Run\Canary\CanaryAuthorizationDenied;
use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use App\Services\Outreach\Run\OutreachConsentConfig;
use App\Services\Outreach\Run\OutreachWhatsappProviderIdentities;
use App\Services\Outreach\Run\WhatsappC9Authorization;
use App\Services\Outreach\Run\WhatsappRetrySafety;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Throwable;

/**
 * Entrega de un mensaje saliente ya registrado, con reintentos acotados.
 *
 * Una aceptación conocida (meta_message_id) nunca se repite. Un intento que
 * expira en vuelo tampoco se reintenta automáticamente: queda visible para
 * revisión. En el camino diferido del asesor ocurre lo mismo con un fallo de
 * transporte; en el resto del tráfico ese fallo se reintenta (recordFailure).
 * Cache y claim transaccional por fila excluyen entregas locales simultáneas;
 * esto no promete exactly-once a través de la frontera del proveedor.
 *
 * Un fallo no es un fallo cualquiera. Un 429 por límite de tasa es pasajero y
 * merece otro intento; un número que no tiene WhatsApp no mejora por insistir,
 * y reintentarlo solo gasta cuota y ensucia el inbox. `MetaMessagingService`
 * decide cuál es cuál y aquí se actúa en consecuencia.
 */
class WhatsappOutboxService
{
    /** Estado inicial de un saliente que aún no ha salido. */
    public const STATUS_QUEUED = 'queued';

    /** Meta lo aceptó. Los callbacks lo llevarán a delivered/read. */
    public const STATUS_SENT = 'sent';

    /** Falló y aún quedan intentos por delante. */
    public const STATUS_FAILED = 'failed';

    /** Se agotaron los intentos o el fallo no tiene arreglo: mira un humano. */
    public const STATUS_DEAD = 'dead';

    /** Meta apagado: se preparó pero no salió. Sigue siendo un éxito de flujo. */
    public const STATUS_DRY_RUN = 'dry_run';

    /** Longer than the bounded provider calls; an expired attempt is unknown, not safe to resend. */
    public const DELIVERY_LEASE_SECONDS = 300;

    public const DELIVERY_PROTOCOL = 'whatsapp-outbox/2';

    private const DELIVERY_META = 'outbox_delivery';

    /**
     * Hito 9 · W9 (SC-10): por qué un REINTENTO de una plantilla de la
     * automatización comercial ya no sale (los mismos códigos que la puerta,
     * {@see MarketingMessageDispatcher::dispatchWhatsappTemplate()}) y cómo lo
     * lee quien atiende el Inbox.
     *
     * @var array<string, array{title: string, message: string}>
     */
    public const OUTREACH_TEMPLATE_REFUSALS = [
        'do_not_contact' => [
            'title' => 'No se envió: la persona pidió que no le escriban',
            'message' => 'Este mensaje automático esperaba un reintento y se canceló: el contacto está marcado como «no contactar» o rechazó el tratamiento de sus datos.',
        ],
        'no_proactive_consent' => [
            'title' => 'No se envió: ya no consta la autorización para escribirle primero',
            'message' => 'Este mensaje automático esperaba un reintento y se canceló: la autorización de la persona ya no está vigente.',
        ],
        'do_not_contact_sibling' => [
            'title' => 'No se envió: este número pidió que no le escriban',
            'message' => 'Este mensaje automático esperaba un reintento y se canceló: otro registro con el mismo número está marcado como «no contactar».',
        ],
        'outreach_retry_blocked' => [
            'title' => 'No se envió: la campaña o su autorización requieren revisión',
            'message' => 'El reintento automático se canceló al comprobar los permisos, la campaña y sus controles actuales. Revisa la campaña y el consentimiento antes de preparar otro contacto.',
        ],
    ];

    /**
     * Por qué un saliente de la máquina ya no sale cuando ULTRON no lo autoriza
     * ({@see UltronScope::authorizes()}) y cómo lo lee quien atiende el Inbox.
     *
     * @var array<string, array{title: string, message: string}>
     */
    public const SCOPE_REFUSALS = [
        'ultron_disabled' => [
            'title' => 'No se envió: ULTRON está apagado',
            'message' => 'Esta respuesta automática se canceló porque ULTRON está apagado. Si hace falta, contesta a mano.',
        ],
        'ultron_aborted' => [
            'title' => 'No se envió: el freno de ULTRON está echado',
            'message' => 'Esta respuesta automática se canceló porque el freno de emergencia de ULTRON está echado. Si hace falta, contesta a mano.',
        ],
        UltronScope::REASON_NOT_IN_SCOPE => [
            'title' => 'No se envió: ULTRON ya no atiende esta conversación',
            'message' => 'Esta respuesta automática se canceló porque la conversación salió del alcance de ULTRON (por ejemplo, se liberó su plaza). Si hace falta, contesta a mano.',
        ],
        UltronScope::REASON_SLOT_SUSPENDED => [
            'title' => 'No se envió: la plaza de esta conversación está suspendida',
            'message' => 'Esta respuesta automática se canceló porque la plaza canaria de la conversación está suspendida. Si hace falta, contesta a mano.',
        ],
        UltronScope::REASON_UNAVAILABLE => [
            'title' => 'No se envió: no se pudo comprobar el estado de ULTRON',
            'message' => 'Esta respuesta automática se canceló porque no se pudo leer el estado de ULTRON. Si hace falta, contesta a mano.',
        ],
    ];

    /**
     * Los salientes con remitente `ai` que NO son respuestas de ULTRON y que la
     * revalidación de alcance no toca: los avisos transaccionales de pago
     * ({@see MarketingAgentSwitch::TRANSACTIONAL_KINDS}), las plantillas de la
     * automatización comercial y los mensajes de cobro. El enlace de cobro de
     * ULTRON queda fuera del alcance pero no del techo ni del freno
     * ({@see self::ultronPaymentLink()}).
     */
    public const SCOPE_EXEMPT_KINDS = [...MarketingAgentSwitch::TRANSACTIONAL_KINDS, 'outreach_template', 'payment_link', 'payment_pending'];

    public function __construct(
        private readonly MetaMessagingService $messaging,
        private readonly MarketingAgentSwitch $agentSwitch = new MarketingAgentSwitch,
    ) {}

    /**
     * Intenta entregar un mensaje. Idempotente: llamarlo dos veces sobre el
     * mismo mensaje no lo envía dos veces.
     *
     * @return array{sent:bool,provider_message_id:?string,reason:?string,retryable:bool}
     */
    public function deliver(MarketingMessage $message, string $to): array
    {
        $lock = Cache::lock('marketing:outbox:'.$message->id, self::DELIVERY_LEASE_SECONDS);
        if (! $lock->get()) {
            return self::notSent('delivery_in_progress');
        }
        try {
            $current = $message->newQuery()->find($message->id);
            if ($current === null) {
                return self::notSent('message_not_found');
            }
            $authorization = app(CanaryAuthorization::class);
            if ($authorization->requiresMessageAuthorization($current)) {
                $authorization->enforceCohortSafety();
            }
            $deliver = fn (): array => $this->deliverLocked($current, $to);
            // El mismo fence de las paradas abarca también la persistencia de
            // la recepción. El fence HTTP interior es reentrante, no otro envío.
            $result = ($authorization->requiresMessageAuthorization($current) || app(ApprovedOfferAuthorization::class)->requiresMessage($current) || app(CampaignSendAuthorization::class)->requiresMessage($current))
                ? $authorization->withEmergencyFence($deliver)
                : $deliver();
            $message->setRawAttributes($current->getAttributes(), true);

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function deliverLocked(MarketingMessage $message, string $to): array
    {
        // Meta pudo aceptar y persistirse la recepción del permiso antes de
        // fallar el save del Inbox. Reparar ese ID no necesita permiso vigente
        // y nunca vuelve a llamar al proveedor, tampoco después de una parada.
        $authorization = app(CanaryAuthorization::class);
        if (empty($message->meta_message_id) && $authorization->requiresMessageAuthorization($message)
            && ($accepted = $authorization->acceptedReceipt($message)) !== null) {
            $message->forceFill([
                'status' => self::STATUS_SENT, 'meta_message_id' => $accepted,
                'last_error_code' => null, 'last_error_message' => null,
                'next_attempt_at' => null, 'metadata' => $this->deliveryMetadata($message, 'accepted'),
            ])->save();
        }
        $campaign = app(CampaignSendAuthorization::class);
        if (empty($message->meta_message_id) && $campaign->requiresMessage($message)
            && ($accepted = $campaign->acceptedReceipt($message)) !== null) {
            $message->forceFill(['status' => self::STATUS_SENT, 'meta_message_id' => $accepted, 'last_error_code' => null, 'last_error_message' => null,
                'next_attempt_at' => null, 'metadata' => $this->deliveryMetadata($message, 'accepted')])->save();
        }
        // Ya salió. Este es el punto que impide el doble envío.
        if (! empty($message->meta_message_id)) {
            $this->reconcileReceipt($message);
            $this->reconcileProviderIdentity($message);
            ChannelLog::info('outbox.skipped', [
                'reason' => 'already_delivered',
                'message_id' => $message->id,
            ]);

            return [
                'sent' => true,
                'provider_message_id' => $message->meta_message_id,
                'reason' => 'already_delivered',
                'retryable' => false,
            ];
        }

        if ($campaign->recoverUncertainDelivery($message)) {
            return $this->unknown($message);
        }

        if ($message->status === self::STATUS_DEAD) {
            return self::notSent(data_get($message->metadata, self::DELIVERY_META.'.state') === 'unknown'
                ? 'delivery_outcome_unknown' : 'dead');
        }

        if ($campaign->requiresMessage($message) && ! $campaign->allowsMessage($message, $to)) {
            $message->forceFill(['status' => self::STATUS_DEAD, 'last_error_code' => null, 'last_error_message' => 'campaign_authorization_unverifiable', 'next_attempt_at' => null])->save();

            return self::notSent('campaign_authorization_unverifiable');
        }
        $offer = app(ApprovedOfferAuthorization::class);
        if ($offer->requiresMessage($message) && ($offerDenial = $offer->jobRefusal((string) app(CampaignSendAuthorization::class)->jobUuidForMessage($message), $message)) !== null) {
            $message->forceFill(['status' => self::STATUS_DEAD, 'last_error_code' => null, 'last_error_message' => $offerDenial, 'next_attempt_at' => null])->save();

            return self::notSent($offerDenial);
        }

        if (data_get($message->metadata, 'outbox_deferred') === true) {
            $refusal = app(MarketingMessageDispatcher::class)->preparedDeliveryRefusal($message, $to);
            if ($refusal !== null) {
                $message->newQuery()->whereKey($message->id)->whereNull('meta_message_id')->update([
                    'status' => self::STATUS_DEAD, 'next_attempt_at' => null, 'last_error_message' => $refusal]);
                $message->refresh();
                if (! empty($message->meta_message_id)) {
                    return $this->deliverLocked($message, $to);
                }

                return self::notSent($refusal);
            }
        }

        // Una persona manda sobre la IA, también hacia atrás.
        if ($this->supersededByHuman($message)) {
            $message->forceFill([
                'status' => self::STATUS_DEAD,
                'last_error_message' => 'superseded_by_human_takeover',
                'next_attempt_at' => null,
            ])->save();

            ChannelLog::info('outbox.cancelled', [
                'reason' => 'human_takeover',
                'message_id' => $message->id,
                'conversation_id' => $message->conversation_id,
            ]);

            return [
                'sent' => false,
                'provider_message_id' => null,
                'reason' => 'human_takeover',
                'retryable' => false,
            ];
        }

        $canaryAuthorization = app(CanaryAuthorization::class);
        if ($canaryAuthorization->requiresMessageAuthorization($message)
            && ! $canaryAuthorization->allowsMessage($message, $to)) {
            // Un mensaje ligado al ejercicio nunca vuelve a la ruta Legacy al
            // apagar la bandera, reanudar General o alterar sus metadatos.
            $message->forceFill([
                'status' => self::STATUS_DEAD, 'last_error_code' => null,
                'last_error_message' => 'canary_authorization_unverifiable', 'next_attempt_at' => null,
            ])->save();

            return self::notSent('canary_authorization_unverifiable');
        }

        /*
         * El agente pausado, también hacia atrás: un saliente de la máquina que
         * esperaba su reintento, o que se redactó justo antes de pausar, no sale
         * ni durante la pausa ni al reactivar —se juzga por cuándo NACIÓ—. Queda
         * muerto y visible en el Inbox con su motivo. Va aquí porque este es el
         * único punto por el que sale un mensaje, también desde retry-outbox.
         */
        if ($this->agentSwitch->holdsOutbound(
            (string) $message->sender_type,
            is_array($message->metadata) ? $message->metadata : null,
            $message->created_at,
        ) && ! app(CanaryAuthorization::class)->allowsMessage($message, $to) && ! app(CampaignSendAuthorization::class)->allowsMessage($message, $to)) {
            $message->forceFill([
                'status' => self::STATUS_DEAD,
                // Sin el código ni el fallo de Meta de un intento anterior: a
                // este saliente no lo paró Meta sino la pausa. IRON GUARD titula
                // sus incidentes con ese código, y el Inbox le enseñaría al
                // asesor aquel fallo como si fuera el motivo.
                'last_error_code' => null,
                'last_error_message' => MarketingAgentSwitch::REASON,
                'next_attempt_at' => null,
                'metadata' => array_merge((array) $message->metadata, [
                    'failure' => [
                        'code' => MarketingAgentSwitch::REASON,
                        'title' => 'No se envió: el agente IA estaba en pausa',
                        'message' => 'Esta respuesta automática se canceló al pausar el agente IA. Si hace falta, contesta a mano.',
                    ],
                ]),
            ])->save();

            ChannelLog::info('outbox.cancelled', [
                'reason' => MarketingAgentSwitch::REASON,
                'message_id' => $message->id,
                'conversation_id' => $message->conversation_id,
            ]);

            return [
                'sent' => false,
                'provider_message_id' => null,
                'reason' => MarketingAgentSwitch::REASON,
                'retryable' => false,
            ];
        }

        /*
         * EL TECHO, EL FRENO Y EL ALCANCE DE ULTRON, JUSTO ANTES DE LA RED (A.2).
         *
         * Todo saliente de la máquina (`ai`) vuelve a preguntar a
         * {@see UltronScope::authorizes()} con el estado de AHORA: el envío
         * directo y el diferido, el primer intento y cada reintento, porque este
         * es el único punto por el que sale un mensaje. Antes, el envío directo
         * —el de todo turno Legacy— y sus reintentos salían sin mirar el freno
         * ni el alcance (H1), y un freno echado entre las puertas del commit y
         * la red no se veía (H2). Si se deniega, queda muerto y visible en el
         * Inbox con su motivo, sin reintento, como en la pausa.
         *
         * No cambia nada más: lo que escribe una persona o el sistema, las
         * plantillas, los pagos y los avisos transaccionales salen igual
         * ({@see self::scopeGoverned()}), salvo el enlace de cobro de ULTRON,
         * que pasa el techo y el freno (R4). Queda un residuo inevitable: una
         * petición ya entregada a Meta no se puede retirar.
         */
        $alcance = $this->scopeRefusal($message);
        if ($alcance !== null) {
            $message->forceFill([
                'status' => self::STATUS_DEAD,
                // Como en la pausa: no lo paró Meta, y el Inbox enseñaría un fallo anterior de Meta como el motivo.
                'last_error_code' => null,
                'last_error_message' => $alcance,
                'next_attempt_at' => null,
                'metadata' => array_merge((array) $message->metadata, [
                    'failure' => ['code' => $alcance] + (self::SCOPE_REFUSALS[$alcance] ?? self::SCOPE_REFUSALS[UltronScope::REASON_UNAVAILABLE]),
                ]),
            ])->save();

            ChannelLog::info('outbox.cancelled', [
                'reason' => $alcance,
                'message_id' => $message->id,
                'conversation_id' => $message->conversation_id,
            ]);

            return [
                'sent' => false,
                'provider_message_id' => null,
                'reason' => $alcance,
                'retryable' => false,
            ];
        }

        /*
         * Hito 9 · W9 (SC-10): una PLANTILLA de la automatización comercial que
         * vuelve por un REINTENTO pasa otra vez las guardas de la persona que
         * pasó al nacer en la puerta (`dispatchWhatsappTemplate`). Entre el
         * primer intento y el último pasan minutos, y en ese tiempo la persona
         * pudo retirar su autorización o pedir que no le escriban —ella o una
         * hermana con su mismo número—. Si ya no se puede, no sale: queda muerta
         * y visible en el Inbox con su motivo, como en la pausa. Solo plantillas
         * del H9 y solo reintentos: el texto libre de hoy y el primer intento,
         * que la puerta acaba de comprobar, no cambian.
         */
        $refusal = $this->outreachTemplateRefusal($message, $to);
        if ($refusal !== null) {
            $message->forceFill([
                'status' => self::STATUS_DEAD,
                // Como en la pausa: no lo paró Meta, y el Inbox enseñaría un fallo anterior de Meta como el motivo.
                'last_error_code' => null,
                'last_error_message' => $refusal,
                'next_attempt_at' => null,
                'metadata' => array_merge((array) $message->metadata, [
                    'failure' => ['code' => $refusal] + (self::OUTREACH_TEMPLATE_REFUSALS[$refusal] ?? self::OUTREACH_TEMPLATE_REFUSALS['outreach_retry_blocked']),
                ]),
            ])->save();

            ChannelLog::info('outbox.cancelled', [
                'reason' => $refusal,
                'message_id' => $message->id,
                'conversation_id' => $message->conversation_id,
            ]);

            return [
                'sent' => false,
                'provider_message_id' => null,
                'reason' => $refusal,
                'retryable' => false,
            ];
        }

        if (($claimed = $this->claim($message)) !== null) {
            if ($claimed['sent']) {
                $this->reconcileReceipt($message);
            }

            return $claimed;
        }
        $attempt = (int) $message->send_attempts;

        // Un resultado desconocido del asesor diferido o del canario temporal
        // nunca se reintenta. Los demás salientes conservan su contrato legado.
        $deferred = data_get($message->metadata, 'outbox_deferred') === true;
        $canaryFenced = app(CanaryAuthorization::class)->requiresMessageAuthorization($message) || app(CampaignSendAuthorization::class)->requiresMessage($message);

        // Un mensaje con archivo no viaja como texto: hay que subir el binario a
        // Meta, obtener su id y mandar ESE id. Si la subida falla, el envío no
        // se intenta —mandar el pie de foto sin la foto es peor que no mandar
        // nada, porque el cliente lee "mira esto" y no hay nada que mirar—.
        try {
            $attachment = $this->attachmentFor($message);

            // Hito 9 · W9 (contrato H9, D9-9.3): un saliente de PLANTILLA de la
            // automatización comercial sale como plantilla —también en cada
            // reintento— y nunca como texto libre.
            $template = $this->outreachTemplateResult($message, $to);

            $result = $template ?? ($attachment === null
                ? $this->messaging->sendWhatsappText($to, (string) $message->body, $this->quotedIdFor($message))
                : $this->deliverMedia($message, $attachment, $to));
        } catch (CanaryAuthorizationDenied|CampaignSendDenied $e) {
            if (in_array($e->reason, ['canary_delivery_ambiguous', 'campaign_delivery_ambiguous'], true)) {
                return $this->unknown($message);
            }
            // La autoridad denegó antes del HTTP: fallo definitivo, no una
            // aceptación desconocida. La plaza del ejercicio no se recicla.
            $message->forceFill([
                'status' => self::STATUS_DEAD, 'last_error_code' => null,
                'last_error_message' => $e->reason, 'next_attempt_at' => null,
            ])->save();

            return self::notSent($e->reason);
        } catch (Throwable $e) {
            ChannelLog::warning('outbox.delivery_exception', ['message_id' => $message->id, 'error_class' => class_basename($e)]);
            if (! $deferred && ! $canaryFenced) {
                throw $e;
            }

            return $this->unknown($message);
        }

        if (($deferred || $canaryFenced) && (($result['reason'] ?? null) === 'transport_error'
            || (($result['ok'] ?? false) && (! is_string($result['message_id'] ?? null) || trim($result['message_id']) === '')))) {
            return $this->unknown($message);
        }

        if ($result['ok'] && $result['message_id'] !== null) {
            $acceptedMetadata = $this->deliveryMetadata($message, 'accepted');
            if ((WhatsappDestination::enabled() || WhatsappDestination::preparationEnabled()) && OutreachTemplateMessage::isTemplate($message->metadata)) {
                $acceptedMetadata[OutreachWhatsappProviderIdentities::META] = app(OutreachWhatsappProviderIdentities::class)->acknowledgementMetadata($to, $result);
            }
            $message->forceFill([
                'status' => self::STATUS_SENT,
                'meta_message_id' => $result['message_id'],
                'last_error_code' => null,
                'last_error_message' => null,
                'next_attempt_at' => null,
                'metadata' => $acceptedMetadata,
            ])->save();
            $this->reconcileReceipt($message);
            $this->reconcileProviderIdentity($message);

            ChannelLog::info('outbox.sent', [
                'message_id' => $message->id,
                'attempt' => $attempt,
            ]);

            return [
                'sent' => true,
                'provider_message_id' => $result['message_id'],
                'reason' => null,
                'retryable' => false,
            ];
        }

        return $this->recordFailure($message, $result, $attempt);
    }

    /** La aceptación ya existe: reparar identidad nunca reenvía el mensaje. */
    private function reconcileProviderIdentity(MarketingMessage $message): void
    {
        if (! WhatsappDestination::preparationEnabled() || ! OutreachTemplateMessage::isTemplate($message->metadata)
            || data_get($message->metadata, OutreachWhatsappProviderIdentities::META.'.state') !== 'pending') {
            return;
        }
        try {
            app(OutreachWhatsappProviderIdentities::class)->reconcileAcknowledgement($message);
        } catch (Throwable) {
            // La observación cifrada se conserva con el ID aceptado. Otro
            // deliver() repara localmente; no ejecuta un segundo POST.
            ChannelLog::warning('outbox.provider_identity_pending', ['message_id' => $message->id, 'reason' => 'identity_reconciliation_failed']);
        }
    }

    /** Receipt recovery never repeats a provider POST or changes its accepted result. */
    private function reconcileReceipt(MarketingMessage $message): void
    {
        if (data_get($message->metadata, 'outbox_deferred') !== true || ! data_get($message->metadata, 'ai_action_id')) {
            return;
        }
        try {
            app(UltronCommercialDeliveryReceipt::class)->reconcile($message);
            $message->refresh();
        } catch (Throwable $e) {
            // Provider acceptance was already persisted. A failed local receipt
            // remains repairable independently; it never becomes a send retry.
            try {
                $message->refresh();
                $metadata = (array) $message->metadata;
                $metadata[self::DELIVERY_META] = array_merge((array) ($metadata[self::DELIVERY_META] ?? []),
                    ['receipt_pending' => true, 'receipt_state' => 'reconciliation_failed',
                        'receipt_retry_at' => now()->utc()->addMinute()->toIso8601String()]);
                $message->forceFill(['metadata' => $metadata])->save();
            } catch (Throwable) {
                // The code-only log still identifies the pending reconciliation
                // if the database itself is unavailable after provider acceptance.
            }
            ChannelLog::warning('outbox.receipt_pending', ['message_id' => $message->id,
                'ai_action_id' => data_get($message->metadata, 'ai_action_id'), 'error_class' => class_basename($e)]);
        }
    }

    /** Atomic persisted claim also works when distinct workers use separate cache stores. */
    private function claim(MarketingMessage $message): ?array
    {
        return $message->getConnection()->transaction(function () use ($message): ?array {
            $current = $message->newQuery()->whereKey($message->id)->lockForUpdate()->firstOrFail();
            $message->setRawAttributes($current->getAttributes(), true);
            if (! empty($current->meta_message_id)) {
                return ['sent' => true, 'provider_message_id' => $current->meta_message_id,
                    'reason' => 'already_delivered', 'retryable' => false];
            }
            $delivery = data_get($current->metadata, self::DELIVERY_META, []);
            if (($delivery['state'] ?? null) === 'in_flight') {
                try {
                    $started = $delivery['started_at'] ?? null;
                    $live = is_string($started) && $started !== ''
                        && Carbon::parse($started)->betweenIncluded(now()->subSeconds(self::DELIVERY_LEASE_SECONDS), now()->addSeconds(5));
                } catch (Throwable) {
                    $live = false;
                }
                if ($live) {
                    return self::notSent('delivery_in_progress');
                }

                return $this->unknown($message);
            }
            if (($delivery['state'] ?? null) === 'unknown') {
                return self::notSent('delivery_outcome_unknown');
            }
            if ($current->status === self::STATUS_DEAD) {
                return self::notSent('dead');
            }
            // A queued historical attempt with no outcome cannot be proved safe.
            if ($current->status === self::STATUS_QUEUED && (int) $current->send_attempts > 0) {
                return $this->unknown($message);
            }
            $message->forceFill(['status' => self::STATUS_QUEUED,
                'send_attempts' => (int) $current->send_attempts + 1, 'next_attempt_at' => null,
                'metadata' => array_merge((array) $current->metadata, [self::DELIVERY_META => [
                    'protocol' => self::DELIVERY_PROTOCOL, 'state' => 'in_flight',
                    'started_at' => now()->toIso8601String(), 'claim' => (string) Str::uuid(),
                ]]),
            ])->save();

            return null;
        });
    }

    private static function notSent(string $reason): array
    {
        return ['sent' => false, 'provider_message_id' => null, 'reason' => $reason, 'retryable' => false];
    }

    private function deliveryMetadata(MarketingMessage $message, string $state): array
    {
        return array_merge((array) $message->metadata, [self::DELIVERY_META => array_merge(
            (array) data_get($message->metadata, self::DELIVERY_META, []),
            ['state' => $state, 'finished_at' => now()->toIso8601String()],
        )]);
    }

    private function unknown(MarketingMessage $message): array
    {
        $message->forceFill(['status' => self::STATUS_DEAD, 'next_attempt_at' => null,
            'last_error_code' => null, 'last_error_message' => 'delivery_outcome_unknown',
            'metadata' => array_merge($this->deliveryMetadata($message, 'unknown'), [
                'failure' => ['code' => 'delivery_outcome_unknown', 'title' => 'Resultado de envío desconocido',
                    'message' => 'No se reenvía automáticamente: verifique la entrega antes de volver a contactar.'],
            ]),
        ])->save();
        ChannelLog::warning('outbox.delivery_unknown', ['message_id' => $message->id,
            'conversation_id' => $message->conversation_id, 'attempt' => (int) $message->send_attempts,
            'reason' => 'delivery_outcome_unknown']);

        return self::notSent('delivery_outcome_unknown');
    }

    /**
     * ¿Una persona tomó el control después de que la IA escribiera esto?
     *
     * El caso que obliga a esta comprobación no tiene nada roto dentro: la IA
     * redactó una respuesta, Meta la rechazó con un 429, y quedó esperando su
     * turno en la cola de reintentos. Media hora después una persona entró en
     * la conversación —normalmente porque el cliente se quejó o porque el
     * agente se equivocó— y está hablando ella. Si ese reintento sale ahora, el
     * cliente recibe al bot justo después de que un humano le dijera que a
     * partir de ahora le atiende él, y con un texto que responde a una
     * conversación que ya no existe.
     *
     * El corte es por AUTOR, no por conversación: el mensaje que escribió el
     * propio asesor sí se reintenta. Cancelarlo también sería quitarle al
     * humano su mensaje justo cuando acaba de tomar el mando, que es el
     * problema contrario y igual de malo.
     *
     * Va aquí y no en el comando de reintentos porque este es el único punto
     * por el que sale un mensaje: una barrera que hay que acordarse de poner en
     * cada sitio es una barrera que algún día falta.
     */
    private function supersededByHuman(MarketingMessage $message): bool
    {
        if ($message->sender_type !== MarketingMessage::SENDER_AI) {
            return false;
        }

        $conversation = $message->conversation;

        return $conversation !== null
            && (bool) $conversation->human_takeover
            && $conversation->human_takeover_source === 'manual';
    }

    /**
     * ¿Lo gobierna el alcance de ULTRON? Solo lo que escribe la máquina (`ai`)
     * y no es un aviso de pago, una plantilla ni un cobro.
     */
    public static function scopeGoverned(MarketingMessage $message): bool
    {
        if ($message->sender_type !== MarketingMessage::SENDER_AI) {
            return false;
        }

        return ! in_array(data_get($message->metadata, 'kind'), self::SCOPE_EXEMPT_KINDS, true);
    }

    /**
     * ¿Es el enlace de cobro que manda ULTRON desde su commit (`kind=payment_link`,
     * `origin=ultron`)? No lo gobierna el alcance (es un cobro), pero sí el techo
     * y el freno (R4): antes salía en sus reintentos con ULTRON apagado o frenado.
     */
    public static function ultronPaymentLink(MarketingMessage $message): bool
    {
        return $message->sender_type === MarketingMessage::SENDER_AI
            && data_get($message->metadata, 'kind') === 'payment_link'
            && data_get($message->metadata, 'origin') === 'ultron';
    }

    /**
     * El «no» de {@see UltronScope::authorizes()} para un saliente de la máquina,
     * o null si sale. La pausa ya la juzgó `holdsOutbound()` arriba (desde que
     * nació el mensaje, que abarca el «pausado ahora»); si llega aquí por una
     * carrera, `authorizes()` la devuelve igual y tampoco sale. El enlace de
     * cobro de ULTRON pregunta solo por el techo y el freno, no por el alcance.
     */
    private function scopeRefusal(MarketingMessage $message): ?string
    {
        if (self::ultronPaymentLink($message)) {
            $scope = app(UltronScope::class);

            return match (true) {
                ! $scope->ceilingEnabled() => 'ultron_disabled',
                $scope->brakeEngaged() => 'ultron_aborted',
                default => null,
            };
        }
        if (! self::scopeGoverned($message)) {
            return null;
        }
        $alcance = app(UltronScope::class)->authorizes((int) $message->conversation_id);

        return $alcance->allowed ? null : $alcance->reason;
    }

    /**
     * Decide qué hacer con el fallo: programar otro intento o rendirse y
     * dejarlo visible.
     *
     * @param  array<string,mixed>  $result
     * @return array{sent:bool,provider_message_id:?string,reason:?string,retryable:bool}
     */
    private function recordFailure(MarketingMessage $message, array $result, int $attempt): array
    {
        $maxAttempts = max(1, (int) config('marketing.outbox.max_attempts', 4));
        $retryable = (bool) ($result['retryable'] ?? false);
        $hasAttemptsLeft = $attempt < $maxAttempts;
        $willRetry = $retryable && $hasAttemptsLeft;

        $message->forceFill([
            'status' => $willRetry ? self::STATUS_FAILED : self::STATUS_DEAD,
            'last_error_code' => $result['error_code'] ?? null,
            'last_error_message' => $this->errorSummary($result),
            'next_attempt_at' => $willRetry ? $this->nextAttemptAt($attempt) : null,
            'metadata' => array_merge($this->deliveryMetadata($message, 'rejected'), [
                'failure' => array_filter([
                    'code' => $result['error_code'] ?? null,
                    'title' => $result['error_title'] ?? null,
                    'message' => $result['error_message'] ?? null,
                    'http_status' => $result['http_status'] ?? null,
                ], fn ($v) => $v !== null),
            ]),
        ])->save();

        ChannelLog::warning($willRetry ? 'outbox.retry_scheduled' : 'outbox.dead', [
            'message_id' => $message->id,
            'attempt' => $attempt,
            'max_attempts' => $maxAttempts,
            'error_code' => $result['error_code'] ?? null,
            'retryable' => $retryable,
            'next_attempt_at' => $message->next_attempt_at?->toIso8601String(),
        ]);

        return [
            'sent' => false,
            'provider_message_id' => null,
            'reason' => $result['reason'] ?? 'provider_send_failed',
            'retryable' => $willRetry,
        ];
    }

    /**
     * Espera creciente con dispersión.
     *
     * El crecimiento evita martillear a Meta cuando ya nos ha dicho que vamos
     * demasiado rápido. La dispersión evita que veinte mensajes fallidos a la
     * vez vuelvan todos juntos en el mismo segundo y provoquen exactamente el
     * límite de tasa del que estábamos saliendo.
     */
    private function nextAttemptAt(int $attempt): Carbon
    {
        $baseSeconds = (int) config('marketing.outbox.retry_base_seconds', 30);
        $delay = $baseSeconds * (2 ** max(0, $attempt - 1));
        $delay = min($delay, (int) config('marketing.outbox.retry_max_seconds', 1800));

        $jitter = random_int(0, max(1, (int) ($delay * 0.25)));

        return now()->addSeconds($delay + $jitter);
    }

    /**
     * Mensajes que toca reintentar ahora.
     *
     * @return Collection<int, MarketingMessage>
     */
    public function due(int $limit = 50)
    {
        return MarketingMessage::query()
            ->whereNull('meta_message_id')          // cinturón: nunca lo ya entregado
            ->where(function ($query): void {
                $query->where(fn ($q) => $q->where('status', self::STATUS_FAILED)
                    ->whereNotNull('next_attempt_at')->where('next_attempt_at', '<=', now()))
                    ->orWhere(fn ($q) => $q->where('status', self::STATUS_QUEUED)
                        ->where('updated_at', '<=', now()->subSeconds(self::DELIVERY_LEASE_SECONDS))
                        ->where(fn ($owned) => $owned->where('metadata->outbox_deferred', true)
                            ->orWhere('metadata->outbox_delivery->protocol', self::DELIVERY_PROTOCOL)));
            })
            ->orderByRaw('COALESCE(next_attempt_at, created_at)')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Accepted messages of the new journal protocol whose local receipt is
     * missing. This is independent of send retries, including the crash gap
     * before receipt_pending could be written. Old/generic deliveries do not
     * opt into this recovery merely by having a provider acknowledgement.
     *
     * @return Collection<int, MarketingMessage>
     */
    public function receiptsDue(int $limit = 50): Collection
    {
        $retrySelector = MarketingMessage::query()->getQuery()->getGrammar()->wrap('metadata->outbox_delivery->receipt_retry_at');

        return MarketingMessage::query()
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->whereNotNull('meta_message_id')->where('meta_message_id', '!=', '')
            ->whereIn('status', [self::STATUS_SENT, 'delivered', 'read'])
            ->where('metadata->outbox_deferred', true)
            ->whereIn('metadata->ai_action_id', MarketingAiAction::query()
                // JSON scalar selectors are text in PostgreSQL; this explicit
                // SQL type also preserves parity with the SQLite test driver.
                ->selectRaw('CAST(id AS VARCHAR(32))')
                ->where('metadata->commercial_delivery_context->contract', UltronCommercialDeliveryReceipt::CONTRACT))
            ->where(fn ($q) => $q->whereNull('metadata->outbox_delivery->receipt_state')
                ->orWhere('metadata->outbox_delivery->receipt_state', '!=', 'recorded'))
            ->where(fn ($q) => $q->whereNull('metadata->outbox_delivery->receipt_retry_at')
                ->orWhere('metadata->outbox_delivery->receipt_retry_at', '<=', now()->utc()->toIso8601String()))
            // New unattempted receipts precede repeated failures even after a
            // backoff expires, so an invalid journal cannot starve the batch.
            ->orderByRaw('CASE WHEN '.$retrySelector.' IS NULL THEN 0 ELSE 1 END')
            ->orderBy('metadata->outbox_delivery->receipt_retry_at')
            ->orderBy('id')->limit(max(1, $limit))->get();
    }

    /** Bounded local repair only: never enters deliver() or contacts Meta. */
    public function recoverReceipts(int $limit = 50): array
    {
        $messages = $this->receiptsDue($limit);
        $recorded = 0;
        foreach ($messages as $message) {
            $this->reconcileReceipt($message);
            if (data_get($message->fresh()?->metadata, 'outbox_delivery.receipt_state') === 'recorded') {
                $recorded++;
            }
        }

        return ['considered' => $messages->count(), 'recorded' => $recorded, 'pending' => $messages->count() - $recorded];
    }

    /**
     * El archivo que lleva este mensaje, si lleva alguno.
     *
     * Un saliente carga como mucho uno: WhatsApp entrega un archivo por
     * mensaje, así que adjuntar tres fotos son tres mensajes y no uno con tres.
     * Modelarlo de otra forma haría que el inbox mostrara algo distinto de lo
     * que le llegó al cliente.
     */
    private function attachmentFor(MarketingMessage $message): ?MarketingMessageAttachment
    {
        return MarketingMessageAttachment::query()
            ->where('message_id', $message->id)
            ->where('direction', 'outbound')
            ->orderBy('id')
            ->first();
    }

    /**
     * Sube el archivo y manda el mensaje que lo cita.
     *
     * La subida se hace aquí y no al adjuntar a propósito: entre que alguien
     * suelta la foto en el compositor y pulsa enviar pueden pasar minutos, y
     * subir a Meta lo que quizá nunca se mande gasta cuota y deja archivos
     * nuestros en su servidor sin motivo.
     *
     * `media_id` queda guardado en la ficha, así que un reintento reutiliza la
     * subida en vez de crear un archivo nuevo en Meta.
     *
     * @return array{ok:bool,message_id:?string,http_status:?int,error_code:?int,error_title:?string,error_message:?string,retryable:bool,reason:?string}
     */
    private function deliverMedia(MarketingMessage $message, MarketingMessageAttachment $attachment, string $to): array
    {
        $mediaId = app(MetaMediaService::class)->upload($attachment);

        if ($mediaId === null) {
            ChannelLog::warning('outbox.media_upload_failed', [
                'message_id' => $message->id,
                'attachment_id' => $attachment->id,
            ]);

            // Reintentable: casi siempre es red o un 5xx de Meta. Si es el
            // archivo el que está mal, los intentos se agotan y queda 'dead'
            // con el motivo a la vista, que es lo que necesita quien atiende.
            return [
                'ok' => false, 'message_id' => null, 'http_status' => null,
                'error_code' => null, 'error_title' => 'media_upload_failed',
                'error_message' => 'No se pudo subir el archivo a WhatsApp.',
                'retryable' => true, 'reason' => 'media_upload_failed',
            ];
        }

        // Audio y sticker no admiten pie de foto en Cloud API: mandarlo es un
        // 400. El texto del asesor ya viajó como mensaje aparte.
        $caption = in_array($attachment->kind, ['image', 'video', 'document'], true)
            ? (trim((string) $message->body) ?: null)
            : null;

        return $this->messaging->sendWhatsappMedia(
            $to,
            (string) $attachment->kind,
            $mediaId,
            $caption,
            $attachment->kind === 'document' ? $attachment->original_filename : null,
        );
    }

    /**
     * Hito 9 · W9: la rama de PLANTILLAS. null si el mensaje no es una
     * plantilla de la automatización comercial (todo lo de hoy sigue igual).
     *
     * Si lo es, sale por `sendWhatsappTemplate` con la plantilla que guardó
     * la puerta ({@see OutreachTemplateMessage::fromStored()}). Fuera de la
     * ventana de 24 h Meta solo admite plantillas aprobadas, y dentro de ella
     * mandar el texto como libre sería mandar algo que nadie aprobó: si lo
     * guardado no tiene la forma del contrato, el mensaje NO sale (fallo
     * definitivo, queda `dead` y visible en el Inbox con su motivo).
     *
     * @return array{ok:bool,message_id:?string,http_status:?int,error_code:?int,error_title:?string,error_message:?string,retryable:bool,reason:?string}|null
     */
    private function outreachTemplateResult(MarketingMessage $message, string $to): ?array
    {
        if (! OutreachTemplateMessage::isTemplate($message->metadata)) {
            return null;
        }

        $template = OutreachTemplateMessage::fromStored($message->metadata, $message->body);
        if ($template === null) {
            ChannelLog::warning('outbox.template_invalid', ['message_id' => $message->id]);

            return [
                'ok' => false, 'message_id' => null, 'http_status' => null,
                'error_code' => null, 'error_title' => 'template_metadata_invalid',
                'error_message' => 'La plantilla guardada no tiene la forma del contrato: no se envía.',
                'retryable' => false, 'reason' => 'template_metadata_invalid',
            ];
        }

        $send = function () use ($message, $to, $template): array {
            $offer = app(ApprovedOfferAuthorization::class);
            if ($offer->requiresMessage($message) && ($denial = $offer->jobRefusal((string) app(CampaignSendAuthorization::class)->jobUuidForMessage($message), $message)) !== null) {
                return ['ok' => false, 'message_id' => null, 'retryable' => false, 'reason' => $denial, 'error_message' => $denial];
            }

            return $this->messaging->sendWhatsappTemplate($to, $template->name, $template->language, $template->components(),
                WhatsappDestination::preparationEnabled() || WhatsappDestination::enabled());
        };
        $authorization = app(CanaryAuthorization::class);

        $campaign = app(CampaignSendAuthorization::class);
        if ($campaign->requiresMessage($message)) {
            return $campaign->withHttpFence($message, $to, $send);
        }

        return $authorization->requiresMessageAuthorization($message)
            ? $authorization->withHttpFence($message, $to, $send)
            : $send();
    }

    /**
     * Hito 9 · W9 (SC-10): el motivo por el que un REINTENTO de una plantilla
     * de la automatización comercial ya no puede salir, o null si puede (o si
     * no es una plantilla del H9, o es su primer intento). Las guardas de la
     * persona de la puerta, en su orden: `canReplyReactively()`
     * (`do_not_contact`), `canContactProactively()` (`no_proactive_consent`;
     * sin prospecto no consta) y la baja de las hermanas con el mismo número
     * NORMALIZADO, como `MarketingMessageDispatcher::phoneOptedOut()`
     * (`do_not_contact_sibling`).
     */
    private function outreachTemplateRefusal(MarketingMessage $message, string $to): ?string
    {
        $profile = WhatsappDestination::enabled();
        if (! OutreachTemplateMessage::isTemplate($message->metadata) || ((int) $message->send_attempts < 1 && ! $profile)) {
            return null;
        }
        $lead = $message->conversation?->lead;
        $confirmedCommercial = false;
        if ($profile) {
            $uuid = data_get($message->metadata, 'outreach_job_uuid');
            $hash = data_get($message->metadata, 'template.hash');
            if ($lead === null || ! is_string($uuid) || ! is_string($hash)) {
                return 'outreach_dispatch_unverifiable';
            }
            $authority = app(WhatsappC9Authorization::class);
            if (($reason = $authority->refusal($uuid, $lead, $to, $hash, now()->toDateTimeImmutable())) !== null) {
                return $reason;
            }
            $confirmedCommercial = $authority->commercialJob($uuid);
        }
        if ((int) $message->send_attempts >= 1 && OutreachConsentConfig::requiresConfirmedCommercialWhatsapp()) {
            $uuid = data_get($message->metadata, 'outreach_job_uuid');
            $reason = is_string($uuid) ? app(WhatsappRetrySafety::class)->refusal($uuid, (int) $message->id, $to, now()->toDateTimeImmutable()) : 'outreach_retry_unverifiable';
            if ($reason !== null) {
                return $reason;
            }
        }

        if ($lead === null) {
            return 'no_proactive_consent';
        }
        if (! $lead->canReplyReactively()) {
            return 'do_not_contact';
        }
        if (! $confirmedCommercial && ! $lead->canContactProactively()) {
            return 'no_proactive_consent';
        }

        // La misma regla que la puerta: filtrar por la bandera y comparar el número normalizado en PHP.
        $hermanas = MarketingLead::query()
            ->where('do_not_contact', true)
            ->where('id', '!=', $lead->id)
            ->whereNotNull('phone')
            ->get(['id', 'phone']);
        if ($hermanas->isEmpty()) {
            return null;
        }
        $telefonos = app(MarketingMessageDispatcher::class);

        return $hermanas->contains(fn (MarketingLead $hermana): bool => $telefonos->normalizePhone($hermana->phone) === $to)
            ? 'do_not_contact_sibling'
            : null;
    }

    /**
     * Si este saliente responde a un mensaje concreto del cliente, se envía
     * como cita. En un hilo largo, ver a qué contesta el gimnasio evita
     * malentendidos.
     */
    private function quotedIdFor(MarketingMessage $message): ?string
    {
        $quoted = data_get($message->metadata, 'reply_to_meta_message_id');

        return is_string($quoted) && $quoted !== '' ? $quoted : null;
    }

    /** @param array<string,mixed> $result */
    private function errorSummary(array $result): ?string
    {
        $parts = array_filter([
            $result['error_title'] ?? null,
            $result['error_message'] ?? null,
        ]);

        return $parts === [] ? null : mb_substr(implode(': ', $parts), 0, 1000);
    }

    /** El correlation_id vigente, para coser el saliente con lo que lo provocó. */
    public static function currentCorrelationId(): ?string
    {
        $id = Context::get('correlation_id');

        return is_string($id) ? $id : null;
    }
}
