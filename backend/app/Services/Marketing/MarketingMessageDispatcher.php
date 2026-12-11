<?php

namespace App\Services\Marketing;

use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\MarketingMessageAttachment;
use App\Services\Marketing\Ultron\UltronCommercialCatalog;
use App\Services\Marketing\Ultron\UltronDecideService;
use App\Services\Marketing\Ultron\UltronScope;
use App\Services\Marketing\Ultron\UltronSource;
use App\Services\Meta\MetaAuthService;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Run\Campaigns\CampaignSendAuthorization;
use App\Services\Outreach\Run\Campaigns\CampaignSendDenied;
use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use App\Services\Outreach\Run\Canary\CanaryAuthorizationDenied;
use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use App\Services\Outreach\Run\WhatsappC9Authorization;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

/**
 * Despacho de mensajes salientes de marketing por WhatsApp, con guardrails y
 * SIN entrega real cuando Meta está deshabilitado/sin credenciales (dry_run).
 * Compartido por el endpoint send-message, payment-links/send y el cerebro IA.
 *
 * Nunca lanza por falta de config Meta. No activa membresías. Logs sin secretos.
 */
class MarketingMessageDispatcher
{
    public function __construct(
        private readonly MetaAuthService $auth,
        private readonly WhatsappOutboxService $outbox,
        private readonly MarketingAgentSwitch $agentSwitch = new MarketingAgentSwitch,
    ) {}

    /**
     * @param  string  $senderType  Autor del outbound (ai por defecto; human para envío manual del Inbox).
     * @param  int|null  $senderUserId  Admin/asesor que envía (solo para sender_type=human).
     * @param  MarketingMessageAttachment|null  $attachment  Archivo que acompaña al mensaje (borrador ya subido).
     * @param  bool  $deferDelivery  Persist only; caller delivers the saved id after its transaction commits.
     * @return array{ok:bool,sent:bool,dry_run:bool,safe_to_send:bool,message_id:?int,provider_message_id:?string,reason:?string,conversation_id:?int,will_retry:bool,queued?:bool}
     */
    public function dispatchWhatsapp(
        MarketingLead $lead,
        string $channel,
        string $body,
        array $metadata = [],
        string $senderType = MarketingMessage::SENDER_AI,
        ?int $senderUserId = null,
        ?MarketingMessageAttachment $attachment = null,
        ?MarketingConversation $conversation = null,
        bool $deferDelivery = false,
    ): array {
        $base = [
            'ok' => true, 'sent' => false, 'dry_run' => false, 'safe_to_send' => false,
            'message_id' => null, 'provider_message_id' => null, 'reason' => null,
            'conversation_id' => null, 'will_retry' => false,
        ];

        // Guardrail: do_not_contact o consentimiento denegado.
        if (! $lead->canReplyReactively()) {
            return array_merge($base, ['reason' => 'do_not_contact']);
        }

        // Solo WhatsApp implementado hoy (IG/FB en fase viva).
        if ($channel !== 'whatsapp') {
            return array_merge($base, ['reason' => 'channel_not_supported']);
        }

        // Guardrail: WhatsApp exige un teléfono válido del lead.
        $to = $this->normalizePhone($lead->phone);
        if ($to === null) {
            return array_merge($base, ['reason' => 'lead_without_phone']);
        }

        /*
         * EL OPT-OUT ES DEL TELÉFONO, NO DE LA FILA.
         *
         * La guardia de arriba pregunta por la fila de lead que resolvió el
         * webhook, y esa fila se elige por (canal, meta_user_id): el teléfono
         * no entra nunca en la resolución. Así que un mismo número puede tener
         * varias filas —la que resuelve Meta hoy y las históricas— y el
         * `do_not_contact` quedarse en una mientras el mensaje sale por otra.
         *
         * En esta base ya pasa: el mismo número está guardado con diez dígitos
         * en una fila y con el 57 delante en otra, de modo que ni siquiera una
         * igualdad de texto las une. Por eso se compara sobre el número
         * NORMALIZADO, que es exactamente el que se le pasa a Meta y la única
         * identidad que la persona comparte entre filas.
         *
         * Basta UNA hermana cerrada para no escribir. Falla hacia el lado que
         * protege a quien pidió que no le escriban, y eso tiene un coste que
         * conviene no esconder: dos personas que compartan número de verdad
         * —una familia, un número reciclado— quedan calladas las dos. Entre
         * escribirle a quien dijo que no y no escribirle a quien sí quería, el
         * daño reparable es el segundo.
         */
        if ($this->phoneOptedOut($to, (int) $lead->id)) {
            return array_merge($base, ['reason' => 'do_not_contact_sibling']);
        }

        /*
         * El agente pausado desde el CRM: lo que redacta la máquina no sale, y
         * no deja fila ni mueve `last_outbound_at`, igual que el opt-out de
         * arriba. Lo que escribe una persona y los avisos de pago sí salen
         * ({@see MarketingAgentSwitch::holdsOutbound()}). Es la misma puerta
         * para todo el que llega aquí: el commit de ULTRON, el cerebro local y
         * los endpoints internos de envío.
         */
        if ($this->agentSwitch->holdsOutbound($senderType, $metadata)) {
            return array_merge($base, ['reason' => MarketingAgentSwitch::REASON]);
        }

        // El recipiente normalizado usado para Meta queda en metadata (no se
        // sobrescribe el teléfono guardado del lead).
        $metadata = array_merge($metadata, ['recipient' => $to], $deferDelivery ? ['outbox_deferred' => true] : []);

        /*
         * LA CONVERSACIÓN LA PONE QUIEN LA SABE.
         *
         * Aquí había un `firstOrCreate(['lead_id' => ..., 'channel' => ...])`,
         * que devuelve la PRIMERA fila por orden de inserción. Para un lead con
         * más de una conversación eso es la más ANTIGUA —normalmente cerrada—,
         * así que la respuesta llegaba bien a la persona (Meta solo necesita el
         * teléfono) y se archivaba en el hilo equivocado.
         *
         * No es cosmético: el modelo lee `recent_messages` de SU conversación,
         * de modo que dejaba de ver sus propias respuestas. Contestaba a ciegas
         * sobre lo que ya había dicho. Se vio en el canario físico: siete
         * entrantes en la 19 y cuatro salientes archivados en la 2.
         *
         * Quien ya resolvió la conversación —el commit de ULTRON, el envío
         * manual, el webhook— la pasa. Para quien no puede saberla, el respaldo
         * usa la misma regla del dominio que el entrante
         * ({@see \App\Services\Meta\MetaLeadService::ensureConversation()}):
         * abierta primero, luego la del último mensaje, y solo entonces una
         * nueva.
         */
        $conversation = $conversation
            ?? MarketingConversation::query()
                ->where('lead_id', $lead->id)
                ->where('channel', $channel)
                ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
                ->orderByRaw('CASE WHEN last_message_at IS NULL THEN 1 ELSE 0 END')
                ->orderByDesc('last_message_at')
                ->orderByDesc('id')
                ->first()
            ?? MarketingConversation::create([
                'lead_id' => $lead->id,
                'channel' => $channel,
                'status' => 'open',
                'ai_enabled' => true,
                'human_takeover' => false,
                'last_message_at' => now(),
            ]);

        // META deshabilitado o sin credenciales → dry_run (prepara, no entrega).
        if (! $this->auth->isConfigured()) {
            $message = $this->recordOutbound($conversation, $body, 'dry_run', null, $metadata, $senderType, $senderUserId);
            $this->linkAttachment($message, $attachment);

            return array_merge($base, [
                'dry_run' => true,
                'safe_to_send' => true,
                'message_id' => $message->id,
                'conversation_id' => $conversation->id,
                'reason' => 'meta_disabled_or_unconfigured',
            ]);
        }

        // El mensaje se registra ANTES de salir a la red. Si el proceso muere
        // en mitad del POST a Meta, el mensaje existe, el inbox lo muestra y el
        // outbox puede retomarlo; antes desaparecía sin dejar rastro.
        $message = $this->recordOutbound(
            $conversation,
            $body,
            WhatsappOutboxService::STATUS_QUEUED,
            null,
            $metadata,
            $senderType,
            $senderUserId,
        );

        // El archivo se ata al mensaje ANTES de salir a la red: el outbox
        // decide por él si esto es un envío de texto o de media, y un reintento
        // que lo encontrara suelto mandaría el pie de foto sin la foto.
        $this->linkAttachment($message, $attachment);

        if ($deferDelivery) {
            return array_merge($base, ['safe_to_send' => true, 'message_id' => $message->id,
                'conversation_id' => $conversation->id, 'will_retry' => true, 'queued' => true,
                'reason' => 'transaction_deferred']);
        }

        $delivery = $this->outbox->deliver($message, $to);

        return array_merge($base, [
            'sent' => $delivery['sent'],
            'safe_to_send' => true,
            'message_id' => $message->id,
            'provider_message_id' => $delivery['provider_message_id'],
            'conversation_id' => $conversation->id,
            'reason' => $delivery['reason'],
            // Un fallo con reintento programado no es lo mismo que uno
            // definitivo: quien llama puede decidir si avisar o esperar.
            'will_retry' => $delivery['retryable'],
        ]);
    }

    /** Deliver an already persisted outbound after the caller's transaction commits. */
    public function deliverPrepared(int $messageId): array
    {
        $message = MarketingMessage::with('conversation.lead')->find($messageId);
        $base = ['ok' => false, 'sent' => false, 'dry_run' => false, 'safe_to_send' => false,
            'message_id' => $message?->id, 'provider_message_id' => null, 'reason' => 'message_not_found',
            'conversation_id' => $message?->conversation_id, 'will_retry' => false, 'queued' => false];
        if ($message === null || $message->direction !== MarketingMessage::DIRECTION_OUTBOUND) {
            return $base;
        }
        $to = $this->normalizePhone(data_get($message->metadata, 'recipient'));
        $reason = $this->preparedDeliveryRefusal($message, $to);
        if ($reason !== null) {
            $message->newQuery()->whereKey($message->id)->whereNull('meta_message_id')->update([
                'status' => WhatsappOutboxService::STATUS_DEAD, 'next_attempt_at' => null, 'last_error_message' => $reason]);
            $message->refresh();
            if (empty($message->meta_message_id)) {
                return array_merge($base, ['ok' => true, 'reason' => $reason]);
            }
        }
        $delivery = $this->outbox->deliver($message, $to ?? '');

        return array_merge($base, ['ok' => true, 'safe_to_send' => true, 'sent' => $delivery['sent'],
            'provider_message_id' => $delivery['provider_message_id'], 'reason' => $delivery['reason'],
            'will_retry' => $delivery['retryable']]);
    }

    /** Reused by deferred delivery and its outbox recovery, never grants a new permission. */
    public function preparedDeliveryRefusal(MarketingMessage $message, ?string $to): ?string
    {
        // A saved provider id is an accepted delivery, never a new permission request.
        // Replays may repair its receipt; later flags/catalogue cannot cancel history.
        if (! empty($message->meta_message_id)) {
            return null;
        }
        $conversation = $message->conversation;
        $lead = $conversation?->lead;

        $reason = match (true) {
            $lead === null => 'lead_missing',
            $conversation->channel !== 'whatsapp' => 'channel_not_supported',
            $to === null => 'recipient_unavailable',
            ! $lead->canReplyReactively() => 'do_not_contact',
            $this->phoneOptedOut($to, (int) $lead->id) => 'do_not_contact_sibling',
            $this->normalizePhone($lead->phone) !== $to => 'recipient_changed',
            default => null,
        };
        if ($reason !== null) {
            return $reason;
        }
        $metadata = (array) $message->metadata;
        if (($metadata['outbox_deferred'] ?? false) !== true
            || (! str_starts_with((string) ($metadata['origin'] ?? ''), 'ultron') && ! array_key_exists('ai_action_id', $metadata))) {
            return null;
        }
        if (($alcance = $this->ultronRefusal($conversation)) !== null) {
            return $alcance;
        }
        $id = filter_var($metadata['ai_action_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $action = $id === false ? null : MarketingAiAction::find($id);
        if ($action === null || $action->source_type !== UltronSource::INBOUND_MESSAGE
            || (int) $action->conversation_id !== (int) $conversation->id || (int) $action->lead_id !== (int) $lead->id) {
            return 'source_context_mismatch';
        }
        $source = MarketingMessage::find((int) $action->source_event_id);
        if ($source === null) {
            return 'source_context_missing';
        }
        $decide = app(UltronDecideService::class);
        if (($ineligible = $decide->ineligibleReason($conversation, $source)) !== null) {
            return $ineligible;
        }
        if (array_key_exists('commercial_catalog', (array) $action->metadata)) {
            $catalog = app(UltronCommercialCatalog::class)->assertCurrent($action->metadata['commercial_catalog']);
            if ($catalog !== null) {
                return $catalog;
            }
        }

        return $decide->supersededBy($conversation, $source) === null ? null : 'superseded';
    }

    /**
     * El techo, el freno y el alcance de ULTRON para un envío diferido ({@see UltronScope::authorizes()}), con los
     * códigos de siempre de esta puerta: `ultron_disabled`, `ultron_aborted` y `not_canary` (fuera de alcance); más
     * `canary_slot_suspended` y `scope_unavailable`. La pausa no se devuelve aquí: la juzga `ineligibleReason()` más
     * abajo, como siempre; con la pausa puesta `authorizes()` no mira la pertenencia, así que se pregunta aparte.
     */
    private function ultronRefusal(MarketingConversation $conversation): ?string
    {
        $scope = app(UltronScope::class);
        $alcance = $scope->authorizes($conversation);
        if ($alcance->allowed) {
            return null;
        }
        if ($alcance->reason === MarketingAgentSwitch::REASON) {
            return $scope->membership($conversation) === null ? 'not_canary' : null;
        }

        return $alcance->reason === UltronScope::REASON_NOT_IN_SCOPE ? 'not_canary' : $alcance->reason;
    }

    // ── Hito 9 · W9: plantillas de la automatización comercial ──────────────

    /**
     * Una PLANTILLA aprobada de la automatización comercial
     * (`App\Services\Outreach`, contrato H9 D9-9.3 «W-B»), por ESTA puerta y
     * con TODAS sus guardas, en el mismo orden que {@see dispatchWhatsapp()},
     * más la que exige escribir primero:
     *
     *  - `canReplyReactively()` (`do_not_contact`) y, nuevo en esta ruta,
     *    `canContactProactively()` (`no_proactive_consent`: escribir primero
     *    exige `consent_status = granted`, Ley 1581);
     *  - el teléfono normalizado (`lead_without_phone`) y el opt-out de los
     *    leads hermanos por ese número (`do_not_contact_sibling`);
     *  - la pausa del agente: el remitente es `ai` y la plantilla no es un
     *    aviso de pago, así que la pausa la retiene (`agent_paused`), aquí y
     *    en cada reintento del outbox;
     *  - por defecto, una conversación de WhatsApp YA existente del lead.
     *    El perfil H9 de destinos verificados, apagado por defecto, permite
     *    iniciar el primer hilo bajo C9, trabajo real, puerta y guardas completas;
     *  - Meta apagado o sin credenciales: simulacro (`dry_run`), como hoy.
     *
     * El mensaje se crea como hoy (`recordOutbound()`: remitente `ai`, la
     * conversación al día) con `metadata.kind = outreach_template`, la
     * plantilla y `outreach_job_uuid`, y `correlation_id` = el uuid del
     * trabajo: un solo id lleva del trabajo al mensaje, a sus reintentos, a
     * sus estados de Meta y a los registros del canal. Lo entrega el outbox
     * (su rama de plantillas), con su regla de `meta_message_id`.
     *
     * IDEMPOTENTE POR TRABAJO (un trabajo es un intento): bajo un cerrojo por
     * `$outreachJobUuid` se busca antes de insertar el saliente que ya lleve
     * esa correlación; si existe, no se crea otro ni se vuelve a entregar
     * (`replayed: true`): los reintentos son del outbox.
     *
     * @return array{ok:bool,sent:bool,dry_run:bool,safe_to_send:bool,message_id:?int,provider_message_id:?string,reason:?string,conversation_id:?int,will_retry:bool,replayed:bool,status:?string,provider_error_code:?int}
     */
    public function dispatchWhatsappTemplate(MarketingLead $lead, OutreachTemplateMessage $template, string $outreachJobUuid): array
    {
        $base = [
            'ok' => true, 'sent' => false, 'dry_run' => false, 'safe_to_send' => false,
            'message_id' => null, 'provider_message_id' => null, 'reason' => null,
            'conversation_id' => null, 'will_retry' => false, 'replayed' => false,
            'status' => null, 'provider_error_code' => null,
        ];
        $metadata = $template->metadata($outreachJobUuid);
        $jobUuid = $metadata['outreach_job_uuid'];
        $to = $this->normalizePhone($lead->phone);
        if (($refusal = $this->templateRefusal($lead, $template, $jobUuid, $to)) !== null) {
            return array_merge($base, ['reason' => $refusal]);
        }

        $dispatch = fn (): array => Cache::lock('marketing:outreach-template:'.$jobUuid, 30)->block(10, function () use ($base, $template, $jobUuid, $lead, $metadata, $to): array {
            // Además del cerrojo por trabajo, el lead serializa trabajos
            // distintos que abren su primer hilo; el mensaje se comprueba
            // DESPUÉS del bloqueo, también entre procesos sin caché compartida.
            try {
                $prepared = DB::transaction(function () use ($base, $template, $jobUuid, $lead, $metadata, $to): MarketingMessage|array {
                    $fresh = MarketingLead::query()->whereKey($lead->id)->lockForUpdate()->first();
                    if ($fresh === null || $this->normalizePhone($fresh->phone) !== $to) {
                        return array_merge($base, ['reason' => 'whatsapp_identity_changed']);
                    }
                    if (($refusal = $this->templateRefusal($fresh, $template, $jobUuid, $to)) !== null) {
                        return array_merge($base, ['reason' => $refusal]);
                    }
                    $previous = MarketingMessage::query()->where('correlation_id', $jobUuid)
                        ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)->orderBy('id')->first();
                    if ($previous !== null) {
                        return array_merge($base, [
                            'replayed' => true, 'sent' => ! empty($previous->meta_message_id),
                            'dry_run' => $previous->status === WhatsappOutboxService::STATUS_DRY_RUN,
                            'safe_to_send' => true, 'message_id' => $previous->id,
                            'provider_message_id' => $previous->meta_message_id,
                            'conversation_id' => $previous->conversation_id, 'reason' => 'already_dispatched',
                            'status' => $previous->status, 'provider_error_code' => $previous->last_error_code,
                        ]);
                    }

                    $conversation = $this->templateConversation($fresh);
                    $newThread = false;
                    if ($conversation === null) {
                        // Solo una identidad explícita H9 con C9 vigente, job
                        // real y puerta abierta puede iniciar un hilo genuino.
                        // Sin Meta configurado NO se inventa un hilo de simulacro.
                        if (! WhatsappDestination::enabled() || ! app(WhatsappC9Authorization::class)->commercialJob($jobUuid)) {
                            return array_merge($base, ['reason' => 'no_whatsapp_conversation']);
                        }
                        if (! $this->auth->isConfigured()) {
                            return array_merge($base, ['reason' => 'meta_disabled_or_unconfigured']);
                        }
                        $conversation = MarketingConversation::create([
                            'lead_id' => $fresh->id, 'channel' => 'whatsapp', 'status' => 'open',
                            'ai_enabled' => false, 'human_takeover' => false, 'last_inbound_at' => null,
                        ]);
                        $newThread = true;
                    }
                    $messageMetadata = array_merge($metadata, ['recipient' => $to], $newThread ? ['outreach_initiated_thread' => true] : []);
                    $status = $this->auth->isConfigured() ? WhatsappOutboxService::STATUS_QUEUED : WhatsappOutboxService::STATUS_DRY_RUN;
                    $requiresCanaryAuthorization = app(CanaryAuthorization::class)->requiresJobAuthorization($jobUuid);
                    if ($requiresCanaryAuthorization) {
                        // Esta marca sólo obliga a revalidar: no concede permiso.
                        // La autoridad liga el ID real al trabajo dentro del commit.
                        $messageMetadata['canary_authorization_required'] = true;
                    }
                    $created = $this->withCorrelation($jobUuid, fn (): MarketingMessage => $this->recordOutbound($conversation, $template->body, $status, null, $messageMetadata));
                    if ($requiresCanaryAuthorization && ! app(CanaryAuthorization::class)->bindMessage($jobUuid, $created, $to, now()->toDateTimeImmutable())) {
                        throw new CanaryAuthorizationDenied('canary_authorization_unverifiable');
                    }

                    $campaign = app(CampaignSendAuthorization::class);
                    if ($campaign->requiresJob($jobUuid) && ! $campaign->bindMessage($jobUuid, $created, $to)) {
                        throw new CampaignSendDenied('campaign_slot_not_reserved');
                    }

                    return $created;
                }, 3);
            } catch (CanaryAuthorizationDenied|CampaignSendDenied $exception) {
                return array_merge($base, ['reason' => $exception->reason]);
            }

            if (is_array($prepared)) {
                return $prepared;
            }
            $message = $prepared;
            $common = [
                'safe_to_send' => true, 'message_id' => $message->id,
                'conversation_id' => $message->conversation_id, 'status' => $message->status,
            ];
            if ($message->status === WhatsappOutboxService::STATUS_DRY_RUN) {
                return array_merge($base, $common, ['dry_run' => true, 'reason' => 'meta_disabled_or_unconfigured']);
            }

            // Red DESPUÉS del commit: el hilo y el saliente son atómicos.
            // El outbox conserva sus guardas, su ID Meta y sus reintentos.
            $delivery = $this->withCorrelation($jobUuid, fn (): array => $this->outbox->deliver($message, $to));

            return array_merge($base, $common, [
                'sent' => $delivery['sent'], 'provider_message_id' => $delivery['provider_message_id'],
                'reason' => $delivery['reason'], 'will_retry' => $delivery['retryable'],
                'status' => $message->status, 'provider_error_code' => $message->last_error_code,
            ]);
        });
        // Mantener el orden fence → filas; el outbox concilia bajo ese mismo
        // fence y puede bloquear lead/member. bindMessage es reentrante.
        $authorization = app(CanaryAuthorization::class);

        return ($authorization->requiresJobAuthorization($jobUuid) || app(ApprovedOfferAuthorization::class)->requiresJob($jobUuid) || app(CampaignSendAuthorization::class)->requiresJob($jobUuid))
            ? $authorization->withEmergencyFence($dispatch)
            : $dispatch();
    }

    /** Guardas compartidas antes y después del bloqueo; nunca eleva el granted legado. */
    private function templateRefusal(MarketingLead $lead, OutreachTemplateMessage $template, string $jobUuid, ?string $to): ?string
    {
        if (! $lead->canReplyReactively()) {
            return 'do_not_contact';
        }
        $profile = WhatsappDestination::enabled();
        if (! $profile && ! $lead->canContactProactively()) {
            return 'no_proactive_consent';
        }
        if ($to === null) {
            return 'lead_without_phone';
        }
        if ($this->phoneOptedOut($to, (int) $lead->id)) {
            return 'do_not_contact_sibling';
        }
        if (($offerDenial = app(ApprovedOfferAuthorization::class)->jobRefusal($jobUuid)) !== null) {
            return $offerDenial;
        }
        $authorization = app(CanaryAuthorization::class);
        $paused = $this->agentSwitch->holdsOutbound(MarketingMessage::SENDER_AI, $template->metadata($jobUuid));
        $campaign = app(CampaignSendAuthorization::class);
        $oldRequired = $authorization->requiresJobAuthorization($jobUuid);
        $newRequired = $campaign->requiresJob($jobUuid);
        $oldAllowed = ($paused || $oldRequired) && $authorization->allowsJob($jobUuid, $to, $template->templateHash, null, now()->toDateTimeImmutable());
        $newAllowed = $newRequired && $campaign->allowsJob($jobUuid, $to, now()->toDateTimeImmutable());
        if ($oldRequired && ! $oldAllowed) {
            return 'canary_authorization_unverifiable';
        }
        if ($newRequired && ! $newAllowed) {
            return 'campaign_authorization_unverifiable';
        }
        if ($paused && ! $oldAllowed && ! $newAllowed) {
            return MarketingAgentSwitch::REASON;
        }
        if ($profile) {
            $c9 = app(WhatsappC9Authorization::class);
            $hash = $template->metadata($jobUuid)['template']['hash'];
            if (($reason = $c9->refusal($jobUuid, $lead, $to, $hash, now()->toDateTimeImmutable())) !== null) {
                return $reason;
            }
            if (! $c9->commercialJob($jobUuid) && ! $lead->canContactProactively()) {
                return 'no_proactive_consent';
            }
        }

        return null;
    }

    /**
     * La conversación de WhatsApp del lead por la que sale una plantilla: la
     * MISMA regla del dominio que {@see dispatchWhatsapp()} y el entrante
     * (abierta primero, luego la del último mensaje), pero sin crear ninguna:
     * la automatización no abre conversaciones por la puerta de atrás.
     */
    private function templateConversation(MarketingLead $lead): ?MarketingConversation
    {
        return MarketingConversation::query()
            ->where('lead_id', $lead->id)
            ->where('channel', 'whatsapp')
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
            ->orderByRaw('CASE WHEN last_message_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Ejecuta `$fn` con el `correlation_id` del trabajo en el contexto (el
     * mensaje lo hereda en `recordOutbound()` y los registros del outbox lo
     * llevan) y devuelve el que había al salir, aunque `$fn` lance.
     *
     * @template T
     *
     * @param  Closure(): T  $fn
     * @return T
     */
    private function withCorrelation(string $correlationId, Closure $fn): mixed
    {
        $habia = Context::has('correlation_id');
        $previo = Context::get('correlation_id');
        Context::add('correlation_id', $correlationId);
        try {
            return $fn();
        } finally {
            $habia ? Context::add('correlation_id', $previo) : Context::forget('correlation_id');
        }
    }

    /**
     * Convierte un borrador en el archivo de este mensaje.
     *
     * Es aquí donde el adjunto deja de ser de quien lo subió y pasa a ser del
     * mensaje. La condición `whereNull('message_id')` es la que impide que dos
     * envíos simultáneos reclamen el mismo borrador y el cliente reciba la foto
     * dos veces: el segundo no actualiza ninguna fila.
     */
    private function linkAttachment(MarketingMessage $message, ?MarketingMessageAttachment $attachment): void
    {
        if ($attachment === null) {
            return;
        }

        MarketingMessageAttachment::query()
            ->where('id', $attachment->id)
            ->whereNull('message_id')
            ->update(['message_id' => $message->id, 'updated_at' => now()]);
    }

    /** Registra el mensaje saliente y avanza los timestamps de la conversación. */
    private function recordOutbound(
        MarketingConversation $conversation,
        string $body,
        string $status,
        ?string $providerId,
        array $metadata,
        string $senderType = MarketingMessage::SENDER_AI,
        ?int $senderUserId = null,
    ): MarketingMessage {
        $message = MarketingMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => MarketingMessage::DIRECTION_OUTBOUND,
            'sender_type' => $senderType,
            'sender_user_id' => $senderUserId,
            'body' => $body,
            'meta_message_id' => $providerId,
            'status' => $status,
            'metadata' => $metadata ?: null,
            // Cose la respuesta con el mensaje entrante que la provocó: en el
            // log, un solo id lleva del webhook hasta lo que salió de vuelta.
            'correlation_id' => WhatsappOutboxService::currentCorrelationId(),
        ]);

        // Bookkeeping del Inbox (aditivo, no cambia el comportamiento de envío):
        // avanza last_message_at/last_outbound_at y marca la primera respuesta.
        $changes = ['last_message_at' => now(), 'last_outbound_at' => now()];
        $outreachFirstContact = WhatsappDestination::enabled() && OutreachTemplateMessage::isTemplate($metadata) && $conversation->last_inbound_at === null;
        if ($conversation->getAttribute('first_response_at') === null && ! $outreachFirstContact) {
            $changes['first_response_at'] = now();
        }
        $conversation->forceFill($changes)->save();

        return $message;
    }

    /**
     * Normaliza un teléfono al formato que espera WhatsApp Cloud API (dígitos,
     * con indicativo de país, SIN '+'). Colombia: 10 dígitos empezando por 3 →
     * antepone 57. Valida E.164 (11–15 dígitos). Inválido → null (bloquea envío).
     * No modifica el teléfono guardado del lead.
     */
    /**
     * ¿Alguna OTRA fila de lead con este mismo número pidió que no le escriban?
     *
     * Se filtra por la BANDERA primero, no por el teléfono. Parece un detalle
     * de rendimiento y es lo que hace que la guardia funcione: aquí había un
     * `LIKE '%últimos-dígitos'` sobre la columna CRUDA, y una hermana guardada
     * como «+57 315 053 6026» no casaba nunca —los separadores la tiraban antes
     * de llegar a la comparación normalizada—. La guardia fallaba ABIERTA, que
     * es la peor forma de fallar para un opt-out: se medió, y el mensaje salía.
     *
     * Y esa columna se llena a mano, desde el panel o desde importaciones
     * —`MetaLeadService` ni siquiera la rellena—, así que los `+57`, los
     * guiones y los espacios son la norma y no la excepción.
     *
     * Filtrando por `do_not_contact` la lista es diminuta —quien pide que no le
     * escriban es una minoría— y se puede normalizar en PHP, que es la única
     * forma de comparar que vale igual en PostgreSQL y en SQLite. Se acabaron
     * las coincidencias de texto sobre un dato que nadie normalizó.
     */
    private function phoneOptedOut(string $normalizado, int $exceptoLeadId): bool
    {
        return MarketingLead::query()
            ->where('do_not_contact', true)
            ->where('id', '!=', $exceptoLeadId)
            ->whereNotNull('phone')
            ->get(['id', 'phone'])
            ->contains(fn (MarketingLead $hermana) => $this->normalizePhone($hermana->phone) === $normalizado);
    }

    public function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', (string) $phone) ?? '';
        if ($digits === '') {
            return null;
        }
        if (strlen($digits) === 10 && str_starts_with($digits, '3')) {
            $digits = '57'.$digits;
        }
        if (strlen($digits) < 11 || strlen($digits) > 15) {
            return null;
        }

        return $digits;
    }
}
