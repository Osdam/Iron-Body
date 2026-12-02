<?php

namespace App\Services\Marketing\Ultron;

use App\Models\MarketingAiAction;
use App\Models\MarketingAppointment;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Services\Marketing\CommercialPhaseMachine;
use App\Services\Marketing\HumanHandoffAuthority;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\MarketingKnowledgeBaseService;
use App\Services\Marketing\MarketingMessageDispatcher;
use App\Services\Marketing\MobileAppCatalog;
use App\Services\Marketing\OutboundContentGuard;
use App\Services\Marketing\SalesAgentDecisionSchema;
use App\Services\Marketing\SalesAgentDecisionValidator;
use App\Services\Marketing\SalesAgentGuardrailService;
use App\Services\Marketing\SalesConversationMemoryService;
use App\Services\Marketing\SalesConversationReplyService;
use App\Services\Marketing\SalesGuardrailException;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\SalesPaymentGuardrailService;
use App\Services\Marketing\StaffReviewAuthority;
use App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler;
use App\Services\Marketing\Ultron\Prompts\UltronPromptStamp;
use App\Services\Marketing\WompiPaymentLinkService;
use App\Services\Observability\ChannelLog;
use App\Services\Wompi\PaymentStateMachine as SM;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * La única puerta por la que una propuesta de ULTRON llega a ejecutarse.
 *
 * n8n propone; aquí se decide. Todo lo que entra es una SUGERENCIA, incluido el
 * texto: nada de lo que manda el workflow se ejecuta sin volver a pasar por el
 * validador y los guardrails que ya gobiernan al cerebro local.
 *
 * El orden importa y no es negociable:
 *
 *   0  validar la forma del request
 *   1  idempotencia (clave UNIQUE en base de datos, no una comprobación lógica)
 *   2  cerrojo de conversación — el MISMO que usan la ingesta y el job
 *   3  recargar lead/conversación/mensaje de AHORA
 *   4  revalidar los hechos duros: DNC, takeover, ai_enabled, propiedad
 *   5  ¿llegó algo más nuevo? entonces esta respuesta ya no va
 *   6  recalcular transiciones legales AHORA, no fiarse de las del decide
 *   7  comprobar el token: ¿decidió sobre el mundo que sigue existiendo?
 *   8  adaptar la propuesta al objeto de decisión canónico
 *   9  validar contenido (sin cifras: el draft todavía lleva marcadores)
 *  10  resolver el plan y SUSTITUIR los marcadores por el precio real
 *  11  guardrails
 *  12  persistir decisión, fase y memoria
 *  13  ejecutar las herramientas que sobrevivieron
 *  14  enviar por el outbox de siempre
 *
 * Entre el paso 3 y el 7 se comprueba todo lo que puede haber cambiado mientras
 * el modelo pensaba. Son quince segundos en los que un asesor puede haber
 * tomado la conversación o el cliente puede haber pedido que no le escriban, y
 * ejecutar una decisión tomada antes de eso es exactamente el fallo que este
 * servicio existe para evitar.
 */
class UltronCommitService
{
    /** Cuánto se espera por el turno de la conversación antes de rendirse. */
    private const LOCK_WAIT_SECONDS = 10;

    /**
     * Lo que sale cuando la respuesta entera era la frase que mentía.
     *
     * No niega el cobro, no promete que nadie escriba y no inventa un enlace
     * que en ese momento no se pudo acuñar: dice lo que es verdad siempre.
     */
    /** Lo que sale cuando el borrador entero daba por confirmada una visita. */
    private const CORTESIA_SIN_CONFIRMAR = 'Dejé registrada tu solicitud de día de cortesía. El equipo de Iron Body la revisará para tener todo listo para tu visita.';

    /**
     * Cuando la guarda retira TODO y no hay ninguna solicitud de cortesía.
     *
     * No afirma nada: ni que algo quedó registrado, ni que alguien espera a
     * nadie. Devuelve la conversación al único sitio donde puede seguir sin
     * mentir, que es preguntar.
     */
    private const NADA_QUE_CONFIRMAR = 'Para no darte un dato equivocado: la visita la confirma el equipo de Iron Body. ¿Qué día y a qué hora te quedarían bien?';

    private const SIN_ENLACE_PERO_SIN_MENTIR = 'Puedes hacer el pago desde la app Iron Body Workout o directamente en el gimnasio. Dime qué plan quieres y lo dejamos listo.';

    private const LOCK_TTL_SECONDS = 60;

    /**
     * Cuánto tiene que pasar para volver a mandar los enlaces de la app a la
     * MISMA conversación. La memoria ya anotaba `app_context.links_sent_at`,
     * pero nadie la leía: el modelo podía pedir `app_links_send` en cada turno
     * y Laravel despachaba tres URLs en cada turno.
     */
    public const APP_LINKS_RESEND_MINUTES = 60;

    /**
     * Las resoluciones que por sí solas prueban que alguien quiere PAGAR.
     *
     * Era una lista de cuatro y se midió que tres de ellas no lo prueban. El
     * caso concreto: el agente ofrece un plan, la persona contesta «me
     * interesa», el resolver lo llama `choose_plan` —está en su lista de
     * verbos de elección— y con eso se acuñaba y se entregaba un enlace
     * pagable COLGADO DE UNA PREGUNTA DE DESCUBRIMIENTO: «¿buscas bajar de
     * peso o ganar masa?» y debajo «Este es tu enlace de pago seguro por
     * $80.000». A quien solo estaba mirando.
     *
     * Elegir un plan, preguntar cómo se empieza o decir que sí a una oferta
     * cualquiera es INTERÉS. Querer pagar es otra cosa, y sólo `send_it` —«me
     * lo mandas», «pásame el link»— lo dice sin ambigüedad.
     *
     * La única aceptación que cuenta va aparte, abajo, porque depende de QUÉ
     * se aceptó: decir que sí a «¿te paso el link de pago?» sí es querer
     * pagar; decir que sí a «¿te explico cómo empezar?» no.
     *
     * Esto no deja a nadie sin poder pagar: quedan los otros dos testigos —que
     * el modelo pida la herramienta y que la respuesta niegue el cobro— y una
     * frase de pago resuelve a `send_it`.
     */
    private const RESOLUCIONES_QUE_PAGAN = [
        ReferenceResolver::SEND_IT,
    ];

    /** La oferta que, aceptada, sí prueba intención de pagar. */
    private const OFERTA_DE_COBRO = 'send_payment_link';

    /**
     * El borrador aprobado no cabe en el tope publicado ni recortándolo
     * (apartado 4 del cierre V2, D-4): entra por la rama de la política.
     */
    public const VIOLACION_LONGITUD = 'policy_length_exceeded';

    /**
     * El borrador aprobado tutea con la versión publicada en «profesional» y
     * quitarle la pregunta final no basta (apartado 4 del cierre V2, H4-9,
     * T-3): entra por la rama de la política, como el que no cabe.
     */
    public const VIOLACION_REGISTRO = 'policy_register_mismatch';

    /**
     * Una frase que nombra UN plan le atribuye un beneficio del catálogo de
     * otro plan («regenerar antes de sustituir», P-4; comprobación literal y
     * por frase, {@see UltronBenefitAttribution}): con versión del Studio,
     * entra por la rama de la política, como la longitud y el registro.
     */
    public const VIOLACION_BENEFICIO = 'policy_benefit_misattributed';

    /**
     * Traza de la lista que redacta el modelo (`metadata.plans_overview.detail`),
     * además de los detalles de {@see UltronPlansOverview::verify()}: un plan
     * que el borrador nombra con su marcador ya no se vende (cambió entre
     * `decide` y `commit`, H14). No lo arregla una reescritura: lo decide el
     * commit.
     */
    private const LISTA_NO_VENDIBLE = 'not_sellable';

    /**
     * Traza: con la lista del servidor (`k` ≥ 8), el texto de un plan de la
     * lista no puede salir (un control de dirección, un salto de línea o forma
     * de marcador en su nombre del CRM; {@see UltronPlansOverview::unsafeListText()}).
     * El plan SÍ se vende: no es `not_sellable` (revisión de seguridad de la
     * puerta 2, M2). Se trata igual: la lista del modelo no sale.
     */
    private const LISTA_NOMBRE_NO_SEGURO = 'unsafe_plan_name';

    /** Traza: `decide` ofreció la lista pero el turno es de cobro, y en un turno de cobro la lista no vale (P-3, cambio 5). */
    private const LISTA_EN_COBRO = 'money_turn';

    /** Un turno sin versión del Studio aplicada: ninguna rama del apartado 4 se ejecuta. */
    private const TURNO_LEGACY = ['studio' => false, 'tope' => null, 'tono' => null];

    /**
     * Los «no» de las puertas de operación ({@see UltronScope::authorizes()}): el código es el motivo y el texto, el
     * de siempre para los tres que ya existían. Todos son 403 y ninguno deja fila.
     */
    private const OPERATIONAL_REFUSALS = [
        'ultron_disabled' => 'ULTRON está apagado: aquí no se ejecuta nada.',
        'ultron_aborted' => 'ULTRON está parado por el freno de emergencia: aquí no se ejecuta nada.',
        UltronScope::REASON_NOT_IN_SCOPE => 'El canario está acotado a otra conversación: aquí no se ejecuta nada.',
        UltronScope::REASON_SLOT_SUSPENDED => 'La plaza canaria de esta conversación está suspendida: aquí no se ejecuta nada.',
        UltronScope::REASON_UNAVAILABLE => 'No se pudo leer el alcance de ULTRON: aquí no se ejecuta nada.',
    ];

    public function __construct(
        private readonly UltronDecideService $decide,
        private readonly UltronDecideToken $tokens,
        private readonly UltronDraftPlaceholders $placeholders,
        private readonly CommercialPhaseMachine $phases,
        private readonly SalesAgentDecisionValidator $validator,
        private readonly SalesAgentGuardrailService $guardrail,
        private readonly OutboundContentGuard $contentGuard,
        private readonly HumanHandoffAuthority $handoff,
        private readonly ConversationMemoryService $memoryService,
        private readonly ReferenceResolver $references,
        private readonly NoveltyGuard $novelty,
        private readonly CustomerIntelligenceService $customers,
        private readonly ComposerStyleGuard $style,
        private readonly SalesConversationMemoryService $memory,
        private readonly SalesConversationReplyService $replies,
        private readonly MarketingMessageDispatcher $dispatcher,
        private readonly MarketingKnowledgeBaseService $knowledge,
        private readonly SalesPaymentGuardrailService $paymentGuardrail,
        private readonly MembershipFactsProvider $membershipFacts,
        private readonly MembershipFactGuard $membershipGuard,
        private readonly PaymentFactGuard $paymentGuard,
        private readonly UltronDraftCheck $draftCheck,
        private readonly ?UltronScope $scope = null,
        private readonly StaffReviewAuthority $staffReview = new StaffReviewAuthority,
        private readonly PromiseAuthority $promises = new PromiseAuthority,
        private readonly CourtesyRequestService $courtesy = new CourtesyRequestService,
        private readonly GymFactsProvider $gym = new GymFactsProvider,
        private readonly LeadProfileService $leadProfile = new LeadProfileService,
        private readonly UltronPublishedConfig $publishedConfig = new UltronPublishedConfig,
    ) {}

    /**
     * @param  array<string,mixed>  $payload  ya validado en su FORMA por el controlador
     * @return array<string,mixed>
     *
     * @throws UltronCommitException
     */
    public function commit(array $payload): array
    {
        unset($payload['_defer_delivery'], $payload['_catalog_snapshot'], $payload['_commercial_stamp'], $payload['_commercial_evidence'], $payload['_commercial_po'], $payload['_commercial_policy']);
        $conversationId = (int) $payload['conversation_id'];
        $idempotencyKey = (string) $payload['idempotency_key'];

        // 1) ¿Esto ya se hizo? Antes incluso de pedir el cerrojo.
        if ($previa = $this->findCommitted($idempotencyKey)) {
            throw UltronCommitException::make(
                'already_committed',
                'Esta decisión ya se ejecutó. No se repite.',
                409,
                ['ai_action_id' => (int) $previa->id, 'status' => $previa->status],
            );
        }

        // 2) Un solo commit a la vez por conversación. Mismo cerrojo que la
        // ingesta y el job del agente: así ULTRON entra en la exclusión mutua
        // que ya existe en lugar de esquivarla por llegar vía HTTP.
        return Cache::lock('marketing:conversation:'.$conversationId, self::LOCK_TTL_SECONDS)
            ->block(self::LOCK_WAIT_SECONDS, fn () => $this->executeWithCommercialTransaction($payload));
    }

    /** New signed pure-answer turns persist state and outbox before any network delivery. */
    private function executeWithCommercialTransaction(array $payload): array
    {
        $peek = $this->tokens->peek($payload['decide_token'] ?? null, (int) $payload['conversation_id'], (int) $payload['source_event_id']);
        $extra = $peek['extra'] ?? [];
        $tools = (array) ($payload['proposal']['tools_requested'] ?? []);
        $atomic = ($peek['valid'] ?? false) && isset($extra['cc'])
            && UltronCommercialCatalog::enabled((array) ($extra['sp'] ?? []))
            && ! in_array($payload['proposal']['intent'] ?? null, SalesIntents::PAYMENT_INTENTS, true)
            && array_diff($tools, [SalesIntents::TOOL_APP_LINKS_SEND]) === [];
        if (! $atomic) {
            return $this->execute($payload);
        }

        $snapshot = null;
        $result = DB::transaction(function () use ($payload, &$snapshot): array {
            MarketingConversation::query()->whereKey((int) $payload['conversation_id'])->lockForUpdate()->first();
            $snapshot = app(UltronCommercialCatalog::class)->capture(lockRows: true);

            return $this->execute($payload + ['_defer_delivery' => true, '_catalog_snapshot' => $snapshot]);
        }, 1);
        $action = isset($result['ai_action_id']) ? MarketingAiAction::find($result['ai_action_id']) : null;
        if ($action === null || ($action->metadata['outbound']['reason'] ?? null) !== 'transaction_deferred'
            || ! is_int($result['message_id'] ?? null)) {
            return $result;
        }

        // The transaction is committed. A crash here leaves a recoverable queued
        // outbox, not an action without a message and not a second network send.
        $send = $this->dispatcher->deliverPrepared($result['message_id']);
        if (($send['reason'] ?? null) === 'delivery_in_progress') {
            $send['queued'] = true;
        }
        $outcome = $send['sent'] || $send['dry_run']
            ? (isset($result['fallback_mode']) ? 'curated_fallback' : ($send['dry_run'] ? 'dry_run' : 'sent'))
            : (($send['queued'] ?? false) ? 'queued' : 'failed');
        $this->finalise($action->fresh(), $outcome, $send);
        $result['outcome'] = $outcome;
        $result['provider_message_id'] = $send['provider_message_id'];
        // Outbox reconciles the durable receipt. A failed receipt remains
        // explicitly pending; it must never turn an accepted POST into a retry.

        return $result;
    }

    /**
     * Save accepted delivery facts, not a second source for future generation.
     *
     * @param  array{planes:array<int,string>}|null  $precios  the fixed list rendered by this commit ({@see respaldoDePrecios()}), if it rendered one
     */
    private function stageCommercialDelivery(MarketingAiAction $action, array $payload, array $context, ?array $precios = null): void
    {
        if (($payload['_defer_delivery'] ?? false) !== true || ! is_array($payload['_catalog_snapshot'] ?? null)) {
            return;
        }
        $snapshot = $payload['_catalog_snapshot'];
        $body = $context['body'];
        unset($context['body']);
        $po = $payload['_commercial_po'] ?? [];
        $resolvedPrice = false;
        if (str_contains((string) ($payload['proposal']['reply_draft'] ?? ''), '{{PLAN_PRICE}}')) {
            foreach ($snapshot['plans'] as $entry) {
                if ($entry['id'] === ($context['plan_id'] ?? null)
                    && str_contains($body, $this->replies->formatCop((float) $entry['price']))) {
                    $resolvedPrice = true;
                }
            }
        }
        if (! $resolvedPrice && ! in_array($context['plan_id'] ?? null, CommercialTurnPolicy::plansNamedIn($body, $snapshot['plans']), true)) {
            $context['plan_id'] = null;
        }
        $evidence = UltronCommercialEvidence::inspect($body, $snapshot['plans'], $po,
            ['resolved_plan_id' => $payload['_commercial_policy']['hard_required_plan'] ?? $context['plan_id'] ?? null]);
        $policyDefects = CommercialTurnPolicy::commercialDefects($body,
            $payload['_commercial_policy'] ?? [], $snapshot['plans'], $po, $payload['proposal']['recommended_plan_id'] ?? null);
        $policyDefects = [...$evidence['defects'], ...$policyDefects];
        if ($policyDefects !== []) {
            // Dispatch is only staged inside the transaction. A confirmed
            // final defect rolls the action/outbox/state back before any POST.
            throw UltronCommitException::make($policyDefects[0]['code'], 'El texto final contradice los hechos comerciales autorizados.', 422,
                ['kind' => $policyDefects[0]['kind']]);
        }
        // The fixed list writes each plan in its own form («Name, $price COP»), never as the canonical
        // item. A plan it names is journalled with that exact text, and only if the text goes out.
        $listed = array_filter($precios['planes'] ?? [], static fn ($text): bool => is_string($text) && $text !== '' && str_contains($body, $text));
        // Every plan the accepted body names, by the memory's rule for focus (the short name too), so that the receipt
        // knows when it named several. Named only, its row proves nothing: no price text and no benefit, so it never teaches either.
        $named = $this->memoryService->plansNamedForFocus($body, $snapshot['plans']);
        $rows = [];
        foreach ($snapshot['plans'] as $entry) {
            $explicit = array_values(array_filter($evidence['developed'], static fn ($fact) => ($fact['binding'] ?? null) === 'explicit_plan' && ($fact['plan_id'] ?? null) === $entry['id']));
            $item = UltronPlansOverview::item((new Plan)->forceFill($entry));
            $fixed = $listed[$entry['id']] ?? null;
            if (! str_contains($body, $item) && $entry['id'] !== ($context['plan_id'] ?? null) && $explicit === [] && $fixed === null
                && ! in_array($entry['id'], $named, true)) {
                continue;
            }
            $indices = array_column($explicit, 'benefit_index');
            $rows[] = ['id' => $entry['id'], 'name' => $entry['name'], 'price' => $entry['price'],
                'duration_days' => $entry['duration_days'],
                'benefits' => array_values(array_intersect_key($entry['benefits'], array_flip($indices)))]
                + ($fixed === null ? [] : ['listed_as' => $fixed]);
        }
        $meta = (array) $action->metadata;
        $meta['commercial_delivery_context'] = ['contract' => 'ultron-commercial-delivery/1',
            'body_sha256' => hash('sha256', $body), 'plans' => $rows] + $context;
        $action->forceFill(['metadata' => $meta])->save();
    }

    /**
     * El «no» de las puertas de operación para esta conversación, o null si puede seguir.
     *
     * Es {@see UltronScope::authorizes()} con una sola salvedad: la pausa no se devuelve aquí. La juzga
     * `UltronDecideService::ineligibleReason()` (desde el entrante, que abarca el «pausado ahora» de `authorizes()`),
     * que deja la fila `blocked` de la que depende el vigía. Con la pausa puesta `authorizes()` no llega a mirar la
     * pertenencia, así que se pregunta aparte: fuera de alcance sigue siendo un 403, como antes con la canaria.
     */
    private function operationalRefusal(MarketingConversation $conversation): ?ScopeDecision
    {
        $scope = $this->scope ?? app(UltronScope::class);
        $alcance = $scope->authorizes($conversation);
        if ($alcance->allowed) {
            return null;
        }
        if ($alcance->reason !== MarketingAgentSwitch::REASON) {
            return $alcance;
        }

        return $scope->membership($conversation) === null
            ? ScopeDecision::deny(UltronScope::REASON_NOT_IN_SCOPE, $alcance->mode)
            : null;
    }

    /** @return array<string,mixed> */
    private function execute(array $payload): array
    {
        $conversationId = (int) $payload['conversation_id'];
        $sourceEventId = (int) $payload['source_event_id'];
        $idempotencyKey = (string) $payload['idempotency_key'];
        $proposal = (array) ($payload['proposal'] ?? []);
        $critic = (array) ($payload['critic'] ?? []);

        // Dentro del cerrojo, por si otro commit ganó la carrera mientras
        // esperábamos turno.
        if ($previa = $this->findCommitted($idempotencyKey)) {
            throw UltronCommitException::make(
                'already_committed',
                'Esta decisión ya se ejecutó. No se repite.',
                409,
                ['ai_action_id' => (int) $previa->id, 'status' => $previa->status],
            );
        }

        // 3) El estado de AHORA, no el que había cuando se pidió el contexto.
        $conversation = MarketingConversation::with('lead')->find($conversationId);
        $message = MarketingMessage::find($sourceEventId);

        if ($conversation === null || $message === null) {
            throw UltronCommitException::make('not_found', 'La conversación o el mensaje ya no existen.', 404);
        }

        $lead = $conversation->lead;
        Context::add('conversation_id', $conversation->id);

        /*
         * LAS TRES PUERTAS DE OPERACIÓN —TECHO, FRENO Y ALCANCE—, AQUÍ TAMBIÉN.
         *
         * Una sola pregunta, {@see UltronScope::authorizes()}, DENTRO del cerrojo
         * de la conversación y con el estado de AHORA (sin caché), con los
         * mismos 403 y los mismos códigos de siempre:
         *  - El techo (`ultron_disabled`). El emisor ya no crea eventos con
         *    ULTRON apagado y el job que los envía a n8n lo vuelve a comprobar,
         *    pero sin esta puerta «apagar ULTRON» dependía de que nadie llamara
         *    al commit: un commit rezagado, un reintento de n8n o una ejecución a
         *    mano seguían mandando un WhatsApp de verdad. Se comprobó en el
         *    canario físico.
         *  - El freno de emergencia (`ultron_aborted`). Los eventos que ya
         *    estaban en vuelo sí llegan aquí: n8n tarda veinte segundos en pensar,
         *    y en esos veinte segundos el vigía puede haber parado ULTRON.
         *  - El alcance (`not_canary_conversation`; `canary_slot_suspended` con
         *    la plaza suspendida; `scope_unavailable` si no se puede leer). El
         *    emisor ya impide que nazca un evento fuera de alcance, pero quien
         *    tenga el secreto —o una ejecución manual del workflow, o un pin de
         *    datos— puede llamar aquí con cualquier `conversation_id`. El mismo
         *    hecho se comprueba en los dos extremos.
         *
         * Se LANZA en vez de registrar un turno bloqueado: una llamada con el
         * sistema parado o a una conversación ajena no merece una fila en su
         * historial, merece un no.
         *
         * LA PAUSA NO ES UNA DE ESTAS PUERTAS, y es deliberado: la juzga
         * `ineligibleReason()` más abajo, como siempre, con su fila `blocked`, que
         * es la constancia con la que el vigía sabe que la cortó la pausa y no
         * un fallo. Con la pausa puesta, la pertenencia sigue siendo un 403.
         */
        $alcance = $this->operationalRefusal($conversation);
        if ($alcance !== null) {
            ChannelLog::warning('ultron.commit.'.$alcance->reason, [
                'conversation_id' => (int) $conversation->id,
                'mode' => $alcance->mode,
            ]);

            throw UltronCommitException::make(
                $alcance->reason,
                self::OPERATIONAL_REFUSALS[$alcance->reason] ?? self::OPERATIONAL_REFUSALS[UltronScope::REASON_UNAVAILABLE],
                403,
            );
        }

        /*
         * EL SELLO DE LA PUBLICACIÓN DEL STUDIO (contrato H5 §A4.6).
         *
         * Una lectura por commit, aquí: después de las tres puertas —lo que el
         * interruptor, el freno o el canario rechazan no deja fila, así que no
         * hay nada que sellar— y antes de la elegibilidad, que es el primer
         * camino que escribe. El recorrido histórico no abre transacción aquí;
         * la nueva respuesta comercial pura sí comparte transacción con outbox,
         * sin ejecutar HTTP dentro de ella.
         *
         * NO ES UNA PUERTA. El lector nunca lanza y nada de lo que devuelve
         * cambia lo que hace este commit: en este hito el motor solo SELLA.
         * Con `MARKETING_ULTRON_STUDIO_CONFIG=off` devuelve null sin consultar
         * nada, y la fila queda idéntica a la de antes del Hito 5.
         *
         * Viaja hasta `persist()` como argumento, no en una propiedad: dos
         * commits seguidos no pueden compartir sello, y lo lleva TODA fila que
         * cree este commit (ejecutada, bloqueada, crítico fallido, rendición o
         * la hora de la visita).
         */
        $studio = $this->publishedConfig->forConversation((int) $conversation->id);

        // 4) Los hechos duros ganan a cualquier propuesta.
        if ($reason = $this->decide->ineligibleReason($conversation, $message)) {
            return $this->blocked($conversation, $message, $payload, $reason, $studio);
        }

        // 5) Alguien escribió después. Esta respuesta contesta a una pregunta
        // que la persona ya superó: no sale.
        if ($newer = $this->decide->supersededBy($conversation, $message)) {
            return $this->blocked($conversation, $message, $payload, 'superseded', $studio, ['superseded_by' => $newer]);
        }

        // 6) Transiciones legales recalculadas con los hechos de ahora.
        $currentPhase = $this->decide->currentPhase($conversation);
        $phaseContext = $this->decide->phaseContext($conversation, $message);
        $allowedTransitions = $this->phases->allowedTransitions($currentPhase, $phaseContext);

        // 7) ¿El token decidió sobre este mismo mundo?
        $token = $this->tokens->verify(
            $payload['decide_token'] ?? null,
            (int) $conversation->id,
            (int) $message->id,
            $currentPhase,
            $allowedTransitions,
            $this->knowledge->version(),
        );

        if (! $token['valid']) {
            throw UltronCommitException::make(
                'stale_decision',
                'La decisión se tomó sobre un estado que ya cambió. Vuelve a pedir contexto.',
                422,
                ['reason' => $token['reason']],
            );
        }

        $commercialSnapshot = null;
        if (isset($token['extra']['cc']) && UltronCommercialCatalog::enabled((array) ($token['extra']['sp'] ?? []))) {
            $canonicalKey = trim((string) $message->meta_message_id);
            $canonicalKey = $canonicalKey !== '' ? $canonicalKey : 'msg:'.$message->id;
            if (! hash_equals($canonicalKey, $idempotencyKey)) {
                throw UltronCommitException::make('source_key_mismatch', 'La clave no corresponde al mensaje firmado.', 422);
            }
            $sameSource = MarketingAiAction::query()->where('conversation_id', $conversationId)
                ->where('source_type', $payload['source_type'])->where('source_event_id', $sourceEventId)->first();
            if ($sameSource !== null) {
                throw UltronCommitException::make('already_committed', 'El mensaje ya tiene una decisión registrada.', 409,
                    ['ai_action_id' => (int) $sameSource->id]);
            }
            $commercialSnapshot = $payload['_catalog_snapshot'] ?? app(UltronCommercialCatalog::class)->capture();
            if (($catalogReason = UltronCommercialCatalog::mismatch($token['extra']['cc'], $commercialSnapshot)) !== null) {
                throw UltronCommitException::make('stale_decision', 'El catálogo cambió; solicite un contexto nuevo.', 422,
                    ['reason' => $catalogReason]);
            }
            $payload['_commercial_stamp'] = UltronCommercialCatalog::stamp($commercialSnapshot);
            $payload['_catalog_snapshot'] = $commercialSnapshot;
            $payload['_commercial_po'] = UltronPlansOverview::signedList($token['extra']['po'] ?? null) ?? [];
            $policyRead = app(UltronTurnPolicyReader::class)->read($conversation, (string) $message->body,
                (string) ($proposal['intent'] ?? SalesIntents::UNKNOWN), $commercialSnapshot['plans'], true);
            $payload['_commercial_policy'] = CommercialTurnPolicy::withOfferedPlans($policyRead['policy'], $payload['_commercial_po']);
            $payload['_commercial_evidence'] = UltronCommercialEvidence::inspect((string) ($proposal['reply_draft'] ?? ''),
                $commercialSnapshot['plans'], $payload['_commercial_po'],
                ['resolved_plan_id' => $payload['_commercial_policy']['hard_required_plan'] ?? null]);
            $payload['_commercial_evidence']['defects'] = [...$payload['_commercial_evidence']['defects'],
                ...CommercialTurnPolicy::commercialDefects((string) ($proposal['reply_draft'] ?? ''),
                    $payload['_commercial_policy'], $commercialSnapshot['plans'], $payload['_commercial_po'], $proposal['recommended_plan_id'] ?? null)];
        }

        /*
         * EL SELLO DE LOS PROMPTS (Enmienda M-1 del H5; plan de motores §B.6).
         *
         * Lo OFRECIDO (lo que `decide` dio a n8n, firmado en el token como `sp`)
         * frente a lo OBSERVADO (el bloque `prompts` del cuerpo: la huella que n8n
         * calculó sobre los textos que pasó a OpenAI). Justo después del token,
         * que es lo que hace fiable lo ofrecido; las filas `blocked` de antes no
         * lo llevan (no hubo respuesta que observar).
         *
         * NO ES UNA PUERTA: nada de lo que sigue se ramifica por él y nunca lanza
         * (un fallo es `stamp_error`). Sin `sp` ni bloque es null y la fila queda
         * exactamente como antes. Viaja como argumento hasta `persist()`, igual
         * que `$studio`: dos commits seguidos no comparten sello.
         */
        $studioPrompts = $this->promptStamp($token['extra']['sp'] ?? null, $payload['prompts'] ?? null);

        /*
         * LA VERSIÓN Y EL TOPE DE ESTE TURNO (apartado 4 del cierre V2, D-1).
         *
         * Del mismo `sp` firmado: `studio` = a n8n se le ofrecieron los prompts
         * de la versión publicada; `tope` = el `persona.maxChars` que se le
         * pidió al modelo (`sp.n`), solo si no es el de la línea base; `tono`
         * = el `persona.tone` que se le pidió (`sp.t`, H4-9), con la misma
         * regla. A diferencia del sello, ESTO SÍ SE RAMIFICA: el respaldo de
         * precios y el panorama cuelgan de `studio`, la medida de longitud de
         * `tope` y el registro de usted de `tono`. Sin `studio`
         * (Legacy, un token de antes del despliegue, la llave apagada) es
         * `TURNO_LEGACY` y no se ejecuta ni una rama nueva.
         */
        $turno = $this->turnoDelStudio($token['extra']['sp'] ?? null, (int) $conversation->id);

        /*
         * ── 7.ter) LA HORA DE LA VISITA LA DECIDE LARAVEL ─────────────────────
         *
         * Medido en el canario el 2026-10-04: la visita a las 18:00, «Mejor
         * mañana a las 7», y el Strategist etiquetó el turno `goal_fat_loss`
         * sin pedir la herramienta; el critic tumbó los dos borradores y salió
         * el respaldo de ESA etiqueta: «Listo. Para bajar grasa…». La pregunta
         * de a. m./p. m. sólo vivía en el camino de la herramienta, y aquí ni
         * se pidió la herramienta ni hubo camino normal.
         *
         * Con una visita viva (o a medio concretar) y una hora con dos lecturas
         * dentro del horario, el turno es de la visita diga lo que diga la
         * etiqueta: no se ejecuta nada y se pregunta. La respuesta a esa
         * pregunta («7 p. m.») la resuelve Laravel también, porque la pregunta
         * la hizo él. Va antes de la rendición y del critic justo por eso: esos
         * caminos eligen el texto por la etiqueta del modelo. Y después del
         * token, del relevo y de la elegibilidad: no es un salvoconducto.
         */
        if ($horaDeLaVisita = $this->horaDeLaVisita($conversation, $message, $proposal)) {
            return $this->contestarLaHoraDeLaVisita($conversation, $message, $payload, $currentPhase, $horaDeLaVisita, $studio, $studioPrompts, $turno);
        }

        /*
         * ── 7.bis) RENDICIÓN: este turno ya fue rechazado una vez ─────────────
         *
         * Va aquí, y no más abajo, por la misma razón por la que existe: lo que
         * viene a continuación son precisamente los guards que tumbaron el
         * intento anterior. Pasar otra vez por ellos con el mismo borrador sólo
         * sirve para repetir el silencio.
         *
         * Va DESPUÉS del token, del relevo y del interruptor a propósito: una
         * rendición no es un salvoconducto. Si la conversación ya no es
         * elegible, o alguien escribió después, o el mundo cambió, esto se
         * bloquea exactamente igual que cualquier otro commit.
         */
        if ($rendicion = $this->recoveryReason($payload)) {
            return $this->handleRecovery($conversation, $message, $payload, $currentPhase, $rendicion, $studio, $studioPrompts, $turno, (array) ($token['extra'] ?? []));
        }

        if ($commercialSnapshot !== null && ($confirmed = $payload['_commercial_evidence']['defects'][0] ?? null) !== null) {
            return $this->safeFallback($conversation, $message, $payload, $currentPhase, $studio, $studioPrompts, [
                'flag' => $confirmed['code'], 'origin' => 'ultron_recovery_fallback', 'log' => 'ultron.commit.commercial_evidence',
                'metadata' => [
                    'recovery' => ['reason' => $confirmed['code'], 'attempt' => (int) ($critic['attempt'] ?? 1)],
                    'quality' => ['code' => $confirmed['code'], 'kind' => $confirmed['kind']],
                    'discarded_draft_check' => $this->causaDeterminista($conversation, $message, $payload, (array) $token['extra']),
                    'critic' => CriticContract::forMetadata($critic),
                ],
            ], $turno, (array) $token['extra']);
        }

        // ── Camino del critic fallido ─────────────────────────────────────────
        /*
         * EL VETO ACOTADO DEL REVISOR (PT-17, puerta 1, L4; decisión P-1 del
         * propietario del 24-11-2026: «El revisor solo podrá provocar fallback
         * ante errores graves, defectos de servidor o incumplimientos reales de
         * seguridad, exactitud o política»). En un turno de lista, un rechazo
         * BLANDO (sin fallo duro) sobre la lista limpia del turno —la que la
         * comprobación del servidor da por buena— no produce respaldo: sigue
         * por el camino normal con TODAS sus guardas (dinero, marcadores,
         * contenido, política, longitud, registro) y la fila lo anota como
         * aviso (`critic_advisory`). Un fallo duro, cualquier defecto del
         * servidor o cualquier otro turno: el respaldo de siempre.
         */
        $avisoDelRevisor = CriticContract::isFail($critic)
            && $this->avisoDelRevisor($conversation, $message, $payload, $critic, $turno, (array) ($token['extra'] ?? []));
        // IM-OC-1: un rechazo SOLO DE ESTILO sobre un borrador que el servidor da por bueno tampoco produce respaldo (ver rechazoSoloDeEstilo()).
        $soloEstilo = CriticContract::isFail($critic) && ! $avisoDelRevisor
            ? $this->rechazoSoloDeEstilo($conversation, $message, $payload, $critic, $turno, (array) ($token['extra'] ?? []))
            : null;
        if (CriticContract::isFail($critic) && ! $avisoDelRevisor && $soloEstilo === null) {
            return $this->handleCriticFailure($conversation, $message, $payload, $currentPhase, $studio, $studioPrompts, $turno, (array) ($token['extra'] ?? []));
        }

        // El tercer Composer no pasa de nuevo por ai/check. Validar también
        // con critic PASS el ORIGINAL firmado, antes de adaptar, recortar o
        // ejecutar herramientas. Nunca completar ni puntuar una frase rota.
        $signed = (array) ($token['extra'] ?? []);
        $list = UltronPlansOverview::isMoneyTurn((string) ($proposal['intent'] ?? ''), (array) ($proposal['tools_requested'] ?? []))
            ? [] : (UltronPlansOverview::signedList($signed['po'] ?? null) ?? []);
        $ending = UltronDraftDefects::incompleteEnding((string) ($proposal['reply_draft'] ?? ''), (array) ($signed['sp'] ?? []), $list);
        if ($ending !== null) {
            return $this->safeFallback($conversation, $message, $payload, $currentPhase, $studio, $studioPrompts, [
                'flag' => UltronRegenerationNotes::INCOMPLETE_ENDING,
                'origin' => 'ultron_recovery_fallback',
                'log' => 'ultron.commit.incomplete_ending',
                'metadata' => [
                    'recovery' => ['reason' => UltronRegenerationNotes::INCOMPLETE_ENDING, 'attempt' => (int) ($critic['attempt'] ?? 1)],
                    'quality' => ['code' => UltronRegenerationNotes::INCOMPLETE_ENDING, 'reason' => $ending],
                    'discarded_draft_check' => $this->causaDeterminista($conversation, $message, $payload, $signed),
                    'critic' => CriticContract::forMetadata($critic),
                ],
            ], $turno, $signed);
        }

        // PT-17, revisión `.8`. Lo mismo, y detrás del cierre: el ORIGINAL
        // firmado que niega dar precios, o remite a otro sitio por ellos,
        // junto a la lista oficial que los muestra no sale, tampoco con PASS
        // del tercer revisor. Sale la lista fija; el texto no se repara.
        $priceDenied = UltronDraftDefects::listedPriceDenied((string) ($proposal['reply_draft'] ?? ''), (array) ($signed['sp'] ?? []), $list);
        if ($priceDenied !== null) {
            return $this->safeFallback($conversation, $message, $payload, $currentPhase, $studio, $studioPrompts, [
                'flag' => UltronRegenerationNotes::LISTED_PRICE_DENIED,
                'origin' => 'ultron_recovery_fallback',
                'log' => 'ultron.commit.listed_price_denied',
                'metadata' => [
                    'recovery' => ['reason' => UltronRegenerationNotes::LISTED_PRICE_DENIED, 'attempt' => (int) ($critic['attempt'] ?? 1)],
                    'quality' => ['code' => UltronRegenerationNotes::LISTED_PRICE_DENIED, 'reason' => $priceDenied],
                    'discarded_draft_check' => $this->causaDeterminista($conversation, $message, $payload, $signed),
                    'critic' => CriticContract::forMetadata($critic),
                ],
            ], $turno, $signed);
        }

        // 8) La propuesta se convierte en el objeto de decisión canónico. Un
        // adaptador explícito y pequeño: meter a la fuerza un objeto de n8n
        // dentro del validador haría que cualquier cambio del workflow se
        // colara como cambio de contrato.
        $draft = trim((string) ($proposal['reply_draft'] ?? ''));

        if ($draft === '') {
            throw UltronCommitException::make('empty_reply_draft', 'La propuesta no trae respuesta.');
        }

        $nextState = (string) ($proposal['next_state'] ?? $currentPhase);

        /*
         * 8.bis) CERROJO DE DERIVACIÓN. La última barrera, y la que sigue en pie
         * aunque Strategist, Composer, Critic y el propio n8n se equivoquen a la
         * vez: se ejecuta ANTES de cualquier efecto —sin mensaje, sin acción,
         * sin `needs_staff_review`, sin `human_takeover`— y no delega en nada
         * que haya viajado desde el workflow salvo como propuesta a verificar.
         *
         * Va ANTES de la legalidad de la transición a propósito. El menú que
         * firmó el token se calculó con los hechos de Laravel; el veredicto de
         * aquí puede sumar uno más (la persona lo pidió y el motivo lo
         * corrobora), y ese hecho extra sólo entra en la comprobación de
         * legalidad, nunca en el fingerprint: si lo tocara, toda derivación
         * legítima moriría como `stale_decision`.
         */
        $handoffDecision = $this->autorizarHandoff($conversation, $message, $proposal);
        $handoffPropuesto = $nextState === CommercialPhaseMachine::HUMAN_HANDOFF
            || (bool) ($proposal['human_handoff_requested'] ?? false);

        if ($handoffPropuesto && ! $handoffDecision['allowed']) {
            throw UltronCommitException::make(
                'unauthorized_handoff',
                'Derivar a una persona no está autorizado en esta conversación. Resuelve tú.',
                422,
                ['handoff_refusal' => $handoffDecision['refusal'], 'proposed_state' => $nextState],
            );
        }

        $handoffAutorizado = $handoffPropuesto && $handoffDecision['allowed'];

        $contextoLegalidad = $phaseContext;
        $contextoLegalidad['needs_human'] = ($phaseContext['needs_human'] ?? false) || $handoffAutorizado;

        if (! $this->phases->canTransition($currentPhase, $nextState, $contextoLegalidad)) {
            throw UltronCommitException::make(
                'illegal_transition',
                'Esa transición de fase no está permitida desde donde está la conversación.',
                422,
                ['proposed' => $nextState, 'from' => $currentPhase, 'allowed' => $allowedTransitions],
            );
        }

        /*
         * 8.ter) LA LISTA DE PLANES DEL TURNO («regenerar antes de sustituir»,
         * ola 3; plan del arquitecto §3 P-3, cambios 1 y 5). Solo con versión
         * del Studio: la que `decide` eligió y firmó (`po`) para quien pidió los
         * planes o los precios en general. Con ella, `{{PLAN_1}}`…`{{PLAN_n}}`
         * son marcadores válidos; sin ella son desconocidos, como cualquier
         * marcador inventado (422 → rendición, igual que hoy).
         *
         * EN UN TURNO DE COBRO LA LISTA NO VALE: con el enlace de pago pedido o
         * con una intención de cobro, los marcadores de la lista pasan a
         * desconocidos. El dinero nunca va pegado a una lista de tres precios.
         * Se lee de la PROPUESTA porque aquí aún no hay nada validado; la
         * validación solo puede quitarle a la intención lo de cobro (la cambia
         * a `unknown` o a `greeting`), nunca dárselo.
         */
        $listaOfrecida = $turno['studio'] ? $this->listaFirmada($token['extra']['po'] ?? null, (int) $conversation->id) : [];
        // La misma regla que la comprobación (`ai/check`): una sola, en la lista.
        $cobroPropuesto = UltronPlansOverview::isMoneyTurn((string) ($proposal['intent'] ?? ''), (array) ($proposal['tools_requested'] ?? []));
        $listaDelTurno = $cobroPropuesto ? [] : $listaOfrecida;
        /*
         * LA LISTA LA COMPONE LARAVEL (PT-17, puerta 2, L1): con versión del
         * Studio compilada con el 8 o posterior (`sp.k`). Entonces la ranura
         * `{{LISTA_DE_PLANES}}` también es un marcador válido, pero SOLO en un
         * turno con la lista y con su caja exacta: sin lista (o en un turno de
         * cobro) o con otra caja, es desconocido (422) como cualquier otro.
         */
        $spFirmado = is_array($token['extra']['sp'] ?? null) ? $token['extra']['sp'] : [];
        $listaDelServidor = $turno['studio'] && UltronPlansOverview::serverList($spFirmado);

        $placeholdersDesconocidos = $this->placeholders->unknown($draft, count($listaDelTurno), $listaDelServidor);
        if ($placeholdersDesconocidos !== []) {
            throw UltronCommitException::make(
                'unknown_placeholder',
                'La respuesta usa marcadores que no existen.',
                422,
                ['unknown' => $placeholdersDesconocidos, 'allowed' => $this->placeholders->allowed(count($listaDelTurno), $listaDelServidor)],
            );
        }

        /*
         * 9) VALIDACIÓN DEL BORRADOR. Todavía lleva marcadores, así que no hay
         * ninguna cifra: si aparece un precio aquí, lo escribió n8n.
         *
         * Primero el guard de salida, que es el mismo que protege
         * `send-message`. Así las DOS puertas por las que entra texto de máquina
         * comparten filtro y código de error, y n8n recibe un motivo que sabe
         * distinguir en vez de un «rechazado» genérico.
         */
        try {
            // El modelo no escribe URLs: los links (pago, app) los pone Laravel en su
            // propio mensaje. Una URL en el borrador es, como mínimo, inventada.
            if (OutboundContentGuard::containsCardDataRequest((string) ($proposal['reply_draft'] ?? ''))) {
                throw SalesGuardrailException::make(OutboundContentGuard::CODE_CARD_DATA_REQUEST, 'El borrador pide datos de tarjeta o claves; el cobro lo hace Wompi en su checkout, nunca el chat.', escalate: true);
            }
            if (OutboundContentGuard::containsUrl((string) ($proposal['reply_draft'] ?? ''))) {
                throw SalesGuardrailException::make(OutboundContentGuard::CODE_URL_IN_REPLY, 'El borrador contiene una URL; los enlaces los envía el CRM en su propio mensaje.', escalate: true);
            }
            /*
             * Quién dice que un pago entró: Wompi, y el CRM lo escribe. El
             * estado viaja firmado en el token, que es el mundo que vio decide;
             * recalcularlo aquí significaría salir otra vez a la pasarela desde
             * el camino de escritura, y ese es justo el error que el PUNTO 8
             * vino a deshacer.
             */
            $pagoFalso = $this->paymentGuard->contradiction(
                (string) ($proposal['reply_draft'] ?? ''),
                (string) ($token['extra']['payment_state'] ?? 'none'),
            );
            if ($pagoFalso !== null) {
                ChannelLog::warning('ultron.commit.payment_fact_rejected', [
                    'conversation_id' => (int) $conversation->id, 'reason' => $pagoFalso['reason'],
                ]);
                throw SalesGuardrailException::make(PaymentFactGuard::CODE, 'El borrador afirma un pago o una activación que el CRM no respalda ('.$pagoFalso['reason'].').', escalate: true);
            }
            // La membresía se afirma con los hechos del CRM o no se afirma: una
            // fecha de fin, unos días restantes o un estado que contradigan
            // `context.membership` (o que se afirmen sin socio identificado) no
            // salen. Los marcadores no llevan fechas, así que el borrador vale.
            $contradiccion = $this->membershipGuard->contradiction(
                (string) ($proposal['reply_draft'] ?? ''),
                $this->membershipFacts->forPrompt($conversation->lead),
            );
            if ($contradiccion !== null) {
                ChannelLog::warning('ultron.commit.membership_fact_rejected', [
                    'conversation_id' => (int) $conversation->id, 'reason' => $contradiccion['reason'],
                ]);
                throw SalesGuardrailException::make(MembershipFactGuard::CODE, 'El borrador afirma una fecha, unos días o un estado de membresía que el CRM no respalda ('.$contradiccion['reason'].').', escalate: true);
            }
            $this->contentGuard->assertSafe($draft, MarketingMessage::SENDER_AI, [
                'endpoint' => 'internal.marketing.ai.commit',
                'conversation_id' => (int) $conversation->id,
            ], $handoffAutorizado);
        } catch (SalesGuardrailException $e) {
            throw UltronCommitException::make($e->errorCode, $e->getMessage(), 422);
        }

        /*
         * El segundo argumento es el mensaje que la persona escribió de verdad.
         *
         * Sin él, «este turno pide un humano» es una afirmación que llega desde
         * n8n y que nadie puede contrastar: así se escaló un «si por favor» y un
         * «no quiero alguien del equipo». Con él, la etiqueta del modelo es una
         * propuesta y el texto es la prueba.
         */
        $sanitized = $this->validator->sanitize([
            'intent' => $proposal['intent'] ?? SalesIntents::UNKNOWN,
            'confidence' => $proposal['confidence'] ?? 0.5,
            'reply' => $draft,
            'tools_requested' => (array) ($proposal['tools_requested'] ?? []),
            'extracted_fields' => [],
            'missing_fields' => [],
        ], (string) $message->body);

        /*
         * UN SALUDO PURO ES UN SALUDO, diga lo que diga la etiqueta del modelo.
         *
         * `decide` ya lo recalcula desde el texto; si aquí se leyera la
         * etiqueta de la propuesta, bastaría que el modelo llamara
         * «high_intent_close» a un «hola» para que el modo recepción no
         * existiera en el commit y saliera plan, precio y pregunta de
         * objetivo. La revisión lo midió. Mismo criterio en las dos mitades.
         */
        if ($sanitized['intent'] !== SalesIntents::GREETING && SalesIntents::isPureGreeting((string) $message->body)) {
            ChannelLog::info('ultron.commit.intent_overridden_by_greeting', [
                'conversation_id' => (int) $conversation->id, 'proposed' => $sanitized['intent'],
            ]);
            $sanitized['intent'] = SalesIntents::GREETING;
        }

        if ($sanitized['reply'] === null) {
            // El validador tiró el texto: precio inventado, promesa prohibida o
            // intento de acción vetada. No se negocia ni se reintenta.
            ChannelLog::warning('ultron.commit.draft_rejected', [
                'risk_flags' => $sanitized['risk_flags'],
                'conversation_id' => $conversation->id,
            ]);

            throw UltronCommitException::make(
                'draft_rejected',
                'La respuesta propuesta no cumple las reglas de contenido.',
                422,
                ['risk_flags' => $sanitized['risk_flags']],
            );
        }

        /*
         * 9.bis) LA LISTA DEL MODELO, EXPANDIDA AQUÍ Y UNA SOLA VEZ (plan del
         * arquitecto §3 P-3, cambio 4). Cada `{{PLAN_k}}` pasa a «Nombre
         * ($precio COP)» del plan k de la lista firmada, leído de `Plan` AHORA
         * (el precio o el nombre pudieron cambiar desde `decide`).
         *
         * El sitio no es cosmético. Después del validador, que tira cualquier
         * cifra: el borrador se valida sin precios y el precio lo escribe
         * Laravel, como `{{PLAN_PRICE}}`. Y antes de `resolvePlan()` y sobre
         * `$sanitized['reply']`: los tres sitios que vuelven a resolver el
         * texto (el plan que impone la política, la realineación y la frase del
         * precio) parten de ahí, y expandir después de uno de ellos perdería la
         * lista. Todo lo que viene detrás (estilo, novedad, política, longitud,
         * registro, guardas) ve el texto que va a salir.
         */
        $listaRanuraExplicita = UltronPlansOverview::requiresExplicitSlot(is_array($token['extra']['sp'] ?? null) ? $token['extra']['sp'] : []);
        $lista = $listaOfrecida === [] ? null : $this->listaDelModelo($sanitized['reply'], $listaDelTurno, $listaOfrecida, $listaDelServidor, (int) $conversation->id, $listaRanuraExplicita);
        /*
         * EL TOPE DE LA LISTA (Enmienda A4-6 del H5, PT-17b; decisión B del
         * propietario). Con el compilador 6 (`sp.k`), un tope publicado (el
         * firmado o, sin `sp.n`, el de la línea base) y la lista del turno
         * (no un turno de cobro), el borrador se mide contra max(tope
         * publicado, 320) y no se le quita la pregunta final, lo traiga o no
         * (PT-17, puerta 1, L2: un solo tope por turno;
         * {@see UltronReplyFitter::plansListCap()}, la misma regla que
         * `ai/check` y el laboratorio). Null en cualquier otro caso: el tope
         * publicado, como hoy; Legacy nunca llega aquí con lista.
         */
        $topeDeLista = $lista === null ? null : UltronReplyFitter::plansListCap(is_array($token['extra']['sp'] ?? null) ? $token['extra']['sp'] : [], $listaDelTurno);
        if ($lista !== null) {
            $sanitized['reply'] = $lista['text'];
        }
        // Lo que la memoria anota si la lista sale (P-3, cambio 6): cada plan con su texto expandido.
        $preciosDeLaLista = ($lista['textos'] ?? []) === [] ? null : ['planes' => $lista['textos']];

        // 10) El plan y su precio REAL, leídos ahora.
        $plan = $this->resolvePlan($proposal['recommended_plan_id'] ?? null, $sanitized['reply']);
        // Con versión del Studio, el nombre del plan sin llaves (correcciones, C1; R-1): Legacy, tal cual.
        $replyFinal = $this->placeholders->resolve($sanitized['reply'], $plan, $turno['studio']);

        /*
         * 10.pre) TONO. La persona debe sentir que la ayudan, no que la empujan.
         * Urgencia y escasez inventadas, culpa, vergüenza corporal y testimonios
         * que nadie verificó NO salen: es contenido, como un precio inventado, y
         * se rechaza antes de cualquier efecto. El folleto, las viñetas, las
         * muletillas y la longitud se anotan para medirlos; el Critic los juzga.
         */
        $planesVendibles = $this->memoryService->sellablePlansForMemory();
        $estilo = $this->style->inspect(
            $replyFinal,
            $planesVendibles,
            $this->style->askedForAllPlans((string) $message->body),
            $this->style->askedForDetail((string) $message->body),
            // Y las frases comparativas que el negocio aprobó por escrito: sin
            // esto, «el mejor gimnasio de Neiva» mata el turno incluso cuando
            // el negocio la autorizó, y con esto sigue muriendo cuando no.
            $this->knowledge->approvedBrandCopy(),
        );
        if ($estilo['hard'] !== []) {
            ChannelLog::warning('outbound.style.blocked', [
                'endpoint' => 'internal.marketing.ai.commit', 'conversation_id' => (int) $conversation->id,
                'code' => ComposerStyleGuard::CODE_PRESSURE, 'signals' => $estilo['hard'], 'body_length' => mb_strlen($replyFinal),
            ]);
            throw UltronCommitException::make(
                ComposerStyleGuard::CODE_PRESSURE,
                'La respuesta presiona a la persona: urgencia o escasez inventadas, culpa o testimonios sin fuente.',
                422,
                ['signals' => $estilo['hard']],
            );
        }

        /*
         * 10.bis) NOVEDAD DURA. Una respuesta casi idéntica a una que ya salió
         * no vuelve a salir: así se mandó seis veces el mismo precio a la misma
         * persona. Se compara el texto FINAL (con el precio ya puesto) contra
         * las últimas salidas de máquina, antes de cualquier efecto. La
         * novedad fina —«cuéntame más» que repite beneficios— la juzga el
         * Critic con `novelty.must_not_repeat`; esto es la red de abajo.
         */
        // El referente se resuelve sobre la memoria de ANTES de este turno.
        $memoriaPrevia = $this->memoryService->load($conversation);
        // Y la ficha del lead aprende del delta entre esta foto y lo que quede
        // al final. Copia, no referencia: la memoria es mutable, y `$memoriaPrevia`
        // se recarga más abajo con el rechazo ya dentro, lo que dejaba el
        // episodio «Rechazó el X» imposible de ver.
        $memoriaAlEntrar = ConversationMemory::fromArray($memoriaPrevia->toArray());
        $resolution = $this->references->resolve(
            (string) $message->body,
            $memoriaPrevia,
            $planesVendibles,
        );

        $previas = $this->previousMachineReplies($conversation);
        /*
         * Una pregunta de MEMORIA pide repetir por definición: «¿a qué hora
         * era mi visita?» por segunda vez en el día merece la misma hora, no un
         * «cuéntame en qué te ayudo». Mismo criterio que la política.
         *
         * Y con la versión del Studio (IM-OC-1), quien REPITE una pregunta suya
         * anterior también pide que se lo repitan: «¿Qué incluye el Plan
         * Mensual?» por segunda vez merece la misma respuesta, no el último
         * recurso ({@see repitePreguntaAnterior()}). Legacy, como siempre.
         */
        $pideRepetir = $this->novelty->isExplicitRepeatRequest((string) $message->body)
            || CommercialTurnPolicy::esTurnoDeMemoria((string) $sanitized['intent'], (string) $message->body, $this->knowledge->activePlans(), $resolution)
            || ($turno['studio'] && $this->repitePreguntaAnterior($conversation, $message, (string) $sanitized['intent']));
        $duplicadoDe = $pideRepetir
            ? null // «me repites la dirección?»: repetir es exactamente lo que pidió.
            : $this->novelty->nearDuplicateOf($replyFinal, $previas);
        $respuestaRepetida = $duplicadoDe !== null;
        if ($respuestaRepetida) {
            // No es una excepción: las herramientas del turno (el opt-out de
            // quien pide que no le escriban) se ejecutan igual. Sólo el TEXTO no
            // sale, y la fase no avanza sobre una respuesta que no se envió.
            ChannelLog::warning('ultron.commit.repeated_reply', [
                'conversation_id' => $conversation->id,
                'similarity' => round($this->novelty->similarity($replyFinal, $previas[$duplicadoDe]), 2),
            ]);
            $nextState = $currentPhase;
        }

        /*
         * 10.bis) LA POLÍTICA DEL TURNO. QUÉ HAY QUE HACER, DECIDIDO AQUÍ.
         *
         * Las reglas comerciales estaban escritas en el prompt y una prueba
         * física las desmintió las tres: se preguntó el objetivo sin contar
         * nada, se volvió a saludar en el segundo turno y se ofreció el plan
         * por defecto en vez del insignia. Una regla que sólo vive en el
         * prompt es una sugerencia.
         *
         * El plan OBLIGATORIO se impone aquí, antes de rellenar el borrador,
         * para que el precio y el nombre que se inyectan sean los suyos. No
         * hay id escrito en el código: el insignia es el que el CRM marca como
         * recomendado, y deja de ser obligatorio en cuanto la persona pide
         * otro, ya lo rechazó, o viene hablando de otro sin ambigüedad.
         */
        $policy = CommercialTurnPolicy::decide(
            (string) $sanitized['intent'],
            $currentPhase,
            $memoriaPrevia,
            $commercialSnapshot['plans'] ?? $this->knowledge->activePlans(),
            $resolution,
            (string) $message->body,
            $commercialSnapshot !== null,
        );
        $policy = CommercialTurnPolicy::withOfferedPlans($policy, $payload['_commercial_po'] ?? []);

        /*
         * Un turno de MEMORIA sólo contesta: la persona preguntó por su visita.
         * Si el modelo pidió el enlace de pago, los de la app o la cortesía, se
         * retiran aquí, ANTES de que se acuñe o se registre nada: un cobro
         * acuñado para un texto que la política va a sustituir quedaría vivo
         * sin que nadie lo viera, y la cortesía, rellenada con el día y la hora
         * de la PREGUNTA, movía la visita y le quitaba la aprobación. Cambiar o
         * cancelar nunca entra en modo memoria, así que aquí no se pierde nada.
         * El marcador de la app tampoco se honra: no hay enlaces en este turno.
         */
        if (($policy['memory_mode'] ?? false) === true) {
            $soloContesta = fn (array $tools): array => array_values(array_diff($tools, [SalesIntents::TOOL_PAYMENT_LINK_SEND, SalesIntents::TOOL_APP_LINKS_SEND, SalesIntents::TOOL_COURTESY_REQUEST]));
            $sanitized['tools_requested'] = $soloContesta((array) ($sanitized['tools_requested'] ?? []));
            $proposal['tools_requested'] = $soloContesta((array) ($proposal['tools_requested'] ?? []));
            $replyFinal = $this->placeholders->resolveAppLinks($replyFinal, '');
        }

        /*
         * «Menciona otro plan» es un NO a lo anterior, y se anota como tal.
         * Sin esto, dos turnos después el insignia volvería a ser obligatorio
         * y se le ofrecería otra vez lo que acaba de rechazar.
         */
        if (($policy['wants_alternative'] ?? false) === true) {
            /*
             * Se rechaza el plan que se OFRECIÓ, no el insignia.
             *
             * «El trimestre está muy caro» es un no al trimestre. Anotar el
             * insignia porque sí lo dejaba vetado para siempre sin que nadie
             * lo hubiera rechazado, y de paso dejaba vivo el que sí molestaba.
             * El orden es: el que la persona nombra, el último que se le
             * recomendó, y sólo si no hay ninguno, el insignia.
             */
            $negados = array_values(array_map('intval', (array) ($policy['rejected_plan_ids'] ?? [])));
            $rechazados = $negados !== []
                ? $negados
                : array_filter([
                    ($policy['required_plan_id'] !== null && in_array($policy['required_plan_source'] ?? null, ['named_by_person', 'resolved_reference'], true))
                        ? $policy['required_plan_id']
                        : (($memoriaPrevia->get('last_recommendation')['plan_ids'][0] ?? null)
                            ?? ($commercialSnapshot === null ? CommercialTurnPolicy::planInsignia($this->knowledge->activePlans()) : null)),
                ]);

            foreach ($rechazados as $rechazado) {
                $this->memoryService->recordPlanRejected($conversation, (int) $rechazado);
            }
            if ($rechazados !== []) {
                $memoriaPrevia = $this->memoryService->load($conversation->fresh());
            }
        }

        /*
         * LA POLÍTICA PISA EL PLAN DEL MODELO, venga de la prioridad comercial
         * o de que la persona lo NOMBRÓ.
         *
         * Antes sólo pisaba la prioridad comercial, con el argumento de que si
         * la persona lo nombró «el id de la propuesta ya es el bueno». Una
         * prueba física lo desmintió: «¿cuánto vale el mensual?» llegó con el
         * Trimestral propuesto por el estratega y «Plan Mensual» escrito por
         * el redactor, y salió el precio del Trimestral bajo el nombre del
         * Mensual. El plan que la persona nombra es un HECHO, corroborado por
         * el resolutor de Laravel; ni el estratega ni el redactor lo mueven,
         * y con él va el precio y el cobro. El texto que nombre otro se
         * sustituye más abajo.
         */
        if ($policy['required_plan_id'] !== null
            && in_array($policy['required_plan_source'] ?? null, ['commercial_priority', 'named_by_person'], true)
            && (int) $policy['required_plan_id'] !== ($plan?->id)) {
            $forzado = $this->resolvePlan((int) $policy['required_plan_id'], $sanitized['reply']);

            if ($forzado !== null) {
                ChannelLog::info('ultron.commit.policy_plan_forced', [
                    'conversation_id' => (int) $conversation->id,
                    'propuesto' => $plan?->id,
                    'obligatorio' => $forzado->id,
                    'origen' => $policy['required_plan_source'] ?? null,
                ]);

                $plan = $forzado;
                $replyFinal = $this->placeholders->resolve($sanitized['reply'], $plan, $turno['studio']);
            }
        }

        /*
         * 10.quater) EL PRECIO ES EL DEL PLAN QUE LAS PALABRAS NOMBRAN.
         *
         * Prueba física: el estratega eligió el Mensual, el redactor escribió
         * «Plan Semana» y el marcador se rellenó con el precio del Mensual.
         * Salió «El Plan Semana … por $80.000» y al turno siguiente «$45.000»:
         * dos precios para el mismo nombre, y ninguna guarda lo vio, porque
         * cada una miraba una mitad. El nombre y el precio son UNA cosa.
         *
         * Si el texto nombra exactamente un plan y no es el que se iba a
         * cotizar, se cotiza el que nombra: el precio sigue saliendo del
         * catálogo del CRM, sólo que del plan correcto. Si nombra varios y
         * cotiza, no se adivina: sale el respaldo sin cifra. Nada de esto
         * corre cuando la prioridad comercial ya impuso el plan: ahí el texto
         * que nombra otro se sustituye unos pasos más abajo.
         */
        $realineado = null;
        $catalogoCompleto = $this->knowledge->activePlans();
        $nombrados = CommercialTurnPolicy::plansNamedIn($sanitized['reply'], $catalogoCompleto);
        /*
         * NO se realinea cuando la política ya fijó el plan, venga de donde
         * venga. Con la prioridad comercial, el texto que nombra otro se
         * sustituye más abajo. Y cuando el plan lo NOMBRÓ LA PERSONA, el id
         * de la propuesta es el suyo: dejar que la prosa del redactor lo
         * mueva habría movido también el COBRO —la revisión acuñó un link del
         * Trimestral a quien pidió el Mensual—, y el modelo no toca el dinero.
         */
        $obligado = $policy['required_plan_id'] !== null ? (int) $policy['required_plan_id'] : null;
        $fuerzaComercial = $obligado !== null && (
            in_array($policy['required_plan_source'] ?? null, ['commercial_priority', 'named_by_person'], true)
            || $obligado === ($plan?->id)
        );
        /*
         * Una cifra sólo es atribuible cuando el texto nombra UN plan (o ninguno
         * y habla del que se cotiza). Con dos nombres y una cifra, quien lee
         * decide a cuál pertenece, y no tiene por qué acertar: sale sin cifra.
         */
        $cotiza = $this->placeholders->needsPlan($sanitized['reply']);
        // El dueño de la cifra: el plan nombrado en la misma oración que el
        // marcador; si nombra uno solo en todo el texto, ése. Con varios
        // nombres y ningún dueño claro, no se adivina.
        $dueno = $cotiza ? CommercialTurnPolicy::planOwningPrice($sanitized['reply'], $catalogoCompleto) : null;
        if ($dueno === null && count($nombrados) === 1) {
            $dueno = $nombrados[0];
        }
        $ambiguo = $cotiza && $nombrados !== [] && $dueno === null;
        // Con un plan obligado por referencia y otro propuesto, la cifra sólo
        // puede moverse HACIA el obligado: nunca hacia un tercero que nombre
        // la prosa.
        if ($obligado !== null && $dueno !== null && $dueno !== $obligado) {
            $dueno = null;
            $ambiguo = $cotiza;
        }
        /*
         * EN UN TURNO DE COBRO LA CIFRA NO SE MUEVE NUNCA. El link se acuña
         * para el plan de la propuesta, que ya valida la autoridad de pagos;
         * si la prosa nombra otro, la prosa se sustituye y el link sale igual.
         * Mover el plan por lo que escribió el redactor acuñó un cobro de
         * 210.000 a quien pidió el de 80.000, y eso es el modelo tocando el
         * dinero.
         */
        $turnoDeCobro = in_array(SalesIntents::TOOL_PAYMENT_LINK_SEND, (array) ($sanitized['tools_requested'] ?? []), true)
            || in_array((string) $sanitized['intent'], [SalesIntents::HIGH_INTENT_CLOSE, SalesIntents::PAYMENT_LINK_REQUEST], true);
        if ($plan !== null && ! $fuerzaComercial && $nombrados !== [] && ($ambiguo || ($dueno !== null && $dueno !== (int) $plan->id) || (! $cotiza && ! in_array((int) $plan->id, $nombrados, true) && count($nombrados) === 1))) {
            if ($turnoDeCobro) {
                ChannelLog::warning('ultron.commit.plan_price_mismatch', [
                    'conversation_id' => (int) $conversation->id,
                    'cotizado' => (int) $plan->id,
                    'nombrados' => $nombrados,
                    'turno_de_cobro' => true,
                ]);
                $sinCifra = $this->ultimoRecurso($conversation, (string) $sanitized['intent'], null, $turno['tono']);
                if ($sinCifra !== null) {
                    // El plan se queda: es el del link. Solo cambia el texto.
                    $realineado = ['from' => (int) $plan->id, 'to' => (int) $plan->id, 'fallback' => true, 'money_turn' => true];
                    $replyFinal = $sinCifra;
                }
            } elseif ($dueno !== null || ($obligado === null && count($nombrados) === 1)) {
                try {
                    $alineado = $this->resolvePlan($dueno ?? $nombrados[0], $sanitized['reply']);
                } catch (UltronCommitException $e) {
                    $alineado = null;
                }
                if ($alineado !== null) {
                    ChannelLog::warning('ultron.commit.plan_price_realigned', [
                        'conversation_id' => (int) $conversation->id,
                        'cotizado' => (int) $plan->id,
                        'nombrado' => (int) $alineado->id,
                    ]);
                    $realineado = ['from' => (int) $plan->id, 'to' => (int) $alineado->id];
                    $plan = $alineado;
                    $replyFinal = $this->placeholders->resolve($sanitized['reply'], $plan, $turno['studio']);
                }
            }
            if ($realineado === null) {
                ChannelLog::warning('ultron.commit.plan_price_mismatch', [
                    'conversation_id' => (int) $conversation->id,
                    'cotizado' => (int) $plan->id,
                    'nombrados' => $nombrados,
                ]);
                /*
                 * El respaldo HABLA DEL PLAN, sin cifra. La revisión midió que
                 * «Tenemos el Mensual por {{PLAN_PRICE}} y también el
                 * Trimestral; ¿cuál te sirve?» acababa en «dime si empiezas
                 * este mes»: se perdía todo. El plan cotizado se presenta con
                 * sus beneficios del CRM y la puerta abierta; la cifra, que era
                 * lo ambiguo, es lo único que no sale.
                 */
                /*
                 * Se conserva el texto y se retira SOLO la oración del marcador;
                 * la cifra vuelve en una frase propia, atribuida al plan que el
                 * estratega eligió y Laravel validó. Así no se pierde lo que el
                 * redactor contó de los dos planes y la persona lee un precio
                 * con dueño explícito.
                 */
                $conservado = $this->sinLaOracionDelMarcador($sanitized['reply']);
                $frasePrecio = 'El '.trim((string) $plan->name).' cuesta '.$this->replies->formatCop((float) $plan->price).'.';
                $realineado = ['from' => (int) $plan->id, 'to' => (int) $plan->id, 'price_sentence' => true];
                $replyFinal = trim($conservado === '' ? $frasePrecio : $conservado.' '.$frasePrecio);
            }
        }

        /*
         * 10.ter) A QUIEN YA PAGÓ NO SE LE COTIZA LO MISMO. Anclado al efecto
         * (el plan que este turno cotiza o compromete), no a la etiqueta de
         * fase que elija el modelo, y sólo cuando se sabe seguro que es el plan
         * que ya tiene. No es una excepción: como la novedad, el texto no sale,
         * la fase no avanza y las herramientas del turno se ejecutan igual.
         */
        $perfil = $this->customers->profile($conversation, $message, $memoriaPrevia, $resolution, (string) $sanitized['intent']);
        $revende = $this->customers->isResell($perfil, $plan?->id);
        if ($revende) {
            ChannelLog::warning('ultron.commit.resell_blocked', [
                'conversation_id' => $conversation->id,
                'customer_lifecycle' => $perfil['customer_lifecycle'],
                'current_plan_id' => $perfil['known']['current_plan_id'] ?? $perfil['known']['paid_plan_id'] ?? null,
                'quoted_plan_id' => $plan?->id,
            ]);
            $nextState = $currentPhase;
        }

        // 11) Guardrails sobre la decisión ya ensamblada.
        $decision = $this->guardrail->apply([
            'ok' => true,
            'intent' => $sanitized['intent'],
            'confidence' => $sanitized['confidence'],
            // Para quién es este turno. Lo lee el guardrail, que desde el
            // canario ya no puede contestar con la bandera global.
            'conversation_id' => (int) $conversation->id,
            'reply' => $replyFinal,
            'should_reply' => true,
            'should_send_message' => true,
            'should_generate_payment_link' => false,
            'should_schedule_followup' => false,
            'followup_delay_minutes' => null,
            'should_escalate' => false,
            'needs_staff_review' => (bool) $sanitized['force_escalate'],
            'staff_review_reason' => $sanitized['escalation_reason'],
            /*
             * Lo que el MODELO dice que justifica la revisión, sin mezclarlo
             * con lo que afirma el backend. Viajan en claves distintas porque
             * no valen lo mismo: uno es un hecho calculado aquí, el otro una
             * etiqueta que llegó desde n8n. Quien decide es
             * {@see StaffReviewAuthority}.
             */
            'staff_review_proposed_reason' => $proposal['staff_review_reason'] ?? null,
            'escalation_reason' => $sanitized['escalation_reason'],
            'risk_flags' => $sanitized['risk_flags'],
            'extracted_fields' => [],
            'missing_fields' => [],
            'recommended_action' => SalesIntents::ACTION_REPLY,
            'tools_requested' => $this->allowedTools((array) ($proposal['tools_requested'] ?? []), (int) $conversation->id),
            /*
             * El día y la hora de la cortesía viajan tal y como los propuso el
             * modelo. No se interpretan aquí: quien decide si eso se puede
             * registrar es {@see CourtesyAuthority}, contra el horario aprobado.
             */
            'courtesy_action' => $proposal['courtesy_action'] ?? null,
            'courtesy_date' => $proposal['courtesy_date'] ?? null,
            'courtesy_time' => $proposal['courtesy_time'] ?? null,
            'safe_to_send' => false,
            'responder' => 'ultron',
        ], $lead);

        if ($respuestaRepetida) {
            $decision['should_send_message'] = false;
            $decision['recommended_action'] = 'repeated_reply';
            $decision['risk_flags'] = array_values(array_unique(array_merge((array) ($decision['risk_flags'] ?? []), ['repeated_reply'])));
        }
        if ($revende) {
            $decision['should_send_message'] = false;
            $decision['should_generate_payment_link'] = false;
            $decision['recommended_action'] = 'resell_blocked';
            $decision['risk_flags'] = array_values(array_unique(array_merge((array) ($decision['risk_flags'] ?? []), ['resell_blocked'])));
        }

        /*
         * LA MISMA PUERTA AL SILENCIO, CON EL JUEZ DEL OTRO LADO.
         *
         * El último recurso vivía sólo en la rendición —cuando el critic TUMBA
         * el borrador—, y este camino es el de cuando el critic lo APRUEBA y
         * lo tumbamos nosotros: repetido, o venta a quien ya compró. Acababa
         * igual, en `skipped` sin saliente, y además sin marca para nadie.
         * Misma persona esperando, otra puerta.
         *
         * Que el texto del modelo no pueda salir no significa que no haya nada
         * que decir: significa que hay que decir OTRA cosa. Estos dos motivos
         * son recuperables por definición —«ya lo dijiste» y «a éste no le
         * vendas»— y los dos se resuelven con un texto que ni repite ni vende.
         *
         * Lo que NO se recupera aquí es el resto: un texto que un guard tumbó
         * por lo que dice es un problema del texto, y ése camino ya tiene su
         * propia salida más abajo. Y quien pide que no le escriban sigue sin
         * recibir nada, se mire el intent o la herramienta.
         */
        $intentPropuesto = (string) ($proposal['intent'] ?? SalesIntents::UNKNOWN);
        $pideBaja = $intentPropuesto === SalesIntents::DO_NOT_CONTACT_REQUEST
            || in_array(SalesIntents::TOOL_MARK_DNC, (array) ($proposal['tools_requested'] ?? []), true);

        if (($respuestaRepetida || $revende) && ! $pideBaja) {
            $alternativa = $this->ultimoRecurso($conversation, $intentPropuesto, null, $turno['tono']);

            if ($alternativa !== null) {
                ChannelLog::info('ultron.commit.last_resort_recovered', [
                    'conversation_id' => (int) $conversation->id,
                    'motivo' => $decision['recommended_action'],
                ]);

                $replyFinal = $alternativa;
                $decision['safe_to_send'] = true;
                $decision['should_send_message'] = true;
                $decision['recommended_action'] = $decision['recommended_action'].'_recovered';

                /*
                 * La bandera es lo que gobierna; la etiqueta sólo se lee.
                 *
                 * Esto colgaba de mirar si `recommended_action` terminaba en
                 * «_recovered», y una puerta del dinero que depende de cómo se
                 * escriba una cadena se desarma sola el día que alguien
                 * renombre la etiqueta, sin que nada se ponga rojo.
                 */
                $decision['recovered_reply'] = true;

                /*
                 * Y LAS HERRAMIENTAS SE QUEDAN FUERA. Esto casi se me escapa y
                 * lo caz{ó} un test de dinero: reabrir el env{í}o reabri{ó} tambi{é}n el
                 * cobro, y a un socio que ya tiene el plan le sali{ó} un enlace
                 * de pago de verdad, acu{ñ}ado, justo en el caso que el bloqueo
                 * de reventa existe para impedir.
                 *
                 * El razonamiento es el mismo que en la rendici{ó}n: el enlace
                 * de pago y los de la app colgaban del texto del modelo, y ese
                 * texto NO sali{ó}. Lo {ú}nico que se ejecuta es lo que pidi{ó} la
                 * PERSONA, no lo que propuso el modelo.
                 */
                $decision['should_generate_payment_link'] = false;

                /*
                 * Sólo se caen las DOS que viajaban dentro del texto.
                 *
                 * El enlace de pago y los de la app se insertan en el mensaje
                 * del modelo, y ese mensaje no salió: anunciarlos sería
                 * mentir. Lo demás sí ocurre, porque no lo pidió el modelo
                 * sino la PERSONA: la marca para el equipo, la baja y la
                 * solicitud de cortesía son efectos del mundo real y que el
                 * texto se repita no los cancela. Quitarlas todas dejaba sin
                 * marcar una operación que sólo hace el equipo.
                 */
                $decision['tools_requested'] = array_values(array_diff(
                    (array) ($decision['tools_requested'] ?? []),
                    [SalesIntents::TOOL_PAYMENT_LINK_SEND, SalesIntents::TOOL_APP_LINKS_SEND],
                ));
            }
        }

        if (($respuestaRepetida || $revende) && ($decision['safe_to_send'] ?? false) !== true) {
            $decision['safe_to_send'] = false;
            $decision['should_send_message'] = false;
        }

        /*
         * 11.bis) EL INVARIANTE DE LA PROMESA. Si el texto dice que algo pasa,
         * tiene que pasar.
         *
         * Va AQUÍ, entre el guardrail y `persist()`, y el sitio no es
         * cosmético. Antes, en `assertSafe()` (línea ~416), todavía no se sabe
         * si el backend tiene causa: `sanitize()` corre después. Aquí ya son
         * definitivos `needs_staff_review`, el motivo propuesto y el
         * `tools_requested` con la inyección del guardrail, y
         * {@see StaffReviewAuthority::decide()} es una función pura, así que
         * preguntarle no tiene efectos. Y va antes de `persist()` a propósito:
         * un 422 aquí no deja fila que deshacer, igual que `draft_rejected`.
         *
         * Dos familias y dos tratos, porque no son el mismo problema:
         *
         *  - ACCIÓN FUTURA («te escribo mañana», «te guardo el cupo»): no hay
         *    nada que contrastar. `should_schedule_followup` está fijado a
         *    false y no existe programador de seguimientos, así que la frase es
         *    falsa siempre. Muere aquí.
         *  - EFECTO DURABLE («lo dejo marcado», «lo escalo»): puede ser verdad.
         *    Se comprueba contra la autoridad Y contra el menú del turno,
         *    porque la autoridad decide si PUEDE marcarse y la herramienta
         *    decide si SE VA a marcar; las dos tienen que darse.
         *
         * Lo que sale por aquí no es un turno mudo: es un 422 antes de escribir
         * nada, que es exactamente de lo que cuelga la rendición de n8n. La
         * persona recibe el texto curado, que sí dice la verdad.
         */
        // La fecha y la hora de la cortesía, resueltas UNA vez: la invariante y la herramienta ven lo mismo.
        $decision = $this->conCortesiaDelTexto($conversation, $message, $decision);

        $promesa = $this->promises->detectar($replyFinal);

        if ($promesa['kind'] === PromiseAuthority::ACCION_FUTURA) {
            ChannelLog::warning('ultron.commit.unsupported_future_promise', [
                'conversation_id' => (int) $conversation->id,
                'message_id' => (int) $message->id,
                'quote' => $promesa['quote'],
            ]);

            throw UltronCommitException::make(
                PromiseAuthority::ACCION_FUTURA,
                'El borrador promete una acción futura que el sistema no puede cumplir.',
                422,
                ['quote' => $promesa['quote']],
            );
        }

        if ($promesa['kind'] === PromiseAuthority::EFECTO_DURABLE) {
            $marcaAutorizada = $this->staffReview->decide(
                (bool) ($decision['needs_staff_review'] ?? false),
                $decision['staff_review_reason'] ?? null,
                $decision['staff_review_proposed_reason'] ?? null,
            )['allowed'];

            // Poder marcarse no es marcarse: la herramienta tiene que estar en
            // el menú del turno, o el efecto no ocurre aunque haya causa.
            $marcaEnElTurno = in_array(
                SalesIntents::TOOL_STAFF_REVIEW,
                (array) ($decision['tools_requested'] ?? []),
                true,
            );

            /*
             * LA CORTESÍA TAMBIÉN DEJA CONSTANCIA, Y AHÍ DECIR «LO DEJÉ
             * REGISTRADO» NO ES UNA PROMESA: ES UN HECHO.
             *
             * Esta invariante nació contra un modelo que prometía que el equipo
             * revisaría algo sin que nadie lo marcara. Pero la frase honesta de
             * la cortesía —«dejé registrada tu solicitud»— engancha las mismas
             * palabras, y sin esto el turno moriría en 422 justo después de
             * haber escrito la fila correctamente: el agente no podría contar
             * lo que acaba de hacer.
             *
             * La condición es la misma que para la marca, no una excepción: que
             * el efecto esté AUTORIZADO y que la herramienta esté en el turno.
             * Aquí la autorización es la propia ejecución, que ya corrió unos
             * pasos antes y escribió la solicitud. Si la cortesía se rechazó
             * —día cerrado, fecha pasada—, `tools_executed` no la trae y la
             * frase vuelve a ser mentira, que es exactamente lo que tiene que
             * pasar.
             */
            $cortesiaEnElTurno = in_array(
                SalesIntents::TOOL_COURTESY_REQUEST,
                (array) ($decision['tools_requested'] ?? []),
                true,
            );

            // Esta comprobación corre ANTES que las herramientas, igual que la
            // de la marca, así que pregunta si el efecto VA A OCURRIR y no si
            // ocurrió: la autoridad es pura y contesta lo mismo aquí que allí.
            /*
             * CANCELAR SÓLO ES UN EFECTO SI HAY ALGO QUE CANCELAR.
             *
             * Esto cortocircuitaba en «cancel» sin preguntar nada más, y ahí
             * se abría la invariante desde dentro: un turno que pide cancelar
             * una solicitud que no existe no toca una sola fila —la
             * herramienta contesta `courtesy_nothing_to_cancel`— y aun así
             * desactivaba la comprobación entera. Con eso, «listo, lo dejo
             * marcado para que el equipo te contacte» salía tal cual sin que
             * nadie marcara nada ni nadie mirara nada: exactamente el fallo
             * que esta invariante nació para impedir.
             *
             * La solicitud abierta se mira AQUÍ, antes de las herramientas,
             * que es cuando todavía está viva: la cancelación la borra del
             * mapa unos pasos después.
             */
            $cancela = ($decision['courtesy_action'] ?? 'request') === 'cancel';

            $cortesiaRegistrada = $cortesiaEnElTurno && (
                $cancela
                    // La solicitud abierta del lead, también la de otra conversación: es la que cancela la herramienta.
                    ? ($this->courtesy->openFor($conversation) ?? ($lead !== null ? $this->courtesy->openForLead($lead) : null)) !== null
                    : CourtesyAuthority::decide(
                        $decision['courtesy_date'] ?? null,
                        $decision['courtesy_time'] ?? null,
                        $this->gym->openingWindows(),
                        null,
                        (string) $message->body,
                    )['ok']
            );

            /*
             * Y RECORDAR UNA VISITA QUE YA ESTÁ SOLICITADA TAMPOCO ES UNA PROMESA.
             *
             * «Tu visita quedó solicitada para el miércoles a las 14:00» en
             * una conversación nueva engancha las mismas palabras que la
             * constancia, y sin esto el turno moría en 422 justo cuando la
             * persona preguntaba por lo que ya pidió. La autoridad aquí es la
             * fila viva del CRM: sólo en modo memoria, sólo si el lead tiene
             * una solicitud pendiente y por llegar, y sólo si el texto habla
             * de esa visita. Fuera de eso, la frase vuelve a ser mentira.
             */
            $recuerdaVisitaViva = ($policy['memory_mode'] ?? false)
                && $lead !== null
                && $this->soloRecuerdaLaVisita($replyFinal, $this->courtesy->commitmentsForLead($lead));

            /*
             * SI LO ÚNICO QUE SE AFIRMA ES UN CAMBIO DE LA VISITA, NO SE TUMBA EL
             * TURNO: SE CUENTA LA VERDAD. «Cambio la visita para mañana a las 7»
             * sin herramienta ejecutada es falso, pero el 422 dejaba a la persona
             * con un texto genérico. Laravel lo reescribe tras las herramientas
             * con el estado real de la fila y, si la hora era ambigua, pregunta
             * ({@see sinConstanciaDeUnaCortesiaQueNoSeRegistro()}). Cualquier otro
             * efecto durable sin autoridad (escalar, marcar) sigue cayendo aquí.
             */
            // Con la hora ambigua, la herramienta no va a registrar nada: cualquier
            // constancia SOBRE LA VISITA («queda registrada tu solicitud de día de
            // cortesía») va por la misma reescritura, que pregunta la hora.
            $horaAmbigua = $cortesiaEnElTurno && ! $cancela && CourtesyAuthority::decide(
                $decision['courtesy_date'] ?? null,
                $decision['courtesy_time'] ?? null,
                $this->gym->openingWindows(),
                null,
                (string) $message->body,
            )['reason'] === CourtesyAuthority::HORA_AMBIGUA;
            $soloLaVisita = $horaAmbigua
                ? $this->promises->efectoDurableEn($this->sinCambiosDeVisita($replyFinal, true)) === null
                : $this->promises->cambioDeVisita($replyFinal) !== null
                    && $this->promises->efectoDurableEn($this->sinCambiosDeVisita($replyFinal)) === null;

            if (! ($marcaAutorizada && $marcaEnElTurno) && ! $cortesiaRegistrada && ! $recuerdaVisitaViva && ! $soloLaVisita) {
                ChannelLog::warning('ultron.commit.promised_effect_without_authority', [
                    'conversation_id' => (int) $conversation->id,
                    'message_id' => (int) $message->id,
                    'quote' => $promesa['quote'],
                    'authorised' => $marcaAutorizada,
                    'tool_in_turn' => $marcaEnElTurno,
                ]);

                throw UltronCommitException::make(
                    'promised_effect_without_authority',
                    'El borrador afirma un efecto que este turno no produce.',
                    422,
                    ['quote' => $promesa['quote']],
                );
            }
        }

        // 12) Persistir. La fase solo avanza cuando el commit se acepta.
        /*
         * Economía de preguntas, observable: a quien ya quiere pagar no se le
         * pregunta el objetivo. El Critic lo rechaza; aquí queda constancia
         * cuando aun así llega, para medirlo en el laboratorio.
         */
        // Las pistas que decide EMITIÓ, leídas del token firmado: el modelo no
        // puede apagar su propia bandera declarando otro intent.
        $hints = is_array($token['extra']['hints'] ?? null)
            ? array_merge(StrategyContract::hints($perfil, $resolution, $this->decide->canOfferLink((int) $conversation->id), (string) $sanitized['intent']), $token['extra']['hints'])
            : StrategyContract::hints($perfil, $resolution, $this->decide->canOfferLink((int) $conversation->id), (string) $sanitized['intent']);
        if (StrategyContract::asksDiscoveryToReadyBuyer($replyFinal, $hints, $turno['tono'])) {
            $decision['risk_flags'] = array_values(array_unique(array_merge((array) ($decision['risk_flags'] ?? []), ['discovery_question_to_ready_buyer'])));
        }
        if ($estilo['soft'] !== []) {
            $decision['risk_flags'] = array_values(array_unique(array_merge((array) ($decision['risk_flags'] ?? []), array_map(fn ($s) => 'style:'.$s, $estilo['soft']))));
        }
        if ($soloEstilo !== null) {
            $decision['risk_flags'] = array_values(array_unique(array_merge((array) ($decision['risk_flags'] ?? []), ['critic_failed', 'critic_style_override'])));
        }

        $action = $this->persist($conversation, $message, $payload, $decision, $nextState, $plan, $studio, $studioPrompts, [
            'source' => 'external_draft',
            /*
             * Si la derivación de este turno la AUTORIZÓ Laravel. Se guarda
             * porque, sin ella, leer la conversación después no distingue el
             * traspaso que pidió la persona del que se ofreció solo, y el acta
             * del canario —donde ese contador tiene que ser cero— tendría que
             * adivinarlo. Cuando no hay derivación, no se escribe.
             */
            'handoff_authorized' => $handoffAutorizado ?: null,
            // El veredicto se audita también cuando aprueba; si no vino, no se inventa.
            'critic' => CriticContract::judged($critic) ? CriticContract::forMetadata($critic) : null,
            // PT-17, L4: el revisor lo rechazó sin fallo grave y sale igual (la lista limpia del turno). Sin aviso, no se escribe.
            UltronReplyOrigin::CRITIC_ADVISORY => $avisoDelRevisor ?: null,
            // IM-OC-1: el revisor lo rechazó solo por estilo y el servidor lo da por bueno. Sin anulación, no se escribe.
            'critic_override' => $soloEstilo === null ? null : ['reason' => 'style_only', 'issues' => $soloEstilo],
            'strategy' => StrategyContract::fromProposal($proposal) ?: null,
            'plans_mentioned' => $estilo['plans_mentioned'],
            'plan_price_realigned' => $realineado,
            // La lista que redacta el modelo, si el token la trae: qué se ofreció, qué usó, si vale y por qué no.
            'plans_overview' => $lista['trace'] ?? null,
            'strategy_hints' => ['hot_lead_fast_path' => $hints['hot_lead_fast_path'], 'lifecycle_mode' => $hints['lifecycle_mode']],
            'price_enriched' => $plan !== null && $replyFinal !== $sanitized['reply'],
            'reference_resolution' => $resolution['type'],
            'lead_temperature' => $perfil['lead_temperature'],
            'customer_lifecycle' => $perfil['customer_lifecycle'],
            'novelty_max_similarity' => $previas === [] ? null
                : round(max(array_map(fn ($b) => $this->novelty->similarity($replyFinal, $b), $previas)), 2),
        ], $turno['studio']);

        $this->applyPhase($conversation, $nextState, $proposal, $plan);
        $this->memory->remember($conversation->fresh(), $decision, (string) $message->body);

        // 13) Las herramientas se ejecutan ANTES de mirar si hay respuesta.
        //
        // No es un detalle de orden. Cuando alguien pide que no le escriban, el
        // guardrail hace dos cosas a la vez: deja `reply` en null —correcto, no
        // se le contesta— y deja `mark_do_not_contact` en la lista. Si se
        // comprobara primero si hay algo que enviar, se saldría antes de marcar
        // el opt-out y la petición de la persona se perdería: exactamente lo
        // contrario de lo que pidió.
        $executed = $this->runTools($conversation, $message, $decision);

        /*
         * Lo que corrió, EN LA FILA. `executedTools()` promete en su docblock
         * que «la respuesta a n8n y la metadata dicen lo mismo», y para
         * `staff_review` y `mark_do_not_contact` no lo decían: las dos se
         * ejecutan aquí y sólo se anotaban las dos que corren después del envío
         * (los enlaces y el link de pago). Resultado medido en el canario: la
         * conversación quedó marcada para revisión humana y la acción que la
         * marcó no lo contaba. Quien auditara la fila veía una revisión
         * pendiente sin ninguna acción que la explicara.
         *
         * Va antes del corte por `safe_to_send` a propósito: ese camino también
         * devuelve `applied.tools_executed`, y ahí es donde corre el opt-out de
         * quien pidió que no le escriban.
         */
        if ($executed !== []) {
            $meta = is_array($action->metadata) ? $action->metadata : [];
            $meta['tools_executed'] = $this->executedTools($executed);

            /*
             * Y lo que se PIDIÓ y no se concedió, también.
             *
             * `tools_executed` filtra por `executed|created`, así que una
             * revisión rechazada por falta de causa no aparecía por ningún
             * lado: ni ahí, ni en `tools_rejected` —que compara pedidas contra
             * PERMITIDAS, y `staff_review` está siempre permitida—. Vivía sólo
             * en el log, y un log no es el expediente del turno. Se anota con
             * la misma forma que `payment_link`: qué se decidió, por qué, y
             * quién puso la causa.
             */
            foreach ($executed as $resultado) {
                if (($resultado['tool'] ?? null) === SalesIntents::TOOL_STAFF_REVIEW) {
                    $meta['staff_review'] = array_filter([
                        'status' => $resultado['status'] ?? null,
                        'reason' => $resultado['reason'] ?? null,
                        'source' => $resultado['source'] ?? null,
                    ], fn ($v) => $v !== null);
                }
            }

            $action->forceFill(['metadata' => $meta])->save();
        }

        $rechazadas = array_values(array_diff((array) ($proposal['tools_requested'] ?? []), (array) $decision['tools_requested']));
        if ($rechazadas !== []) {
            // Una petición sin permiso no tumba el turno, pero tampoco pasa en silencio.
            ChannelLog::warning('ultron.commit.tools_rejected', ['conversation_id' => $conversation->id, 'tools' => $rechazadas]);
        }

        if (! ($decision['safe_to_send'] ?? false)) {
            $action->forceFill(['status' => 'skipped'])->save();
            $this->memoryService->recordSilentTurn($conversation->fresh(), $message, $resolution);

            ChannelLog::info('ultron.commit.no_reply', [
                'ai_action_id' => $action->id,
                'conversation_id' => $conversation->id,
                'recommended_action' => $decision['recommended_action'] ?? null,
            ]);

            return [
                'ok' => true,
                'ai_action_id' => (int) $action->id,
                'outcome' => 'no_reply',
                'blocked_reason' => $decision['recommended_action'] ?? 'guardrail_blocked',
                'message_id' => null,
                'provider_message_id' => null,
                'commercial_phase' => ['from' => $currentPhase, 'to' => $nextState],
                'reply_final' => null,
                'applied' => ['tools_executed' => $this->executedTools($executed)],
            ];
        }

        /*
         * 13.bis) LOS ENLACES DE LA APP, DENTRO DE LA RESPUESTA.
         *
         * Salían como mensaje propio detrás de la respuesta, así que la persona
         * recibía dos globos seguidos: «te paso los enlaces para descargarla» y,
         * a continuación, los enlaces. Eso se leyó en el canario físico como lo
         * que parece —el asistente repitiéndose—, y no era un fallo: estaba
         * escrito así en los dos prompts y en el backend.
         *
         * Ahora es UN mensaje. El modelo sigue sin poder escribir una URL: deja
         * el marcador `{{APP_LINKS}}` —o ni eso, y entonces las pega Laravel al
         * final— y la sustitución ocurre aquí, después de todos los guards, por
         * el mismo orden que ya gobierna al precio.
         */
        $textoSustituido = false;
        $enlaces = $this->appLinksDecision($conversation, $decision, $replyFinal);

        if ($enlaces !== null && $enlaces['status'] === 'executed') {
            $replyFinal = $this->conEnlaces($replyFinal, MobileAppCatalog::linksInline());
        } elseif ($enlaces !== null) {
            // No se despachan (ya salieron hace poco, o no hay a quién): el
            // marcador no puede quedarse escrito en el mensaje del cliente.
            $replyFinal = $this->placeholders->resolveAppLinks($replyFinal, MobileAppCatalog::LINKS_ALREADY_SENT);
        }

        /*
         * 13.ter) EL COBRO MANDA SOBRE LA EXPLICACIÓN.
         *
         * Esto existe por un fallo medido en el canario físico. La persona
         * escribió «Listo, quiero pagarlo. ¿Me puedes mandar el enlace para
         * hacer el pago?» y recibió instrucciones para pagar en el gimnasio o
         * desde la app, más los tres enlaces de descarga. El checkout real
         * existía, la autoridad lo permitía y la herramienta estaba en el menú
         * del turno: el modelo simplemente no la pidió.
         *
         * Y no fue un capricho suyo: los prompts, escritos cuando el cobro
         * automático estaba apagado para siempre, le enseñaban que pagar es la
         * app o el gimnasio y que no pedir los enlaces de la app es «el error
         * más caro». Hizo lo que le enseñamos.
         *
         * Por eso el arreglo no puede vivir en el prompt. Cuando la intención
         * VALIDADA es de pago, hay plan vendible y la autoridad permite cobrar,
         * el checkout no es una opción del redactor: lo impone Laravel, igual
         * que impone el precio y los enlaces. El modelo no puede omitirlo, ni
         * sustituirlo por la app, ni inventarse una URL.
         *
         * Va DESPUÉS de los enlaces de la app y ANTES del envío, para que salga
         * UNA sola respuesta visible con el cobro dentro, y no tres globos.
         */
        /*
         * SOBRE UN TEXTO DE RELLENO NO SE ACUÑA NADA.
         *
         * Apagar `should_generate_payment_link` y quitar la herramienta NO
         * bastaba: {@see checkoutDecision()} corrobora por su cuenta —con la
         * referencia resuelta `send_it` o con una oferta de cobro aceptada— y
         * no lee esa bandera. Lo que impedía acuñar aquí era el corte por
         * `safe_to_send`, que es justo el que se abrió para dejar de callar.
         *
         * Medido en código por la revisión: un socio con plan vigente fuera de
         * ventana que dice «sí, mándame el link» caía en `resell_blocked`,
         * entraba en la recuperación y salía con un checkout ACUÑADO pegado a
         * un texto genérico. El enlace cuelga del mensaje del modelo, y ese
         * mensaje no salió: sin mensaje no hay enlace.
         */
        $recuperado = ($decision['recovered_reply'] ?? false) === true;

        if (($payload['_defer_delivery'] ?? false) === true && in_array((string) $sanitized['intent'], SalesIntents::PAYMENT_INTENTS, true)) {
            throw UltronCommitException::make('commercial_turn_requires_external_effect',
                'El turno requiere un recorrido de pago; no se ejecuta dentro de la transacción de respuesta.', 409);
        }

        $cobro = $recuperado
            ? null
            : $this->checkoutDecision($conversation, $lead, $decision, $plan, (string) $sanitized['intent'], $resolution, $replyFinal);

        if ($cobro !== null && ($cobro['status'] ?? null) === 'inlined') {
            /*
             * Si el borrador NEGABA el cobro, no se le pega el enlace debajo.
             *
             * Quedaría un mensaje que se contradice en dos líneas: «no
             * contamos con un link de pago» y, a renglón seguido, el link. Ese
             * borrador ya no sirve para nada, así que se tira entero y sale el
             * texto curado, que dice el plan, el precio y el enlace.
             */
            $replyFinal = ($cobro['nego_el_cobro'] ?? null) !== null && $plan !== null
                ? UltronFormalReplies::segun($turno['tono'], $this->replies->paymentLinkMessage($plan, (float) ($cobro['amount'] ?? 0), (string) $cobro['payment_url']))
                : $this->conCheckout($replyFinal, $cobro, $turno['tono']);
            // El texto curado del cobro sustituyó el borrador entero: es texto del servidor (correcciones, C4 b; solo con versión del Studio).
            if ($turno['studio'] && ($cobro['nego_el_cobro'] ?? null) !== null && $plan !== null) {
                $this->anotarTextoDelServidor($action, UltronReplyOrigin::SERVER_PAYMENT_LINK);
            }

            /*
             * Y la fila cuenta que el cobro salió. Se ejecutó —hay referencia y
             * hay enlace en el mensaje—, sólo que dentro de la respuesta en vez
             * de en un globo aparte. Que `tools_executed` dijera que no habría
             * sido el mismo expediente que miente que ya se corrigió tres veces.
             */
            $anotacion = [
                'tool' => SalesIntents::TOOL_PAYMENT_LINK_SEND,
                'status' => 'executed',
                'reference' => $cobro['reference'] ?? null,
                'expires_at' => $cobro['expires_at'] ?? null,
                'delivery' => 'inlined',
            ];
            $this->annotatePayment($action, $anotacion);

            // Y la respuesta a n8n dice lo mismo que la fila. Su docblock lo
            // promete y ya se rompió una vez: el cobro se ejecutó, sólo que
            // dentro del mensaje en vez de en uno aparte.
            $executed[] = $anotacion;
        } elseif ($cobro !== null) {
            $this->annotatePayment($action, [
                'tool' => SalesIntents::TOOL_PAYMENT_LINK_SEND,
                'status' => $cobro['status'] ?? 'skipped',
                'reason' => $cobro['reason'] ?? null,
                'other_plan_id' => $cobro['other_plan_id'] ?? null,
            ]);
        }

        /*
         * 13.quater) NO SE NIEGA UN COBRO QUE EXISTE.
         *
         * La red, por debajo del enrutado. El testigo de arriba arregla el caso
         * que se midió —intención de pago validada y respuesta que niega el
         * enlace—, pero la invariante tiene que valer aunque el turno llegue
         * por un camino que nadie previó: si el cobro está disponible y la
         * respuesta dice que no existe, esa respuesta es falsa y no sale.
         *
         * Falso en el sentido literal: la autoridad permite cobrar en esta
         * conversación, hay un plan vendible y nadie ha pagado todavía. Decirle
         * a alguien que no hay forma de pagar por aquí, en ese estado, es la
         * clase de mentira que cuesta una venta y la confianza de quien la lee.
         *
         * Lo que cae es el BORRADOR, no el turno. Esto llegó a lanzar un 422, y
         * era peor que el problema: el turno se quedaba mudo, la fila de la
         * acción ya estaba escrita como ejecutada dos pasos antes, y el vigía
         * —que busca turnos sin desenlace— no veía nada que abrir. Un cerrojo
         * que apaga la conversación y además ciega al que vigila no es un
         * cerrojo. Se quita la frase que miente y sale lo demás.
         *
         * Se paga barata: primero se mira el texto, que es memoria; las tres
         * preguntas al estado sólo se hacen cuando ya hay una negación que
         * verificar, y eso es una minoría ínfima de los turnos.
         */
        $replyFinal = $this->sinNegarUnCobroDisponible($conversation, $lead, $plan, $replyFinal, $action, $turno['tono']);
        // Primero la constancia sin registro y después la confirmación: al revés, la
        // primera retiraba el acta que la segunda acababa de escribir con la fila del CRM.
        $replyFinal = $this->sinConstanciaDeUnaCortesiaQueNoSeRegistro($conversation, $message, $replyFinal, $action, $executed, $decision, $turno['tono']);
        $replyFinal = $this->sinConfirmarUnaCortesiaQueNadieConfirmo($conversation, $replyFinal, $action, $turno['tono']);
        // Y lo último de la cortesía: el día y la hora que se dicen son los de la fila guardada.
        $replyFinal = $this->conLaFechaDeLaCita($replyFinal, $action, $executed, $turno['tono']);

        /*
         * 13.bis) Y LO ÚLTIMO: QUE EL TEXTO CUMPLA LA POLÍTICA DEL TURNO.
         *
         * El Critic juzga calidad; esto comprueba HECHOS: que a quien pidió
         * información se le informe antes de interrogarle, que no se salude
         * dos veces, y que el plan que se nombra primero sea el que el CRM
         * manda. Los tres se midieron incumplidos en una prueba física con el
         * Critic diciendo que estaba bien.
         *
         * Si el borrador no cumple, NO se calla: sale el texto de respaldo de
         * la MISMA intención, que por construcción cumple —cuenta algo y deja
         * una puerta abierta sin nombrar plan— y el incumplimiento queda
         * anotado en la fila. La regeneración con el motivo concreto ya existe
         * aguas arriba, en el Critic y el Composer de reintento; esto es el
         * suelo, no el primer intento.
         */
        // Current signed c9 rows already belong to this transaction/capture.
        // Do not mix a later legacy projection into the final factual veto.
        $catalogo = $payload['_catalog_snapshot']['plans'] ?? $this->knowledge->activePlans();

        /*
         * UNA EXCUSA INVENTADA SOBRE EL PRECIO NO SALE.
         *
         * «La diferencia puede ser por confusión con otro plan o información
         * previa» es especulación: el modelo no sabe por qué la persona vio
         * dos precios, y lo que sabe el CRM es el precio de hoy. Se retira la
         * frase y sale lo demás; si queda claro que la persona pregunta por
         * un precio, el precio actual se afirma abajo desde el catálogo.
         */
        $replyFinal = $this->sinExcusasDePrecio($conversation, $replyFinal, $action, (string) $sanitized['intent'], $turno['tono'], $turno['studio']);

        /*
         * UNA CLASE QUE NO EXISTE TAMPOCO SALE.
         *
         * «Entrenadores especializados en musculación, funcional, pilates,
         * yoga y más» salió en una prueba física: ni pilates ni yoga son
         * clases del gimnasio; eran especialidades de la ficha de los
         * entrenadores y el Critic las dio por respaldadas. Lo que ofrecemos
         * lo dice el CRM; la oración que afirme otra cosa se retira.
         */
        $hechos = $this->hechosDelGimnasio();
        $replyFinal = $this->sinServiciosInventados($conversation, $replyFinal, $action, $hechos, $plan, $turno['tono']);

        /*
         * EL TOPE DE LA VERSIÓN PUBLICADA (apartado 4 del cierre V2, D-4).
         *
         * Medido en una prueba real: el redactor se pasó del tope en 4 de 5
         * borradores. A un borrador aprobado que se pasa SOLO SE LE QUITA SU
         * PREGUNTA FINAL, y no si lleva una cifra (F1 del lead; los enlaces que
         * pegó Laravel se quedan); si ni así cabe, se descarta y entra por la
         * rama de la política con el borrador como evidencia. Antes se
         * soltaban frases enunciativas desde el final, y la revisión midió
         * «Te entiendo.», «Claro.» o «Listo.» saliendo solos (B-1), una
         * reserva sin su «todavía no está confirmado» (S-1) y una visita
         * registrada sin su día ni su hora (I-2): ninguna guarda vuelve a
         * mirar el texto recortado. Va aquí, antes de `violations()`, para
         * que la política, la memoria y la traza vean el texto que va a salir.
         *
         * Con la lista de planes (`$topeDeLista`, compilador 6), contra el tope
         * de la lista y SIN quitar la pregunta final: si no cabe, se descarta
         * igual (`policy_length_exceeded`) y sale el respaldo de hoy, medido
         * con el tope publicado. La traza lleva el tope aplicado (`list_cap`).
         * También sin tope publicado firmado (la línea base, 320: `decide` no
         * firma `n`), porque el tope de la lista sí existe (B1 de la revisión
         * del 23-11-2026); sin lista, la línea base sigue sin medirse.
         */
        $longitud = null;
        if ($turno['tope'] !== null || $topeDeLista !== null) {
            $desde = UltronReplyFitter::measure($replyFinal);
            $recorte = $topeDeLista !== null
                ? UltronReplyFitter::plansListDraft($replyFinal, $topeDeLista)
                : UltronReplyFitter::draft($replyFinal, $turno['tope']);
            $longitud = ($recorte === null
                ? ['action' => 'discarded', 'from' => $desde, 'dropped' => 0]
                : ['action' => $recorte['dropped'] > 0 ? 'trimmed' : 'fit', 'from' => $desde, 'dropped' => $recorte['dropped']])
                + ($topeDeLista !== null ? ['list_cap' => $topeDeLista] : []);
            if ($recorte !== null && $recorte['dropped'] > 0) {
                ChannelLog::info('ultron.commit.draft_trimmed_to_cap', [
                    'conversation_id' => (int) $conversation->id, 'cap' => $turno['tope'], 'from' => $desde, 'dropped' => $recorte['dropped'],
                ]);
                $replyFinal = $recorte['text'];
            }
        }

        /*
         * EL REGISTRO DE LA VERSIÓN PUBLICADA (apartado 4 del cierre V2, H4-9, T-3).
         *
         * Medido en la prueba real del 18-11: con la versión en «profesional»
         * (de usted), el revisor de n8n aprobó un horario escrito entero de tú
         * y una respuesta de precios que mezclaba; tutear solo le restaba
         * puntos. Solo con `tono` = profesional (con `cercano`, `entusiasta` o
         * sin tono no se mira nada), un borrador que tutea SE DESCARTA SIEMPRE
         * (`policy_register_mismatch`) y entra por la rama de la política,
         * cuyo respaldo sale de usted: recepción, memoria, el acta, la lista,
         * la ficha o el texto curado de la intención (G3).
         *
         * Única excepción (G2-bis del lead, B-2 del revisor): el turno lleva
         * un bloque que pega Laravel —los enlaces de la app o el cobro dentro
         * de la respuesta— y TODO el tuteo está en la pregunta final. Entonces
         * se le quita esa pregunta con la regla de la longitud (F1: la última
         * frase que no sea el bloque, pregunta, sin cifras, no la primera) y
         * sale, sin mínimo de frases: «Claro, con gusto.» más los enlaces que
         * la persona pidió es una respuesta completa, y descartarla se lleva
         * los enlaces. Sin ese bloque no hay recorte: quitada la pregunta, lo
         * que queda del borrador suele ser solo la apertura o la cortesía
         * («¡Hola! Buenas tardes.», «Sí, claro. Con mucho gusto.»), que no
         * contesta y para la conversación. El bloque cuenta si Laravel lo pegó
         * (`$enlaces` ejecutados, `$cobro` dentro) Y sigue en el texto que se
         * mira: una guarda pudo retirarlo después de pegarlo (lo mismo que
         * comprueba el envío con `llevaLosEnlaces()`).
         *
         * La regla F1 de la longitud no cambia. No se reescribe el texto del
         * modelo ni se pide otro intento: el reintento es de n8n, cuando su
         * revisor falla. Va después del recorte por longitud y antes de
         * `violations()`, para que la política y la memoria vean lo que va a
         * salir. La traza (`metadata.register`) dice qué se esperaba, qué
         * marcas había y qué se hizo, nunca el texto. Si la longitud ya lo
         * descartó, solo se mira.
         */
        $registro = null;
        if (UltronFormalReplies::aplica($turno['tono'])) {
            $marcas = UltronRegisterDetector::tuteo($replyFinal, $catalogo);
            $conBloqueDeLaravel = (($enlaces['status'] ?? null) === 'executed' && self::llevaLosEnlaces($replyFinal))
                || (($cobro['status'] ?? null) === 'inlined' && (string) ($cobro['payment_url'] ?? '') !== '' && str_contains($replyFinal, (string) $cobro['payment_url']));
            $sinPregunta = $marcas === [] || ! $conBloqueDeLaravel || ($longitud['action'] ?? null) === 'discarded' ? null : UltronReplyFitter::withoutFinalQuestion($replyFinal);
            $registro = ['expected' => 'usted', 'found' => $marcas, 'action' => match (true) {
                $marcas === [] => 'ok',
                $sinPregunta !== null && UltronRegisterDetector::tuteo($sinPregunta, $catalogo) === [] => 'trimmed',
                default => 'discarded',
            }];
            if ($registro['action'] === 'trimmed') {
                $replyFinal = (string) $sinPregunta;
            }
            if ($marcas !== []) {
                ChannelLog::info('ultron.commit.register_mismatch', [
                    'conversation_id' => (int) $conversation->id, 'action' => $registro['action'], 'marks' => count($marcas),
                ]);
            }
            $meta = is_array($action->metadata) ? $action->metadata : [];
            $meta['register'] = $registro;
            $action->forceFill(['metadata' => $meta])->save();
        }

        $incumple = CommercialTurnPolicy::violations($replyFinal, $policy, $catalogo, $hechos, $turno['tono']);

        /*
         * Saludar dos veces se ARREGLA, no se castiga.
         *
         * Detrás del saludo de más suele venir justo lo que la persona pidió
         * —la dirección, el horario—, así que tirar el mensaje entero
         * cambiaría un defecto de forma por uno de fondo. Se recorta la
         * fórmula y se vuelve a mirar qué queda incumpliendo.
         */
        if (in_array(CommercialTurnPolicy::VIOLACION_SALUDO_REPETIDO, $incumple, true)) {
            $replyFinal = CommercialTurnPolicy::withoutRepeatedGreeting($replyFinal);
            $incumple = CommercialTurnPolicy::violations($replyFinal, $policy, $catalogo, $hechos, $turno['tono']);
        }

        /*
         * En modo memoria, el día y la hora que el borrador afirma tienen que
         * ser los del compromiso real. Es justo el dato que este modo existe
         * para dar bien: «a las 4 pm» por un compromiso de las 14:00 manda a
         * alguien a una hora que nadie preparó. Si no casan, sale el respaldo,
         * que está escrito con la fila del CRM.
         */
        if (($policy['memory_mode'] ?? false) && $this->contradiceLosCompromisos($conversation, $replyFinal)) {
            $incumple[] = self::VIOLACION_MEMORIA_DATO;
        }
        if (($longitud['action'] ?? null) === 'discarded') {
            $incumple[] = self::VIOLACION_LONGITUD;
        }
        if (($registro['action'] ?? null) === 'discarded') {
            $incumple[] = self::VIOLACION_REGISTRO;
        }

        /*
         * EL BENEFICIO DE OTRO PLAN («regenerar antes de sustituir», P-4;
         * decisión L-5 del lead). Solo con versión del Studio: una frase del
         * texto que va a salir que nombra UN plan y le cuelga, por palabras
         * completas, un beneficio del catálogo de OTRO plan (de dos palabras o
         * más, y que ninguno de los suyos contiene ni está contenido en él) entra
         * por la rama de la política y sale el respaldo de la intención. La
         * regla es literal y conservadora, con límites declarados
         * ({@see UltronBenefitAttribution}): no ve paráfrasis ni pronombres. La
         * traza (`metadata.benefits`) lleva los planes y el ÍNDICE del
         * beneficio, nunca su texto.
         */
        $malAtribuidos = $turno['studio'] ? (
            UltronCommercialCatalog::enabled((array) ($token['extra']['sp'] ?? []))
            && UltronCommercialCatalog::readStamp($payload['_commercial_stamp'] ?? null) !== null
                ? UltronCommercialEvidence::misattributedWithOperativeSupport($replyFinal, $catalogo)
                : UltronBenefitAttribution::misattributed($replyFinal, $catalogo)
        ) : [];
        if ($malAtribuidos !== []) {
            $incumple[] = self::VIOLACION_BENEFICIO;
            ChannelLog::info('ultron.commit.benefit_misattributed', [
                'conversation_id' => (int) $conversation->id, 'count' => count($malAtribuidos),
            ]);
            $meta = is_array($action->metadata) ? $action->metadata : [];
            $meta['benefits'] = ['misattributed' => array_map(fn (array $b): array => [
                'plan_id' => $b['plan_id'], 'benefit_plan_id' => $b['benefit_plan_id'], 'benefit_index' => $b['benefit_index'],
            ], $malAtribuidos)];
            $action->forceFill(['metadata' => $meta])->save();
        }

        /*
         * EL PANORAMA DE PLANES (apartado 4 del cierre V2, H4-10, P-1).
         *
         * Medido en la prueba real del 18-11: a «¿Qué planes tienen y cuánto
         * cuesta la mensualidad?» salió UN plan. El modelo no puede hacerlo
         * mejor: un borrador cotiza un solo plan (el marcador se resuelve
         * contra uno). Solo con la versión aplicada (`studio`): si pide el
         * panorama y además el precio, siempre la lista del catálogo; si pide
         * el panorama sin precio, el borrador se queda si nombra al menos dos
         * planes vendibles distintos, y si no, la lista. Una violación, y no
         * «siempre la lista», para reutilizar la rama de la política entera:
         * la traza, el borrador como evidencia, el plan anulado y la memoria
         * de lo que salió.
         *
         * Con CUALQUIER versión del Studio, no solo con «profesional» (I-1,
         * decisión del lead): un solo plan a quien pregunta por todos no
         * depende del tono. Y nunca en un turno con herramientas (G1.2, tras
         * S-4 e I-3): si el turno ejecutó o tiene autorizada una cortesía, una
         * revisión, el no contactar, un relevo, el cobro, los enlaces de la app
         * o un seguimiento, lo que sale es lo que salía sin la lista, porque la
         * persona tiene que leer lo que acaba de pasar. La intención, la
         * petición y el tema único los mira la política
         * ({@see CommercialTurnPolicy::pideElPanorama()}).
         */
        $conHerramientas = (array) ($decision['tools_requested'] ?? []) !== [] || $handoffAutorizado
            || $this->executedTools($executed) !== []
            || ($enlaces['status'] ?? null) === 'executed' || ($cobro['status'] ?? null) === 'inlined';
        $panorama = $turno['studio'] && (! $conHerramientas || ($listaRanuraExplicita && $listaDelTurno !== []))
            && CommercialTurnPolicy::pideElPanorama((string) $message->body, $policy, $resolution);
        /*
         * Y SI LA LISTA LA REDACTÓ EL MODELO («regenerar antes de sustituir»,
         * P-3, cambio 7): con una lista VÁLIDA (al menos dos marcadores
         * distintos de la lista firmada, sin mezclarlos con `PLAN_NAME`,
         * `PLAN_PRICE` ni `PLAN_DURATION`, sin repetir, sin el nombre escrito a
         * mano y con todos sus planes vendibles ahora), el panorama ya está
         * contestado con nombres y precios del catálogo: no salta aunque se
         * pregunte el precio. Si no vale, salta como hoy y sale la lista fija.
         */
        $listaValida = ($lista['trace']['valid'] ?? false) === true;
        if ($listaDelServidor && $lista !== null) {
            /*
             * CON LA LISTA DEL SERVIDOR (`k` ≥ 8; PT-17, puerta 2, L1, §1.5
             * «no omite»): en un turno de lista sin herramientas (el panorama)
             * sale la lista entera o la fija. Con el panorama, una lista que no
             * vale salta SIEMPRE, sin la disyunción del precio o de los
             * nombres; sin él (con herramientas), sale como esté y solo la para
             * la red de marcadores (M3). Solo con la lista
             * FIRMADA (revisión de seguridad de la puerta 2, I1): si `decide`
             * no la ofreció, no hay lista que componer y el panorama se juzga
             * como antes, con la disyunción de abajo.
             */
            if ($panorama && ! $listaValida) {
                $incumple[] = CommercialTurnPolicy::VIOLACION_PANORAMA;
            }
        } elseif ($panorama && ! $listaValida && ((string) $sanitized['intent'] === SalesIntents::PRICING_QUESTION
            || CommercialTurnPolicy::preguntaPorPrecio((string) $message->body)
            || count(array_unique(CommercialTurnPolicy::plansNamedIn($replyFinal, $catalogo))) < 2)) {
            $incumple[] = CommercialTurnPolicy::VIOLACION_PANORAMA;
        }
        /*
         * Un plan de la lista que YA NO SE VENDE no sale nunca, haya panorama o
         * no (con una herramienta en el turno, por ejemplo): su marcador se dejó
         * sin sustituir ({@see listaDelModelo()}) y el texto va por la rama de
         * la política, que da la lista fija del catálogo de ahora.
         */
        if (in_array($lista['trace']['detail'] ?? null, [self::LISTA_NO_VENDIBLE, self::LISTA_NOMBRE_NO_SEGURO], true) && ! in_array(CommercialTurnPolicy::VIOLACION_PANORAMA, $incumple, true)) {
            $incumple[] = CommercialTurnPolicy::VIOLACION_PANORAMA;
        }
        /*
         * Y con la lista del servidor, el borrador del panorama que no cabe en
         * el tope de la lista (con la lista dentro) también se sustituye por la
         * lista fija entera (comprobación 3 del propietario: «si el último
         * borrador sigue sin caber, sale la lista fija entera»). No es otra
         * violación: la causa es la longitud (lo que `ai/check` señaló), pero
         * lo que sale en su lugar es la lista, no el respaldo de la intención.
         */
        $pideLaLista = in_array(CommercialTurnPolicy::VIOLACION_PANORAMA, $incumple, true)
            || ($listaDelServidor && $lista !== null && $panorama && in_array(self::VIOLACION_LONGITUD, $incumple, true));

        // D-6: con la versión aplicada, a quien pregunta precios (o pide el panorama) y se le descarta el borrador se le dan los precios.
        // Con la lista del servidor en un turno de lista, ENTERA (PT-17, puerta 2, L1, comprobación 3): si no cabe en el publicado, con el tope de la lista.
        $precios = null;
        if ($incumple !== [] && $turno['studio'] && ((string) $sanitized['intent'] === SalesIntents::PRICING_QUESTION || $pideLaLista)) {
            $precios = $this->respaldoDePrecios($policy, $turno['tope'], $listaDelServidor ? $topeDeLista : null);
        }

        $sustituidoPorLaPolitica = false;
        if ($incumple !== []) {
            $alternativa = $this->respaldoPorIntencion(
                $conversation, (string) $sanitized['intent'], $policy, $turno, $precios, (string) $message->body,
                // G3: tras un descarte por REGISTRO, la intención sin respaldo propio recibe su texto curado de usted.
                in_array(self::VIOLACION_REGISTRO, $incumple, true),
            );
            if (($policy['reception_mode'] ?? false) || ($policy['memory_mode'] ?? false)) {
                // Un saludo o un recuerdo no cotizan nada: la memoria dice lo que salió.
                $plan = null;
            }

            ChannelLog::warning('ultron.commit.policy_violation', [
                'conversation_id' => (int) $conversation->id,
                'violaciones' => $incumple,
                'sustituido' => $alternativa !== null,
            ]);

            $meta = is_array($action->metadata) ? $action->metadata : [];
            $meta['policy'] = $policy;
            $meta['policy_violations'] = $incumple;
            $meta['policy_discarded_draft'] = mb_substr($replyFinal, 0, 400);
            $action->forceFill(['metadata' => $meta])->save();

            /*
             * Si lo que falló fue el PLAN, el respaldo habla de planes.
             *
             * Mandar «cuéntame qué necesitas» a quien acaba de preguntar por
             * planes cambia un plan mal elegido por una respuesta vacía. El
             * texto se arma con el catálogo del CRM, así que sigue al negocio
             * y no a lo que alguien escribiera aquí.
             */
            if (in_array(CommercialTurnPolicy::VIOLACION_PLAN_EQUIVOCADO, $incumple, true)) {
                $dePlanes = UltronFormalReplies::colaSegun($turno['tono'], CommercialTurnPolicy::planReply($policy, $catalogo));

                /*
                 * El sustituto también se mide. Sonaba absurdo hasta que la
                 * revisión lo demostró: si el plan obligatorio estaba a la vez
                 * en la lista de prohibidos, el respaldo volvía a nombrarlo y
                 * el turno salía incumpliendo lo mismo que venía a arreglar.
                 * Si no cumple, se cae al respaldo genérico, que no nombra
                 * ningún plan y por construcción no puede fallar por esto.
                 */
                if ($dePlanes !== null && $turno['tope'] !== null) {
                    // Con tope, el sustituto también cabe o no se usa (regla general).
                    $dePlanes = UltronReplyFitter::curated($dePlanes, $turno['tope']);
                }
                if ($dePlanes !== null
                    && CommercialTurnPolicy::violations($dePlanes, $policy, $catalogo, $hechos, $turno['tono']) === []) {
                    $alternativa = $dePlanes;
                }
            }

            /*
             * Si lo que falló fue la VISITA —se puso a vender con el día y la
             * hora a medias—, el respaldo sigue con la visita: pide el dato
             * que falta y nada más. Sale del estado, no de una plantilla.
             */
            if (in_array(CommercialTurnPolicy::VIOLACION_OBJETIVO_PERDIDO, $incumple, true)) {
                $deVisita = UltronFormalReplies::segun($turno['tono'], CommercialTurnPolicy::courtesyReply($policy));
                if ($deVisita !== null && $turno['tope'] !== null) {
                    $deVisita = UltronReplyFitter::curated($deVisita, $turno['tope']);
                }
                if ($deVisita !== null) {
                    $alternativa = $deVisita;
                    // Este turno no cotiza nada: lo que se anote en memoria
                    // tiene que decir lo mismo que lo que salió.
                    $plan = null;
                }
            }

            /*
             * Si lo que falló fue que pidió información y no recibió ni un
             * hecho, el respaldo se arma CON los hechos del CRM: cumple por
             * construcción, y si mañana cambia la ficha del gimnasio cambia
             * con ella sin tocar código.
             */
            if (in_array(CommercialTurnPolicy::VIOLACION_SIN_HECHO, $incumple, true)) {
                $conHechos = $this->respuestaConHechos($turno['tope'], $turno['tono']);
                if ($conHechos !== null) {
                    $alternativa = $conHechos;
                }
            }

            /*
             * La lista del panorama manda sobre los sustitutos de arriba (H4-10,
             * P-1): con el panorama pedido, la persona preguntó por LOS planes,
             * y el sustituto de un plan («El que más recomendamos es…») vuelve
             * a darle uno. La lista ya pone primero el que nombró y deja fuera
             * los que rechazó. Solo llega aquí sin herramientas en el turno
             * (G1.2): con una cortesía ejecutada no hay lista y el acta de abajo
             * no compite con ella.
             */
            if ($pideLaLista && $precios !== null
                && $this->contentGuard->inspect($precios['esqueleto'], MarketingMessage::SENDER_AI, false)['safe']) {
                $alternativa = $precios['texto'];
            }

            /*
             * LA VISITA YA ESTÁ REGISTRADA: LA PERSONA LEE EL DÍA Y LA HORA (F2 del
             * lead, hallazgo I-2 del revisor; m-3). Si en este turno se ejecutó
             * la cortesía y el borrador se descarta, ninguno de los respaldos de
             * arriba lo cuenta —el de la intención no sabe que la cita existe— y
             * la persona se quedaba sin la constancia de lo que acaba de pasar.
             * Sale el acta que Laravel escribe desde la fila (la misma de
             * `conLaFechaDeLaCita()`), con «profesional» de usted. Dos descartes
             * la traen: el de la longitud (solo existe con tope) y el del
             * registro (H4-9, decisión de `backend`: un borrador que tutea pero
             * acompaña a una cortesía ya registrada), con tope o sin él. Con
             * tope, el acta se ajusta con la regla de los curados. La de la
             * longitud también existe con el tope de la lista (compilador 6),
             * aunque el publicado sea el de la línea base.
             */
            if (((($turno['tope'] !== null || $topeDeLista !== null) && in_array(self::VIOLACION_LONGITUD, $incumple, true)) || in_array(self::VIOLACION_REGISTRO, $incumple, true))
                && ($cita = $this->citaDelTurno($executed)) !== null) {
                $acta = UltronFormalReplies::segun($turno['tono'], $this->courtesy->actaDeLaFila($cita));
                $acta = $acta === null || $turno['tope'] === null ? $acta : UltronReplyFitter::curated($acta, $turno['tope']);
                if ($acta !== null && $this->contentGuard->inspect($acta, MarketingMessage::SENDER_AI, false)['safe']) {
                    $alternativa = $acta;
                    // El acta no cotiza nada: la memoria dice lo que salió.
                    $plan = null;
                }
            }

            // El borrador con un marcador sin plan vendible no puede salir ni como último recurso de esta rama.
            if ($alternativa === null && in_array($lista['trace']['detail'] ?? null, [self::LISTA_NO_VENDIBLE, self::LISTA_NOMBRE_NO_SEGURO], true)) {
                $alternativa = $this->ultimoRecurso($conversation, (string) $sanitized['intent'], $turno['tope'], $turno['tono']);
            }

            if ($alternativa !== null) {
                $sustituidoPorLaPolitica = $alternativa !== $replyFinal;
                // m-3: la traza dice que el texto se SUSTITUYÓ, con la medida del borrador (la de lo que sale la pone el punto de control).
                if ($longitud !== null && $alternativa !== $replyFinal) {
                    // Con el tope de la lista que se le aplicó al borrador, si lo hubo (compilador 6).
                    $longitud = ['action' => 'replaced', 'from' => $longitud['from'], 'dropped' => 0] + array_intersect_key($longitud, ['list_cap' => true]);
                }
                $replyFinal = $alternativa;
                // Lo que colgaba del texto del modelo (los enlaces de la app ya pegados) no salió con él.
                $textoSustituido = true;
                /*
                 * F3 del lead (hallazgo I-1): el respaldo de precios no cotiza el
                 * plan del modelo, enseña varios. Con el plan puesto,
                 * `recordSentTurn()` veía una cifra en el texto y daba por
                 * entregado el precio de un plan que no salió (el Trimestre, con
                 * una lista de planes de un mes), y `price_source` lo nombraba.
                 * Sin plan, la memoria anota lo que salió de verdad
                 * ({@see conPreciosEntregados()}).
                 */
                if ($precios !== null && $alternativa === $precios['texto']) {
                    $plan = null;
                }
            }
        }

        // La respuesta con la lista que pasó su tope (compilador 6) se controla con ese tope (aquí y antes de enviar); un respaldo, con el publicado.
        // Y la lista fija entera que solo cabía en el tope de la lista (PT-17, puerta 2, L1), con ese tope: si no, se cambiaría por el último recurso.
        $topeDelTexto = $topeDeLista !== null && (in_array($longitud['action'] ?? null, ['fit', 'trimmed'], true)
            || (($precios['tope_de_lista'] ?? false) === true && $replyFinal === $precios['texto'])) ? $topeDeLista : null;

        /*
         * 13.ter) RETOMAR LO QUE SE ESTABA HACIENDO.
         *
         * Una pregunta incidental se contesta y NO borra el hilo: si había una
         * visita a medio concretar y el texto ya contestó lo suyo pero no la
         * retoma, se le añade la frase que la retoma, con el dato que falta.
         * Corrige sin amordazar: lo que contestó sale entero.
         */
        if (($policy['resume_goal_after_answer'] ?? false) === true && ! CommercialTurnPolicy::mentionsVisit($replyFinal)) {
            $cola = UltronFormalReplies::segun($turno['tono'], CommercialTurnPolicy::courtesyResumption($policy));
            // Con tope, la frase que retoma la visita solo se añade si cabe (D-4). Sin publicado (línea base), la respuesta con la lista mide contra el suyo.
            $topeDeLaCola = $turno['tope'] ?? $topeDelTexto;
            $conCola = $cola === null ? null
                : ($topeDeLaCola === null ? rtrim($replyFinal).' '.$cola : UltronReplyFitter::append($replyFinal, $cola, $topeDeLaCola, false)['text'] ?? null);
            if ($conCola !== null) {
                ChannelLog::info('ultron.commit.goal_resumed', ['conversation_id' => (int) $conversation->id]);
                $replyFinal = $conCola;
            } elseif ($cola !== null) {
                ChannelLog::info('ultron.commit.goal_resumption_skipped_cap', ['conversation_id' => (int) $conversation->id, 'cap' => $topeDeLaCola]);
            }
        }

        /*
         * 13.quater) QUIEN DUDA DE UN PRECIO RECIBE EL PRECIO DE HOY.
         *
         * Del catálogo, con el plan de la política —el que la persona nombró
         * o el que se venía cotizando—. Si el texto ya lo trae, no se repite;
         * si el modelo contestó dando rodeos, se añade la cifra verdadera.
         */
        if (($policy['price_verification'] ?? false) === true && $plan !== null
            && preg_match('/\$\s?\d|\d{2,3}[.,]\d{3}/u', $replyFinal) !== 1) {
            $frasePrecio = 'El precio actual del '.trim((string) $plan->name).' es '.$this->replies->formatCop((float) $plan->price).'.';
            if ($turno['tope'] === null) {
                $replyFinal = rtrim($replyFinal).' '.$frasePrecio;
            } else {
                /*
                 * Con tope, el precio verificado manda sobre el cuerpo: se le hace
                 * sitio quitando la pregunta final del cuerpo (la misma regla que
                 * el borrador, F1) y, si ni así, sale la frase del precio sola. Las
                 * frases que no salen las cuenta el ajustador: contarlas por
                 * diferencia fallaba con un cuerpo sin puntuación final (m-3).
                 */
                $conPrecio = UltronReplyFitter::append($replyFinal, $frasePrecio, $turno['tope'], true);
                if ($conPrecio === null) {
                    // m-8: ni la frase del precio sola cabe (un nombre de plan larguísimo). El cuerpo ya cabía: sale como estaba.
                    ChannelLog::warning('ultron.commit.verified_price_skipped_cap', [
                        'conversation_id' => (int) $conversation->id, 'cap' => $turno['tope'], 'plan_id' => (int) $plan->id,
                    ]);
                } else {
                    if ($conPrecio['dropped'] > 0 && $longitud !== null) {
                        $longitud['dropped'] += $conPrecio['dropped'];
                        $longitud['action'] = $longitud['action'] === 'fit' ? 'trimmed' : $longitud['action'];
                    }
                    $replyFinal = $conPrecio['text'];
                }
            }
        }

        /*
         * LA MEMORIA DICE LO QUE SALIÓ, también tras un descarte (G4 del lead,
         * I-4 del revisor, R5). Con la versión del Studio, si la rama de la
         * política sustituyó el borrador y lo que sale no nombra el plan que
         * cotizaba el modelo, ese plan no salió: ni `plans_discussed` ni
         * `price_source` lo citan. Se mira el texto FINAL, después de 13.quater,
         * que puede haber añadido el precio verificado de ese mismo plan (y
         * entonces sí salió). Medido: «Quiero bajar de peso» con un borrador que
         * tuteaba y recomendaba el Mensual salió con el texto del objetivo y la
         * memoria anotaba el Mensual como tratado, a $80.000. Solo para la
         * memoria y la traza: el enlace de pago aparte (14.bis, apagado) sigue
         * con el plan del turno, como estaba (S-5, fuera de esta tanda).
         * Legacy no entra: sin `studio`, idéntico.
         */
        /*
         * Lo mismo cuando sale la lista que redactó el modelo («regenerar antes
         * de sustituir», P-3, cambio 6): enseña varios planes y no cotiza el
         * del modelo; si no lo nombra, ese plan no salió, y `recordSentTurn()`
         * vería las cifras de la lista y le daría por entregado su precio (F3).
         * Los precios que sí salieron los anota `conPreciosEntregados()`.
         */
        $planQueSalio = $plan;
        if ($turno['studio'] && ($sustituidoPorLaPolitica || $preciosDeLaLista !== null) && $plan !== null
            && ! in_array((int) $plan->id, CommercialTurnPolicy::plansNamedIn($replyFinal, $catalogo), true)) {
            $planQueSalio = null;
        }

        // 14) Envío por el camino de siempre.
        // La conversación va explícita: la respuesta pertenece al hilo del
        // turno, no al primero que encuentre el despachador.
        $antesDelControl = $replyFinal;
        $replyFinal = $this->antesDeEnviar($conversation, $action, $replyFinal, (string) $sanitized['intent'], $turno, $longitud, $topeDelTexto);
        $send = $this->dispatcher->dispatchWhatsapp(
            $lead->fresh(),
            $conversation->channel,
            $replyFinal,
            ['kind' => 'reply', 'origin' => 'ultron', 'ai_action_id' => $action->id],
            MarketingMessage::SENDER_AI,
            conversation: $conversation,
            deferDelivery: ($payload['_defer_delivery'] ?? false) === true,
        );
        $journalPlan = $planQueSalio;
        if ($turno['studio'] && $replyFinal !== $antesDelControl && $journalPlan !== null
            && ! in_array((int) $journalPlan->id, CommercialTurnPolicy::plansNamedIn($replyFinal, $catalogo), true)) {
            $journalPlan = null;
        }
        $this->stageCommercialDelivery($action, $payload, [
            'body' => $replyFinal, 'intent' => (string) $sanitized['intent'], 'tone' => $turno['tono'],
            'resolution' => $resolution, 'last_resort' => ($decision['recovered_reply'] ?? false) === true,
            'plan_id' => $journalPlan?->id, 'before_memory' => $memoriaAlEntrar->toArray(),
            'app_links_delivered' => $enlaces !== null && ($enlaces['status'] ?? null) === 'executed' && self::llevaLosEnlaces($replyFinal),
        ], $precios);

        $outcome = $send['sent'] ? 'sent' : ($send['dry_run'] ? 'dry_run' : 'failed');
        $this->finalise($action, $outcome, $send);

        /*
         * Si el punto de control cambió el texto (la red de los marcadores, C1, o
         * el desbordamiento; los dos, solo con versión del Studio), lo que salió
         * es su último recurso: el plan del modelo no salió si no lo nombra, y
         * ni la memoria ni `price_source` lo dan por entregado (la regla de G4,
         * la de la sustitución por la política). Legacy no entra: ahí el punto
         * de control nunca cambia el texto.
         */
        if ($turno['studio'] && $replyFinal !== $antesDelControl && $planQueSalio !== null
            && ! in_array((int) $planQueSalio->id, CommercialTurnPolicy::plansNamedIn($replyFinal, $catalogo), true)) {
            $planQueSalio = null;
        }

        // 14.bis) El link de pago, si el modelo lo pidió y Laravel lo permite: se
        // genera con el precio del catálogo y sale como mensaje propio DESPUÉS de
        // la respuesta, para que la persona lea primero el texto y luego el link.
        $pago = $this->execPaymentLink($conversation, $message, $decision, $plan, $outcome, $turno['tono']);
        if ($pago !== null) {
            $executed[] = $pago;
            $this->annotatePayment($action, $pago);
        }

        // 14.ter) Los enlaces viajaron DENTRO de la respuesta; aquí sólo queda
        // anotar qué pasó y espaciar el próximo envío. La marca se escribe sólo
        // si el mensaje llegó a existir: si el despachador lo bloqueó, no hay
        // enlaces que espaciar y marcarlo los callaría una hora por nada.
        if ($enlaces !== null) {
            if ($enlaces['status'] === 'executed') {
                if ($textoSustituido || ! self::llevaLosEnlaces($replyFinal)) {
                    // Una guarda cambió o recortó el texto después de pegar los enlaces: no salieron, y
                    // anotarlos haría que durante una hora se le dijera «te los dejé aquí mismo» sin que estén.
                    $enlaces = ['tool' => $enlaces['tool'], 'status' => 'skipped', 'reason' => 'reply_replaced'];
                } elseif ($outcome === 'failed') {
                    $enlaces = ['tool' => $enlaces['tool'], 'status' => 'skipped', 'reason' => 'reply_not_sent'];
                } else {
                    $this->memoryService->recordAppLinksSent($conversation->fresh());
                    $enlaces['sent'] = $send['sent'];
                    $enlaces['dry_run'] = $send['dry_run'];
                    $enlaces['message_id'] = $send['message_id'] ?? null;
                }
            }

            $executed[] = $enlaces;
            $this->annotateExecuted($action, $enlaces);
        }

        // 15) La memoria registra lo que SALIÓ, con el plan y el precio reales.
        if ($outcome !== 'failed') {
            $memoriaFinal = $this->memoryService->recordSentTurn(
                $conversation->fresh(), $message, $replyFinal, $planQueSalio,
                (string) $sanitized['intent'], $resolution, $send['message_id'] ?? null,
                ($decision['recovered_reply'] ?? false) === true,
                // Con «profesional», la memoria reconoce también las ofertas de usted (H4-9).
                $turno['tono'],
            );
            $memoriaFinal = $this->conPreciosEntregados($conversation, $memoriaFinal, $precios, $replyFinal, $send['message_id'] ?? null);
            // Y los de la lista del modelo, con la misma función: cada «Nombre ($precio COP)» que esté de verdad en lo que salió.
            $memoriaFinal = $this->conPreciosEntregados($conversation, $memoriaFinal, $preciosDeLaLista, $replyFinal, $send['message_id'] ?? null);
            // 15.bis) Y la ficha del lead aprende lo que vale para la próxima conversación.
            $this->leadProfile->absorb($conversation->fresh(), $message, (string) $sanitized['intent'], $memoriaAlEntrar, $memoriaFinal);
        }

        ChannelLog::info('ultron.commit.done', [
            'ai_action_id' => $action->id,
            'conversation_id' => $conversation->id,
            'outcome' => $outcome,
            'phase_from' => $currentPhase,
            'phase_to' => $nextState,
        ]);

        return [
            'ok' => true,
            'ai_action_id' => (int) $action->id,
            'outcome' => $outcome,
            'message_id' => $send['message_id'],
            'provider_message_id' => $send['provider_message_id'],
            'commercial_phase' => ['from' => $currentPhase, 'to' => $nextState],
            'reply_final' => $replyFinal,
            'price_source' => $planQueSalio === null ? null : [
                'plan_id' => (int) $planQueSalio->id,
                'price' => (float) $planQueSalio->price,
                'resolved_at_commit' => true,
            ],
            'applied' => [
                'tools_executed' => $this->executedTools($executed),
                'tools_rejected' => array_values(array_diff(
                    (array) ($proposal['tools_requested'] ?? []),
                    (array) $decision['tools_requested'],
                )),
            ],
        ];
    }

    // ── Rendiciones: cuando el borrador del modelo no puede salir ─────────────

    /**
     * El borrador que el critic rechazó NO se envía. Ni se valida, ni se
     * enriquece: se guarda como evidencia y muere ahí. Lo que sale en su lugar
     * lo decide {@see safeFallback()}.
     *
     * @param  array<string,mixed>  $firmado  la carga del token (`x`): el `sp` y la lista `po` de este turno
     * @return array<string,mixed>
     */
    private function handleCriticFailure(
        MarketingConversation $conversation,
        MarketingMessage $message,
        array $payload,
        string $currentPhase,
        ?array $studio,
        ?array $studioPrompts,
        array $turno = self::TURNO_LEGACY,
        array $firmado = [],
    ): array {
        $comprobacion = $turno['studio'] ? $this->causaDeterminista($conversation, $message, $payload, $firmado) : null;

        return $this->safeFallback($conversation, $message, $payload, $currentPhase, $studio, $studioPrompts, [
            'flag' => 'critic_failed',
            'origin' => 'ultron_curated_fallback',
            'log' => 'ultron.commit.critic_failed',
            'metadata' => [
                // Un fail solo llega aquí tras el segundo Critic (o el tercero, con S2, que
                // siempre dice el intento): si no dice el intento (ausente o null, que es
                // como n8n manda lo que no aplica), fue el 2.
                'critic' => CriticContract::forMetadata(array_replace(['attempt' => 2], array_filter((array) ($payload['critic'] ?? []), fn ($v) => $v !== null))),
            ] + ($comprobacion === null ? [] : ['discarded_draft_check' => $comprobacion]),
        ], $turno, $firmado);
    }

    /**
     * LA CAUSA DETERMINISTA DEL BORRADOR QUE EL REVISOR RECHAZÓ (corrección
     * (1b) del turno 2 de la tercera prueba real, 22-11-2026;
     * `informe-debugger-a4-turno2.md` §7).
     *
     * En la prueba, el revisor rechazó el tercer borrador y el informe de
     * origen lo contó como «el revisor rechazó todos los intentos», cuando el
     * servidor tampoco lo habría dejado salir (`plans_overview/mixed` y 251
     * caracteres expandido): con el visto bueno del revisor habría salido la
     * MISMA lista fija. Esto anota en la fila, en
     * `metadata.discarded_draft_check`, lo que la comprobación `ai/check` le
     * encuentra a ESE borrador, con la MISMA clase y el `sp` y la lista
     * firmados ({@see UltronDraftCheck::inspect()}): `pass`, los códigos
     * (`código` o `código/detalle`, en el orden de la comprobación) y la
     * medida del texto expandido. Sin textos.
     *
     * ES TRAZA: no cambia lo que sale ni el camino; solo con versión del Studio
     * (sin ella la comprobación no mira nada) y con un borrador. No hay
     * transacción abierta aquí (el commit va con el cerrojo de la caché), así
     * que una lectura que falle no deja nada a medias: la fila sale sin la
     * clave, como una de antes, y queda el aviso.
     *
     * @param  array<string,mixed>  $firmado  la carga del token (`x`)
     * @return array{pass:bool,codes:list<string>,length:int}|null
     */
    private function causaDeterminista(MarketingConversation $conversation, MarketingMessage $message, array $payload, array $firmado): ?array
    {
        $proposal = (array) ($payload['proposal'] ?? []);
        $borrador = (string) ($proposal['reply_draft'] ?? '');
        if (trim($borrador) === '') {
            return null;
        }

        try {
            $r = $this->draftCheck->inspect((int) $conversation->id, (int) $message->id, (array) ($firmado['sp'] ?? []), $firmado['po'] ?? null, [
                'reply_draft' => $borrador,
                'intent' => (string) ($proposal['intent'] ?? ''),
                'recommended_plan_id' => $proposal['recommended_plan_id'] ?? null,
                'tools_requested' => array_values((array) ($proposal['tools_requested'] ?? [])),
            ], $firmado['cc'] ?? null);
        } catch (Throwable $e) {
            try {
                ChannelLog::warning('ultron.commit.discarded_draft_check_failed', [
                    'conversation_id' => (int) $conversation->id, 'error_class' => class_basename($e),
                ]);
            } catch (Throwable) {
                // Tragado a propósito: es traza; un log que no se escribe no puede dejar el turno sin respuesta.
            }

            return null;
        }
        $codigos = array_map(fn (array $d): string => $d['detail'] === null ? $d['code'] : $d['code'].'/'.$d['detail'], $r['defects']);

        return ['pass' => $codigos === [], 'codes' => $codigos, 'length' => $r['length']];
    }

    /**
     * EL AVISO DEL REVISOR (PT-17, puerta 1, L4; decisión P-1 del propietario
     * del 24-11-2026). ¿El rechazo del revisor de ESTE borrador es solo un
     * aviso? Sí, y solo si se cumple todo:
     *  - versión del Studio (`$turno['studio']`): Legacy no cambia;
     *  - el rechazo es BLANDO ({@see CriticContract::isSoftFail()}): un fallo
     *    duro, del vocabulario o no, va al respaldo como siempre;
     *  - el turno es de lista y el borrador es su lista limpia: la MISMA
     *    comprobación que `ai/check` ({@see UltronDraftCheck::inspect()}, con
     *    el `sp` y la lista firmados) no le encuentra ningún defecto y la lista
     *    vale ({@see UltronDraftDefects::isListFinal()}).
     * Lo que venga después lo decide el camino normal con todas sus guardas:
     * un aviso no es un salvoconducto. Lo mismo predice el laboratorio
     * (`StudioLabEngineCheck::predict()`, que el motor no importa).
     *
     * Sin la lista firmada no se consulta nada. Si la comprobación falla al
     * leer, NO hay aviso (falla cerrado: el respaldo de siempre) y queda el
     * log, sin textos.
     *
     * @param  array<string,mixed>  $critic  el veredicto tal como llegó
     * @param  array{studio:bool,tope:?int,tono:?string}  $turno
     * @param  array<string,mixed>  $firmado  la carga del token (`x`): el `sp` y la lista `po`
     */
    private function avisoDelRevisor(MarketingConversation $conversation, MarketingMessage $message, array $payload, array $critic, array $turno, array $firmado): bool
    {
        $proposal = (array) ($payload['proposal'] ?? []);
        $borrador = (string) ($proposal['reply_draft'] ?? '');
        if (! ($turno['studio'] ?? false) || ! CriticContract::isSoftFail($critic) || trim($borrador) === ''
            || UltronPlansOverview::signedList($firmado['po'] ?? null) === null) {
            return false;
        }

        try {
            $r = $this->draftCheck->inspect((int) $conversation->id, (int) $message->id, (array) ($firmado['sp'] ?? []), $firmado['po'] ?? null, [
                'reply_draft' => $borrador,
                'intent' => (string) ($proposal['intent'] ?? ''),
                'recommended_plan_id' => $proposal['recommended_plan_id'] ?? null,
                'tools_requested' => array_values((array) ($proposal['tools_requested'] ?? [])),
            ], $firmado['cc'] ?? null);
        } catch (Throwable $e) {
            try {
                ChannelLog::warning('ultron.commit.critic_advisory_check_failed', [
                    'conversation_id' => (int) $conversation->id, 'error_class' => class_basename($e),
                ]);
            } catch (Throwable) {
                // Tragado a propósito: es traza; sin aviso sale el respaldo de siempre.
            }

            return false;
        }
        if (! $r['list_final']) {
            return false;
        }
        ChannelLog::info('ultron.commit.critic_advisory', [
            'conversation_id' => (int) $conversation->id, 'issues' => CriticContract::issues($critic['issues'] ?? null),
        ]);

        return true;
    }

    /**
     * EL RECHAZO SOLO DE ESTILO (IM-OC-1, canaria #991, turnos #9270 y
     * #9272 del 01-12-2026). El revisor tumbó tres veces un borrador correcto
     * («¿Qué incluye el Plan Mensual?» repetida; «¿Cómo hago para empezar?»)
     * solo por `repetition`, `novelty`, `progressive_disclosure`,
     * `naturalness` o `question_discipline`, la comprobación del servidor lo
     * daba por bueno (`discarded_draft_check.pass`) y salió la ficha del
     * gimnasio, que no contestaba a nada. Devuelve los motivos si se cumple
     * todo; si no, null y el respaldo de siempre:
     *  - versión del Studio (`$turno['studio']`): Legacy no cambia;
     *  - un rechazo SOLO de estilo ({@see CriticContract::styleOnlyIssues()}):
     *    sin fallo duro y sin ningún motivo fuera de la lista cerrada;
     *  - NO es un turno de la LISTA de planes: ni lleva la lista firmada
     *    (`po`), ni es una pregunta de precios, ni pide el panorama. Ahí, con
     *    el revisor en contra, sale la lista fija del servidor (PT-17, D-6,
     *    H4-10; el aviso de la lista limpia es {@see avisoDelRevisor()}) y
     *    esto no lo toca: solo levanta turnos de respuesta;
     *  - con `repetition` o `novelty` entre los motivos, solo si la persona
     *    REPITE una pregunta suya anterior ({@see repitePreguntaAnterior()}):
     *    si el modelo se repite solo, el respaldo como hoy;
     *  - la MISMA comprobación que deja la traza del descartado
     *    ({@see causaDeterminista()}) pasa sin ningún código. Si no se puede
     *    leer (null), falla cerrado.
     * El borrador sigue por el camino NORMAL, el de un borrador aprobado, con
     * todas sus guardas: lo que ese camino rechace va, como siempre, a la
     * rendición (422) o a su sustituto. No es un salvoconducto.
     *
     * @param  array<string,mixed>  $critic  el veredicto tal como llegó
     * @param  array{studio:bool,tope:?int,tono:?string}  $turno
     * @param  array<string,mixed>  $firmado  la carga del token (`x`)
     * @return list<string>|null
     */
    private function rechazoSoloDeEstilo(MarketingConversation $conversation, MarketingMessage $message, array $payload, array $critic, array $turno, array $firmado): ?array
    {
        $motivos = CriticContract::styleOnlyIssues($critic);
        if (! ($turno['studio'] ?? false) || $motivos === null) {
            return null;
        }
        // El turno de la lista, con la intención normalizada como en safeFallback(), que es quien daría la lista fija.
        $intent = (string) (((array) ($payload['proposal'] ?? []))['intent'] ?? SalesIntents::UNKNOWN);
        if (! in_array($intent, SalesAgentDecisionSchema::INTENTS, true)) {
            $intent = SalesIntents::UNKNOWN;
        }
        if (UltronPlansOverview::signedList($firmado['po'] ?? null) !== null || $intent === SalesIntents::PRICING_QUESTION
            || $this->pideElPanoramaEnElRespaldo($conversation, (string) $message->body, $intent)) {
            return null;
        }
        // Repetir solo se levanta cuando la persona lo vuelve a pedir: con `repetition` o `novelty`, el entrante tiene que repetir una pregunta suya anterior.
        if (array_intersect($motivos, self::MOTIVOS_DE_REPETICION) !== [] && ! $this->repitePreguntaAnterior($conversation, $message, $intent)) {
            return null;
        }
        $comprobacion = $this->causaDeterminista($conversation, $message, $payload, $firmado);
        if (($comprobacion['pass'] ?? false) !== true || ($comprobacion['codes'] ?? null) !== []) {
            return null;
        }
        ChannelLog::info('ultron.commit.critic_style_override', [
            'conversation_id' => (int) $conversation->id, 'issues' => $motivos,
        ]);

        return $motivos;
    }

    /** Los motivos de estilo que solo se levantan si la persona repite su pregunta ({@see repitePreguntaAnterior()}). */
    private const MOTIVOS_DE_REPETICION = ['repetition', 'novelty'];

    /** Cuántos entrantes anteriores de la persona se miran: la conversación reciente, con una cota. */
    private const PREGUNTAS_ANTERIORES = 50;

    /**
     * ¿El entrante REPITE una pregunta anterior de la persona en esta
     * conversación? (IM-OC-1: «permitir repetir información correcta cuando
     * el cliente vuelve a solicitarla explícitamente».) Con el MISMO criterio
     * que la novedad del motor ({@see NoveltyGuard::nearDuplicateOf()},
     * umbral {@see NoveltyGuard::NEAR_DUPLICATE}): bigramas del texto en
     * minúsculas, sin tildes ni signos, así que el texto normalizado igual da
     * 1,0. Falla cerrado: el entrante tiene que ser una PREGUNTA (lleva
     * «?» o empieza, tras un saludo si acaso, por un interrogativo: qué, cómo,
     * cuánto, cuál, cuándo, dónde, por qué, quién), de dos palabras o más, y
     * no un saludo, un agradecimiento ni una despedida (ni el saludo puro de
     * {@see SalesIntents::isPureGreeting()} ni esas intenciones): «Buenas
     * tardes» o «muchas gracias» repetidos no piden que se repita nada.
     */
    private function repitePreguntaAnterior(MarketingConversation $conversation, MarketingMessage $message, string $intent): bool
    {
        $actual = (string) $message->body;
        $t = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^a-z0-9\s]+/u', ' ', SalesAgentDecisionSchema::normalize($actual))));
        $esPregunta = str_contains($actual, '?')
            || preg_match('/^((hola|buenas|buenos dias|buen dia|buenas tardes|buenas noches) )?(y )?(que|como|cuanto|cuanta|cuantos|cuantas|cual|cuales|cuando|donde|por que|quien|quienes)\b/u', $t) === 1;
        if (! $esPregunta || count(explode(' ', $t)) < 2 || SalesIntents::isPureGreeting($actual)
            || in_array($intent, [SalesIntents::GREETING, SalesIntents::THANKS, SalesIntents::GOODBYE], true)) {
            return false;
        }
        $anteriores = $conversation->messages()
            ->where('direction', MarketingMessage::DIRECTION_INBOUND)
            ->where('sender_type', MarketingMessage::SENDER_LEAD)
            ->where('id', '<', (int) $message->id)
            ->latest('id')->limit(self::PREGUNTAS_ANTERIORES)->pluck('body')
            ->filter(fn ($b) => is_string($b) && trim($b) !== '')
            ->values()->all();

        return $this->novelty->nearDuplicateOf($actual, $anteriores) !== null;
    }

    /**
     * RENDICIÓN. El propio CRM rechazó el turno anterior y n8n vuelve a llamar
     * pidiendo lo único que aquí no se puede rechazar: el texto de Laravel.
     *
     * Existe por un fallo medido en el canario físico. Un borrador cayó en un
     * guard, `/ai/commit` devolvió 422 ANTES de escribir una sola fila, el nodo
     * HTTP de n8n no considera eso un error y la ejecución terminó en verde.
     * Resultado: la persona preguntó, nadie contestó, y en las tablas no había
     * ni rastro de que hubiera habido un turno. Un rechazo del CRM es una razón
     * para cambiar de texto; nunca una razón para dejar a alguien sin respuesta.
     *
     * Lo que NO hace, y es la mitad del diseño:
     *  - No envía el borrador rechazado. Ni lo revalida: se guarda de evidencia.
     *  - No se fía de que n8n diga la verdad sobre el motivo. `recovery.reason`
     *    es una ETIQUETA para la auditoría; no abre ninguna puerta ni se lee
     *    para decidir nada. Todo lo de arriba —interruptor, canario,
     *    elegibilidad, relevo, token— ya se comprobó y sigue mandando.
     *  - No inventa un veredicto del Critic que nadie emitió: la alternativa
     *    era que n8n mandara `critic.verdict='fail'` fabricado, y eso ensucia
     *    la única métrica que mide si el Critic sirve.
     *
     * @param  array{reason:string,attempt:int}  $rendicion
     * @param  array<string,mixed>  $firmado  la carga del token (`x`): el `sp` y la lista `po` de este turno
     * @return array<string,mixed>
     */
    private function handleRecovery(
        MarketingConversation $conversation,
        MarketingMessage $message,
        array $payload,
        string $currentPhase,
        array $rendicion,
        ?array $studio,
        ?array $studioPrompts,
        array $turno = self::TURNO_LEGACY,
        array $firmado = [],
    ): array {
        ChannelLog::warning('ultron.commit.recovery', [
            'conversation_id' => (int) $conversation->id,
            'message_id' => (int) $message->id,
            'reason' => $rendicion['reason'],
            'attempt' => $rendicion['attempt'],
        ]);

        return $this->safeFallback($conversation, $message, $payload, $currentPhase, $studio, $studioPrompts, [
            'flag' => 'commit_rejected',
            'origin' => 'ultron_recovery_fallback',
            'log' => 'ultron.commit.recovered',
            'metadata' => ['recovery' => $rendicion],
        ], $turno, $firmado);
    }

    /**
     * La salida segura, compartida por las dos rendiciones.
     *
     * Lo que sale en lugar del borrador lo decide una regla, no un modelo: si
     * existe un texto curado para la intención validada, se usa; si no existe,
     * no se responde y se marca para el equipo. La existencia del texto curado
     * ES el discriminante, y ya estaba escrita.
     *
     * @param  array<string,mixed>|null  $studio  el sello de la publicación ({@see UltronPublishedConfig})
     * @param  array<string,mixed>|null  $studioPrompts  el sello de los prompts ({@see UltronPromptStamp})
     * @param  array{flag:string,origin:string,log:string,metadata:array<string,mixed>}  $causa
     * @param  array{studio:bool,tope:?int,tono:?string}  $turno  la versión, el tope y el tono de este turno ({@see turnoDelStudio()})
     * @param  array<string,mixed>  $firmado  la carga del token (`x`): el `sp` y la lista `po`, para la lista fija entera ({@see topeDeLaListaEntera()})
     * @return array<string,mixed>
     */
    private function safeFallback(
        MarketingConversation $conversation,
        MarketingMessage $message,
        array $payload,
        string $currentPhase,
        ?array $studio,
        ?array $studioPrompts,
        array $causa,
        array $turno = self::TURNO_LEGACY,
        array $firmado = [],
    ): array {
        $proposal = (array) ($payload['proposal'] ?? []);
        $lead = $conversation->lead;

        $intent = (string) ($proposal['intent'] ?? SalesIntents::UNKNOWN);
        if (! in_array($intent, SalesAgentDecisionSchema::INTENTS, true)) {
            $intent = SalesIntents::UNKNOWN;
        }

        /*
         * EL RESPALDO ES SEMÁNTICO, NO GENÉRICO.
         *
         * Con el critic caído, un «hola» recibía el texto curado de saludo y,
         * si ya se había usado en 24 h, el último recurso genérico («dime qué
         * necesitas —planes, horarios…»). Quien saluda recibe una bienvenida;
         * quien pide información, la ficha real. Lo demás sigue por el texto
         * curado de su intención.
         */
        /*
         * D-6 (apartado 4 del cierre V2): con la versión aplicada, a quien
         * pregunta por planes y precios se le dan planes y precios. Medido en
         * la prueba real: el revisor tumbó los dos borradores y el texto curado
         * de esta intención pregunta el objetivo sin dar ninguna cifra.
         */
        // H4-10 (P-1): y a quien pide el panorama de planes, la lista, pregunte o no el precio. Con la
        // MISMA política del camino normal (G1: la intención, la petición y el tema único) y, como allí,
        // nunca en un turno con herramientas (G1.2): aquí solo corre el no contactar, y con él no hay lista.
        $conOptOut = $intent === SalesIntents::DO_NOT_CONTACT_REQUEST
            || in_array(SalesIntents::TOOL_MARK_DNC, (array) ($proposal['tools_requested'] ?? []), true);
        // Con la lista del servidor en un turno de lista, la fija va ENTERA y con el tope de la lista (PT-17, puerta 2, L1, comprobación 3).
        $topeDeLaLista = $this->topeDeLaListaEntera($turno, $firmado, $intent, (array) ($proposal['tools_requested'] ?? []), (int) $conversation->id);
        $precios = $turno['studio'] && ($intent === SalesIntents::PRICING_QUESTION
                || (! $conOptOut && $this->pideElPanoramaEnElRespaldo($conversation, (string) $message->body, $intent)))
            ? $this->respaldoDePrecios($this->politicaDePrecios($conversation, (string) $message->body), $turno['tope'], $topeDeLaLista)
            : null;
        // IM-OC-1 (a): con la versión del Studio, a quien pregunta por UN plan vendible concreto, el dato de ese plan del catálogo; no la ficha.
        // Quien pregunta cómo empezar recibe el proceso (b), aunque la memoria tenga un plan en foco: no preguntó por él.
        if ($precios === null && $turno['studio'] && $intent === SalesIntents::GENERAL_INFO && ! $this->preguntaComoEmpezar($conversation, (string) $message->body)) {
            $precios = $this->respaldoDeUnPlan($conversation, (string) $message->body, $turno['tope'], $turno['tono']);
        }

        $semantico = $intent === SalesIntents::DO_NOT_CONTACT_REQUEST
            ? null
            : $this->respaldoSemantico($conversation, (string) $message->body, $intent, $precios, $turno['tope'], $turno['tono'], $turno['studio']);
        $curado = match (true) {
            $intent === SalesIntents::DO_NOT_CONTACT_REQUEST => null,
            $semantico !== null => $semantico,
            default => self::textoDeLaIntencion($turno['tono'], $intent, $this->replies->replyFor($intent, ['lead' => $lead, 'channel' => $conversation->channel])),
        };
        $esDePrecios = $precios !== null && $curado === $precios['texto'];

        /*
         * EL TOPE, SOBRE EL TEXTO QUE YA EXISTE (D-5). Entero si cabe; si no,
         * ajustado (el horario, con su orden; el resto, con la regla general);
         * si ni así, el último recurso que quepa, más abajo. Antes del guard y
         * de la antirrepetición: los dos miran el texto que va a salir.
         */
        $longitud = null;
        // La lista fija entera que solo cabía en el tope de la lista: lo lleva la traza y se controla con él antes de enviar.
        $listaFijaEntera = $esDePrecios && ($precios['tope_de_lista'] ?? false) === true;
        if ($turno['tope'] !== null && $curado !== null && trim($curado) !== '') {
            if ($esDePrecios) {
                $longitud = ['action' => $precios['soltadas'] > 0 ? 'fitted' : 'fit', 'from' => $precios['desde'], 'dropped' => $precios['soltadas']]
                    + ($listaFijaEntera ? ['list_cap' => $topeDeLaLista] : []);
            } else {
                $desde = UltronReplyFitter::measure($curado);
                $ajustado = $intent === SalesIntents::SCHEDULE_QUESTION && $semantico === null
                    ? UltronReplyFitter::schedule($curado, $turno['tope'], (string) $message->body)
                    : UltronReplyFitter::curated($curado, $turno['tope']);
                $longitud = $ajustado === null
                    ? ['action' => 'last_resort', 'from' => $desde, 'dropped' => 0]
                    : ['action' => $ajustado === $curado ? 'fit' : 'fitted', 'from' => $desde, 'dropped' => count(UltronReplyFitter::sentences($curado)) - count(UltronReplyFitter::sentences($ajustado))];
                $curado = $ajustado;
            }
        }

        /*
         * El texto curado es de Laravel y se confía en él, pero confiar no es
         * no mirar: es la única salida de máquina que no pasaba por el guard,
         * y por ahí salieron dos ofertas de traspaso. Si un texto futuro
         * vuelve a ofrecerlo, no sale: se marca revisión y se calla.
         *
         * El de precios se inspecciona por su ESQUELETO: los nombres y las
         * cifras del catálogo van como marcadores, igual que en el borrador
         * del modelo, y se ponen después (D-6).
         */
        if ($curado !== null) {
            $inspeccion = $this->contentGuard->inspect($esDePrecios ? $precios['esqueleto'] : $curado, MarketingMessage::SENDER_AI, false);
            if (! $inspeccion['safe']) {
                ChannelLog::warning('ultron.commit.curated_reply_blocked', [
                    'conversation_id' => $conversation->id, 'intent' => $intent, 'code' => $inspeccion['code'],
                ]);
                $curado = null;
            }
        }

        // Y el texto curado tampoco se repite palabra por palabra: dos fallos del
        // critic con la misma intención no pueden mandar dos veces la misma frase.
        // (La bienvenida elige ella misma la variante no repetida, y si todas
        // se dijeron, repite antes que caer en un menú.)
        if ($curado !== null && $semantico === null && $this->novelty->nearDuplicateOf($curado, $this->previousMachineReplies($conversation)) !== null) {
            ChannelLog::warning('ultron.commit.curated_reply_repeated', ['conversation_id' => $conversation->id, 'intent' => $intent]);
            $curado = null;
        }

        /*
         * Y AQUÍ NO SE ACABA LA BÚSQUEDA. SIN TEXTO, SE BUSCA OTRO.
         *
         * Esto faltaba, y costó tres mensajes seguidos sin respuesta en una
         * prueba real. La cadena era: el critic tumba el borrador → sale el
         * texto curado de esa intención → al turno siguiente el critic vuelve
         * a tumbar → el MISMO texto curado ya está dicho → la guarda
         * antirrepetición lo anula → silencio. Un último recurso que sólo
         * puede dispararse una vez por conversación no es un último recurso.
         *
         * La regla es: un entrante atendible termina en un saliente visible.
         * Las excepciones son gobernadas y se cuentan con los dedos —aquí,
         * quien pidió que no le escriban—, y no incluyen «al agente se le
         * atragantó la redacción». Repetirse es un defecto de estilo;
         * callarse deja a una persona esperando delante del teléfono.
         */
        $mudoPorDiseno = $intent === SalesIntents::DO_NOT_CONTACT_REQUEST
            // La herramienta cuenta tanto como el intent: unas líneas más
            // abajo el opt-out se ejecuta por las dos vías, y mirar sólo una
            // aquí elegía un texto de respaldo para alguien que acaba de pedir
            // que no le escriban. No llegaba a salir —el despachador lo frena—
            // pero el turno moría marcado como fallido en vez de como correcto.
            || in_array(SalesIntents::TOOL_MARK_DNC, (array) ($proposal['tools_requested'] ?? []), true);

        if (! $mudoPorDiseno && ($curado === null || trim($curado) === '')) {
            $curado = $this->ultimoRecurso($conversation, $intent, $turno['tope'], $turno['tono']);
            if ($turno['tope'] !== null && $curado !== null && ($longitud['action'] ?? null) !== 'last_resort') {
                $longitud = ['action' => 'last_resort', 'from' => $longitud['from'] ?? UltronReplyFitter::measure($curado), 'dropped' => 0];
            }
        }

        $modo = $curado !== null && trim($curado) !== '' ? 'SAFE_CURATED_REPLY' : 'NO_REPLY_AND_HANDOFF';

        /*
         * Qué hace falta una persona AQUÍ, y qué no.
         *
         * Antes, cualquier rendición marcaba la conversación, y eso llenaba la
         * bandeja de turnos bien resueltos. Ahora la bandera sigue a dos cosas,
         * y las dos hacen falta:
         *
         *   LA RAMA. `NO_REPLY_AND_HANDOFF` significa que no salió nada:
         *   alguien preguntó y se quedó sin contestar. Eso lo coge una persona
         *   siempre. Con `SAFE_CURATED_REPLY` salió un texto de Laravel, así
         *   que por sí sola la rendición no pide a nadie: el borrador que el
         *   critic tumbó NUNCA se envió, no hay nada que reparar.
         *
         *   LA CAUSA. Y aquí está lo que casi se me escapa, porque el
         *   razonamiento de arriba es cierto para un turno normal y FALSO para
         *   una intención sensible: el texto curado de esas cinco dice, con
         *   esas palabras, «lo dejo marcado para revisión del equipo». Si la
         *   bandera no se levanta, Laravel acaba de prometer en primera persona
         *   algo que no va a pasar, y quien escribió una queja se queda
         *   esperando a alguien que nunca fue avisado. Es el mismo fallo que
         *   este sistema lleva meses persiguiendo —dejar a una persona
         *   esperando—, sólo que escrito por nosotros.
         *
         * La regla, entonces, es literal: SI EL TEXTO QUE SALE PROMETE LA
         * MARCA, LA MARCA SE PONE. Y quien elige el texto es el mismo `$intent`
         * que se consulta aquí, así que las dos decisiones no pueden separarse.
         *
         * Que no se levante en el resto de los casos no pierde el fallo: quedan
         * el warning en el log, la fila con sus `risk_flags`, el borrador
         * descartado como evidencia y `fallback_mode`, que es lo que lee el
         * informe del canario.
         */
        $motivoSensible = StaffReviewAuthority::motivoDeIntencion($intent);
        $necesitaPersona = $modo === 'NO_REPLY_AND_HANDOFF' || $motivoSensible !== null;

        /*
         * El motivo dice por qué hace falta alguien, y eso depende de la rama:
         * si nadie contestó, el hecho urgente es ése; si salió el texto curado
         * de una queja, el hecho es la queja.
         */
        $reason = $modo === 'NO_REPLY_AND_HANDOFF'
            ? $causa['flag'].'_no_safe_reply'
            : ($motivoSensible ?? $causa['flag']);

        /*
         * EL OPT-OUT NO SE PIERDE POR RENDIRSE.
         *
         * El paso 13 de {@see execute()} corre las herramientas ANTES de mirar
         * si hay algo que enviar, y su comentario dice exactamente por qué:
         * «para que el opt-out no se pierda». Este camino era el único donde
         * ese razonamiento no se aplicaba, porque la rendición no ejecutaba
         * NINGUNA herramienta. Resultado medido: quien escribía «no me escriban
         * más» en un turno que se rendía quedaba marcado para el equipo y con
         * `do_not_contact` en false. La máquina conservaba el derecho a
         * escribirle a alguien que acababa de pedir que no le escribieran,
         * hasta que una persona procesara la marca a mano.
         *
         * Corre SÓLO esta herramienta, y no por prudencia: las demás no tienen
         * sentido aquí. El link de pago cuelga de una respuesta que no salió,
         * los enlaces de la app van dentro de un texto que se descartó, y la
         * revisión del equipo ya la decidió la regla de arriba. Lo que se
         * ejecuta es lo que la PERSONA pidió, no lo que el modelo propuso.
         *
         * La condición es la misma que aplica {@see SalesAgentGuardrailService}
         * en el camino normal —la intención `do_not_contact_request` basta— más
         * la petición explícita, que allí también se honra. No se inventa una
         * regla nueva para este camino: se aplica la que ya existía y que aquí
         * faltaba.
         */
        $pideOptOut = $intent === SalesIntents::DO_NOT_CONTACT_REQUEST
            || in_array(SalesIntents::TOOL_MARK_DNC, (array) ($proposal['tools_requested'] ?? []), true);

        $ejecutables = $pideOptOut ? [SalesIntents::TOOL_MARK_DNC] : [];

        /*
         * Y lo que se pidió y AQUÍ no se corre, se anota igual.
         *
         * Antes la fila decía `tools_requested: []` siempre, así que una
         * petición de enlaces de la app en un turno que se rendía desaparecía
         * del expediente entera: ni pedida, ni ejecutada, ni descartada. No
         * ejecutarla es correcto —el texto donde iban los enlaces se descartó—,
         * pero borrar que se pidió no lo es. Quien audite el turno tiene que
         * poder ver la diferencia entre «no se pidió» y «se pidió y este camino
         * no la corre».
         */
        $descartadas = array_values(array_diff(
            (array) ($proposal['tools_requested'] ?? []),
            $ejecutables,
        ));

        $action = $this->persist(
            $conversation,
            $message,
            $payload,
            [
                'intent' => $intent,
                'confidence' => (float) ($proposal['confidence'] ?? 0.0),
                'recommended_action' => SalesIntents::ACTION_REPLY,
                'risk_flags' => [$causa['flag']],
                // La fila dice lo que de verdad se va a ejecutar aquí. Decía
                // siempre `[]`, y eso era falso en cuanto hubo una herramienta.
                'tools_requested' => $ejecutables,
                'needs_staff_review' => $necesitaPersona,
                'staff_review_reason' => $reason,
            ],
            // La fase NO avanza: el critic dijo que la respuesta no servía, así
            // que la conversación no ha progresado.
            $currentPhase,
            null,
            $studio,
            $studioPrompts,
            array_merge(array_filter([
                'fallback_mode' => $modo,
                // Evidencia de lo que se descartó, para poder revisarlo. No sale.
                'discarded_draft' => mb_substr((string) ($proposal['reply_draft'] ?? ''), 0, 500),
                'tools_not_run_on_fallback' => $descartadas ?: null,
            ], fn ($v) => $v !== null), $causa['metadata']),
            $turno['studio'],
        );

        if ($necesitaPersona) {
            $conversation->forceFill([
                'staff_review_pending' => true,
                'staff_review_reason' => $reason,
            ])->save();
        }

        /*
         * Y ahora sí, el opt-out. Va DESPUÉS de `persist()` —igual que en el
         * camino normal— para que la acción exista y pueda anotar el efecto:
         * una fila que causa un efecto durable y no lo cuenta es un expediente
         * que miente sobre sí mismo, y eso ya se corrigió una vez aquí.
         *
         * No repite nada: el turno entero está protegido por la clave de
         * idempotencia, que se comprueba dos veces —antes del cerrojo y dentro—
         * y tiene un UNIQUE detrás, así que un reintento del mismo turno muere
         * en 409 sin volver a pasar por aquí.
         */
        if ($pideOptOut) {
            $optOut = $this->execMarkDnc($conversation);
            $meta = is_array($action->metadata) ? $action->metadata : [];
            $meta['tools_executed'] = $this->executedTools([$optOut]);
            $meta['mark_do_not_contact'] = array_filter([
                'status' => $optOut['status'] ?? null,
                'reason' => $optOut['reason'] ?? null,
            ], fn ($v) => $v !== null);
            $action->forceFill(['metadata' => $meta])->save();

            ChannelLog::info('ultron.commit.opt_out_on_fallback', [
                'conversation_id' => (int) $conversation->id,
                'ai_action_id' => (int) $action->id,
                'status' => $optOut['status'] ?? null,
            ]);
        }

        $memoriaPrevia = $this->memoryService->load($conversation);
        $resolution = $this->references->resolve(
            (string) $message->body,
            $memoriaPrevia,
            $this->memoryService->sellablePlansForMemory(),
        );

        if ($modo === 'NO_REPLY_AND_HANDOFF') {
            $action->forceFill(['status' => 'skipped'])->save();
            $this->memoryService->recordSilentTurn($conversation->fresh(), $message, $resolution);

            ChannelLog::info($causa['log'], [
                'ai_action_id' => $action->id, 'mode' => $modo, 'conversation_id' => $conversation->id,
            ]);

            return [
                'ok' => true,
                'ai_action_id' => (int) $action->id,
                'outcome' => 'handoff',
                'fallback_mode' => $modo,
                'message_id' => null,
                'provider_message_id' => null,
                'commercial_phase' => ['from' => $currentPhase, 'to' => $currentPhase],
                'reply_final' => null,
            ];
        }

        $curado = $this->antesDeEnviar($conversation, $action, (string) $curado, $intent, $turno, $longitud,
            $listaFijaEntera && $curado === $precios['texto'] ? $topeDeLaLista : null);
        $send = $this->dispatcher->dispatchWhatsapp(
            $lead->fresh(),
            $conversation->channel,
            $curado,
            ['kind' => 'reply', 'origin' => $causa['origin'], 'ai_action_id' => $action->id],
            MarketingMessage::SENDER_AI,
            conversation: $conversation,
            deferDelivery: ($payload['_defer_delivery'] ?? false) === true,
        );
        $this->stageCommercialDelivery($action, $payload, [
            'body' => (string) $curado, 'intent' => $intent, 'tone' => $turno['tono'],
            'resolution' => $resolution, 'last_resort' => false, 'plan_id' => null,
            'before_memory' => $memoriaPrevia->toArray(), 'app_links_delivered' => false,
        ], $precios);

        $outcome = $send['sent'] || $send['dry_run'] ? 'curated_fallback' : 'failed';
        $this->finalise($action, $outcome, $send);

        if ($outcome !== 'failed') {
            $memoriaFinal = $this->memoryService->recordSentTurn(
                $conversation->fresh(), $message, (string) $curado, null, $intent, $resolution, $send['message_id'] ?? null, false, $turno['tono'],
            );
            $memoriaFinal = $this->conPreciosEntregados($conversation, $memoriaFinal, $precios, (string) $curado, $send['message_id'] ?? null);
            // La ficha del lead también aprende de los turnos que salieron por el respaldo.
            // La ficha aprende del texto de la persona y de lo que salió, nunca de la etiqueta de la propuesta que se tumbó.
            $this->leadProfile->absorb($conversation->fresh(), $message, $intent, $memoriaPrevia, $memoriaFinal);
        }

        ChannelLog::info($causa['log'], [
            'ai_action_id' => $action->id, 'mode' => $modo,
            'conversation_id' => $conversation->id, 'outcome' => $outcome,
        ]);

        return [
            'ok' => true,
            'ai_action_id' => (int) $action->id,
            'outcome' => $outcome,
            'fallback_mode' => $modo,
            'message_id' => $send['message_id'],
            'provider_message_id' => $send['provider_message_id'],
            'commercial_phase' => ['from' => $currentPhase, 'to' => $currentPhase],
            'reply_final' => $curado,
        ];
    }

    /**
     * ¿Este turno es la HORA DE LA VISITA, y la decide Laravel? Dos casos:
     *
     *  - `preguntar`: hay visita viva o a medio concretar y la persona propone
     *    una hora con dos lecturas dentro del horario de ese día («mejor
     *    mañana a las 7»). No se ejecuta nada: se pregunta cuál.
     *  - `resolver`: Laravel ya preguntó (queda `pending_hour` en el objetivo)
     *    y la persona elige, sin dudas, una de esas lecturas («7 p. m.»).
     *
     * Null —y el turno sigue su camino— si la persona trae otra cosa (precio,
     * planes, horario, ubicación), rechaza o cancela la visita, o si el modelo
     * propone que no le escriban, una revisión del equipo o una persona: esos
     * caminos tienen su propia autoridad y no se secuestran.
     *
     * @param  array<string,mixed>  $proposal
     * @return array{modo:string,fecha:string,opciones?:array<int,string>,hora?:string}|null
     */
    private function horaDeLaVisita(MarketingConversation $conversation, MarketingMessage $message, array $proposal): ?array
    {
        $lead = $conversation->lead;
        $texto = (string) $message->body;
        $intent = (string) ($proposal['intent'] ?? '');
        if ($lead === null
            || $intent === SalesIntents::DO_NOT_CONTACT_REQUEST
            || StaffReviewAuthority::motivoDeIntencion($intent) !== null
            || array_intersect((array) ($proposal['tools_requested'] ?? []), [SalesIntents::TOOL_MARK_DNC, SalesIntents::TOOL_STAFF_REVIEW]) !== []
            || ($proposal['next_state'] ?? null) === CommercialPhaseMachine::HUMAN_HANDOFF
            || (bool) ($proposal['human_handoff_requested'] ?? false)
            || ($proposal['courtesy_action'] ?? null) === 'cancel'
            || CommercialTurnPolicy::declinesVisit($texto)
            || CommercialTurnPolicy::traeOtroTema($texto, $this->knowledge->activePlans())) {
            return null;
        }

        $objetivo = $this->memoryService->load($conversation)->activeGoal();
        $objetivo = ($objetivo['kind'] ?? null) === ConversationMemoryService::GOAL_COURTESY ? $objetivo : null;
        $viva = $this->courtesy->visitaVivaDe($lead, $conversation);
        if ($objetivo === null && $viva === null) {
            return null;
        }

        $ventanas = $this->gym->openingWindows();
        $fechaDelTexto = CourtesyAuthority::fechaDesdeTexto($texto);
        // Un día nombrado que no se lee sin dudas no es una hora por aclarar.
        if ($fechaDelTexto === null && CourtesyAuthority::mencionesEn($texto)['fechas'] !== []) {
            return null;
        }

        $pendiente = (array) ($objetivo['data']['pending_hour'] ?? []);
        $vigente = isset($pendiente['date'], $pendiente['at']) && is_array($pendiente['options'] ?? null)
            && rescue(fn () => Carbon::parse((string) $pendiente['at'])->diffInHours(now()) < ConversationMemoryService::GOAL_COLLECTING_HOURS, false, false);
        if ($vigente && ($fechaDelTexto === null || $fechaDelTexto === $pendiente['date']) && CourtesyAuthority::textoSinDudas($texto)) {
            $elegida = CourtesyAuthority::lecturasPropuestas($texto, (string) $pendiente['date'], $ventanas);
            if ($elegida !== null && count($elegida) === 1 && in_array($elegida[0], $pendiente['options'], true)) {
                return ['modo' => 'resolver', 'fecha' => (string) $pendiente['date'], 'hora' => $elegida[0]];
            }
        }

        // El día de la pregunta: el que nombra, el de la aclaración en curso, el que se recogía o el de su visita.
        $fecha = $fechaDelTexto
            ?? ($vigente ? (string) $pendiente['date'] : null)
            ?? (($objetivo['status'] ?? null) === ConversationMemoryService::GOAL_COLLECTING ? ($objetivo['data']['date'] ?? null) : null)
            ?? $viva?->scheduled_at?->copy()->setTimezone(BusinessClock::TZ)->toDateString()
            ?? ($objetivo['data']['date'] ?? null);
        if ($fecha === null) {
            return null;
        }
        $lecturas = CourtesyAuthority::lecturasPropuestas($texto, (string) $fecha, $ventanas);

        return $lecturas !== null && count($lecturas) >= 2
            ? ['modo' => 'preguntar', 'fecha' => (string) $fecha, 'opciones' => $lecturas]
            : null;
    }

    /**
     * El turno de la hora de la visita, contestado por Laravel. La etiqueta y
     * el borrador del modelo no se usan: quedan en la fila como evidencia.
     *
     * Al preguntar no se ejecuta nada; se dice cómo está la visita y se
     * pregunta, y la aclaración queda pendiente sin tocar el objetivo. Al
     * resolver corre la MISMA herramienta que pediría el modelo —con su pausa
     * y su autoridad— DESPUÉS de dejar la fila, como en el camino normal, y lo
     * que se dice es el acta de la cita tal y como quedó.
     *
     * @param  array{modo:string,fecha:string,opciones?:array<int,string>,hora?:string}  $turno
     * @return array<string,mixed>
     */
    private function contestarLaHoraDeLaVisita(
        MarketingConversation $conversation,
        MarketingMessage $message,
        array $payload,
        string $currentPhase,
        array $turno,
        ?array $studio,
        ?array $studioPrompts,
        array $delStudio = self::TURNO_LEGACY,
    ): array {
        $proposal = (array) ($payload['proposal'] ?? []);
        $lead = $conversation->lead;
        $resolver = $turno['modo'] === 'resolver';
        // La etiqueta más cercana del contrato: la que pone el decide de Laravel a estos mensajes.
        $intent = SalesIntents::SCHEDULE_QUESTION;
        $decision = [
            'intent' => $intent,
            'confidence' => 1.0,
            'recommended_action' => SalesIntents::ACTION_REPLY,
            'risk_flags' => [],
            'tools_requested' => $resolver ? [SalesIntents::TOOL_COURTESY_REQUEST] : [],
            'needs_staff_review' => false,
            'courtesy_action' => 'request',
            'courtesy_date' => $turno['fecha'],
            'courtesy_time' => $turno['hora'] ?? null,
        ];
        $memoriaPrevia = $this->memoryService->load($conversation);

        $action = $this->persist($conversation, $message, $payload, $decision, $currentPhase, null, $studio, $studioPrompts, array_filter([
            'visit_hour' => array_filter([
                'mode' => $resolver ? 'resolve' : 'ask',
                'date' => $turno['fecha'],
                'options' => $turno['opciones'] ?? null,
                'chosen' => $turno['hora'] ?? null,
            ], fn ($v) => $v !== null),
            'model_intent' => $proposal['intent'] ?? null,
            'model_tools_requested' => ((array) ($proposal['tools_requested'] ?? [])) ?: null,
            'discarded_draft' => mb_substr((string) ($proposal['reply_draft'] ?? ''), 0, 500) ?: null,
        ], fn ($v) => $v !== null), $delStudio['studio']);

        $ejecutadas = [];
        if ($resolver) {
            $r = $this->execCourtesyRequest($conversation, $message, $decision);
            $ejecutadas[] = $r;
            $this->annotateExecuted($action, $r);
            $meta = is_array($action->metadata) ? $action->metadata : [];
            $meta['visit_hour']['result'] = array_filter([
                'status' => $r['status'] ?? null,
                'courtesy' => $r['courtesy'] ?? null,
                'reason' => $r['reason'] ?? null,
                'appointment_id' => $r['appointment_id'] ?? null,
            ], fn ($v) => $v !== null);
            $action->forceFill(['metadata' => $meta])->save();

            $cita = ($r['status'] ?? null) === 'executed' ? MarketingAppointment::find((int) ($r['appointment_id'] ?? 0)) : null;
            $texto = $cita !== null ? $this->courtesy->actaDeLaFila($cita) : null;
            if ($texto === null) {
                $estado = $this->courtesy->estadoDe($lead, $conversation);
                $texto = ($estado !== null ? rtrim($estado, '.').'. ' : '').'Todavía no cambié nada de tu visita. ¿Qué día y a qué hora te queda bien?';
            }
        } else {
            $this->memoryService->recordCourtesyHourQuestion($conversation->fresh(), $turno['fecha'], (array) $turno['opciones']);
            $estado = $this->courtesy->estadoDe($lead, $conversation);
            $pregunta = CourtesyRequestService::preguntaDeHora((array) $turno['opciones'], $estado === null);
            $texto = $estado === null ? $pregunta : rtrim($estado, '.').'. '.$pregunta;
        }
        // Todo este texto lo escribe Laravel desde la fila (acta, estado y pregunta): con «profesional», de usted (H4-9, T-4).
        $texto = (string) UltronFormalReplies::segun($delStudio['tono'], $texto);

        ChannelLog::info('ultron.courtesy.visit_hour_turn', [
            'conversation_id' => (int) $conversation->id,
            'ai_action_id' => (int) $action->id,
            'mode' => $resolver ? 'resolve' : 'ask',
            'model_intent' => $proposal['intent'] ?? null,
        ]);

        $resolution = $this->references->resolve((string) $message->body, $memoriaPrevia, $this->memoryService->sellablePlansForMemory());
        // Con tope, la regla general: la pregunta de la hora es obligatoria (D-5).
        $longitud = null;
        if ($delStudio['tope'] !== null) {
            $desde = UltronReplyFitter::measure($texto);
            $ajustado = UltronReplyFitter::curated($texto, $delStudio['tope']);
            $longitud = ['action' => $ajustado === null ? 'last_resort' : ($ajustado === $texto ? 'fit' : 'fitted'), 'from' => $desde,
                'dropped' => $ajustado === null ? 0 : count(UltronReplyFitter::sentences($texto)) - count(UltronReplyFitter::sentences($ajustado))];
            $texto = $ajustado ?? $texto;
        }
        $texto = $this->antesDeEnviar($conversation, $action, $texto, $intent, $delStudio, $longitud);
        $send = $this->dispatcher->dispatchWhatsapp(
            $lead->fresh(),
            $conversation->channel,
            $texto,
            ['kind' => 'reply', 'origin' => 'ultron', 'ai_action_id' => $action->id],
            MarketingMessage::SENDER_AI,
            conversation: $conversation,
            deferDelivery: ($payload['_defer_delivery'] ?? false) === true,
        );
        $this->stageCommercialDelivery($action, $payload, [
            'body' => $texto, 'intent' => $intent, 'tone' => $delStudio['tono'],
            'resolution' => $resolution, 'last_resort' => false, 'plan_id' => null,
            'before_memory' => $memoriaPrevia->toArray(), 'app_links_delivered' => false,
        ]);
        $outcome = $send['sent'] ? 'sent' : ($send['dry_run'] ? 'dry_run' : 'failed');
        $this->finalise($action, $outcome, $send);

        if ($outcome !== 'failed') {
            $memoriaFinal = $this->memoryService->recordSentTurn(
                $conversation->fresh(), $message, $texto, null, $intent, $resolution, $send['message_id'] ?? null, false, $delStudio['tono'],
            );
            $this->leadProfile->absorb($conversation->fresh(), $message, $intent, $memoriaPrevia, $memoriaFinal);
        }

        return [
            'ok' => true,
            'ai_action_id' => (int) $action->id,
            'outcome' => $outcome,
            'message_id' => $send['message_id'],
            'provider_message_id' => $send['provider_message_id'],
            'commercial_phase' => ['from' => $currentPhase, 'to' => $currentPhase],
            'reply_final' => $texto,
            'applied' => [
                'tools_executed' => $this->executedTools($ejecutadas),
                'tools_rejected' => array_values(array_diff((array) ($proposal['tools_requested'] ?? []), $this->executedTools($ejecutadas))),
            ],
        ];
    }

    // ── Piezas ────────────────────────────────────────────────────────────────

    /**
     * ¿Este commit viene a rendirse? Devuelve el motivo etiquetado, o null.
     *
     * Deliberadamente tonto: no valida el motivo contra ninguna lista ni lo usa
     * para decidir nada. Es una etiqueta de auditoría —«esto salió así porque
     * el intento anterior murió en tal guard»— y la forma (código corto, sin
     * prosa ni PII) ya la impone la validación del controlador.
     *
     * @return array{reason:string,attempt:int}|null
     */
    private function recoveryReason(array $payload): ?array
    {
        $rendicion = (array) ($payload['recovery'] ?? []);
        $motivo = trim((string) ($rendicion['reason'] ?? ''));

        if ($motivo === '') {
            return null;
        }

        return [
            'reason' => $motivo,
            'attempt' => max(1, (int) ($rendicion['attempt'] ?? 2)),
        ];
    }

    private function findCommitted(string $key): ?MarketingAiAction
    {
        return MarketingAiAction::where('idempotency_key', $key)->first();
    }

    /**
     * Herramientas que sobreviven: la intersección con lo que la v1 permite.
     * Nunca la unión.
     *
     * @param  string[]  $requested
     * @return string[]
     */
    private function allowedTools(array $requested, ?int $conversationId = null): array
    {
        return array_values(array_intersect($requested, $this->decide->allowedTools($conversationId)));
    }

    /**
     * El plan que ULTRON recomendó, si lo recomendó y el texto lo necesita.
     *
     * Se vuelve a leer de la base de datos: entre `/decide` y `/commit` pueden
     * haber desactivado el plan o cambiado la tarifa, y el precio que sale al
     * cliente tiene que ser el de ahora.
     */
    private function resolvePlan(mixed $planId, string $draft): ?Plan
    {
        $necesita = $this->placeholders->needsPlan($draft);

        if ($planId === null || $planId === '') {
            if ($necesita) {
                throw UltronCommitException::make(
                    'plan_required_for_placeholder',
                    'La respuesta cotiza un plan pero la propuesta no dice cuál.',
                );
            }

            return null;
        }

        $plan = Plan::find((int) $planId);

        if ($plan === null) {
            throw UltronCommitException::make('plan_not_found', 'El plan recomendado ya no existe.', 422, [
                'recommended_plan_id' => (int) $planId,
            ]);
        }

        if (! (bool) $plan->active) {
            // No se recalcula a otro plan en silencio: sería contestar una
            // recomendación que ULTRON nunca hizo.
            throw UltronCommitException::make('plan_inactive', 'El plan recomendado ya no está activo.', 422, [
                'recommended_plan_id' => (int) $plan->id,
            ]);
        }

        /*
         * Último cerrojo antes de que una cifra salga hacia una persona.
         *
         * El catálogo que ve ULTRON ya está filtrado, pero esto no depende de
         * ese filtro a propósito: aquí llega un id que mandó un modelo, y la
         * pregunta «¿se le puede vender esto a alguien?» tiene que contestarla
         * Laravel mirando la fila, no confiando en quién la eligió. Sin esto,
         * proponer el plan contable de precio 0 bastaría para que el gimnasio
         * cotizara «$0» por WhatsApp.
         */
        if (! $plan->isSellable()) {
            throw UltronCommitException::make('plan_not_sellable', 'Ese plan no está a la venta.', 422, [
                'recommended_plan_id' => (int) $plan->id,
            ]);
        }

        return $plan;
    }

    /**
     * El sello de los prompts de este turno ({@see UltronPromptStamp}). Nunca
     * lanza: si calcularlo fallara, `stamp_error`. Los estados que delatan algo
     * raro —n8n dice haber aplicado otra cosa (`mismatch`) o alguien editó a
     * mano las constantes Legacy del flujo (`legacy_drift`)— dejan un aviso en
     * el log: códigos y modos, nunca textos ni huellas completas.
     *
     * @return array<string,mixed>|null
     */
    private function promptStamp(mixed $sp, mixed $block): ?array
    {
        $error = null;
        try {
            $sello = UltronPromptStamp::build($sp, $block);
        } catch (Throwable $e) {
            $sello = UltronPromptStamp::failed();
            $error = $e;
        }

        if ($sello !== null && in_array($sello['state'], [UltronPromptStamp::MISMATCH, UltronPromptStamp::LEGACY_DRIFT, UltronPromptStamp::STAMP_ERROR], true)) {
            try {
                ChannelLog::warning('ultron.commit.studio_prompts', array_filter([
                    'state' => $sello['state'],
                    'offered_mode' => $sello['offered']['mode'] ?? null,
                    'observed_mode' => $sello['observed']['mode'] ?? null,
                    'flow_rev' => $sello['observed']['flowRev'] ?? null,
                    'error_class' => $error === null ? null : class_basename($error),
                ], fn ($v) => $v !== null));
            } catch (Throwable) {
                // Tragado a propósito: observar no puede cambiar lo observado,
                // y un log que no se escribe no es motivo para dejar un turno mudo.
            }
        }

        return $sello;
    }

    /**
     * @param  array<string,mixed>|null  $studio  el sello de la publicación del Studio, leído UNA vez
     *                                            al principio del commit ({@see UltronPublishedConfig});
     *                                            null con la llave en `off`. Obligatorio a propósito: un
     *                                            camino nuevo que cree filas tiene que decidir qué sella.
     * @param  array<string,mixed>|null  $studioPrompts  el sello de los prompts ({@see UltronPromptStamp}),
     *                                                   calculado tras verificar el token; null antes del
     *                                                   token o sin nada que sellar. Obligatorio por lo mismo.
     */
    private function persist(
        MarketingConversation $conversation,
        MarketingMessage $message,
        array $payload,
        array $decision,
        string $nextState,
        ?Plan $plan,
        ?array $studio,
        ?array $studioPrompts,
        array $extraMetadata = [],
        bool $regeneracionOfrecida = false,
    ): MarketingAiAction {
        $proposal = (array) ($payload['proposal'] ?? []);

        /*
         * LA TRAZA, SOLO CON LA OFERTA FIRMADA (correcciones, C5; R-4 de
         * seguridad). `$regeneracionOfrecida` = el token de `decide` de este turno
         * lleva `sp.m = studio`, que es cuando `decide` ofreció `regeneration`
         * (aunque la versión se haya revertido después: lo que hizo n8n es
         * verdad). Sin la oferta, el bloque es una anomalía de n8n: no se guarda
         * y queda un aviso. Un tercer intento del revisor sin la oferta (S1 solo
         * hace dos) se guarda tal cual, también con su aviso. Nada se ramifica
         * por esto: es traza.
         */
        if (! $regeneracionOfrecida) {
            if (($payload['regeneration'] ?? null) !== null) {
                ChannelLog::warning('ultron.commit.regeneration_not_offered', ['conversation_id' => (int) $conversation->id]);
            }
            $intento = is_array($extraMetadata['critic'] ?? null) ? ($extraMetadata['critic']['attempt'] ?? null) : null;
            if (is_int($intento) && $intento > UltronDraftCheck::LEGACY_MAX_DRAFTS) {
                ChannelLog::warning('ultron.commit.critic_attempt_not_offered', ['conversation_id' => (int) $conversation->id, 'attempt' => $intento]);
            }
        }

        $metadata = array_merge([
            'message_id' => (int) $message->id,
            'origin' => 'ultron',
            'intent' => $decision['intent'] ?? null,
            'strategy_goal' => $proposal['strategy_goal'] ?? null,
            'next_best_action' => $proposal['next_best_action'] ?? null,
            'main_barrier' => $proposal['main_barrier'] ?? null,
            'recommended_plan_id' => $plan?->id,
            'previous_phase' => $this->decide->currentPhase($conversation),
            'next_phase' => $nextState,
            'risk_flags' => $decision['risk_flags'] ?? [],
            'tools_requested' => $decision['tools_requested'] ?? [],
            'needs_staff_review' => $decision['needs_staff_review'] ?? false,
            'knowledge_version' => $this->knowledge->version(),
            'commercial_catalog' => $payload['_commercial_stamp'] ?? null,
            'commercial_evidence' => $payload['_commercial_evidence'] ?? null,
            // Contrato H5 §A4.5. Con la llave en `off` es null y el filtro de
            // nulos de abajo lo quita: la fila queda como antes del Hito 5.
            'studio' => $studio,
            // Enmienda M-1 (§B.6). Sin `sp` en el token ni bloque `prompts` es
            // null y desaparece igual: la fila queda como hoy.
            'studio_prompts' => $studioPrompts,
            /*
             * «Regenerar antes de sustituir» (ola 4, §4.3): lo que n8n dice
             * haber hecho en este turno (borradores, revisores, comprobaciones,
             * quién pidió cada reescritura). Es TRAZA, como `prompts`: nada de
             * este commit se ramifica por ella. Se escribe aquí, el único punto
             * por el que pasan todas las filas, con el veredicto tal como queda
             * en ESTA fila para `consistent`. Sin bloque es null y desaparece:
             * la fila queda como hoy.
             */
            'regeneration' => $regeneracionOfrecida ? UltronRegenerationTrace::forMetadata($payload['regeneration'] ?? null, $extraMetadata['critic'] ?? null) : null,
        ], $extraMetadata);

        try {
            return MarketingAiAction::create([
                'lead_id' => $conversation->lead_id,
                'conversation_id' => $conversation->id,
                'action_type' => $decision['recommended_action'] ?? SalesIntents::ACTION_REPLY,
                'reason' => $decision['staff_review_reason'] ?? ($decision['intent'] ?? null),
                'confidence' => $decision['confidence'] ?? null,
                'status' => 'executed',
                'source_type' => (string) $payload['source_type'],
                'source_event_id' => (int) $payload['source_event_id'],
                'idempotency_key' => (string) $payload['idempotency_key'],
                'metadata' => array_filter($metadata, fn ($v) => $v !== null),
            ]);
        } catch (QueryException $e) {
            // La restricción UNIQUE ganó la carrera. Es el caso que la hace
            // valer más que una comprobación lógica: dos procesos que pasaron
            // el paso 1 a la vez, y solo uno escribe.
            $previa = $this->findCommitted((string) $payload['idempotency_key']);

            throw UltronCommitException::make(
                'already_committed',
                'Esta decisión ya se ejecutó. No se repite.',
                409,
                ['ai_action_id' => $previa?->id],
            );
        }
    }

    private function applyPhase(
        MarketingConversation $conversation,
        string $nextState,
        array $proposal,
        ?Plan $plan,
    ): void {
        $cambios = [
            'commercial_phase' => $nextState,
            // `lead_stage` sigue existiendo para el CRM de Mercadeo y ahora se
            // deriva de la fase, que sí tiene transiciones legales.
            'lead_stage' => $this->phases->toLeadStage($nextState),
        ];

        $barrera = $proposal['main_barrier'] ?? null;
        if ($this->phases->isBarrier($barrera)) {
            $cambios['main_barrier'] = $barrera;
        }

        if ($plan !== null) {
            $cambios['recommended_plan_id'] = $plan->id;
        }

        $conversation->forceFill($cambios)->save();
    }

    /** @return array<int, array<string,mixed>> */
    private function runTools(MarketingConversation $conversation, MarketingMessage $message, array $decision): array
    {
        $executed = [];

        foreach ((array) ($decision['tools_requested'] ?? []) as $tool) {
            $executed[] = match ($tool) {
                SalesIntents::TOOL_STAFF_REVIEW => $this->execStaffReview($conversation, $decision),
                SalesIntents::TOOL_MARK_DNC => $this->execMarkDnc($conversation),
                SalesIntents::TOOL_COURTESY_REQUEST => $this->execCourtesyRequest($conversation, $message, $decision),
                // El link de pago corre DESPUÉS de enviar la respuesta (execPaymentLink).
                SalesIntents::TOOL_PAYMENT_LINK_SEND => null,
                // Inalcanzable: la lista ya se filtró contra el menú del turno.
                default => ['tool' => $tool, 'status' => 'skipped', 'reason' => 'not_available'],
            };
        }

        return array_values(array_filter($executed));
    }

    /**
     * DEJA ANOTADA LA CORTESÍA. NO LA AGENDA.
     *
     * El modelo trae el día y la hora que dijo la persona; quien decide si eso
     * se puede registrar es {@see CourtesyAuthority}, contra el horario
     * aprobado del gimnasio. Aquí no se interpreta nada: si la autoridad dice
     * que no, el turno sigue y la respuesta lo cuenta —«ese día cerramos a las
     * dos»—, que es más útil que un registro imposible.
     *
     * Y el efecto va ANTES de que el texto lo afirme, no después. Es la misma
     * regla que el cobro: primero el hecho, luego la frase. Si esto falla, la
     * invariante de promesas de más abajo impide que salga un «lo dejé
     * registrado» que sería falso.
     *
     * @return array<string,mixed>
     */
    private function execCourtesyRequest(MarketingConversation $conversation, MarketingMessage $message, array $decision): array
    {
        $tool = SalesIntents::TOOL_COURTESY_REQUEST;
        $accion = (string) ($decision['courtesy_action'] ?? 'request');

        /*
         * La pausa del agente, otra vez y justo antes de escribir en la agenda.
         * Las cabeceras del commit ya la miraron, pero una pausa que llegue
         * entre ellas y esta herramienta dejaría una cita automática con el
         * agente pausado. Es la misma ventana que cierra el despachador para
         * los envíos: sin efecto automático, la conversación queda para una
         * persona, que sí puede operar la agenda a mano.
         */
        if (app(MarketingAgentSwitch::class)->pausedSince($message->created_at)) {
            return ['tool' => $tool, 'status' => 'skipped', 'reason' => MarketingAgentSwitch::REASON];
        }

        if ($accion === 'cancel') {
            $r = $this->courtesy->cancel($conversation);

            if ($r !== null) {
                $this->memoryService->recordCourtesyCancelled($conversation->fresh());
            }

            return $r === null
                ? ['tool' => $tool, 'status' => 'skipped', 'reason' => 'courtesy_nothing_to_cancel']
                : ['tool' => $tool, 'status' => 'executed', 'courtesy' => 'cancelled', 'appointment_id' => $r['appointment_id']];
        }

        $lead = $conversation->lead;
        if ($lead === null) {
            return ['tool' => $tool, 'status' => 'skipped', 'reason' => 'no_lead'];
        }

        // Idempotente: el commit ya lo resolvió antes de la invariante; aquí sólo por si llega directo.
        $decision = $this->conCortesiaDelTexto($conversation, $message, $decision);

        $veredicto = CourtesyAuthority::decide(
            $decision['courtesy_date'] ?? null,
            $decision['courtesy_time'] ?? null,
            $this->gym->openingWindows(),
            null,
            (string) $message->body,
        );

        if (! $veredicto['ok']) {
            ChannelLog::info('ultron.courtesy.rejected', [
                'conversation_id' => (int) $conversation->id,
                'reason' => $veredicto['reason'],
                'fecha' => $decision['courtesy_date'] ?? null,
                'hora' => $decision['courtesy_time'] ?? null,
            ]);

            /*
             * RECHAZADA NO ES OLVIDADA. Pedir la visita sin hora es lo normal
             * —se pregunta de uno en uno— y la autoridad la rechaza bien; lo
             * que no puede pasar es que del rechazo no quede nada: así el
             * turno siguiente se puso a vender con la visita a medias. Queda
             * el objetivo en recogida, con el dato que SÍ valía para no
             * volver a pedirlo.
             */
            $fechaVale = in_array($veredicto['reason'], [
                CourtesyAuthority::HORA_INVALIDA, CourtesyAuthority::FUERA_DE_HORARIO, CourtesyAuthority::SIN_HORARIO, CourtesyAuthority::HORA_AMBIGUA,
            ], true);
            $horaVale = in_array($veredicto['reason'], [
                CourtesyAuthority::FECHA_INVALIDA, CourtesyAuthority::FECHA_PASADA, CourtesyAuthority::FECHA_LEJANA, CourtesyAuthority::DIA_CERRADO,
            ], true) && CourtesyAuthority::minutosDe($decision['courtesy_time'] ?? null) !== null;
            // La hora ambigua deja la aclaración pendiente y no degrada una visita ya solicitada.
            if ($veredicto['reason'] === CourtesyAuthority::HORA_AMBIGUA && ! empty($veredicto['options'])) {
                $this->memoryService->recordCourtesyHourQuestion($conversation->fresh(), (string) $decision['courtesy_date'], $veredicto['options']);
            } else {
                $this->memoryService->recordCourtesyCollecting($conversation->fresh(), [
                    'date' => $fechaVale ? ($decision['courtesy_date'] ?? null) : null,
                    'time' => $horaVale ? ($decision['courtesy_time'] ?? null) : null,
                ]);
            }

            return array_filter([
                'tool' => $tool,
                'status' => 'skipped',
                'reason' => $veredicto['reason'],
                'closes_at' => $veredicto['closes_at'],
                'weekday' => $veredicto['weekday'],
                'options' => $veredicto['options'] ?? null,
            ], fn ($v) => $v !== null);
        }

        $r = $this->courtesy->request(
            $lead,
            $conversation,
            $message,
            (string) $veredicto['scheduled_at'],
            $decision['courtesy_date'] ?? null,
            $decision['courtesy_time'] ?? null,
        );

        // La misma hora de una visita YA confirmada no cambió nada: ni la memoria
        // ni la ficha pueden contarla como una solicitud pendiente.
        if (! $r['changed'] && in_array($r['status'], MarketingAppointment::CONFIRMED_STATUSES, true)) {
            return ['tool' => $tool, 'status' => 'executed', 'courtesy' => 'unchanged', 'appointment_id' => $r['appointment_id'], 'scheduled_at' => $r['scheduled_at']];
        }

        $this->memoryService->recordCourtesyRequest($conversation->fresh(), [
            'status' => 'requested',
            'appointment_id' => $r['appointment_id'],
            'scheduled_at' => $r['scheduled_at'],
            'date' => $decision['courtesy_date'] ?? null,
            'time' => $decision['courtesy_time'] ?? null,
            'at' => now()->toIso8601String(),
        ]);

        return [
            'tool' => $tool,
            'status' => 'executed',
            'courtesy' => ! $r['changed'] ? 'unchanged' : ($r['nueva'] ? 'requested' : 'updated'),
            'appointment_id' => $r['appointment_id'],
            'scheduled_at' => $r['scheduled_at'],
        ];
    }

    /**
     * Pedir revisión no es obtenerla.
     *
     * Antes sí lo era: bastaba con que el modelo pusiera `staff_review` en
     * `tools_requested` para marcar la conversación, con el motivo genérico
     * `staff_review` porque no había ninguno. Medido en el canario: un turno
     * limpio —pregunta normal, respuesta correcta, sin queja ni lesión ni
     * petición de humano— dejó la bandera levantada. Quien abriera la bandeja
     * veía un aviso que no describía nada.
     *
     * Ahora la causa la decide {@see StaffReviewAuthority}: o la afirma el
     * backend, o es la única que el modelo puede proponer (una operación que
     * el asistente no ejecuta jamás). Lo que se rechaza NO se pierde: queda en
     * el log y en `metadata.staff_review` de la fila, con su motivo. Que eso
     * fuera verdad hubo que arreglarlo: la primera versión de este docblock lo
     * prometía y la fila no lo guardaba en ninguna parte.
     */
    private function execStaffReview(MarketingConversation $conversation, array $decision): array
    {
        $veredicto = $this->staffReview->decide(
            (bool) ($decision['needs_staff_review'] ?? false),
            $decision['staff_review_reason'] ?? null,
            $decision['staff_review_proposed_reason'] ?? null,
        );

        if (! $veredicto['allowed']) {
            ChannelLog::info('ultron.commit.staff_review_not_warranted', [
                'conversation_id' => (int) $conversation->id,
                'refusal' => $veredicto['refusal'],
                'proposed_reason' => $decision['staff_review_proposed_reason'] ?? null,
            ]);

            return [
                'tool' => SalesIntents::TOOL_STAFF_REVIEW,
                'status' => 'skipped',
                'reason' => $veredicto['refusal'],
            ];
        }

        $conversation->forceFill([
            'staff_review_pending' => true,
            'staff_review_reason' => $veredicto['reason'],
        ])->save();

        return [
            'tool' => SalesIntents::TOOL_STAFF_REVIEW,
            'status' => 'created',
            'reason' => $veredicto['reason'],
            'source' => $veredicto['source'],
        ];
    }

    private function execMarkDnc(MarketingConversation $conversation): array
    {
        $lead = $conversation->lead;

        /*
         * Sin lead no hay a quién marcar, y reventar aquí sería peor que no
         * marcar: esta herramienta corre en la rendición, donde el turno ya
         * viene de un fallo. Hasta ahora nadie la llamaba desde un camino que
         * pudiera traer una conversación huérfana; ahora sí.
         */
        if ($lead === null) {
            return ['tool' => SalesIntents::TOOL_MARK_DNC, 'status' => 'skipped', 'reason' => 'no_lead'];
        }

        $lead->forceFill([
            'do_not_contact' => true,
            'consent_status' => MarketingLead::CONSENT_DENIED,
            'consent_source' => $conversation->channel,
            'consent_at' => now(),
        ])->save();

        return ['tool' => SalesIntents::TOOL_MARK_DNC, 'status' => 'executed', 'do_not_contact' => true];
    }

    /**
     * GENERATE_PAYMENT_LINK. El modelo solo PIDE; aquí se decide todo lo demás:
     * permiso vigente (Wompi productivo + autorización del negocio), guardrail
     * (do_not_contact, plan vendible, ningún monto del cliente), un solo link vivo
     * por lead, idempotencia por (lead, plan) y «ya pagó» —los resuelve
     * WompiPaymentLinkService—, y el texto del mensaje con el precio del catálogo.
     * Se ejecuta después de enviar la respuesta; si la respuesta no salió, el link
     * tampoco. Y NUNCA lanza: un fallo aquí no puede romper un turno que ya salió.
     *
     * @return array<string,mixed>|null null cuando no se pidió
     */
    private function execPaymentLink(MarketingConversation $conversation, MarketingMessage $message, array $decision, ?Plan $plan, string $outcome, ?string $tono): ?array
    {
        $tool = SalesIntents::TOOL_PAYMENT_LINK_SEND;

        /*
         * Si el cobro ya viajó DENTRO de la respuesta, aquí no se manda nada.
         *
         * Sin esto, un turno de pago acabaría en dos globos con el mismo
         * enlace: el de la respuesta y el de esta herramienta. Ya pasó una vez
         * con los enlaces de la app y se leyó en el canario como lo que
         * parece, el asistente repitiéndose.
         */
        if (($decision['checkout_inlined'] ?? false) === true) {
            return ['tool' => $tool, 'status' => 'skipped', 'reason' => 'already_inlined'];
        }

        if (! in_array($tool, (array) ($decision['tools_requested'] ?? []), true)) {
            return null;
        }
        if ($outcome === 'failed') {
            return ['tool' => $tool, 'status' => 'skipped', 'reason' => 'reply_not_sent'];
        }

        /*
         * LAS GUARDAS DEL DINERO NO SE COPIAN: SE LLAMAN.
         *
         * Aquí vivían otra vez, palabra por palabra, las mismas seis que están
         * en {@see mintCheckout()}: el permiso del canario, lead y plan nulos,
         * la autoridad, el otro link vivo, «ya pagó» y la URL vacía. Eran
         * equivalentes, así que no fallaba nada… hasta que dejaron de serlo:
         * el corroborador de intención de pago entró en UNA de las dos, y la
         * asimetría empezó ahí. La misma duplicación ya se había cobrado un
         * fallo el mismo día —el camino nuevo no miraba si había un link vivo
         * para otro plan y generaba el segundo—.
         *
         * Lo único que distingue a esta entrada es la ENTREGA: aquí el cobro
         * sale en un mensaje propio, con el texto curado. Todo lo demás es la
         * misma decisión y se pregunta en el mismo sitio.
         */
        $cobro = $this->mintCheckout($conversation, $conversation->lead, $plan, (int) $message->id);

        if (($cobro['status'] ?? null) !== 'ready') {
            return array_filter([
                'tool' => $tool,
                'status' => $cobro['status'] === 'failed' ? 'failed' : 'skipped',
                'reason' => $cobro['reason'] ?? null,
                'reference' => $cobro['reference'] ?? null,
                'other_plan_id' => $cobro['other_plan_id'] ?? null,
            ], fn ($v) => $v !== null);
        }

        $lead = $conversation->lead;
        $link = $cobro;

        try {
            $body = (string) UltronFormalReplies::segun($tono, $this->replies->paymentLinkMessage($plan, (float) $link['amount'], (string) $link['payment_url']));
            $send = $this->dispatcher->dispatchWhatsapp($lead, $conversation->channel, $body, [
                'kind' => 'payment_link', 'origin' => 'ultron', 'reference' => $link['reference'] ?? null,
            ], MarketingMessage::SENDER_AI, conversation: $conversation);
            $this->memoryService->recordPaymentLink($conversation->fresh(), [
                'reference' => $link['reference'] ?? null, 'plan_id' => (int) $plan->id, 'expires_at' => $link['expires_at'] ?? null,
                'status' => 'pending', 'link_sent_at' => now()->toIso8601String(), 'message_id' => $send['message_id'] ?? null,
            ]);
            ChannelLog::info('ultron.payment_link.sent', [
                'conversation_id' => $conversation->id, 'plan_id' => (int) $plan->id, 'reference' => $link['reference'] ?? null,
                'sent' => $send['sent'], 'dry_run' => $send['dry_run'],
            ]);

            return ['tool' => $tool, 'status' => 'executed', 'reference' => $link['reference'] ?? null, 'expires_at' => $link['expires_at'] ?? null, 'sent' => $send['sent'], 'dry_run' => $send['dry_run'], 'message_id' => $send['message_id'] ?? null];
        } catch (SalesGuardrailException $e) {
            return ['tool' => $tool, 'status' => 'skipped', 'reason' => $e->errorCode];
        } catch (Throwable $e) {
            /*
             * Esta clave ya sólo cubre la ENTREGA.
             *
             * Antes cubría las dos mitades: los errores de pasarela al acuñar y
             * los de mandar el mensaje. Desde que la acuñación vive en un solo
             * sitio, los primeros salen como `ultron.checkout.failed` desde
             * {@see mintCheckout()} y aquí queda lo que de verdad pasa aquí:
             * que el cobro existe y el globo no salió. Ninguna de las dos se
             * pierde —las dos son `error`—, pero no son el mismo suceso y
             * conviene que no lo parezcan. Comprobado que nadie consume la
             * clave vieja: ni el repo, ni n8n, ni la configuración del
             * servidor.
             */
            ChannelLog::error('ultron.payment_link.failed', ['conversation_id' => $conversation->id, 'plan_id' => (int) $plan->id, 'exception' => class_basename($e)]);

            return ['tool' => $tool, 'status' => 'failed', 'reason' => 'payment_engine_error'];
        }
    }

    /** Solo lo que de verdad corrió: la respuesta a n8n y la metadata dicen lo mismo. */
    private function executedTools(array $executed): array
    {
        return array_values(array_map(fn ($e) => $e['tool'], array_filter($executed, fn ($e) => in_array($e['status'] ?? null, ['executed', 'created'], true))));
    }

    /**
     * SEND_APP_LINKS. Los enlaces oficiales de la app (MobileAppLinks) salen en un
     * mensaje de Laravel después de la respuesta; la memoria lo anota para no
     * volver a anunciarlos como novedad. Nunca lanza.
     *
     * Esa anotación es también el FRENO: dentro de
     * {@see self::APP_LINKS_RESEND_MINUTES} minutos la herramienta responde
     * `skipped/already_sent` y no despacha nada.
     *
     * @return array<string,mixed>|null null cuando no se pidió
     */
    /**
     * El saliente tal y como se JUZGÓ, sin lo que Laravel le añadió después.
     *
     * La línea de enlaces es literal —la escribe `MobileAppCatalog`—, así que
     * se quita por igualdad exacta; lo que quede con pinta de URL se tapa con
     * la definición del guard. Sin esto, la novedad compara prosa contra
     * prosa+enlaces y el parecido se hunde por debajo del umbral.
     */
    private function comoSeComparo(string $body): string
    {
        $sinEnlaces = trim(str_replace(MobileAppCatalog::linksInline(), '', $body));

        return OutboundContentGuard::withoutUrls($sinEnlaces) ?? $sinEnlaces;
    }

    /**
     * ¿Llevan enlaces de la app este turno? Sin efectos: sólo el veredicto.
     *
     * Se calcula ANTES del envío porque el texto tiene que salir ya con ellos.
     * Lo que antes decidía un despacho aparte ahora decide una sustitución.
     *
     * Se considera pedido también cuando el BORRADOR trae `{{APP_LINKS}}` sin
     * que la estrategia pidiera la herramienta. El marcador es inerte —no puede
     * producir una URL por sí mismo— y tratarlo como petición evita repetir el
     * patrón que dejó mudo al mensaje 915: un desajuste entre lo que escribió el
     * modelo y lo que esperaba el backend que acaba en 422 y en silencio.
     *
     * @return array{tool:string,status:string,reason?:string,sent_at?:string}|null
     */
    private function appLinksDecision(MarketingConversation $conversation, array $decision, string $draft): ?array
    {
        $tool = SalesIntents::TOOL_APP_LINKS_SEND;
        $pedida = in_array($tool, (array) ($decision['tools_requested'] ?? []), true);

        if (! $pedida && ! $this->placeholders->wantsAppLinks($draft)) {
            return null;
        }

        if ($conversation->lead === null) {
            return ['tool' => $tool, 'status' => 'skipped', 'reason' => 'no_lead'];
        }

        // Dentro de la ventana no se repiten: el cliente tiene los tres enlaces
        // unas líneas más arriba, en este mismo chat. Pasada, volver a pedirlos
        // es legítimo («se me borró, reenvíamelo») y salen otra vez.
        $marca = data_get($conversation->memory, 'app_context.links_sent_at');
        if (is_string($marca) && trim($marca) !== '') {
            try {
                $ultimo = CarbonImmutable::parse($marca);
            } catch (Throwable) {
                // Una marca ilegible no puede callar los enlaces para siempre:
                // se trata como si no existiera y el próximo envío la reescribe.
                $ultimo = null;
            }
            if ($ultimo !== null && $ultimo->greaterThan(now()->subMinutes(self::APP_LINKS_RESEND_MINUTES))) {
                return ['tool' => $tool, 'status' => 'skipped', 'reason' => 'already_sent', 'sent_at' => $marca];
            }
        }

        return ['tool' => $tool, 'status' => 'executed'];
    }

    /**
     * ¿Este turno tiene que llevar el cobro dentro, lo haya pedido el modelo o no?
     *
     * Cuatro condiciones, y las cuatro son del backend: la intención validada
     * es de pago, hay plan, el plan se vende hoy y la autoridad del canario
     * permite cobrarle a ESTA conversación. Si alguna falta, se devuelve el
     * motivo y no se toca nada.
     *
     * Reutiliza: `generateForLead()` devuelve la transacción EN VUELO del par
     * (lead, plan) si existe, así que pedir el enlace tres veces sigue siendo
     * una sola referencia. Y si el pago ya está aprobado, no hay checkout que
     * dar: `already_paid` corta antes.
     *
     * NUNCA lanza. Un fallo de la pasarela no puede tumbar un turno; se anota
     * y la respuesta sale sin el enlace, que es peor pero no es mudo.
     *
     * @return array<string,mixed>|null null cuando la intención no es de pago
     */
    private function checkoutDecision(
        MarketingConversation $conversation,
        MarketingLead $lead,
        array &$decision,
        ?Plan $plan,
        string $intent,
        array $resolution,
        string $respuesta = '',
    ): ?array {
        if (! in_array($intent, SalesIntents::PAYMENT_INTENTS, true)) {
            return null;
        }

        /*
         * DOS TESTIGOS PARA ACUÑAR. La etiqueta del modelo no basta.
         *
         * La revisión lo demostró con cinco mensajes que NO piden pagar
         * —«hola, quiero informacion de los planes», «a que hora abren los
         * sabados?» y, el peor, «no me interesa por ahora»— etiquetados como
         * intención de pago: los cinco acuñaban un checkout real y entregaban
         * la URL. Y el daño no es un cobro no querido, que exige teclear la
         * tarjeta: es un enlace pagable POR QUIEN LO TENGA en manos de alguien
         * que acaba de decir que no, una transacción en vuelo que bloquea el
         * link del plan correcto, y una conversación que se lee como presión.
         *
         * El intent y el plan los pone la MISMA etiqueta que esta mañana se
         * equivocó en la dirección contraria. Así que hace falta un segundo
         * testigo, y de los dos que hay sirve cualquiera:
         *
         *   EL RESOLVER. `ReferenceResolver` lee el mensaje contra la memoria
         *   y lo calcula LARAVEL, no el modelo. Es el mismo tipo de
         *   corroboración que se le exige al traspaso. Medido: el mensaje real
         *   del canario da `send_it`, y los cinco falsos positivos dan `none`
         *   o `price_of_pending`.
         *
         *   LA PETICIÓN EXPLÍCITA. Que el modelo además PIDA la herramienta.
         *   No es un testigo independiente, pero exige dos errores suyos a la
         *   vez —clasificar mal Y pedir cobrar— en vez de uno, y es el camino
         *   que ya existía antes de todo esto.
         *
         * Lo que NO se usa es una lista de frases. Se midió: contra el banco
         * de expresiones cubre 2 de 20, porque la mitad de esa categoría son
         * preguntas por el medio de pago y reclamos de pagos ya hechos —«ya
         * pagué», «reciben nequi»—, no peticiones de enlace. Sería el error de
         * `asesor`/`asesoria` con dinero encima.
         */
        /*
         * EL TERCER TESTIGO: QUE NOSOTROS MISMOS LO NEGUEMOS.
         *
         * Los dos primeros fallaron juntos en un turno real. A «y tienes un
         * link de pago mas directo de casualidad?» el resolver dio `none` y el
         * modelo pidió… los enlaces de la app. La intención estaba bien
         * clasificada —`payment_link_request`— pero sin corroborar, así que el
         * cobro se saltó y salió «No contamos con un link de pago directo».
         *
         * Los dos testigos que había dependen de que alguien ACIERTE: el
         * resolver, calculando; el modelo, pidiendo la herramienta que sus
         * propios prompts le enseñaron a no pedir. Éste no depende de acertar,
         * sino de algo que ya ocurrió: si la respuesta NIEGA que exista un
         * enlace de pago, es porque entendió perfectamente que se lo estaban
         * pidiendo. La negación es la prueba.
         *
         * Y es un testigo que los falsos positivos no producen: los cinco
         * mensajes mal etiquetados de la revisión —«hola, quiero informacion de
         * los planes», «a que hora abren los sabados?», «no me interesa por
         * ahora»— se contestan hablando de planes, de horarios o despidiéndose.
         * Ninguna de esas respuestas niega un enlace de pago, porque nadie lo
         * había pedido.
         */
        $nego = $this->contentGuard->checkoutDenialIn($respuesta);

        /*
         * DECIR QUE SÍ AL COBRO ES QUERER PAGAR. DECIR QUE SÍ A OTRA COSA, NO.
         *
         * Lo que decide no es el «sí», es QUÉ se ofreció. Y hay que mirarlo en
         * la memoria, no en la resolución: cuando hay un plan pendiente, el
         * resolver llama `choose_plan` tanto al «sí» de «¿te paso el link de
         * pago?» como al «me interesa» de «¿te lo dejo listo?», y por el camino
         * pierde el dato que los distingue.
         *
         * Con la oferta a la vista, la distinción es limpia: sólo cuenta si lo
         * ofrecido fue el enlace de pago. «¿Te explico cómo empezar?» seguido
         * de «dale» no es aceptar un cobro, y tampoco lo es «me interesa»
         * después de presentar un plan.
         */
        $tipo = $resolution['type'] ?? null;
        $ofrecido = $resolution['offer_kind'] ?? data_get($conversation->memory, 'last_agent_offer.kind');

        $aceptoElCobro = in_array($tipo, [ReferenceResolver::ACCEPT_OFFER, ReferenceResolver::CHOOSE_PLAN], true)
            && $ofrecido === self::OFERTA_DE_COBRO;

        $corroborado = in_array($resolution['type'] ?? null, self::RESOLUCIONES_QUE_PAGAN, true)
            || $aceptoElCobro
            || in_array(SalesIntents::TOOL_PAYMENT_LINK_SEND, (array) ($decision['tools_requested'] ?? []), true)
            || $nego !== null;

        if (! $corroborado) {
            ChannelLog::info('ultron.checkout.intent_not_corroborated', [
                'conversation_id' => (int) $conversation->id,
                'intent' => $intent,
                'resolution' => $resolution['type'] ?? null,
            ]);

            return ['status' => 'skipped', 'reason' => 'payment_intent_not_corroborated'];
        }

        $cobro = $this->mintCheckout($conversation, $lead, $plan);

        if (($cobro['status'] ?? null) !== 'ready') {
            return $cobro;
        }

        // La herramienta de después no vuelve a mandarlo.
        $decision['checkout_inlined'] = true;

        $this->memoryService->recordPaymentLink($conversation->fresh(), [
            'reference' => $cobro['reference'] ?? null,
            'plan_id' => (int) $plan->id,
            'expires_at' => $cobro['expires_at'] ?? null,
            'status' => 'pending',
            'link_sent_at' => now()->toIso8601String(),
        ]);

        ChannelLog::info('ultron.checkout.inlined', [
            'conversation_id' => (int) $conversation->id,
            'plan_id' => (int) $plan->id,
            'reference' => $cobro['reference'] ?? null,
        ]);

        // `+` sobre arrays conserva la clave de la IZQUIERDA, así que
        // `$cobro + ['status' => 'inlined']` seguía devolviendo 'ready' y el
        // llamador no inyectaba nada. Con array_merge gana la derecha.
        return array_merge($cobro, ['status' => 'inlined', 'nego_el_cobro' => $nego]);
    }

    /**
     * Las guardas del cobro, en UN solo sitio.
     *
     * Estaban escritas dos veces —aquí y donde se despachaba el link— durante
     * exactamente una hora, y en esa hora se coló el fallo que tenían que
     * impedir: mi camino nuevo no comprobaba si ya había un link vivo para OTRO
     * plan, así que generaba el segundo. Dos links vivos son dos cobros
     * posibles, y el checkout de Wompi no se puede anular desde aquí.
     *
     * Por eso las guardas del dinero no se copian: se llaman. Las dos entradas
     * —el cobro dentro de la respuesta y la herramienta que lo manda aparte—
     * pasan por aquí, y lo único que las distingue es cómo se entrega.
     *
     * NUNCA lanza: un fallo de la pasarela no puede tumbar un turno.
     *
     * @return array<string,mixed> con `status` ready|skipped y su motivo
     */
    /**
     * NADIE SE PRESENTA UN DÍA QUE NADIE PREPARÓ.
     *
     * El día de cortesía lo confirma una persona del equipo. Mientras la
     * solicitud sólo esté anotada, decir «quedaste agendado» o «te esperamos
     * el sábado» manda a alguien a hacer un viaje a un gimnasio que no lo
     * espera, y eso no lo arregla ninguna disculpa: el viaje ya está hecho.
     *
     * No lo cubría nada: se midió que «quedaste agendado», «tu cortesía quedó
     * confirmada» y «ya te reservé el cupo» pasaban limpias por la invariante
     * de promesas, que sólo cazaba «te agendo» en primera persona.
     *
     * Y si el equipo YA confirmó —existe la cita de verdad— la frase es
     * cierta y sale sin tocarla. Lo que se corrige es afirmar lo que todavía
     * no ha pasado, no hablar de citas.
     */
    private function sinConfirmarUnaCortesiaQueNadieConfirmo(
        MarketingConversation $conversation,
        string $respuesta,
        MarketingAiAction $action,
        ?string $tono,
    ): string {
        /*
         * Una cita real y TODAVÍA POR VENIR hace verdadera la frase.
         *
         * Antes valía cualquier cita, de cualquier fecha y en cualquier
         * estado. Y una conversación de WhatsApp no se cierra: vive ligada al
         * par lead+canal durante meses. Así que a un socio con una visita
         * `completed` en junio se le podía decir en septiembre «quedaste
         * agendado para el sábado a las 10», intacto, porque aquella visita de
         * hace tres meses abría la puerta. Esa persona viaja un día que nadie
         * preparó, y el argumento de la guarda —que el viaje ya está hecho
         * cuando llega la disculpa— vale igual aquí.
         *
         * `completed` se cae por definición: una cita cumplida está en el
         * pasado y no puede hacer verdadera ninguna frase en futuro.
         */
        /*
         * La cita es del LEAD, no de la conversación —quien vuelve en una
         * conversación nueva tiene la misma visita—, pero sólo cuenta una
         * VISITA confirmada: una llamada o una valoración agendada por el
         * equipo no hace verdadera una frase sobre la visita. Y la exime sólo
         * si no hay OTRA solicitud del lead pendiente (entonces la frase habla
         * de ésa) y si la frase NOMBRA el día de la cita —y su hora, si nombra
         * alguna—: con una cita el jueves, «quedaste agendado para el sábado»
         * sigue siendo mentira, y un «quedaste agendado» sin día, en otra
         * conversación, no se sabe de qué visita habla. Si se retira, lo que
         * la persona lee es la cita real, escrita por Laravel.
         */
        $lead = $conversation->lead;
        $citas = $lead !== null ? $this->courtesy->confirmedVisitsFor($lead) : collect();
        $visitas = $citas->map(function (MarketingAppointment $cita): array {
            $d = Carbon::parse($cita->scheduled_at)->setTimezone(BusinessClock::TZ);

            return ['date' => $d->toDateString(), 'time' => $d->format('H:i'), 'at' => $d];
        })->all();
        $abiertaDelLead = $lead !== null ? $this->courtesy->openForLead($lead) : null;
        $laVisitaLaConfirma = function (string $frase) use ($visitas, $abiertaDelLead): bool {
            if ($visitas === [] || $abiertaDelLead !== null) {
                return false;
            }
            $menciones = CourtesyAuthority::mencionesEn($frase);

            return $menciones['fechas'] !== [] && $this->casaConAlguno($menciones, $visitas);
        };

        /*
         * LA DEFENSA PRINCIPAL ES EL ESTADO, NO LA FECHA.
         *
         * Perseguir con una regex todas las formas de escribir un día —«el
         * 26», «el 26 de septiembre», «el 26/09», «este 26», «a la 1»— es una
         * carrera que no se gana: cada forma nueva es un agujero, y
         * ensancharla a ciegas se midió que retira frases honestas («el 1 a 1
         * con el entrenador», «el 80% de los socios», «el 5 de la carrera 5»).
         *
         * Si esta conversación TIENE una solicitud de cortesía, el CRM ya sabe
         * la verdad sin adivinar nada: no está confirmada. Entonces cualquier
         * «te esperamos» habla de esa visita y no puede salir, venga la fecha
         * escrita como venga o sin fecha ninguna. La regex con ancla temporal
         * se queda como defensa SECUNDARIA para las conversaciones donde no
         * hay ninguna solicitud de por medio, que son las que todavía pueden
         * despedirse con un «te esperamos en la sede» sin mentir.
         */
        // El estado se mira en el LEAD: una solicitud sin confirmar en otra conversación también es de esta persona.
        $solicitud = $this->courtesy->latestFor($conversation) ?? $abiertaDelLead;
        // Una cortesía de antes de la agenda (en el panel viejo) también cuenta.
        $porEstado = $solicitud !== null || $this->courtesy->hadLegacyCourtesy($conversation);

        $detecta = fn (string $frase): ?string => $porEstado
            ? $this->contentGuard->courtesyClaimIn($frase)
            // Sin ninguna solicitud, «tu visita quedó registrada» también es falso.
            : ($this->contentGuard->courtesyConfirmationIn($frase) ?? $this->contentGuard->courtesyRegistrationIn($frase));
        /*
         * Si TODAS las fechas y horas de la respuesta son las de la visita
         * confirmada, la frase sin fecha («Te esperamos.», «¡Nos vemos!») habla
         * de esa visita y es verdad. Retirarla pieza a pieza dejaba la
         * plantilla de confirmada sin su cierre y con el acta repetida detrás.
         */
        $todaLaRespuesta = $laVisitaLaConfirma($respuesta);
        $sinFechaNiHora = function (string $frase): bool {
            $m = CourtesyAuthority::mencionesEn($frase);

            return $m['fechas'] === [] && $m['horas'] === [];
        };
        $afirma = fn (string $frase): ?string => ($cita = $detecta($frase)) !== null
            && ! $laVisitaLaConfirma($frase)
            && ! ($todaLaRespuesta && $sinFechaNiHora($frase)) ? $cita : null;

        if ($detecta($respuesta) === null) {
            return $respuesta;
        }

        /*
         * SE CORTA TAMBIÉN POR SALTO DE LÍNEA, Y EL SEPARADOR SE CONSERVA.
         *
         * El bloque del cobro se pega con `\n\n` y no lleva punto final, así
         * que cortando sólo por `.!?` un borrador sin puntuación era UNA sola
         * pieza: la frase y el enlace viajaban juntos y se retiraban juntos.
         * Ese enlace ya está acuñado y no se puede anular desde aquí, así que
         * tragárselo deja a la persona con un cobro vivo que nunca vio.
         *
         * Cortar también por `\n` separa las dos cosas y permite retirar la
         * frase SIN tocar el enlace, que es mejor que elegir entre una de las
         * dos. Los separadores se capturan y se vuelven a poner, para que el
         * mensaje conserve sus saltos de línea tal cual.
         */
        // Sin partir «a. m.» ni «p. m.»: el corte en «p.» mutilaba la frase verdadera («m. Trae ropa cómoda») y la leía de la mañana.
        $trozos = preg_split('/((?<=[.!?])(?<!\b[aApP]\.)\s+|\n+)/u', trim($respuesta), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];

        // Cada pieza con el separador que la sigue, para poder rehacer el
        // mensaje con sus saltos de línea intactos.
        $piezas = [];
        for ($i = 0; $i < count($trozos); $i += 2) {
            if (trim($trozos[$i]) === '') {
                continue;
            }
            $piezas[] = [$trozos[$i], $trozos[$i + 1] ?? ''];
        }

        /*
         * SÓLO SE PERDONA LA PIEZA QUE **ES** UN ENLACE.
         *
         * Perdonar cualquier pieza que CONTENGA un enlace convertía la
         * presencia de una URL en un interruptor para apagar la guarda: los
         * enlaces de la app se insertan donde el modelo los quiso, o sea en
         * medio de su prosa, así que «quedaste agendado para el sábado, y aquí
         * está tu link https://…» salía entero. El bloque del cobro no
         * necesitaba ese permiso: va aislado con `\n\n` y el corte por salto
         * de línea ya lo deja en su propia pieza.
         */
        $frases = array_column($piezas, 0);
        $limpias = array_values(array_filter(
            $piezas,
            fn (array $p) => $afirma($p[0]) === null || preg_match('/^\s*https?:\/\/\S+\s*$/u', $p[0]) === 1,
        ));

        // Todo lo que afirmaba hablaba de la visita confirmada, con su día: es verdad y sale tal cual.
        if (count($limpias) === count($piezas)) {
            return $respuesta;
        }

        // El separador va ENTRE piezas que sobreviven: ponerlo antes de saber
        // si la siguiente se queda dejaba dobles espacios donde se retiró algo.
        $salida = '';
        foreach ($limpias as $i => [$texto, $sep]) {
            $salida .= $texto;
            if ($i < count($limpias) - 1) {
                $salida .= $sep !== '' ? $sep : ' ';
            }
        }

        $limpio = trim($salida);

        ChannelLog::error('ultron.courtesy.claimed_confirmed', [
            'conversation_id' => (int) $conversation->id,
            'modo' => $porEstado ? 'estado' : 'texto',
            'estado_solicitud' => $solicitud?->status ?? ($porEstado ? 'heredada' : null),
            'frases_retiradas' => count($frases) - count($limpias),
            'quedo_vacio' => $limpio === '',
        ]);

        $meta = is_array($action->metadata) ? $action->metadata : [];
        $meta['courtesy_confirmation_dropped'] = [
            'code' => OutboundContentGuard::CODE_CLAIMS_CONFIRMED_COURTESY,
            'frases_retiradas' => count($frases) - count($limpias),
        ];
        $action->forceFill(['metadata' => $meta])->save();

        /*
         * Y si no queda nada, el respaldo tiene que ser verdad TAMBIÉN.
         *
         * Había uno solo, y afirmaba «dejé registrada tu solicitud de día de
         * cortesía». En un turno donde nunca hubo cortesía —un «te esperamos
         * el sábado» a quien va a pagar— la guarda contra afirmar una cortesía
         * falsa acababa afirmando una cortesía falsa. Se elige según lo que de
         * verdad hay escrito en la conversación.
         */
        /*
         * Y la afirmación de estado la pone LARAVEL, con la fecha y la hora
         * que están en la fila. El modelo puede seguir escribiendo alrededor
         * —y lo que escriba sale—, pero lo que la persona lee sobre en qué
         * punto está su visita no depende de que el modelo lo redacte bien.
         */
        $abierta = $this->courtesy->openFor($conversation) ?? $abiertaDelLead;
        $acta = $this->courtesy->actaDe($abierta);
        if ($acta === null && $abierta === null && $visitas !== [] && ! $laVisitaLaConfirma($limpio)) {
            // Sin solicitud pendiente y con la visita confirmada: el acta es la cita real,
            // salvo que lo que queda ya la nombre (repetirla detrás no informa de nada).
            $acta = 'El equipo ya confirmó tu visita: '.$this->courtesy->humanDe($visitas[0]['at']).'.';
        }
        // Con «profesional», lo que escribe Laravel sale de usted; lo que queda del modelo, tal cual (H4-9, T-4).
        $acta = UltronFormalReplies::segun($tono, $acta);

        if ($acta !== null) {
            return $limpio !== '' ? $limpio.' '.$acta : $acta;
        }

        if ($limpio !== '') {
            return $limpio;
        }

        return (string) UltronFormalReplies::segun($tono, $abierta !== null
            ? self::CORTESIA_SIN_CONFIRMAR
            : self::NADA_QUE_CONFIRMAR);
    }

    /**
     * Un turno que NO pidió la cortesía (o pidió cancelar y no había nada) y aun
     * así cuenta un cambio de la visita: «cambio la visita», «te la cancelo»,
     * «la moví al jueves». Se retiran esas frases; sale el estado real de la
     * fila y la pregunta que toque: la de la hora, si la que nombra la persona
     * es ambigua, o la de confirmar, si nombra un día y una hora sin dudas.
     * Lo que se pregunta queda en recogida para el turno siguiente.
     *
     * @param  array<string,mixed>  $decision
     * @param  array<string,mixed>|null  $cortesia
     */
    private function sinCambioDeVisitaQueNoSeHizo(
        MarketingConversation $conversation,
        MarketingMessage $message,
        string $respuesta,
        MarketingAiAction $action,
        array $decision,
        ?array $cortesia,
        ?string $tono,
    ): string {
        $piezas = self::oracionesProtegidas($respuesta);
        $quedan = array_values(array_filter($piezas, fn (string $p): bool => $this->promises->cambioDeVisita($p) === null));
        if (count($quedan) === count($piezas)) {
            return $respuesta;
        }
        $cancelaba = collect($piezas)->contains(fn (string $p): bool => preg_match('/\b(cancel|anul|elimin|borr)/u', (string) $this->promises->cambioDeVisita($p)) === 1);

        $lead = $conversation->lead;
        $estado = UltronFormalReplies::segun($tono, $lead !== null ? $this->courtesy->estadoDe($lead, $conversation) : null);
        $texto = (string) $message->body;
        $menciones = CourtesyAuthority::mencionesEn($texto);
        $ventanas = $this->gym->openingWindows();
        // El día de la pregunta: el que nombra la persona, el que propuso el modelo o el de su visita.
        $fecha = ($menciones['fechas'][0] ?? null) ?? ($decision['courtesy_date'] ?? null)
            ?? ($lead !== null ? optional($this->courtesy->openForLead($lead))->scheduled_at?->copy()->setTimezone(BusinessClock::TZ)->toDateString() : null);
        $pregunta = null;
        if ($menciones['horas'] !== [] && $fecha !== null) {
            $lecturas = CourtesyAuthority::lecturasAmbiguas($texto, $fecha, null, $ventanas);
            if ($lecturas !== null) {
                $pregunta = UltronFormalReplies::segun($tono, CourtesyRequestService::preguntaDeHora($lecturas, $estado === null));
                $this->memoryService->recordCourtesyHourQuestion($conversation->fresh(), (string) $fecha, $lecturas);
            } elseif (count($menciones['horas'][0]) >= 1) {
                $hora = collect($menciones['horas'][0])->first(fn (string $l) => CourtesyAuthority::decide($fecha, $l, $ventanas)['ok']);
                if ($hora !== null) {
                    $d = Carbon::parse($fecha.' '.$hora, BusinessClock::TZ);
                    $pregunta = UltronFormalReplies::segun($tono, '¿Quieres que la deje para el '.CourtesyRequestService::fechaDicha($d).' a las '.CourtesyRequestService::horaDicha($d).'?');
                    $this->memoryService->recordCourtesyCollecting($conversation->fresh(), ['date' => $fecha, 'time' => $hora]);
                }
            }
        }

        ChannelLog::warning('ultron.courtesy.unexecuted_change_dropped', [
            'conversation_id' => (int) $conversation->id,
            'frases_retiradas' => count($piezas) - count($quedan),
            'motivo' => $cortesia['reason'] ?? 'no_tool',
        ]);
        $meta = is_array($action->metadata) ? $action->metadata : [];
        $meta['courtesy_unexecuted_change_dropped'] = count($piezas) - count($quedan);
        $action->forceFill(['metadata' => $meta])->save();

        $partes = array_values(array_filter([
            trim(implode(' ', $quedan)),
            $estado !== null ? rtrim($estado, '.').'.' : null,
            $pregunta,
        ], fn ($p) => $p !== null && $p !== ''));
        $salida = trim(implode(' ', $partes));

        if ($salida !== '') {
            return $salida;
        }

        return (string) UltronFormalReplies::segun($tono, ($decision['courtesy_action'] ?? null) === 'cancel' || $cancelaba
            ? 'No encontré ninguna visita pendiente a tu nombre para cancelar.'
            : 'Todavía no cambié nada de tu visita. ¿Qué día y a qué hora te queda bien?');
    }

    /**
     * El texto sin las oraciones que cuentan un cambio de la visita y, si se
     * pide, tampoco las que dan constancia de ella («queda registrada tu
     * solicitud de día de cortesía»).
     */
    private function sinCambiosDeVisita(string $texto, bool $tambienConstancias = false): string
    {
        return trim(implode(' ', array_filter(
            self::oracionesProtegidas($texto),
            fn (string $p): bool => $this->promises->cambioDeVisita($p) === null
                && ! ($tambienConstancias
                    && $this->promises->efectoDurableEn($p) !== null
                    && preg_match('/\b(visita|cita|cortesia)\b/u', SalesAgentDecisionSchema::normalize($p)) === 1),
        )));
    }

    /**
     * LA FECHA Y LA HORA QUE SE DICEN SON LAS DE LA FILA.
     *
     * El borrador lo escribe el modelo ANTES de que la herramienta se ejecute,
     * así que puede nombrar un día o una hora que no son los que quedaron
     * guardados. Medido en el canario el 2026-10-04: «te registro la visita de
     * cortesía para mañana a las 6:00 a. m.» con la cita guardada a las 18:00.
     *
     * Ejecutada la cortesía (solicitarla, moverla, repetirla o cancelarla),
     * cada frase que nombra un día o una hora que no casa con la cita REAL se
     * retira, y en su lugar va el acta que Laravel escribe desde la fila. Un
     * «a las 6» suelto casa con las 18:00 (es una de sus lecturas); «6:00 a. m.»
     * no. Las frases del horario del gimnasio no hablan de la visita y no se
     * tocan. Lo demás del mensaje sale como lo escribió el modelo.
     *
     * @param  array<int,array<string,mixed>>  $ejecutadas
     */
    private function conLaFechaDeLaCita(string $respuesta, MarketingAiAction $action, array $ejecutadas, ?string $tono): string
    {
        $cita = $this->citaDelTurno($ejecutadas);
        if ($cita === null) {
            return $respuesta;
        }
        $d = $cita->scheduled_at->copy()->setTimezone(BusinessClock::TZ);
        $laFila = [['date' => $d->toDateString(), 'time' => $d->format('H:i')]];
        $delHorario = '/\b(abrimos|abre|abierto|cerramos|cierra|horario|atendemos|atencion|lunes\s+a\s+viernes|de\s+lunes\s+a)\b/u';

        // Una oración termina donde empieza otra en mayúscula: «de 5:00 a. m. a
        // 10:00 p. m.» es UNA, y partirla dejaba «a 10:00 p. m.» sin su «abrimos».
        // Lookbehinds de longitud fija: el PCRE de producción no admite otros.
        $piezas = array_values(array_filter(
            preg_split('/(?<=[.!?;])\s+(?=[A-ZÁÉÍÓÚÑ¿¡])|\n+/u', trim($respuesta)) ?: [],
            fn (string $f) => trim($f) !== '',
        ));
        $quedan = array_values(array_filter($piezas, function (string $frase) use ($laFila, $delHorario): bool {
            $m = CourtesyAuthority::mencionesEn($frase);
            if ($m['fechas'] === [] && $m['horas'] === []) {
                return true;
            }

            return preg_match($delHorario, SalesAgentDecisionSchema::normalize($frase)) === 1 || $this->casaConAlguno($m, $laFila);
        }));
        if (count($quedan) === count($piezas)) {
            return $respuesta;
        }

        $acta = UltronFormalReplies::segun($tono, $this->courtesy->actaDeLaFila($cita));
        $limpio = trim(implode(' ', $quedan));
        $salida = $acta === null || str_contains($limpio, $acta) ? $limpio : trim($limpio.' '.$acta);

        ChannelLog::warning('ultron.courtesy.reply_date_corrected', [
            'conversation_id' => (int) $action->conversation_id,
            'appointment_id' => (int) $cita->id,
            'cita' => $d->format('Y-m-d H:i'),
            'frases_retiradas' => count($piezas) - count($quedan),
        ]);
        $meta = is_array($action->metadata) ? $action->metadata : [];
        $meta['courtesy_reply_corrected'] = [
            'appointment_id' => (int) $cita->id,
            'cita' => $d->format('Y-m-d H:i'),
            'frases_retiradas' => count($piezas) - count($quedan),
        ];
        $action->forceFill(['metadata' => $meta])->save();

        return $salida !== '' ? $salida : (string) UltronFormalReplies::segun($tono, self::CORTESIA_SIN_CONFIRMAR);
    }

    /**
     * La cita que la cortesía de ESTE turno acaba de tocar (solicitarla,
     * moverla, repetirla o cancelarla), con su día y su hora. Null si la
     * herramienta no se ejecutó o la fila no tiene fecha.
     *
     * @param  array<int,array<string,mixed>>  $ejecutadas
     */
    private function citaDelTurno(array $ejecutadas): ?MarketingAppointment
    {
        $hecho = collect($ejecutadas)->first(fn (array $r): bool => ($r['tool'] ?? null) === SalesIntents::TOOL_COURTESY_REQUEST
            && ($r['status'] ?? null) === 'executed'
            && ! empty($r['appointment_id']));
        $cita = $hecho !== null ? MarketingAppointment::find((int) $hecho['appointment_id']) : null;

        return $cita !== null && $cita->scheduled_at !== null ? $cita : null;
    }

    /**
     * «Dejé solicitada tu visita» cuando la herramienta NO la registró.
     *
     * La invariante de promesas sólo ve la constancia si el «equipo» va en la
     * misma oración, y con la petición parcial (sólo el día o sólo la hora, que
     * es lo normal al preguntar de uno en uno) la herramienta no registra
     * nada: la persona leía «dejé solicitada tu visita para el miércoles» y no
     * había ninguna solicitud. Si la cortesía se pidió y no se ejecutó, esas
     * frases se retiran y se pregunta lo que falta, con lo que la conversación
     * ya recogió. Lo demás del mensaje sale.
     *
     * @param  array<int,array<string,mixed>>  $ejecutadas
     * @param  array<string,mixed>  $decision
     */
    private function sinConstanciaDeUnaCortesiaQueNoSeRegistro(
        MarketingConversation $conversation,
        MarketingMessage $message,
        string $respuesta,
        MarketingAiAction $action,
        array $ejecutadas,
        array $decision,
        ?string $tono,
    ): string {
        $cortesia = collect($ejecutadas)->firstWhere('tool', SalesIntents::TOOL_COURTESY_REQUEST);
        if (($cortesia['status'] ?? null) === 'executed') {
            return $respuesta;
        }
        /*
         * SIN HERRAMIENTA EJECUTADA, NINGUNA ACCIÓN SOBRE LA VISITA SE DA POR
         * HECHA. Medido en el canario el 2026-10-04: «Perfecto, cambio la visita
         * de cortesía para mañana a las 7:00 a. m.» en un turno que ni pidió la
         * herramienta; la cita seguía a las 18:00. Lo que dice ULTRON tiene que
         * ser lo que ejecutó Laravel y lo que enseña la agenda: la frase se
         * retira y sale el estado real de la fila y, si la hora era ambigua,
         * la pregunta.
         */
        if ($cortesia === null || ($decision['courtesy_action'] ?? 'request') === 'cancel') {
            return $this->sinCambioDeVisitaQueNoSeHizo($conversation, $message, $respuesta, $action, $decision, $cortesia, $tono);
        }

        $constancia = '/\b(deje|dejo|dejamos|queda|quedo|esta|ya\s+esta)\s+(tu\s+|la\s+|su\s+)?(solicitud\s+|visita\s+|cita\s+)?(de\s+(visita|cortesia)\s+)?(solicitada|registrada|anotada|apuntada)\b'
            .'|\b(tu|la|su)\s+(visita|cita|solicitud)(\s+de\s+(visita|cortesia))?\s+(ya\s+)?(quedo|queda|esta|sigue)\s+(solicitada|registrada|anotada|apuntada)\b'
            .'|\b(registre|anote|apunte|solicite)\s+(tu|la|su)\s+(visita|cita|solicitud)\b'
            .'|\b(ya\s+)?(quedaste|estas)\s+(registrad|anotad|inscrit)[oa]\b/u';
        // «Todavía no queda registrada tu visita» es la verdad que se quiere oír: no se retira.
        $negada = '/\b(no|nunca|tampoco)\s+(\w+\s+){0,2}(solicitad|registrad|anotad|apuntad|inscrit)\w*/u';

        $piezas = self::oracionesProtegidas($respuesta);
        $quedan = array_values(array_filter($piezas, function (string $p) use ($constancia, $negada): bool {
            $n = SalesAgentDecisionSchema::normalize($p);

            // Y tampoco una acción en presente o en pasado: «te registro la visita», «la muevo al jueves».
            return (preg_match($constancia, $n) !== 1 || preg_match($negada, $n) === 1) && $this->promises->cambioDeVisita($p) === null;
        }));
        if (count($quedan) === count($piezas)) {
            return $respuesta;
        }

        $objetivo = $this->memoryService->load($conversation->fresh())->activeGoal();
        $lead = $conversation->lead;
        $estado = UltronFormalReplies::segun($tono, $lead !== null ? $this->courtesy->estadoDe($lead, $conversation) : null);
        $pregunta = (string) UltronFormalReplies::segun($tono, ($cortesia['reason'] ?? null) === CourtesyAuthority::HORA_AMBIGUA && ! empty($cortesia['options'])
            ? CourtesyRequestService::preguntaDeHora((array) $cortesia['options'], $estado === null)
            : (CommercialTurnPolicy::courtesyReply(['active_goal' => $objetivo])
                ?? 'Todavía no quedó registrada tu visita. ¿Qué día y a qué hora te queda bien?'));
        if ($estado !== null && ($cortesia['reason'] ?? null) === CourtesyAuthority::HORA_AMBIGUA) {
            // El punto de «p. m.» cierra la oración: sin otro detrás.
            $pregunta = rtrim($estado, '.').'. '.$pregunta;
        }

        ChannelLog::warning('ultron.courtesy.unregistered_claim_dropped', [
            'conversation_id' => (int) $conversation->id,
            'frases_retiradas' => count($piezas) - count($quedan),
            'motivo' => $cortesia['reason'] ?? null,
        ]);
        $meta = is_array($action->metadata) ? $action->metadata : [];
        $meta['courtesy_unregistered_claim_dropped'] = count($piezas) - count($quedan);
        $action->forceFill(['metadata' => $meta])->save();

        $resto = trim(implode(' ', $quedan));

        return $resto === '' ? $pregunta : (str_contains($resto, '?') ? $resto : $resto.' '.$pregunta);
    }

    /**
     * PAYMENT_CHECKOUT_AVAILABLE + OUTBOUND_DENIES_CHECKOUT: cae el borrador.
     *
     * «Hard fail» es del BORRADOR. Tumbar el turno entero sería cambiar una
     * mentira por un silencio, y el silencio aquí es peor de lo que parece: la
     * fila de la acción se persiste como ejecutada antes de llegar hasta aquí,
     * así que el vigía de turnos sin desenlace no vería nada, no abriría
     * incidente y no accionaría el freno del canario. Se lanzaba un 422 y eso
     * hacía exactamente eso; ya no.
     *
     * El arreglo de verdad está arriba, en {@see checkoutDecision()}: si la
     * respuesta niega el cobro, esa negación vale como prueba de que a la
     * persona le interesaba pagar, se acuña y el borrador se sustituye entero
     * por el texto curado. Aquí abajo sólo quedan los casos en que NO se pudo
     * acuñar —otro enlace vivo para otro plan, la pasarela caída— o en que la
     * negación llegó por un camino que no contemplamos.
     *
     * En esos, se quita la frase que miente y sale el resto. Si no queda nada
     * que se sostenga, sale un texto curado que dice lo que SÍ es verdad: se
     * puede pagar, y por dónde. Nunca se promete que alguien escriba.
     *
     * @return string la respuesta que puede salir
     */
    private function sinNegarUnCobroDisponible(
        MarketingConversation $conversation,
        MarketingLead $lead,
        ?Plan $plan,
        string $respuesta,
        MarketingAiAction $action,
        ?string $tono,
    ): string {
        if ($this->contentGuard->checkoutDenialIn($respuesta) === null) {
            return $respuesta;
        }

        // Sin plan vendible o sin permiso NO hay cobro que ofrecer: la negación
        // es verdad y tiene que poder decirse.
        if ($plan === null || ! $plan->isSellable() || ! $this->decide->canOfferLink((int) $conversation->id)) {
            return $respuesta;
        }

        // Y a quien ya pagó no se le reescribe el turno por una frase que ya no
        // cambia nada: su caso lo resuelve el enrutado con `already_paid`.
        $yaPago = PaymentTransaction::query()
            ->where('idempotency_key', 'like', 'mkt-lead-'.$lead->id.'-plan-'.$plan->id.'-%')
            ->where('status', SM::APPROVED)
            ->exists();

        if ($yaPago) {
            return $respuesta;
        }

        // Frase a frase, porque lo que sobra es UNA, no el mensaje entero.
        $frases = preg_split('/(?<=[.!?])\s+/u', trim($respuesta)) ?: [];
        $limpias = array_values(array_filter(
            $frases,
            fn (string $frase) => $this->contentGuard->checkoutDenialIn($frase) === null,
        ));

        $limpio = trim(implode(' ', $limpias));

        ChannelLog::error('ultron.checkout.denied_but_available', [
            'conversation_id' => (int) $conversation->id,
            'plan_id' => (int) $plan->id,
            'frases_retiradas' => count($frases) - count($limpias),
            'quedo_vacio' => $limpio === '',
        ]);

        /*
         * Y QUEDA EN LA FILA, no sólo en un log que no lee nadie.
         *
         * El log no llega a ningún panel: el vigía mira `metadata.recovery` y
         * el detector de salud mira tablas, no ficheros. Sin esto, el CRM
         * reescribiría al modelo en silencio para siempre —y la causa raíz
         * sigue ahí, porque el prompt todavía le enseña a no mencionar el
         * enlace—. Si mañana esto pasa en uno de cada diez turnos o en todos,
         * la diferencia tiene que verse en algún sitio.
         *
         * Va donde mira el acta del canario, que es quien cuenta lo que hizo
         * cada turno, igual que ya cuenta las rendiciones para no atribuirle al
         * modelo un texto que escribió Laravel.
         */
        $meta = is_array($action->metadata) ? $action->metadata : [];
        $meta['checkout_denial_dropped'] = [
            'code' => OutboundContentGuard::CODE_DENIES_AVAILABLE_CHECKOUT,
            'frases_retiradas' => count($frases) - count($limpias),
            'texto_curado' => $limpio === '',
        ];
        $action->forceFill(['metadata' => $meta])->save();

        return $limpio !== '' ? $limpio : (string) UltronFormalReplies::segun($tono, self::SIN_ENLACE_PERO_SIN_MENTIR);
    }

    private function mintCheckout(MarketingConversation $conversation, ?MarketingLead $lead, ?Plan $plan, ?int $messageId = null): array
    {
        if (! $this->decide->canOfferLink((int) $conversation->id)) {
            return ['status' => 'skipped', 'reason' => 'automatic_links_disabled'];
        }
        if ($lead === null || $plan === null) {
            return ['status' => 'skipped', 'reason' => $plan === null ? 'no_plan_to_charge' : 'no_lead'];
        }
        /*
         * La vendibilidad NO se pregunta aquí.
         *
         * Estaba, y era la TERCERA copia de la misma regla: la resolución del
         * plan ya tumba el turno aguas arriba y el guardrail la vuelve a exigir
         * dos líneas más abajo. Además esta copia era peor que las otras,
         * porque colapsaba `plan_inactive`, `plan_price_invalid` y
         * `plan_duration_invalid` en un `plan_not_sellable` genérico: quien
         * mirara el motivo perdía el dato que explicaba el rechazo.
         *
         * Quitarla no abre nada —`assertCanGeneratePaymentLink()` la comprueba
         * y lanza con el código exacto— y es lo que este método vino a hacer:
         * que la regla del dinero viva en un sitio.
         */

        try {
            $this->paymentGuardrail->assertCanGeneratePaymentLink($lead, $plan, [], [
                'conversation_id' => (int) $conversation->id,
            ]);

            // Dos links vivos para planes distintos serían dos cobros posibles,
            // y el checkout de Wompi no se puede anular desde aquí: el segundo
            // no se genera y lo resuelve una persona.
            $otro = PaymentTransaction::query()
                ->where('idempotency_key', 'like', 'mkt-lead-'.$lead->id.'-plan-%')
                ->where('plan_id', '!=', $plan->id)
                ->whereIn('status', SM::IN_FLIGHT)
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->orderByDesc('id')
                ->first();

            if ($otro !== null) {
                $conversation->forceFill([
                    'staff_review_pending' => true,
                    'staff_review_reason' => 'payment_link_plan_change',
                ])->save();

                return ['status' => 'skipped', 'reason' => 'another_link_in_flight', 'other_plan_id' => (int) $otro->plan_id];
            }

            $link = WompiPaymentLinkService::make()->generateForLead($lead, $plan, [
                'channel' => $conversation->channel,
                'conversation_id' => (int) $conversation->id,
                'message_id' => $messageId,
            ]);
        } catch (SalesGuardrailException $e) {
            return ['status' => 'skipped', 'reason' => $e->errorCode];
        } catch (Throwable $e) {
            ChannelLog::error('ultron.checkout.failed', [
                'conversation_id' => (int) $conversation->id,
                'plan_id' => (int) $plan->id,
                'exception' => class_basename($e),
            ]);

            return ['status' => 'failed', 'reason' => 'payment_engine_error'];
        }

        if (($link['configured'] ?? true) === false) {
            return ['status' => 'skipped', 'reason' => 'wompi_checkout_not_configured'];
        }
        if (($link['already_paid'] ?? false) === true) {
            return ['status' => 'skipped', 'reason' => 'already_paid', 'reference' => $link['reference'] ?? null];
        }
        if (empty($link['payment_url'])) {
            return ['status' => 'skipped', 'reason' => $link['error'] ?? 'link_not_safe_to_send'];
        }

        return [
            'status' => 'ready',
            'payment_url' => (string) $link['payment_url'],
            'reference' => $link['reference'] ?? null,
            'amount' => (float) ($link['amount'] ?? 0),
            'expires_at' => $link['expires_at'] ?? null,
        ];
    }

    /**
     * El texto final con el cobro dentro.
     *
     * Va al final y en su propia línea. El modelo no escribe URLs —el guard se
     * lo prohíbe y el Critic lo tumba—, así que aquí no hay marcador que
     * sustituir: lo pega Laravel después de todos los guards, igual que el
     * precio y los enlaces de la app.
     */
    private function conCheckout(string $reply, array $cobro, ?string $tono): string
    {
        /*
         * Con el PRECIO dentro. La línea sustituye a un mensaje curado que sí
         * lo llevaba, y quitarlo habría dejado a alguien abriendo un checkout
         * sin saber cuánto va a pagar hasta verlo en la pasarela.
         */
        $monto = number_format((float) ($cobro['amount'] ?? 0), 0, ',', '.');

        // Con «profesional», la línea que pega Laravel, de usted; el texto del modelo, tal cual (H4-9, T-4).
        $linea = UltronFormalReplies::aplica($tono) ? UltronFormalReplies::LINEA_DEL_COBRO : "\n\nEste es tu enlace de pago seguro por $";

        return rtrim($reply).$linea.$monto.":\n".$cobro['payment_url'];
    }

    /**
     * El texto final con los enlaces puestos.
     *
     * Con marcador van donde el modelo los quiso; sin marcador van al final,
     * separados, porque el borrador ya los anunció en prosa y el contrato con
     * los dos prompts dice que los escribe Laravel.
     */
    private function conEnlaces(string $reply, string $enlaces): string
    {
        if ($this->placeholders->wantsAppLinks($reply)) {
            return $this->placeholders->resolveAppLinks($reply, $enlaces);
        }

        return rtrim($reply)."\n\n".$enlaces;
    }

    /** Una herramienta que corrió después de persistir la acción se anota encima. */
    private function annotateExecuted(MarketingAiAction $action, array $resultado): void
    {
        if (($resultado['status'] ?? null) !== 'executed') {
            return;
        }
        $meta = is_array($action->metadata) ? $action->metadata : [];
        $meta['tools_executed'] = array_values(array_unique(array_merge((array) ($meta['tools_executed'] ?? []), [$resultado['tool']])));
        $action->forceFill(['metadata' => $meta])->save();
    }

    /** La acción ya está persistida cuando sale el link: se anota encima, sin URL. */
    private function annotatePayment(MarketingAiAction $action, array $pago): void
    {
        $meta = is_array($action->metadata) ? $action->metadata : [];
        if (($pago['status'] ?? null) === 'executed') {
            $meta['tools_executed'] = array_values(array_unique(array_merge((array) ($meta['tools_executed'] ?? []), [$pago['tool']])));
        }
        $meta['payment_link'] = array_filter([
            'status' => $pago['status'] ?? null, 'reason' => $pago['reason'] ?? null, 'reference' => $pago['reference'] ?? null,
            'expires_at' => $pago['expires_at'] ?? null, 'message_id' => $pago['message_id'] ?? null,
        ], fn ($v) => $v !== null);
        $action->forceFill(['metadata' => $meta])->save();
    }

    private function finalise(MarketingAiAction $action, string $outcome, array $send): void
    {
        if (isset($action->metadata['commercial_catalog'])) {
            DB::transaction(function () use ($action, $outcome, $send): void {
                $current = MarketingAiAction::query()->whereKey($action->id)->lockForUpdate()->firstOrFail();
                $metadata = (array) $current->metadata;
                // A late local result must not regress a receipt already recorded
                // by a different outbox worker after provider acceptance.
                if (isset($metadata['commercial_delivery_receipt'])) {
                    return;
                }
                $message = isset($send['message_id']) ? MarketingMessage::find($send['message_id']) : null;
                if ($message !== null && (int) ($message->metadata['ai_action_id'] ?? 0) === (int) $current->id
                    && (int) $message->conversation_id === (int) $current->conversation_id
                    && $message->direction === MarketingMessage::DIRECTION_OUTBOUND
                    && ! empty($message->meta_message_id) && in_array($message->status, ['sent', 'delivered', 'read'], true)) {
                    // Provider acceptance is durable before receipt reconciliation.
                    // Preserve it without inventing a completed memory update.
                    $metadata['outbound'] = ['message_id' => (int) $message->id, 'sent' => true, 'dry_run' => false,
                        'provider_message_id' => $message->meta_message_id, 'delivery_status' => $message->status];
                    $current->forceFill(['status' => 'executed', 'metadata' => $metadata])->save();

                    return;
                }
                $metadata['outbound'] = array_filter([
                    'message_id' => $send['message_id'], 'sent' => $send['sent'], 'dry_run' => $send['dry_run'],
                    'provider_message_id' => $send['provider_message_id'], 'reason' => $send['reason'],
                ], static fn ($value) => $value !== null);
                $current->forceFill(['status' => $outcome === 'failed' ? 'failed' : 'executed', 'metadata' => $metadata])->save();
            }, 1);

            return;
        }
        $meta = is_array($action->metadata) ? $action->metadata : [];
        $meta['outbound'] = array_filter([
            'message_id' => $send['message_id'],
            'sent' => $send['sent'],
            'dry_run' => $send['dry_run'],
            'provider_message_id' => $send['provider_message_id'],
            'reason' => $send['reason'],
        ], fn ($v) => $v !== null);

        $action->forceFill([
            'status' => $outcome === 'failed' ? 'failed' : 'executed',
            'metadata' => $meta,
        ])->save();
    }

    /**
     * La propuesta no se ejecuta y queda constancia de por qué.
     *
     * Se registra con la clave de idempotencia para que un reintento de n8n
     * reciba un 409 en vez de volver a intentarlo: un bloqueo también es una
     * decisión tomada.
     *
     * @return array<string,mixed>
     */
    private function blocked(
        MarketingConversation $conversation,
        MarketingMessage $message,
        array $payload,
        string $reason,
        ?array $studio,
        array $extra = [],
    ): array {
        $action = $this->persist(
            $conversation,
            $message,
            $payload,
            [
                'intent' => $payload['proposal']['intent'] ?? SalesIntents::UNKNOWN,
                'recommended_action' => SalesIntents::ACTION_NO_REPLY,
                'risk_flags' => [$reason],
                'tools_requested' => [],
            ],
            $this->decide->currentPhase($conversation),
            null,
            $studio,
            // Antes del token: no hubo respuesta que observar (§B.6).
            null,
            array_merge(['blocked_reason' => $reason], $extra),
            $this->ofrecioLaRegeneracionAntesDelToken($payload, $conversation, $message),
        );

        $action->forceFill(['status' => 'skipped'])->save();

        ChannelLog::info('ultron.commit.blocked', [
            'ai_action_id' => $action->id,
            'conversation_id' => $conversation->id,
            'reason' => $reason,
        ]);

        return array_merge([
            'ok' => true,
            'ai_action_id' => (int) $action->id,
            'outcome' => 'blocked',
            'blocked_reason' => $reason,
            'message_id' => null,
            'provider_message_id' => null,
            'reply_final' => null,
        ], $extra);
    }

    /**
     * ¿Está autorizada la derivación a una persona, y por qué?
     *
     * El orden importa. Primero los hechos que ya decidió Laravel, porque en
     * esos casos el motivo NO lo pone el modelo: la conversación ya la lleva
     * alguien, o el router de entrada marcó el lead. Solo si Laravel no ha
     * dicho nada se examina la propuesta del modelo, y entonces tiene que
     * pasar la allowlist y —si el motivo es «me lo pidió»— corroborarse contra
     * el texto que la persona escribió de verdad.
     *
     * @param  array<string,mixed>  $proposal
     * @return array{allowed:bool, reason:?string, evidence:?string, refusal:?string}
     */
    private function autorizarHandoff(
        MarketingConversation $conversation,
        MarketingMessage $message,
        array $proposal,
    ): array {
        if ((bool) $conversation->human_takeover) {
            return [
                'allowed' => true,
                'reason' => HumanHandoffAuthority::POLICY_REQUIRED_ESCALATION,
                'evidence' => 'human_takeover',
                'refusal' => null,
            ];
        }

        $lead = $conversation->lead;

        if ($lead !== null && (string) $lead->status === MarketingLead::STATUS_NEEDS_HUMAN) {
            return [
                'allowed' => true,
                'reason' => HumanHandoffAuthority::POLICY_REQUIRED_ESCALATION,
                'evidence' => 'lead_status_needs_human',
                'refusal' => null,
            ];
        }

        /*
         * Tercer hecho de Laravel: la persona lo pidió en ESTE mensaje, y el
         * backend lo lee por sí mismo. Es la misma corroboración con la que
         * decide abrió el menú; si el cerrojo no la aceptara aquí, un modelo
         * que olvide el motivo convertiría una petición legítima en un 422 y
         * en silencio para quien pidió hablar con alguien. El motivo que
         * viaje desde n8n queda como propuesta: nunca concede lo que el texto
         * no concede ya.
         */
        $prueba = $this->handoff->peticionDeHumanoEn((string) $message->body);

        if ($prueba !== null) {
            return [
                'allowed' => true,
                'reason' => HumanHandoffAuthority::EXPLICIT_HUMAN_REQUEST,
                'evidence' => $prueba,
                'refusal' => null,
            ];
        }

        return $this->handoff->decideProposal(
            is_string($proposal['human_handoff_reason'] ?? null) ? $proposal['human_handoff_reason'] : null,
            (string) $message->body,
        );
    }

    /**
     * Las últimas respuestas de máquina de esta conversación, más reciente
     * primero. Tres bastan: una repetición se nota contra el turno anterior.
     *
     * @return string[]
     */
    /**
     * El texto que siempre hay: variantes de lo mismo, de útil a mínima.
     *
     * Se elige la primera que sea segura y que no se haya dicho ya. Si todas
     * se dijeron, se repite la última a propósito: repetirse es peor estilo y
     * mejor servicio que el silencio.
     *
     * Devuelve null sólo si NINGUNA pasa el guard de salida, que sería un
     * fallo de estos textos y no del turno; entonces sí se calla y se marca,
     * que es el comportamiento que ya había.
     */
    /**
     * El borrador sin la oración que contiene el marcador de precio.
     *
     * Para cuando la cifra no tiene dueño claro: se quita esa oración y se
     * deja el resto, que suele contar cosas verdaderas de los planes.
     */
    private function sinLaOracionDelMarcador(string $draft): string
    {
        $trozos = preg_split('/((?<=[.!?;])\s+|\n+)/u', trim($draft), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $salida = [];
        for ($i = 0; $i < count($trozos); $i += 2) {
            $pieza = trim($trozos[$i]);
            if ($pieza === '' || preg_match('/\{\{\s*PLAN_PRICE\s*\}\}/iu', $pieza) === 1) {
                continue;
            }
            // Un punto y coma huérfano al final de lo que queda se vuelve punto.
            $salida[] = (string) preg_replace('/[;,]\s*$/u', '.', $pieza);
        }

        return trim(implode(' ', $salida));
    }

    /**
     * Lo que el CRM sabe del gimnasio, como lista de contenidos normalizados.
     *
     * Son las categorías que describen QUÉ es Iron Body —identidad, lo que
     * ofrece, dónde está, cuándo abre— más los nombres de las clases. Es lo
     * que la política exige que aparezca cuando alguien pide información.
     *
     * @return string[]
     */
    private function hechosDelGimnasio(): array
    {
        // La regla vive en la política: la comprobación (`ai/check`, ola 4b) lee los mismos hechos.
        return CommercialTurnPolicy::knownFacts($this->knowledge->activeItems(), (array) ($this->gym->forPrompt()['classes'] ?? []));
    }

    /**
     * El texto sin teléfonos. El número con su etiqueta («Teléfono de
     * contacto: 314 3455483») se quita dentro de su frase; una frase con un
     * teléfono sin etiqueta («Escríbenos al 3143455483») se retira entera,
     * porque sin el número no dice nada. Teléfono es lo que tiene forma de
     * teléfono colombiano —móvil de 10 cifras que empieza por 3, fijo 60X—,
     * con o sin +57. La versión anterior quitaba cualquier tira de cifras y
     * se comía direcciones («Calle 10 20-30») y años («desde 2015 - 2026»).
     */
    private static function sinTelefonos(string $texto): string
    {
        // Las abreviaturas de dirección y de contacto no terminan una frase: «Cl. 24», «Tel. 608…».
        $abreviatura = '/\b(cl|cll|cra|kr|cr|av|avda|dg|diag|tv|transv|mz|no|nro|num|tel|cel|ed|edif|of|apto|int|km|bis|sur|norte|este|oeste)\./iu';
        // «a. m.» y «p. m.» tampoco: el horario de la ficha se partía en trozos sueltos.
        $protegido = (string) preg_replace(['/\b([ap])\.(\s?)m\./iu', $abreviatura], ['$1§$2m§', '$1§'], trim($texto));

        $numero = '\(?\+?(?:57)?\)?[\s.-]?\(?\d{1,3}\)?[\d\s.-]{5,}\d';
        $etiqueta = '(?:tel[eé]fonos?|tel§?|cel§?|celular|whatsapp|wpp|contacto|fijo|l[ií]nea|ll[aá]manos(?:\s+al)?|escr[ií]benos(?:\s+(?:al|por(?:\s+whatsapp)?(?:\s+al)?))?|cont[aá]ctanos(?:\s+al)?)';
        $etiquetado = '/\s*'.$etiqueta.'(?:\s*[\/|]\s*'.$etiqueta.')*(?:\s+de\s+contacto)?\s*:?\s*'.$numero.'/iu';
        $conForma = '/(?<!\d)\(?(?:\+?57[\s.-]?)?\(?(?:3\d{2}|60\d)\)?[\s.-]?\d{3}[\s.-]?\d{4}(?!\d)/u';
        // Lo que queda colgando al quitar el número: «Escríbenos por.», «Tel.», «(tel.», «Teléfono /», «| Dirección».
        $colgando = '/(\b(al|por|a|de|en|y|o)|'.$etiqueta.'|[\/|(:])\s*[.,;:)]*$/iu';

        $frases = [];
        foreach (preg_split('/(?<=[.!?])\s+/u', $protegido) ?: [] as $frase) {
            $limpia = trim((string) preg_replace($etiquetado, '', $frase));
            if (preg_match($conForma, $limpia) === 1) {
                continue;
            }
            $limpia = trim((string) preg_replace(['/^\s*[|\/,;:]+\s*/u', '/^(o|y)\s+/iu', '/\(\s*\)/u'], '', $limpia));
            $limpia = (string) preg_replace(['/\s*,(\s*,)+/u', '/,\s*\./u', '/\s{2,}/u', '/\s+([.,;:])/u'], [',', '.', ' ', '$1'], $limpia);
            if (trim($limpia, " \t.,;:|/()") === '' || preg_match($colgando, rtrim($limpia, '.')) === 1) {
                continue;
            }
            // Si al quitar el número sólo queda la entradilla («Para más información.»), la frase ya no dice nada.
            if ($limpia !== trim($frase) && preg_match('/^(para|por|pa)\s+(mas\s+|más\s+)?(informaci[oó]n|info|informes|detalles|dudas|consultas)\.?$|^(informes|mas info|más info|cualquier (duda|inquietud|consulta))\.?$/iu', $limpia) === 1) {
                continue;
            }
            $frases[] = mb_strtoupper(mb_substr($limpia, 0, 1)).mb_substr($limpia, 1);
        }

        // «p.m.» al final de una frase protegida deja «p.m..»: un punto basta.
        return trim((string) preg_replace('/\.{2,}/u', '.', str_replace('§', '.', implode(' ', $frases))));
    }

    /**
     * La fecha y la hora EFECTIVAS de la cortesía: lo que trajo el modelo si
     * vale; si no, lo que dijo la persona hoy; si no, lo que la conversación
     * está recogiendo para una visita aún sin registrar. Se resuelve UNA vez, antes de la invariante de promesas, y la
     * invariante y la herramienta usan los mismos valores: antes la invariante
     * decidía con los null del modelo y tumbaba en 422 el turno que la
     * herramienta sí habría registrado —el mismo incidente que esto venía a
     * arreglar—. Lo que el modelo resolvió bien no se pisa con una lectura
     * literal del texto, y la autoridad sigue decidiendo si vale.
     *
     * @param  array<string,mixed>  $decision
     * @return array<string,mixed>
     */
    private function conCortesiaDelTexto(MarketingConversation $conversation, MarketingMessage $message, array $decision): array
    {
        if (! in_array(SalesIntents::TOOL_COURTESY_REQUEST, (array) ($decision['tools_requested'] ?? []), true)
            || ($decision['courtesy_action'] ?? 'request') === 'cancel') {
            return $decision;
        }
        /*
         * Sólo lo que la conversación está RECOGIENDO: el día o la hora que la
         * persona ya dio para una visita que todavía no se registró. Un
         * objetivo ya SOLICITADO es el hueco registrado y no caduca: rellenar
         * con él registraba a las 18:00 del jueves a quien sólo dijo «quiero
         * volver a ir el jueves», o reescribía el viernes que la persona acababa
         * de rechazar con «el viernes no puedo, mejor el miércoles».
         */
        $objetivo = $this->memoryService->load($conversation)->activeGoal();
        $recogido = ($objetivo['kind'] ?? null) === ConversationMemoryService::GOAL_COURTESY
            && ($objetivo['status'] ?? null) === ConversationMemoryService::GOAL_COLLECTING
            ? (array) ($objetivo['data'] ?? [])
            : [];
        // La aclaración de a. m./p. m. en curso sobre una visita ya solicitada: su día es el recogido.
        if ($recogido === [] && ($objetivo['kind'] ?? null) === ConversationMemoryService::GOAL_COURTESY
            && isset($objetivo['data']['pending_hour']['date'])) {
            $recogido = ['date' => (string) $objetivo['data']['pending_hour']['date']];
        }
        /*
         * El texto sólo cuenta si se lee SIN DUDAS: una negación, una
         * alternativa, una corrección, un rango o una pregunta hacen que no se
         * registre nada con él, y se pregunta. Registrar el día equivocado
         * manda al equipo a preparar una visita que nadie pidió; no registrar
         * sólo cuesta una pregunta más. Y si el texto NOMBRA un día o una hora
         * que no se pudo leer sin dudas, tampoco se rellena ese dato con lo
         * recogido: la persona acaba de decir otra cosa.
         */
        $body = (string) $message->body;
        $delTexto = CourtesyAuthority::textoSinDudas($body);
        $menciones = CourtesyAuthority::mencionesEn($body);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($decision['courtesy_date'] ?? '')) !== 1) {
            $decision['courtesy_date'] = ($delTexto ? CourtesyAuthority::fechaDesdeTexto($body) : null)
                ?? ($menciones['fechas'] === [] ? ($recogido['date'] ?? null) : null);
        }
        if (CourtesyAuthority::minutosDe($decision['courtesy_time'] ?? null) === null) {
            $decision['courtesy_time'] = ($delTexto ? CourtesyAuthority::horaDesdeTexto($body) : null)
                ?? ($menciones['horas'] === [] ? ($recogido['time'] ?? null) : null);
        }

        return $decision;
    }

    /**
     * ¿El texto que sale lleva TODOS los enlaces de la app? Se mira el texto
     * final y no qué guarda lo tocó: la política, la guarda de cortesía o la
     * de servicios pueden retirar justo la frase donde se pegaron.
     */
    private static function llevaLosEnlaces(string $texto): bool
    {
        if (preg_match_all('#https?://\S+#u', MobileAppCatalog::linksInline(), $m) < 1) {
            return str_contains($texto, MobileAppCatalog::linksInline());
        }
        foreach ($m[0] as $url) {
            if (! str_contains($texto, rtrim($url, '.,;:!?)'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * La frase HONESTA sobre una visita que existe: «tu visita quedó
     * solicitada», «quedó registrada tu solicitud de visita». Nombra la
     * visita (o la solicitud DE visita), nunca una «solicitud» cualquiera.
     */
    private const RECUERDO_HONESTO = '/\b(tu|la|su)\s+(visita|cita)(\s+de\s+cortesia)?\s+(ya\s+)?(quedo|queda|esta|sigue)\s+(solicitada|registrada|pendiente|anotada)\b'
        .'|\b(quedo|queda|esta)\s+(solicitada|registrada|anotada)\s+(tu|la|su)\s+(visita|cita|solicitud\s+de\s+(visita|cortesia))\b'
        .'|\b(tu|la|su)\s+solicitud\s+de\s+(visita|cortesia)\s+(ya\s+)?(quedo|queda|esta|sigue)\s+(registrada|solicitada|pendiente|anotada)\b/u';

    /** Lo que, pegado a la frase honesta, la convierte en otra constancia: «y escalada», «y el caso de tu cobro», «de cambio». */
    private const MAS_QUE_EL_RECUERDO = '/\b(escalad|radicad|reportad|marcad|anotad|registrad|solicitad|abiert)\w*|\b(cambio|cambiar\w*|mover\w*|cancel\w*|reprogram\w*|caso|reclamo|reporte|revision|peticion|cobro|pago)\b|\b(y|e)\s+(la|el|lo|las|los)\s+de\b/u';

    /**
     * ¿Toda constancia de efecto durable del borrador es el recuerdo honesto
     * de una visita que sigue viva? Oración a oración: cada una que la
     * invariante vea como constancia tiene que ser la frase honesta sobre un
     * compromiso del lead que aún no pasó, con SU día y SU hora si los nombra
     * (todos los que nombre), y sin nada más coordinado. Lo demás sigue
     * necesitando autoridad: «tu visita quedó solicitada. Lo dejo escalado al
     * equipo» es una promesa.
     *
     * @param  array<int,array<string,mixed>>  $compromisos
     */
    private function soloRecuerdaLaVisita(string $texto, array $compromisos): bool
    {
        $vivos = array_values(array_filter($compromisos, fn (array $c) => ! ($c['past'] ?? false)));
        if ($vivos === []) {
            return false;
        }

        $alguna = false;
        foreach (self::oracionesProtegidas(SalesAgentDecisionSchema::normalize($texto)) as $frase) {
            if ($this->promises->efectoDurableEn($frase) === null) {
                continue;
            }
            if (preg_match(self::RECUERDO_HONESTO, $frase) !== 1) {
                return false;
            }
            $resto = (string) preg_replace(self::RECUERDO_HONESTO, ' ', $frase);
            if (preg_match(self::MAS_QUE_EL_RECUERDO, $resto) === 1 || $this->promises->efectoDurableEn($resto) !== null) {
                return false;
            }
            if (! $this->casaConAlguno(CourtesyAuthority::mencionesEn($frase), $vivos)) {
                return false;
            }
            $alguna = true;
        }

        return $alguna;
    }

    /**
     * Las oraciones de un texto sin partir «a. m.» ni «p. m.»: cortar por el
     * punto de «p.» dejaba «…a las 7:00 p.» por un lado y «m. Trae ropa
     * cómoda» por otro, y la hora se leía de la mañana.
     *
     * @return string[]
     */
    private static function oracionesProtegidas(string $texto): array
    {
        return array_values(array_filter(
            preg_split('/(?<=[.!?;])(?<!\b[aApP]\.)\s+|\n+/u', $texto) ?: [],
            fn (string $f) => trim($f) !== '',
        ));
    }

    /**
     * ¿Lo que un texto nombra de fecha y hora casa ENTERO con algún
     * compromiso? Toda fecha que nombre tiene que ser la suya —una que no se
     * puede resolver no casa con nada— y toda hora tiene que tener, entre sus
     * lecturas, la del compromiso. Sin fecha ni hora nombradas, casa.
     *
     * @param  array{fechas: array<int,?string>, horas: array<int,array<int,string>>}  $menciones
     * @param  array<int,array<string,mixed>>  $compromisos
     */
    private function casaConAlguno(array $menciones, array $compromisos): bool
    {
        foreach ($compromisos as $c) {
            $casa = true;
            foreach ($menciones['fechas'] as $f) {
                $casa = $casa && $f !== null && $f === $c['date'];
            }
            foreach ($menciones['horas'] as $lecturas) {
                $casa = $casa && in_array($c['time'], $lecturas, true);
            }
            if ($casa) {
                return true;
            }
        }

        return false;
    }

    /** La violación de un turno de memoria que da un día, una hora o un estado que no son los del compromiso. */
    public const VIOLACION_MEMORIA_DATO = 'memory_turn_wrong_commitment';

    /**
     * ¿El borrador de un turno de memoria da un día, una hora o un estado que
     * no son los de un compromiso del lead? Se leen TODAS las fechas y horas
     * que nombra (no se elige ni se descarta nada: una fecha de más, una
     * negación o una cláusula sobre el horario no lo vuelven un comodín) y
     * tienen que casar con un mismo compromiso. Si el borrador dice que la
     * visita está confirmada, el compromiso tiene que estarlo. Un compromiso
     * que ya pasó sólo vale si el borrador habla en pasado («era», «estaba»).
     * Sin fecha ni hora nombradas no hay nada que contradecir, salvo que
     * afirme una confirmación que no existe.
     */
    private function contradiceLosCompromisos(MarketingConversation $conversation, string $texto): bool
    {
        $menciones = CourtesyAuthority::mencionesEn($texto);
        $afirmaConfirmada = $this->contentGuard->courtesyConfirmationIn($texto) !== null;
        if ($menciones['fechas'] === [] && $menciones['horas'] === [] && ! $afirmaConfirmada) {
            return false;
        }
        $lead = $conversation->lead;
        $compromisos = $lead !== null ? $this->courtesy->commitmentsForLead($lead) : [];
        $enPasado = preg_match('/\b(era|estaba|fue|tenias)\b/u', SalesAgentDecisionSchema::normalize($texto)) === 1;

        $candidatos = array_values(array_filter(
            $compromisos,
            fn (array $c) => (! $c['past'] || $enPasado) && (! $afirmaConfirmada || $c['status'] === 'confirmed'),
        ));

        return ! $this->casaConAlguno($menciones, $candidatos);
    }

    /**
     * El respaldo de «quiero información», armado con la ficha del gimnasio.
     *
     * Quién somos, qué ofrecemos, dónde estamos, cuándo abrimos y qué clases
     * hay: cada pieza sale de la base de conocimiento o del CRM y falta la
     * que no exista. Cerraba con un menú («planes, horarios o cómo empezar»)
     * y eso suena a máquina; ahora cierra con UNA pregunta abierta, que sigue
     * sin verbo de ofrecimiento para no pisar la oferta viva de la memoria.
     * Cumple la política por construcción: los hechos son los mismos que se
     * exigen.
     */
    private function respuestaConHechos(?int $tope, ?string $tono): ?string
    {
        /*
         * La apertura y el cierre son de Laravel: con «profesional», de usted
         * (H4-9, T-4). Las piezas de en medio son de la base de datos y no se
         * reescriben; si tutean, lo anota la última red (`antesDeEnviar()`).
         */
        [$apertura, $cierre] = UltronFormalReplies::aplica($tono)
            ? [UltronFormalReplies::FICHA_APERTURA, UltronFormalReplies::FICHA_CIERRE]
            : ['Con gusto te cuento.', '¿Qué te cuento más a fondo: los planes, las clases o cómo empezar?'];
        $piezas = ['business_identity' => null, 'gym_info' => null, 'location' => null, 'schedule' => null];
        foreach ($this->knowledge->activeItems() as $item) {
            /*
             * Sin teléfonos: la ficha de ubicación de producción trae el
             * número de contacto, y el guard de salida lee siete cifras
             * seguidas como un precio inventado. Este respaldo se bloqueó
             * entero por eso en una prueba física y salió el último recurso.
             */
            $c = self::sinTelefonos(trim((string) $item->content));
            if ($c !== '' && array_key_exists($item->category, $piezas) && $piezas[$item->category] === null) {
                $piezas[$item->category] = $c;
            }
        }
        $partes = array_values(array_filter($piezas));
        $clases = $this->nombresDeClases();
        if ($partes === [] && $clases === []) {
            return null;
        }
        if ($clases !== []) {
            $partes[] = 'Nuestras clases son '.$this->enumerar($clases).'.';
        }

        if ($tope !== null) {
            // Con el tope publicado, cada pieza de la ficha es un segmento entero (D-5): obligatorias la apertura y la pregunta.
            return UltronReplyFitter::pieces([$apertura, ...$partes, $cierre], $tope);
        }

        return $apertura.' '.implode(' ', $partes).' '.$cierre;
    }

    /**
     * Retira las oraciones que afirman una clase, disciplina o instalación que
     * el gimnasio no tiene.
     *
     * Se quita la oración entera, no se reescribe: reescribir sería inventar
     * otro servicio. Si no queda nada, sale la verdad con lo que sí hay
     * registrado, en lugar del respaldo genérico: la persona preguntó por una
     * clase y merece una respuesta sobre clases.
     */
    /**
     * @param  string[]  $hechos  la ficha del gimnasio y los nombres de sus clases
     * @param  Plan|null  $plan  el plan de este turno, por si la oración retirada se llevaba su precio
     */
    private function sinServiciosInventados(MarketingConversation $conversation, string $respuesta, MarketingAiAction $action, array $hechos, ?Plan $plan, ?string $tono): string
    {
        $ofrecido = $this->loQueOfrecemos($hechos);
        if ($this->style->inventedServiceIn($respuesta, $ofrecido) === null) {
            return $respuesta;
        }

        $retiradas = [];
        $limpias = [];
        foreach ($this->oraciones($respuesta) as $pieza) {
            if ($this->style->inventedServiceIn($pieza[0], $ofrecido) !== null) {
                $retiradas[] = trim($pieza[0]);

                continue;
            }
            $limpias[] = $pieza;
        }

        /*
         * Lo que queda tiene que AFIRMAR algo. «Nuestras clases son:» con la
         * lista retirada, o «¿Cuál prefieres?» a secas, no son un mensaje:
         * son la coletilla de uno que ya no existe. En ese caso sale la
         * verdad con las clases reales, y la pregunta final se conserva.
         *
         * Y si la oración retirada era la que traía el precio que la persona
         * preguntó («las clases de yoga están incluidas en el Plan Mensual,
         * que cuesta $80.000»), el precio del plan de este turno se afirma
         * igual: la clase no existe, el precio sí.
         */
        // Sin `\p{L}`: el PCRE de producción no lo compila.
        $esPregunta = fn (array $p) => str_ends_with(trim($p[0]), '?');
        $declara = array_filter($limpias, fn (array $p) => preg_match('/[A-Za-zÁÉÍÓÚÑáéíóúñ]/u', $p[0]) === 1 && preg_match('/[?:]\s*$/u', trim($p[0])) !== 1);
        $precioRetirado = $plan !== null
            && array_filter($retiradas, fn (string $r) => str_contains($r, '$')) !== []
            && ! array_filter($limpias, fn (array $p) => str_contains($p[0], '$'));

        if ($declara === [] || $precioRetirado) {
            $cuerpo = array_map(fn (array $p) => trim($p[0]), array_values(array_filter($limpias, fn (array $p) => isset($declara[array_search($p, $limpias, true)]))));
            if ($cuerpo === []) {
                $cuerpo[] = $this->loQueSiTenemos($tono);
            }
            if ($precioRetirado) {
                $cuerpo[] = 'El '.trim((string) $plan->name).' cuesta '.$this->replies->formatCop((float) $plan->price).'.';
            }
            $preguntas = array_map(fn (array $p) => trim($p[0]), array_filter($limpias, $esPregunta));
            $limpio = trim(implode(' ', $cuerpo).' '.implode(' ', $preguntas));
        } else {
            $salida = '';
            foreach ($limpias as $i => [$texto, $sep]) {
                $salida .= $texto;
                if ($i < count($limpias) - 1) {
                    $salida .= $sep !== '' ? $sep : ' ';
                }
            }
            $limpio = trim($salida);
        }

        ChannelLog::warning('ultron.commit.invented_service_dropped', [
            'conversation_id' => (int) $conversation->id,
            'frases_retiradas' => $retiradas,
            'quedo_sin_afirmacion' => $declara === [],
            'precio_repuesto' => $precioRetirado,
        ]);
        $meta = is_array($action->metadata) ? $action->metadata : [];
        $meta['invented_service_dropped'] = $retiradas;
        $action->forceFill(['metadata' => $meta])->save();

        return $limpio;
    }

    /**
     * El texto partido en oraciones, cada una con el separador que la seguía,
     * para volver a unirlas tal cual tras retirar una.
     *
     * @return array<int, array{0:string, 1:string}>
     */
    private function oraciones(string $texto): array
    {
        $trozos = preg_split('/('.ComposerStyleGuard::SEPARADOR_DE_ORACIONES.')/u', trim($texto), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $piezas = [];
        for ($i = 0; $i < count($trozos); $i += 2) {
            if (trim($trozos[$i]) === '') {
                continue;
            }
            $piezas[] = [$trozos[$i], $trozos[$i + 1] ?? ''];
        }

        return $piezas;
    }

    /**
     * Lo que el gimnasio SÍ ofrece, para medir el borrador: los hechos de la
     * ficha más los tipos de las clases activas (el nombre ya va en los hechos).
     *
     * @return string[]
     */
    private function loQueOfrecemos(array $hechos): array
    {
        $ofrecido = $hechos;
        foreach ((array) ($this->gym->forPrompt()['classes'] ?? []) as $clase) {
            if (is_array($clase) && ! empty($clase['type'])) {
                $ofrecido[] = (string) $clase['type'];
            }
        }

        return $ofrecido;
    }

    /** La verdad sobre clases cuando el borrador entero era una clase que no existe. */
    private function loQueSiTenemos(?string $tono): string
    {
        $clases = $this->nombresDeClases();
        if ($clases === []) {
            return (string) UltronFormalReplies::segun($tono, 'No tengo esa información confirmada en este momento, pero puedo ayudarte con lo que sí tenemos registrado.');
        }

        return 'Esa clase no la tengo confirmada en mi información. Lo que sí tenemos registrado es '.$this->enumerar($clases).'.';
    }

    /**
     * Nombres de las clases activas, una vez cada uno: una clase con tres
     * horarios es una clase.
     *
     * @return string[]
     */
    private function nombresDeClases(): array
    {
        $nombres = [];
        foreach ((array) ($this->gym->forPrompt()['classes'] ?? []) as $clase) {
            if (is_array($clase) && ! empty($clase['name'])) {
                $nombres[] = (string) $clase['name'];
            }
        }

        return array_values(array_unique($nombres));
    }

    /**
     * «A, B y C», con la «e» que pide el español delante de un nombre que
     * empieza por i: «IRON PARTY, IRON POWERFLOW e IRON STRENGTH».
     *
     * @param  string[]  $cosas
     */
    private function enumerar(array $cosas): string
    {
        if (count($cosas) <= 1) {
            return (string) ($cosas[0] ?? '');
        }
        $ultimo = array_pop($cosas);
        $nexo = preg_match('/^h?i(?![aeo])/iu', $ultimo) === 1 ? ' e ' : ' y ';

        return implode(', ', $cosas).$nexo.$ultimo;
    }

    /**
     * Retira las frases que especulan sobre por qué un precio cambió.
     *
     * Se quita la oración entera, no se reescribe: reescribir sería inventar
     * otra explicación. Si el mensaje se queda vacío, sale el respaldo de la
     * intención; si sigue habiendo texto, sale lo que queda.
     */
    private function sinExcusasDePrecio(MarketingConversation $conversation, string $respuesta, MarketingAiAction $action, string $intent, ?string $tono, bool $studio = false): string
    {
        if ($this->style->priceExcuseIn($respuesta) === null) {
            return $respuesta;
        }

        $piezas = $this->oraciones($respuesta);
        $limpias = array_values(array_filter($piezas, fn (array $p) => $this->style->priceExcuseIn($p[0]) === null));

        $salida = '';
        foreach ($limpias as $i => [$texto, $sep]) {
            $salida .= $texto;
            if ($i < count($limpias) - 1) {
                $salida .= $sep !== '' ? $sep : ' ';
            }
        }
        $limpio = trim($salida);

        ChannelLog::warning('ultron.commit.price_excuse_dropped', [
            'conversation_id' => (int) $conversation->id,
            'frases_retiradas' => count($piezas) - count($limpias),
            'quedo_vacio' => $limpio === '',
        ]);
        $meta = is_array($action->metadata) ? $action->metadata : [];
        $meta['price_excuse_dropped'] = count($piezas) - count($limpias);
        $action->forceFill(['metadata' => $meta])->save();

        // Un mensaje vacío no es un mensaje: sale el respaldo de la intención.
        if ($limpio === '') {
            $ultimo = $this->ultimoRecurso($conversation, $intent, null, $tono);
            // Y es texto del servidor (correcciones, C4 b; solo con versión del Studio).
            if ($studio && $ultimo !== null) {
                $this->anotarTextoDelServidor($action, UltronReplyOrigin::SERVER_PRICE_EXCUSE);
            }

            return $ultimo ?? $respuesta;
        }

        return $limpio;
    }

    private function ultimoRecurso(MarketingConversation $conversation, string $intent, ?int $tope, ?string $tono): ?string
    {
        $previas = $this->previousMachineReplies($conversation);
        // Con «profesional», cada variante de usted (H4-9, T-4); con cualquier otro tono, las de hoy.
        $variantes = array_map(fn (string $v): string => (string) UltronFormalReplies::segun($tono, $v), $this->replies->lastResorts($intent));

        /*
         * Con el tope publicado (D-5): solo las variantes que caben. Si no
         * cabe ninguna, la más corta de las seguras: nunca un turno mudo.
         */
        if ($tope !== null) {
            $caben = array_values(array_filter($variantes, fn (string $v) => UltronReplyFitter::fits($v, $tope)));
            if ($caben === []) {
                $seguras = array_values(array_filter($variantes, fn (string $v) => $this->contentGuard->inspect($v, MarketingMessage::SENDER_AI, false)['safe']));
                usort($seguras, fn (string $a, string $b) => UltronReplyFitter::measure($a) <=> UltronReplyFitter::measure($b));

                return $seguras[0] ?? null;
            }
            $variantes = $caben;
        }
        $seguras = [];

        foreach ($variantes as $v) {
            if (! $this->contentGuard->inspect($v, MarketingMessage::SENDER_AI, false)['safe']) {
                ChannelLog::warning('ultron.commit.last_resort_blocked', [
                    'conversation_id' => (int) $conversation->id, 'intent' => $intent,
                ]);

                continue;
            }
            $seguras[] = $v;

            if ($this->novelty->nearDuplicateOf($v, $previas) === null) {
                return $v;
            }
        }

        // Todas dichas ya: se repite la más mínima antes que callar.
        return $seguras === [] ? null : end($seguras);
    }

    /**
     * El respaldo que corresponde a la intención cuando el borrador se
     * descartó por la política: bienvenida para el saludo puro, la ficha
     * real para «quiero información», y el último recurso para el resto
     * (las objeciones y los planes ya tienen su sustituto específico más
     * abajo en la cadena).
     *
     * Con la versión del Studio aplicada (apartado 4 del cierre V2): el
     * texto, ajustado al tope si lo hay; la pregunta de precios recibe los
     * precios (D-6) y la de horario, el horario ajustado (plan §3.2), en vez
     * del último recurso, que no contesta a ninguna de las dos.
     *
     * Tras un descarte por REGISTRO (`$porRegistro`; G3 del lead, punto 9 y
     * m-7 del revisor): la intención sin un respaldo más específico recibe su
     * texto curado de usted ({@see textoCuradoTrasElRegistro()}) en vez del
     * último recurso genérico, que es de usted pero no contesta («Quiero bajar
     * de peso» → «…¿en qué le ayudo hoy?»). El descarte por longitud sigue
     * como está desplegado.
     *
     * @param  array<string,mixed>  $policy
     * @param  array{studio:bool,tope:?int,tono:?string}  $turno
     * @param  array{texto:string,esqueleto:string,planes:array<int,string>,desde:int,soltadas:int}|null  $precios
     */
    private function respaldoPorIntencion(MarketingConversation $conversation, string $intent, array $policy, array $turno, ?array $precios, string $inbound, bool $porRegistro): ?string
    {
        // Toda salida de máquina pasa por el guard, también la de Laravel:
        // por una que no pasaba salieron dos ofertas de traspaso.
        $seguro = fn (?string $texto): ?string => $texto !== null && trim($texto) !== ''
            && $this->contentGuard->inspect($texto, MarketingMessage::SENDER_AI, false)['safe'] ? $texto : null;
        $tope = $turno['tope'];
        $tono = $turno['tono'] ?? null;
        $alTope = fn (?string $texto): ?string => $texto === null || $tope === null ? $texto : UltronReplyFitter::curated($texto, $tope);

        if ($policy['reception_mode'] ?? false) {
            return $seguro($alTope($this->saludoDeBienvenida($conversation, $tono))) ?? $this->ultimoRecurso($conversation, $intent, $tope, $tono);
        }
        if ($policy['memory_mode'] ?? false) {
            return $seguro($alTope($this->respaldoDeMemoria($conversation, $tono))) ?? $this->ultimoRecurso($conversation, $intent, $tope, $tono);
        }
        $curado = fn (): ?string => $porRegistro ? $this->textoCuradoTrasElRegistro($conversation, $intent, $policy, $turno, $inbound) : null;
        if ($intent === SalesIntents::GENERAL_INFO) {
            /*
             * IM-OC-1 (b) también en esta rama (02-12-2026, turno 3 de la canaria #991): el revisor aprobó, el borrador
             * no cupo en el tope tras dos reescrituras y la política lo descartó; a quien pregunta cómo empezar le salía
             * la ficha, porque el proceso escrito solo estaba en el otro respaldo ({@see respaldoSemantico()}). Es el
             * mismo texto aprobado, de usted, ajustado al tope y por el guard; si no pasa, la ficha, como hoy.
             */
            if (($turno['studio'] ?? false) === true && $this->preguntaComoEmpezar($conversation, $inbound, enLaPolitica: true)
                && ($proceso = $seguro($alTope(UltronFormalReplies::segun($tono, $this->replies->paymentPendingReply())))) !== null) {
                return $proceso;
            }

            return $seguro($this->respuestaConHechos($tope, $tono)) ?? $curado() ?? $this->ultimoRecurso($conversation, $intent, $tope, $tono);
        }
        if ($precios !== null && $intent === SalesIntents::PRICING_QUESTION
            && $this->contentGuard->inspect($precios['esqueleto'], MarketingMessage::SENDER_AI, false)['safe']) {
            return $precios['texto'];
        }
        if ($tope !== null && $intent === SalesIntents::SCHEDULE_QUESTION) {
            $horario = self::textoDeLaIntencion($tono, SalesIntents::SCHEDULE_QUESTION, $this->replies->replyFor(SalesIntents::SCHEDULE_QUESTION));
            $ajustado = $horario === null ? null : UltronReplyFitter::schedule($horario, $tope, $inbound);
            if (($deHorario = $seguro($ajustado)) !== null) {
                return $deHorario;
            }
        }

        return $curado() ?? $this->ultimoRecurso($conversation, $intent, $tope, $tono);
    }

    /**
     * EL TEXTO CURADO DE LA INTENCIÓN TRAS UN DESCARTE POR REGISTRO (G3 del
     * lead). El mismo que arma `safeFallback()` —{@see textoDeLaIntencion()}
     * sobre `replyFor()`, de usted con «profesional»— y con las MISMAS
     * comprobaciones que ese camino le hace: ajustado al tope (el horario con
     * su orden, `schedule`; el resto con la regla de los curados), el guard,
     * la antirrepetición; y además medido con `violations()`, como el
     * sustituto de planes. Null si no pasa alguna: entonces, el último recurso.
     *
     * Lo que `safeFallback()` hace con este texto y este camino NO hace: en
     * las cinco intenciones sensibles levanta la marca para el equipo, porque
     * el texto la promete («lo dejo marcado…»). Aquí la promesa solo sale si
     * la marca ya está puesta —la pone la revisión que el guardarraíl añade a
     * toda intención sensible—; si no lo estuviera, null: no se promete lo
     * que este camino no garantiza.
     *
     * @param  array<string,mixed>  $policy
     * @param  array{studio:bool,tope:?int,tono:?string}  $turno
     */
    private function textoCuradoTrasElRegistro(MarketingConversation $conversation, string $intent, array $policy, array $turno, string $inbound): ?string
    {
        if (StaffReviewAuthority::motivoDeIntencion($intent) !== null && ! (bool) $conversation->staff_review_pending) {
            return null;
        }
        $texto = self::textoDeLaIntencion($turno['tono'], $intent, $this->replies->replyFor($intent, ['lead' => $conversation->lead, 'channel' => $conversation->channel]));
        if ($texto === null || trim($texto) === '') {
            return null;
        }
        if ($turno['tope'] !== null) {
            $texto = $intent === SalesIntents::SCHEDULE_QUESTION
                ? UltronReplyFitter::schedule($texto, $turno['tope'], $inbound)
                : UltronReplyFitter::curated($texto, $turno['tope']);
            if ($texto === null) {
                return null;
            }
        }
        if (! $this->contentGuard->inspect($texto, MarketingMessage::SENDER_AI, false)['safe']
            || $this->novelty->nearDuplicateOf($texto, $this->previousMachineReplies($conversation)) !== null
            || CommercialTurnPolicy::violations($texto, $policy, $this->knowledge->activePlans(), $this->hechosDelGimnasio(), $turno['tono']) !== []) {
            return null;
        }

        return $texto;
    }

    /**
     * La respuesta a «¿a qué hora era mi visita?» cuando el modelo no la dio
     * o la dio vendiendo: el compromiso vivo del lead, venga de la
     * conversación que venga, con la verdad de su estado. Confirmada, se dice
     * que el equipo la confirmó; solicitada, que el equipo la revisa; si era
     * hoy y la hora ya pasó, se dice eso y no «te esperamos». No se ofrece
     * moverla ni cancelarla desde aquí: esas herramientas sólo tocan la
     * solicitud de su conversación, y prometerlo sería prometer lo que no se
     * puede cumplir. Sin compromiso, se dice que no hay y se pide el dato.
     * Sin verbos de ofrecimiento.
     */
    private function respaldoDeMemoria(MarketingConversation $conversation, ?string $tono): string
    {
        // Con «profesional», de usted (H4-9, T-4): los cuatro textos son de Laravel, con el día de la fila.
        return (string) UltronFormalReplies::segun($tono, $this->memoriaDeLaVisita($conversation));
    }

    /** Los cuatro textos de la memoria de la visita, tal y como se escriben hoy. */
    private function memoriaDeLaVisita(MarketingConversation $conversation): string
    {
        $lead = $conversation->lead;
        $compromisos = $lead !== null ? $this->courtesy->commitmentsForLead($lead) : [];
        // Van primero las que aún no pasaron: el primero es el que importa.
        $c = $compromisos[0] ?? null;

        if ($c === null) {
            return 'No tengo registrada una visita tuya. Dime el día y la hora que te sirven y la dejo solicitada.';
        }
        if ($c['past']) {
            return 'Tu visita estaba para el '.$c['human'].'. Si no alcanzaste a venir, dime qué otro día y hora te sirven y la dejo solicitada.';
        }
        if ($c['status'] === 'confirmed') {
            return 'Claro. El equipo ya confirmó tu visita: '.$c['human'].'. Te esperamos.';
        }

        return 'Claro. Tu visita de cortesía quedó solicitada para el '.$c['human'].'; el equipo la revisa para tenerlo todo listo.';
    }

    /**
     * Las intenciones que tienen su PROPIO texto curado y su propia marca: ni
     * la memoria ni una visita a medias las pisan con el critic caído. La
     * revisión midió «me lesioné la rodilla» contestado con «¿qué día y a qué
     * hora te queda bien?».
     */
    private const RESPALDO_PROPIO = [
        SalesIntents::MEDICAL_RISK_ESCALATION, SalesIntents::FRAUD_OR_PAYMENT_CLAIM, SalesIntents::HUMAN_REQUEST,
        SalesIntents::COMPLAINT, SalesIntents::INVOICE_REQUEST,
        SalesIntents::NOT_INTERESTED, SalesIntents::DO_NOT_CONTACT_REQUEST,
        SalesIntents::PAYMENT_LINK_REQUEST, SalesIntents::HIGH_INTENT_CLOSE, SalesIntents::PRICING_QUESTION,
        // Las objeciones y las despedidas también tienen el suyo: «lo voy a pensar» no es un día para la visita.
        ...SalesIntents::OBJECTION_INTENTS,
        SalesIntents::THANKS, SalesIntents::GOODBYE, SalesIntents::BOT_QUESTION,
    ];

    /**
     * El respaldo semántico del camino del critic caído, leído del texto
     * entrante con los MISMOS criterios que el camino normal: un saludo puro
     * recibe bienvenida; una pregunta de memoria sobre la visita, el
     * compromiso real; un fragmento de la visita a medias («mañana», «tipo
     * 7»), la visita; «quiero información», la ficha real. Null = no hay
     * respaldo específico y sigue el curado de su intención.
     *
     * @param  array{texto:string,esqueleto:string,planes:array<int,string>,desde:int,soltadas:int}|null  $precios  el respaldo de precios, solo con la versión del Studio aplicada (D-6)
     * @param  int|null  $tope  el tope publicado de este turno, si lo hay
     */
    private function respaldoSemantico(MarketingConversation $conversation, string $inbound, string $intent, ?array $precios, ?int $tope, ?string $tono, bool $studio = false): ?string
    {
        if (SalesIntents::isPureGreeting($inbound)) {
            return $this->saludoDeBienvenida($conversation, $tono);
        }
        // Antes del corte: la pregunta de precio tiene su texto propio, y con la versión aplicada ese texto da los precios (D-6).
        if ($precios !== null && $intent === SalesIntents::PRICING_QUESTION) {
            return $precios['texto'];
        }
        if (in_array($intent, self::RESPALDO_PROPIO, true)) {
            return null;
        }
        /*
         * La lista por PANORAMA va DESPUÉS de esa protección (S-4 de
         * `security`): una queja, un pago reclamado, una lesión, una factura,
         * pedir una persona o un «no me interesa» nunca la reciben, aunque el
         * texto nombre los planes. La política ya los excluye por intención
         * (G1.1); esto es la segunda red, en el orden que el respaldo semántico
         * ya tenía para la memoria y la visita.
         */
        if ($precios !== null) {
            return $precios['texto'];
        }

        $planes = $this->knowledge->activePlans();
        $memoria = $this->memoryService->load($conversation);
        $resolucion = $this->references->resolve($inbound, $memoria, $this->memoryService->sellablePlansForMemory());
        if (CommercialTurnPolicy::esTurnoDeMemoria($intent, $inbound, $planes, $resolucion)) {
            return $this->respaldoDeMemoria($conversation, $tono);
        }

        /*
         * Con la visita a medio concretar, el respaldo es la visita SÓLO si el
         * mensaje es un fragmento de la visita. Lo decide la misma política del
         * camino normal (`goal_takes_turn`) leyendo el TEXTO: una pregunta, un
         * precio, los planes o un «ya no quiero ir» se contestan como lo que
         * son. La etiqueta del modelo no cuenta aquí —lo sensible y lo del
         * dinero ya salieron arriba—, porque este camino existe justo cuando el
         * modelo falló: en producción un «mañana miércoles a 2 pm» llegó
         * etiquetado como pregunta de horario y salió el horario de apertura.
         */
        $politica = CommercialTurnPolicy::decide(
            SalesIntents::UNKNOWN,
            (string) ($conversation->commercial_phase ?? ''),
            $memoria,
            $planes,
            $resolucion,
            $inbound,
        );
        if (($politica['goal_takes_turn'] ?? false) === true && self::esFragmentoDeLaVisita($inbound)) {
            $deVisita = UltronFormalReplies::segun($tono, CommercialTurnPolicy::courtesyReply($politica));
            if ($deVisita !== null) {
                return $deVisita;
            }
        }
        /*
         * IM-OC-1 (b): con la versión del Studio, a quien pregunta cómo empezar
         * (la regla estricta del resolutor y una intención de empezar), el proceso comercial que ya
         * está escrito y aprobado de usted ({@see SalesConversationReplyService::paymentPendingReply()}:
         * la app, el pago y el gimnasio); no la ficha. Pasa por la medida y el
         * guard de {@see safeFallback()} como cualquier otro.
         */
        if ($studio && $intent === SalesIntents::GENERAL_INFO && $this->esComoEmpezar($inbound, $resolucion)) {
            return UltronFormalReplies::segun($tono, $this->replies->paymentPendingReply());
        }
        if ($intent === SalesIntents::GENERAL_INFO) {
            return $this->respuestaConHechos($tope, $tono);
        }

        return null;
    }

    /**
     * ¿El entrante pregunta cómo EMPEZAR? La regla estricta del resolutor
     * ({@see ReferenceResolver::HOW_TO_START}, con su negación) y, además,
     * una intención de empezar ({@see self::INTENCION_DE_EMPEZAR}): «¿Cómo
     * hago para cancelar?» es `how_to_start` para el resolutor y no pide el
     * proceso de inscripción. Y las otras formas de pedirlo ({@see esComoEmpezar()}).
     * Solo para los respaldos: `HOW_TO_START` no cambia.
     *
     * @param  bool  $enLaPolitica  la rama de la política ({@see esComoEmpezar()})
     */
    private function preguntaComoEmpezar(MarketingConversation $conversation, string $inbound, bool $enLaPolitica = false): bool
    {
        $resolucion = $this->references->resolve($inbound, $this->memoryService->load($conversation), $this->memoryService->sellablePlansForMemory());

        return $this->esComoEmpezar($inbound, $resolucion, $enLaPolitica);
    }

    /**
     * Empezar, comenzar, iniciar, inscribirse, registrarse (solo de uno mismo y en presente: «¿cómo hago para registrar
     * mi pago?» o «me registré» no son empezar), afiliarse, matricularse, unirse, arrancar, anotarse o hacerse socio
     * (sin tildes, como `normalize()`).
     */
    private const INTENCION_DE_EMPEZAR = '/\b(empez|empiez|empec|comenz|comienz|comenc|inici|inscrib|inscripc|registrarme|registrarse|registrarnos|me registro\b|afili|matricul|unirme|unirse|me uno|arranc|anotarme|me anoto|ser socio|ser socia|ser miembro|hacerme socio|hacerme socia|hacerme miembro)/u';

    /**
     * ¿Pregunta cómo empezar? (IM-OC-1 (b).) Con la regla estricta del resolutor (`HOW_TO_START`, con su negación), como
     * hasta ahora: si además lleva una intención de empezar. Y desde el 02-12-2026 (turno 3 de la canaria #991), las
     * formas que esa regla no tiene ({@see ReferenceResolver::pideEmpezarConOtraForma()}: «¿cómo puedo inscribirme?»,
     * «quiero registrarme», «quiero comenzar a entrenar»…), solo donde ella habría ganado: si el resolutor no se quedó
     * antes en un precio, un «mándamelo», una persona pedida o rechazada, ni eligió o rechazó un plan; si el entrante no
     * nombra un plan vendible, que tiene su respaldo (IM-OC-1 (a)), como hoy; y si no pregunta o pide otra cosa
     * ({@see ReferenceResolver::preguntaPorOtraCosa()}: precios, horarios, qué plan, otro trámite, la app, una lesión,
     * quien ya se inscribió, una clase o una persona).
     *
     * @param  array<string,mixed>  $resolucion  la del resolutor sobre este entrante
     * @param  bool  $enLaPolitica  la rama de la política ({@see respaldoPorIntencion()}), donde hasta el 02-12 salía siempre
     *                              la ficha: ahí también la regla estricta pasa por `preguntaPorOtraCosa()`. En el respaldo
     *                              ({@see respaldoSemantico()}) y en la guarda del dato de un plan, la regla estricta queda
     *                              exactamente como estaba (cierre de la revisión, B-1: lo que ya contestaba no cambia).
     */
    private function esComoEmpezar(string $inbound, array $resolucion, bool $enLaPolitica = false): bool
    {
        return match ($resolucion['type'] ?? null) {
            ReferenceResolver::HOW_TO_START => preg_match(self::INTENCION_DE_EMPEZAR, SalesAgentDecisionSchema::normalize($inbound)) === 1
                && (! $enLaPolitica || ! $this->references->preguntaPorOtraCosa($inbound)),
            ReferenceResolver::NONE, ReferenceResolver::MORE_INFO => $this->references->pideEmpezarConOtraForma($inbound)
                && CommercialTurnPolicy::plansNamedIn($inbound, $this->knowledge->activePlans()) === [],
            default => false,
        };
    }

    /**
     * EL DATO DE UN PLAN CONCRETO (IM-OC-1 (a)), con la forma del respaldo de
     * precios ({@see respaldoDePrecios()}) para que {@see safeFallback()} lo
     * trate igual: el guard sobre su ESQUELETO (con marcadores, sin cifras) y
     * la memoria de lo entregado. Solo si el ENTRANTE nombra exactamente UN
     * plan vendible ({@see CommercialTurnPolicy::plansNamedIn()}; nunca el
     * plan en foco ni una referencia pendiente) y es el que la política exige
     * (`hard_required_plan`), sin rechazo ni veto; y nunca en un turno de
     * memoria ni con un fragmento de la visita a medias (esos tienen su
     * respaldo). Los beneficios, con el lector estricto del c9. Las piezas son las que
     * ya escribe el motor: el precio con dueño de la realineación, la duración
     * de la lista fija, «Incluye…» y la cola de {@see CommercialTurnPolicy::planReply()}
     * (de usted con «profesional»). Con tope, se sueltan los beneficios y
     * después la pregunta; si ni así cabe, null y sale la ficha, como hoy.
     *
     * @return array{texto:string,esqueleto:string,planes:array<int,string>,desde:int,soltadas:int,tope_de_lista:bool}|null
     */
    private function respaldoDeUnPlan(MarketingConversation $conversation, string $inbound, ?int $tope, ?string $tono): ?array
    {
        $planes = $this->knowledge->activePlans();
        $memoria = $this->memoryService->load($conversation);
        $resolucion = $this->references->resolve($inbound, $memoria, $this->memoryService->sellablePlansForMemory());
        // Solo el plan que el ENTRANTE nombra, exactamente uno: nunca el plan en foco ni una referencia pendiente.
        $nombrados = array_values(array_unique(CommercialTurnPolicy::plansNamedIn($inbound, $planes)));
        if (count($nombrados) !== 1 || CommercialTurnPolicy::esTurnoDeMemoria(SalesIntents::GENERAL_INFO, $inbound, $planes, $resolucion)) {
            return null;
        }
        $politica = CommercialTurnPolicy::decide(SalesIntents::GENERAL_INFO, (string) ($conversation->commercial_phase ?? ''), $memoria, $planes, $resolucion, $inbound);
        if (($politica['goal_takes_turn'] ?? false) === true && self::esFragmentoDeLaVisita($inbound)) {
            return null;
        }
        // Ni un plan que la persona RECHAZA («No me interesa el Plan Mensual…»): el nombrado tiene que ser el que la política exige, sin rechazo ni veto.
        $id = (int) $nombrados[0];
        if (($politica['hard_required_plan'] ?? null) !== $id
            || in_array($id, array_map('intval', [...(array) ($politica['rejected_plan_ids'] ?? []), ...(array) ($politica['forbidden_plan_ids'] ?? [])]), true)) {
            return null;
        }
        $plan = Plan::query()->sellable()->find($id);
        $nombre = $plan === null ? '' : UltronPlansOverview::withoutControls(trim((string) $plan->name));
        if ($plan === null || $nombre === '') {
            return null;
        }
        /*
         * Los beneficios, con el lector ESTRICTO del catálogo c9
         * ({@see UltronCommercialCatalog::fromRows()}): un JSON roto (O-U7-1,
         * planes 2 y 4 de producción) no se trocea por comas, se queda sin
         * lectura y la frase «Incluye…» no sale.
         */
        try {
            $ficha = UltronCommercialCatalog::fromRows([$plan])['plans'][0] ?? null;
        } catch (Throwable $e) {
            ChannelLog::warning('ultron.commit.plan_fallback_unreadable', ['plan_id' => (int) $plan->id, 'error_class' => class_basename($e)]);

            return null;
        }
        if ((int) ($ficha['id'] ?? 0) !== (int) $plan->id) {
            return null;
        }

        $precio = $this->replies->formatCop((float) $plan->price);
        $duracion = (int) $plan->duration_days === 1 ? '1 día' : $this->placeholders->resolve('{{'.UltronDraftPlaceholders::DURATION.'}}', $plan);
        $articulo = preg_match('/^plan\b/iu', $nombre) === 1 ? 'El ' : '';
        $beneficios = ($ficha['benefits_available'] ?? false) === true
            ? array_values(array_filter(array_map(static fn ($b) => trim((string) $b), (array) ($ficha['benefits'] ?? []))))
            : [];
        $incluye = $beneficios === [] ? null : 'Incluye '.mb_strtolower(implode(' y ', array_slice($beneficios, 0, 2))).'.';
        $cola = trim((string) UltronFormalReplies::colaSegun($tono, ' ¿Quieres que te cuente los demás?'));
        $item = $nombre.' ('.$duracion.') cuesta '.$precio;
        $piezas = fn (string $dato, bool $conIncluye, bool $conCola): string => implode(' ', array_filter([
            $articulo.$dato.'.', $conIncluye ? $incluye : null, $conCola ? $cola : null,
        ]));
        $entero = $piezas($item, true, true);
        foreach ([[true, true], [false, true], [true, false], [false, false]] as [$conIncluye, $conCola]) {
            $texto = $piezas($item, $conIncluye, $conCola);
            if ($tope !== null && ! UltronReplyFitter::fits($texto, $tope)) {
                continue;
            }

            return [
                'texto' => $texto,
                'esqueleto' => $piezas('{{PLAN_NAME}} ({{'.UltronDraftPlaceholders::DURATION.'}}) cuesta {{PLAN_PRICE}}', $conIncluye, $conCola),
                'planes' => [(int) $plan->id => $item],
                'desde' => UltronReplyFitter::measure($entero),
                'soltadas' => $texto === $entero ? 0 : (int) (! $conIncluye && $incluye !== null) + (int) ! $conCola,
                'tope_de_lista' => false,
            ];
        }

        return null;
    }

    /**
     * ¿El mensaje es un FRAGMENTO de la visita a medias? Trae un día, una hora
     * o una franja («mañana», «tipo 7», «en la noche»), o es una respuesta
     * cortísima sin negación («sí», «ok»). «Lo voy a pensar», «no voy a ir» o
     * «me da pena» no lo son: tienen su propio texto.
     */
    private static function esFragmentoDeLaVisita(string $inbound): bool
    {
        $t = SalesAgentDecisionSchema::normalize($inbound);
        $menciones = CourtesyAuthority::mencionesEn($inbound);
        if ($menciones['fechas'] !== [] || $menciones['horas'] !== []
            || preg_match('/\b(manana|tarde|noche|mediodia|madrugada|temprano|hoy|pasado)\b/u', $t) === 1) {
            return true;
        }
        // Sin \p{…}: el PCRE de producción no lo soporta. El texto ya viene en minúsculas y sin tildes.
        $palabras = preg_split('/\s+/u', trim((string) preg_replace('/[^a-z0-9\s]/u', ' ', $t))) ?: [];

        return count(array_filter($palabras)) <= 2 && preg_match('/\b(no|nunca|ni|tampoco|nel|paso)\b/u', $t) !== 1;
    }

    /**
     * La bienvenida con el saludo de la franja real del gimnasio; la primera
     * variante que no se haya dicho en esta conversación, y si todas se
     * dijeron, la última: repetir un saludo es mejor que un menú.
     */
    private function saludoDeBienvenida(MarketingConversation $conversation, ?string $tono): string
    {
        $franja = (string) (BusinessClock::forPrompt()['greeting'] ?? '');
        // Ya saludamos en esta conversación, o ya hablamos con esta persona en
        // otra: a quien vuelve se le recibe de nuevo, no se le estrena.
        $yaSaludamos = $this->memoryService->load($conversation)->get('greeted') !== null
            || MarketingConversation::query()->where('lead_id', $conversation->lead_id)->where('id', '!=', $conversation->id)->exists();
        $previas = $this->previousMachineReplies($conversation);
        // Con «profesional», cada variante de usted (H4-9, T-4); con cualquier otro tono, las de hoy.
        $variantes = array_map(fn (string $v): string => (string) UltronFormalReplies::segun($tono, $v), $this->replies->welcomeReplies($franja, $yaSaludamos));

        foreach ($variantes as $v) {
            if ($this->novelty->nearDuplicateOf($v, $previas) === null) {
                return $v;
            }
        }

        return end($variantes) ?: $variantes[0];
    }

    // ── Apartado 4 del cierre V2: la versión, el tope y los precios ──────────

    /**
     * La versión, el tope y el tono de este turno, del `sp` firmado (D-1, D-2
     * y, desde H4-9, T-1).
     *
     * `studio`: se ofrecieron los prompts de la versión publicada. `tope`: el
     * `n` firmado, solo si es un entero del rango del compilador; uno que no
     * lo es se ignora con un aviso (el turno no se mide, que es como hoy), sin
     * el valor en el log. `tono`: el `t` firmado, solo si es un tono del
     * catálogo del compilador; uno desconocido se ignora igual (no se
     * comprueba el registro, que es como hoy), con aviso y sin el valor. Sin
     * `studio`, nada: `TURNO_LEGACY`.
     *
     * @return array{studio:bool,tope:?int,tono:?string}
     */
    private function turnoDelStudio(mixed $sp, int $conversationId): array
    {
        if (! is_array($sp) || ($sp['m'] ?? null) !== UltronPromptStamp::MODE_STUDIO) {
            return self::TURNO_LEGACY;
        }
        $tope = null;
        if (array_key_exists('n', $sp)) {
            $tope = UltronReplyFitter::cap($sp['n']);
            if ($tope === null) {
                ChannelLog::warning('ultron.commit.length_cap_invalid', [
                    'conversation_id' => $conversationId, 'type' => get_debug_type($sp['n']),
                ]);
            }
        }
        $tono = null;
        if (array_key_exists('t', $sp)) {
            $tono = is_string($sp['t']) && in_array($sp['t'], UltronPromptCompiler::TONES, true) ? $sp['t'] : null;
            if ($tono === null) {
                ChannelLog::warning('ultron.commit.tone_invalid', [
                    'conversation_id' => $conversationId, 'type' => get_debug_type($sp['t']),
                ]);
            }
        }

        return ['studio' => true, 'tope' => $tope, 'tono' => $tono];
    }

    /**
     * El texto curado de una intención en el registro del turno: con
     * «profesional», de usted (H4-9, T-4); el del horario solo cambia su
     * pregunta final, porque las líneas de en medio son de la ficha del CRM.
     * Con cualquier otro tono, el de hoy.
     */
    private static function textoDeLaIntencion(?string $tono, string $intent, ?string $texto): ?string
    {
        return $intent === SalesIntents::SCHEDULE_QUESTION
            ? UltronFormalReplies::colaSegun($tono, $texto)
            : UltronFormalReplies::segun($tono, $texto);
    }

    /**
     * ¿El mensaje pide el panorama de planes? En el camino del revisor caído
     * (H4-10, P-1), con la MISMA política que el camino normal calculada con
     * la intención del turno: la recepción, la memoria y la visita a medias
     * no son panorama.
     */
    private function pideElPanoramaEnElRespaldo(MarketingConversation $conversation, string $inbound, string $intent): bool
    {
        $memoria = $this->memoryService->load($conversation);
        $resolucion = $this->references->resolve($inbound, $memoria, $this->memoryService->sellablePlansForMemory());
        $politica = CommercialTurnPolicy::decide($intent, (string) ($conversation->commercial_phase ?? ''), $memoria, $this->knowledge->activePlans(), $resolucion, $inbound);

        return CommercialTurnPolicy::pideElPanorama($inbound, $politica, $resolucion);
    }

    /**
     * EL ÚNICO PUNTO DE CONTROL ANTES DE ENVIAR (D-5).
     *
     * Toda respuesta del commit pasa por aquí justo antes de
     * `dispatchWhatsapp` (el camino normal, la rendición y la hora de la
     * visita). Con tope, mide lo que va a salir: cada camino ya ajustó su
     * texto, así que algo que llegue pasado es un defecto nuestro y se trata
     * como tal —error en el log y el último recurso que quepa—, pero la
     * persona recibe una respuesta. Si NO hay último recurso que quepa (hoy no
     * se alcanza: el más largo mide 102 y el tope mínimo es 160), sale
     * igualmente un texto —el más corto de los últimos recursos seguros o, sin
     * ninguno, el que llegó— y la fila lo marca con `overflow: true`: «nunca
     * mudo» gana a «nunca pasado». Y deja la traza en la fila
     * (`metadata.length`, aditiva). Sin tope no hace nada y no escribe nada.
     *
     * Fuera queda el mensaje aparte del enlace de pago (`execPaymentLink()`):
     * lleva el importe y el enlace, y no se recorta.
     *
     * LA ÚLTIMA RED DEL REGISTRO (H4-9, T-4). Con «profesional», lo que va a
     * salir no debería tutear: el borrador del modelo ya pasó el detector, y
     * los textos de Laravel salen de usted. Si aun así tutea, es contenido de
     * la base de datos (la ficha del gimnasio, las líneas del horario): se
     * anota en la fila (`metadata.register.fallback_mismatch`, las marcas, sin
     * el texto) y un aviso, y sale igual. Antes un texto que tutea que un
     * turno mudo; reescribir la ficha no es de este código.
     *
     * LA RED DE LOS MARCADORES (correcciones de «regenerar antes de sustituir»,
     * C1; R-1 de seguridad e I-1 del revisor). Con versión del Studio, NINGÚN
     * MARCADOR SALE POR WHATSAPP: si lo que va a salir tiene forma de marcador
     * ({@see UltronDraftPlaceholders::looksLikeMarker()}: un `PLAN_1` mal
     * escrito en un turno con herramientas, un nombre del CRM con llaves…), va
     * el último recurso de la intención, con un aviso en el log (sin el texto)
     * y la constancia en la fila (`metadata.server_replaced`), que el informe de
     * origen cuenta como texto del servidor. Si no hubiera último recurso (hoy
     * no se alcanza), el texto sin los marcadores: antes eso que un marcador o
     * que callar. Va primero, para que el registro y la longitud miren lo que de
     * verdad sale. Sin versión del Studio no mira nada: Legacy, igual.
     *
     * EL TOPE DE LA LISTA (compilador 6, Enmienda A4-6). `$topeDelTexto` lo
     * pasa el camino normal cuando lo que llega es la respuesta con la lista
     * de planes que ya pasó su tope ({@see UltronReplyFitter::plansListCap()}):
     * se controla con ese tope. Los últimos recursos se eligen SIEMPRE con el
     * publicado, y si el texto se sustituye aquí, el sustituto se mide con él.
     * La traza (`metadata.length`) añade `list_cap` cuando se le aplicó al
     * borrador; `cap` sigue siendo el tope publicado. Sin tope publicado
     * firmado (la línea base, 320) también corre si se le aplicó el de la
     * lista (B1 de la revisión del 23-11-2026): `cap` va null, el sustituto
     * no se mide (como hoy en la línea base) y la traza se escribe igual.
     *
     * @param  array{studio:bool,tope:?int,tono:?string}  $turno
     * @param  array{action:string,from:int,dropped:int,list_cap?:int}|null  $longitud  lo que hizo el camino con el texto
     * @param  int|null  $topeDelTexto  el tope de la lista, si el texto es la respuesta con la lista que lo pasó
     */
    private function antesDeEnviar(MarketingConversation $conversation, MarketingAiAction $action, string $texto, string $intent, array $turno, ?array $longitud, ?int $topeDelTexto = null): string
    {
        $tope = $turno['tope'];
        if (($turno['studio'] ?? false) && UltronDraftPlaceholders::looksLikeMarker($texto)) {
            ChannelLog::warning('ultron.commit.marker_leak', [
                'conversation_id' => (int) $conversation->id, 'ai_action_id' => (int) $action->id, 'intent' => $intent,
            ]);
            $alternativa = $this->ultimoRecurso($conversation, $intent, $tope, $turno['tono'] ?? null);
            $desde = UltronReplyFitter::measure($texto);
            $texto = $alternativa !== null && ! UltronDraftPlaceholders::looksLikeMarker($alternativa) ? $alternativa : UltronDraftPlaceholders::withoutMarkers($texto);
            // La traza de la longitud dice que el texto se SUSTITUYÓ, con la medida del que no salió (como la rama de la política).
            $longitud = ['action' => 'replaced', 'from' => $longitud['from'] ?? $desde, 'dropped' => 0] + array_intersect_key($longitud ?? [], ['list_cap' => true]);
            // El sustituto ya no es la respuesta con la lista: se mide con el tope publicado.
            $topeDelTexto = null;
            $this->anotarTextoDelServidor($action, UltronReplyOrigin::SERVER_MARKER_LEAK);
        }
        $marcas = UltronFormalReplies::aplica($turno['tono'] ?? null) ? UltronRegisterDetector::tuteo($texto, $this->knowledge->activePlans()) : [];
        if ($marcas !== []) {
            ChannelLog::warning('ultron.commit.register_fallback_mismatch', [
                'conversation_id' => (int) $conversation->id, 'ai_action_id' => (int) $action->id, 'intent' => $intent, 'marks' => $marcas,
            ]);
            $meta = is_array($action->metadata) ? $action->metadata : [];
            $meta['register'] = array_merge((array) ($meta['register'] ?? ['expected' => 'usted']), ['fallback_mismatch' => $marcas]);
            $action->forceFill(['metadata' => $meta])->save();
        }
        // Sin tope publicado no se mira nada (Legacy y la línea base, como hoy), salvo que al borrador se le aplicara el de la lista.
        if ($tope === null && ! isset($longitud['list_cap'])) {
            return $texto;
        }
        $longitud ??= ['action' => 'fit', 'from' => UltronReplyFitter::measure($texto), 'dropped' => 0];

        $topeDeControl = $topeDelTexto ?? $tope;
        if ($topeDeControl !== null && ! UltronReplyFitter::fits($texto, $topeDeControl)) {
            ChannelLog::error('ultron.commit.length_cap_overflow', [
                'conversation_id' => (int) $conversation->id, 'ai_action_id' => (int) $action->id,
                'cap' => $topeDeControl, 'length' => UltronReplyFitter::measure($texto), 'intent' => $intent,
            ]);
            $texto = $this->ultimoRecurso($conversation, $intent, $tope, $turno['tono'] ?? null) ?? $texto;
            $longitud['overflow'] = true;
        }

        $meta = is_array($action->metadata) ? $action->metadata : [];
        $meta['length'] = array_merge(
            ['cap' => $tope, 'action' => $longitud['action'], 'from' => $longitud['from'], 'to' => UltronReplyFitter::measure($texto), 'dropped' => $longitud['dropped']],
            isset($longitud['list_cap']) ? ['list_cap' => $longitud['list_cap']] : [],
            isset($longitud['overflow']) ? ['overflow' => true] : [],
        );
        $action->forceFill(['metadata' => $meta])->save();

        return $texto;
    }

    /**
     * Anota en la fila que el servidor puso el texto dentro del camino del
     * modelo (correcciones, C4 b; I-4 del revisor): `metadata.server_replaced`,
     * los códigos de {@see UltronReplyOrigin::SERVER_REPLACED}, sin repetir y
     * en el orden en que ocurrieron. Aditiva: quien llama solo lo hace con
     * versión del Studio, así que en Legacy la fila queda como hoy.
     */
    private function anotarTextoDelServidor(MarketingAiAction $action, string $codigo): void
    {
        $meta = is_array($action->metadata) ? $action->metadata : [];
        $anotadas = is_array($meta['server_replaced'] ?? null) ? $meta['server_replaced'] : [];
        if (! in_array($codigo, $anotadas, true)) {
            $anotadas[] = $codigo;
        }
        $meta['server_replaced'] = $anotadas;
        $action->forceFill(['metadata' => $meta])->save();
    }

    /**
     * ¿Ofreció `decide` la regeneración en este turno? Para las filas que se
     * escriben ANTES de verificar el token (los bloqueos; correcciones, C5): la
     * oferta se lee del token FIRMADO con `peek()` (la firma, la caducidad y el
     * par conversación/mensaje; el mundo no importa: es lo que dijo `decide`
     * entonces), con la misma regla que {@see turnoDelStudio()}: `sp.m =
     * studio`. Solo si n8n mandó el bloque; si no, no hay nada que guardar y no
     * se mira el token.
     */
    private function ofrecioLaRegeneracionAntesDelToken(array $payload, MarketingConversation $conversation, MarketingMessage $message): bool
    {
        if (($payload['regeneration'] ?? null) === null) {
            return false;
        }
        $token = $this->tokens->peek($payload['decide_token'] ?? null, (int) $conversation->id, (int) $message->id);
        $sp = $token['extra']['sp'] ?? null;

        return $token['valid'] && is_array($sp) && ($sp['m'] ?? null) === UltronPromptStamp::MODE_STUDIO;
    }

    /**
     * EL TOPE DE LA LISTA FIJA ENTERA en los caminos de la rendición
     * ({@see safeFallback()}; PT-17, puerta 2, L1, comprobación 3 del
     * propietario: «sale la lista fija entera, nunca una lista parcial»). Con
     * la lista del servidor (`k` ≥ 8, {@see UltronPlansOverview::serverList()})
     * y un turno de lista (la lista firmada, sin cobro en la propuesta), el
     * tope de la lista del turno ({@see UltronReplyFitter::plansListCap()}),
     * el mismo que en el camino normal; si no, null y el respaldo de precios
     * de siempre, con el tope publicado.
     *
     * @param  array{studio:bool,tope:?int,tono:?string}  $turno
     * @param  array<string,mixed>  $firmado  la carga del token (`x`)
     * @param  list<string>|array<int,mixed>  $tools  las herramientas de la propuesta
     */
    private function topeDeLaListaEntera(array $turno, array $firmado, string $intent, array $tools, int $conversationId): ?int
    {
        $sp = is_array($firmado['sp'] ?? null) ? $firmado['sp'] : [];
        if (! ($turno['studio'] ?? false) || ! UltronPlansOverview::serverList($sp) || UltronPlansOverview::isMoneyTurn($intent, $tools)) {
            return null;
        }

        return UltronReplyFitter::plansListCap($sp, $this->listaFirmada($firmado['po'] ?? null, $conversationId));
    }

    /**
     * La lista de planes que firmó `decide` (`po`, en la carga del token), o
     * vacía. Está firmada, así que nadie la reescribe por el camino; aun así
     * solo vale con la forma que emite `decide`: de
     * {@see UltronPlansOverview::MIN_MARKERS} a
     * {@see UltronPlansOverview::MAX_PLANS} id enteros positivos y distintos,
     * en lista. Otra forma se ignora con aviso (sin el valor) y el turno sigue
     * sin lista, como hoy, igual que un tope o un tono firmados que no valen.
     *
     * @return list<int>
     */
    private function listaFirmada(mixed $po, int $conversationId): array
    {
        if ($po === null) {
            return [];
        }
        // La forma, con la misma regla que la comprobación (`ai/check`).
        $valida = UltronPlansOverview::signedList($po);
        if ($valida === null) {
            ChannelLog::warning('ultron.commit.plans_overview_invalid', [
                'conversation_id' => $conversationId, 'type' => get_debug_type($po),
            ]);

            return [];
        }

        return $valida;
    }

    /**
     * LA LISTA QUE REDACTÓ EL MODELO, EXPANDIDA Y JUZGADA («regenerar antes de
     * sustituir», ola 3; plan del arquitecto §3 P-3, cambios 4 y 7, y §4.3).
     *
     * Cada `{{PLAN_k}}` del borrador pasa al texto de su plan
     * ({@see UltronPlansOverview::item()}: «Nombre ($65.000 COP)»), con el
     * `Plan` leído AHORA y solo si sigue vendible: una sola consulta, de los
     * planes que el borrador nombra. El marcador de un plan que ya no se vende
     * NO se sustituye (no se escribe ni su nombre ni su precio) y la lista no
     * vale (`not_sellable`): el commit la manda por la rama de la política,
     * haya panorama o no. Si no, «vale» lo dice
     * {@see UltronPlansOverview::verify()} sobre el borrador SIN expandir: al
     * menos dos marcadores distintos, sin mezclarlos con `PLAN_NAME`,
     * `PLAN_PRICE` ni `PLAN_DURATION`, sin repetir y sin el nombre escrito a
     * mano.
     *
     * En un turno de cobro (`$po` vacía con la lista ofrecida) no se expande
     * nada: un marcador de la lista ya fue un 422 antes de llegar aquí.
     *
     * Traza (`metadata.plans_overview`): `offered`, la lista firmada; `used`,
     * los planes que el borrador nombra con sus marcadores, por orden de
     * aparición y sin repetir (también el que ya no se vende); `valid`; y
     * `detail`, null o el motivo. Sin textos.
     *
     * LA LISTA LA COMPONE LARAVEL (`$delServidor`: `k` ≥ 8; PT-17, puerta 2,
     * L1). Con la forma B (la ranura, o ninguna marca de lista), los
     * vendibles de TODA la lista, en una consulta, y
     * {@see UltronPlansOverview::render()}: la lista entera, en el orden
     * firmado, en la ranura o antes de la pregunta final; `textos` lleva
     * todos sus planes (la memoria). El detalle es `not_sellable` si no se
     * puede componer (falta un plan) y, si no, el de la regla estricta
     * ({@see UltronPlansOverview::verify()}) o `missing` si no se pudo colocar;
     * vale solo sin detalle y colocada. La forma A, con la regla estricta
     * (todos sus planes y en su orden). La traza añade `shape` y `slot`. Y si
     * el texto de un plan no puede salir (un control o un salto de línea en su
     * nombre; {@see UltronPlansOverview::unsafeListText()}), el detalle es
     * `unsafe_plan_name`, con un aviso que dice sus id y nunca el nombre
     * (revisión de seguridad de la puerta 2, M2). En la forma B, el nombre a
     * mano de un plan que no se vende ahora (sin archivar) también es
     * `name_written` (revisión final, I1-a); el de uno que se vende, no.
     *
     * @param  list<int>  $po  la lista del turno (vacía en un turno de cobro)
     * @param  list<int>  $ofrecida  la lista firmada por `decide`
     * @param  bool  $delServidor  la lista la compone Laravel ({@see UltronPlansOverview::serverList()})
     * @param  int  $conversationId  para el aviso
     * @return array{text:string,textos:array<int,string>,trace:array{offered:list<int>,used:list<int>,valid:bool,detail:?string,shape?:string,slot?:bool}}
     */
    private function listaDelModelo(string $borrador, array $po, array $ofrecida, bool $delServidor = false, int $conversationId = 0, bool $requireSlot = false): array
    {
        if ($po === []) {
            return ['text' => $borrador, 'textos' => [], 'trace' => ['offered' => $ofrecida, 'used' => [], 'valid' => false, 'detail' => self::LISTA_EN_COBRO]];
        }

        $formaB = $delServidor && UltronPlansOverview::shape($borrador) === UltronPlansOverview::SHAPE_SERVER;
        // Qué planes de la lista hay que leer: con la forma B, todos; si no, los que nombra el borrador (la misma lectura de los marcadores que hace la expansión).
        $nombra = $formaB ? $po : UltronPlansOverview::expand($borrador, array_fill_keys($po, ''), $po)['used'];
        $vendibles = $nombra === [] ? collect() : Plan::query()->sellable()->whereIn('id', $nombra)->get()->keyBy('id');
        $textos = [];
        foreach ($nombra as $id) {
            if ($vendibles->has($id)) {
                $textos[$id] = UltronPlansOverview::item($vendibles->get($id));
            }
        }
        $activos = $this->knowledge->activePlans();
        $puesta = UltronPlansOverview::render($borrador, $po, $textos, $activos, $delServidor, $requireSlot);
        // Con la lista del servidor, el texto de un plan que no puede salir (M2): el aviso dice cuál, por su id y sin el nombre.
        $inseguros = $delServidor ? array_keys(array_filter($textos, UltronPlansOverview::unsafeListText(...))) : [];
        if ($inseguros !== []) {
            ChannelLog::warning('ultron.commit.plans_overview_unsafe_name', ['conversation_id' => $conversationId, 'plan_ids' => $inseguros]);
        }
        $detalle = match (true) {
            count($textos) < count($nombra) => self::LISTA_NO_VENDIBLE,
            $inseguros !== [] => self::LISTA_NOMBRE_NO_SEGURO,
            // Forma B: si la lista no se puede componer entera, la del catálogo de ahora (todo o nada, P-2).
            $formaB && UltronPlansOverview::compose($po, $textos) === null => self::LISTA_NO_VENDIBLE,
            // Con los planes que conoce el servidor: tampoco se escribe a mano uno que no se vende ahora (revisión final, I1-a).
            $formaB => UltronPlansOverview::verify($borrador, $po, $activos, true, $this->knowledge->knownPlans(), $requireSlot) ?? ($puesta['placed'] ? null : UltronPlansOverview::MISSING),
            default => UltronPlansOverview::verify($borrador, $po, $activos, $delServidor, null, $requireSlot),
        };

        return [
            'text' => $puesta['text'],
            'textos' => $textos,
            // `used`: los que nombra con sus marcadores (también el que ya no se vende) o, con la forma B, todos los de la lista.
            'trace' => ['offered' => $ofrecida, 'used' => $nombra, 'valid' => $detalle === null && (! $formaB || $puesta['placed']), 'detail' => $detalle]
                + ($delServidor ? ['shape' => $puesta['shape'], 'slot' => $puesta['slot']] : []),
        ];
    }

    /**
     * EL RESPALDO DE PRECIOS (D-6): planes y precios del catálogo del CRM.
     *
     * Qué planes, sin ningún id ni nombre escrito aquí: el que nombró la
     * persona, si nombró uno; después los vendibles de un mes (28 a 31 días,
     * el criterio de `defaultMonthlyPlan()`) en el orden de `activePlans()`;
     * como mucho tres, el mismo límite que aplica el revisor. Sin ninguno de
     * un mes, los tres primeros con su duración. Del resto no se nombra ni se
     * cuenta ninguno: solo qué duraciones quedan.
     *
     * Los planes que la política da por RECHAZADOS en este turno
     * (`forbidden_plan_ids`) no se nombran ni cuentan en «También hay…» (F6
     * del lead, observación funcional de `security`): volver a listarle a la
     * persona el plan que acaba de decir que no quiere es no haberla
     * escuchado, lo mismo que `violations()` castiga en el borrador. La
     * excepción es el que acaba de nombrar (`hard_required_plan`): nombrarlo
     * lo reabre, y la política ya lo saca de los prohibidos.
     *
     * Devuelve el texto y su ESQUELETO (nombres, cifras y duraciones como
     * marcadores): el guard inspecciona el esqueleto, igual que el borrador
     * del modelo, porque un nombre de catálogo puede llevar «gratis» y las
     * cifras las tumba siempre. Neutro (sin tú ni usted): la versión puede ser
     * «profesional».
     *
     * ENTERA (`$topeDeLaLista`; PT-17, puerta 2, L1, comprobación 3 del
     * propietario: «sale la lista fija entera, nunca una lista parcial»). Con
     * la lista del servidor (`k` ≥ 8) en un turno de lista, quien llama pasa
     * el tope de la lista del turno ({@see UltronReplyFitter::plansListCap()})
     * y la lista sale con TODOS sus planes o no sale (null): solo pueden
     * soltarse «También hay…» y la pregunta. Se ajusta primero al tope
     * publicado, como siempre (con el catálogo de hoy sale el mismo texto que
     * aprobó el propietario), y solo si la lista entera no cabe en él, al de
     * la lista (`tope_de_lista` = true: quien llama la controla con ese tope).
     * Si ni así cabe, null.
     *
     * SIN CONTROLES EN UN NOMBRE (revisión final de la puerta 2, menor 2;
     * sonda S7): un salto de línea o un control de dirección en el nombre de
     * un plan (U+000B, U+000C, U+0085, U+2028, U+2029, U+202A a U+202E y
     * U+2066 a U+2069) no sale, y el plan sí: no se suelta ninguno
     * ({@see UltronPlansOverview::withoutControls()}). El aviso dice qué
     * planes, por su id y nunca con el nombre.
     *
     * @param  array<string,mixed>  $policy  la política del turno ({@see CommercialTurnPolicy::decide()}): `hard_required_plan` y `forbidden_plan_ids`
     * @param  int|null  $topeDeLaLista  con la lista del servidor, el tope de la lista del turno: la lista entera o null
     * @return array{texto:string,esqueleto:string,planes:array<int,string>,desde:int,soltadas:int,tope_de_lista:bool}|null
     */
    private function respaldoDePrecios(array $policy, ?int $tope, ?int $topeDeLaLista = null): ?array
    {
        // La selección vive en `UltronPlansOverview` («regenerar antes de sustituir», ola 1): la misma para esta lista y para la del modelo.
        $activos = $this->knowledge->activePlans();
        $catalogo = UltronPlansOverview::candidates($policy, $activos);
        $deUnMes = fn (array $p) => (int) $p['duration_days'] >= 28 && (int) $p['duration_days'] <= 31;

        $elegidos = UltronPlansOverview::select($policy, $activos);
        if ($elegidos === []) {
            return null;
        }

        $modelos = Plan::query()->whereIn('id', $elegidos)->get()->keyBy('id');
        $elegidos = array_values(array_filter($elegidos, fn (int $id) => $modelos->has($id)));
        $todosDeUnMes = array_filter($elegidos, fn (int $id) => ! $deUnMes(['duration_days' => (int) $modelos[$id]->duration_days])) === [];
        $duracion = '{{'.UltronDraftPlaceholders::DURATION.'}}';
        /*
         * F5 del lead (I-4): «1 día», no «1 días». Se corrige AQUÍ y no en
         * `UltronDraftPlaceholders::duration()`, que comparte el camino del
         * borrador del modelo (también el de Legacy) y no es de este cambio.
         */
        $duracionDe = fn (Plan $plan): string => (int) $plan->duration_days === 1 ? '1 día' : $this->placeholders->resolve($duracion, $plan);

        $items = [];
        $esqueleto = [];
        $conControles = [];
        foreach ($elegidos as $id) {
            $plan = $modelos[$id];
            $nombre = UltronPlansOverview::withoutControls(trim((string) $plan->name));
            if ($nombre !== trim((string) $plan->name)) {
                $conControles[] = (int) $id;
            }
            $precio = $this->replies->formatCop((float) $plan->price);
            $items[$id] = $todosDeUnMes ? $nombre.', '.$precio : $nombre.' ('.$duracionDe($plan).'), '.$precio;
            $esqueleto[$id] = $todosDeUnMes ? '{{PLAN_NAME}}, {{PLAN_PRICE}}' : '{{PLAN_NAME}} ({{PLAN_DURATION}}), {{PLAN_PRICE}}';
        }
        if ($conControles !== []) {
            ChannelLog::warning('ultron.commit.fixed_list_name_controls', ['plan_ids' => $conControles]);
        }

        /*
         * Las duraciones que quedan, de los vendibles que no se nombran: ningún
         * plan concreto. Solo las que la frase describe bien (m-5): un día →
         * «por día»; de 5 a 9 días → «por semana»; 32 o más → «de varios
         * meses». Uno de 15 o de 21 días no es «por semana», y uno de un mes
         * ya tiene su cabecera: cualquier otra duración no se menciona.
         */
        $quedan = [];
        foreach ($catalogo as $p) {
            if (in_array((int) $p['id'], $elegidos, true)) {
                continue;
            }
            $d = (int) $p['duration_days'];
            $tipo = match (true) {
                $d === 1 => 0,
                $d >= 5 && $d <= 9 => 1,
                $d >= 32 => 2,
                default => null,
            };
            if ($tipo !== null) {
                $quedan[$tipo] = true;
            }
        }
        $nombres = array_values(array_intersect_key([0 => 'por día', 1 => 'por semana', 2 => 'de varios meses'], $quedan));
        $tambien = $nombres === [] ? null : 'También hay planes '.(count($nombres) === 1 ? $nombres[0] : implode(', ', array_slice($nombres, 0, -1)).' y '.end($nombres)).'.';

        /*
         * EL ENCABEZADO NO CALLA QUE HAY MÁS (encargo del propietario del
         * 19-11: «sin ocultar información de forma engañosa»; el texto nuevo
         * está PENDIENTE de su aprobación: si lo rechaza, vuelve «Planes de un
         * mes» a secas). Con todos los nombrados de un mes: si en el catálogo
         * vendible (sin los rechazados) quedan planes de un mes SIN nombrar
         * —porque son más de tres o porque el tope soltó alguno—, «Algunos
         * planes de un mes»; si se nombran todos, «Planes de un mes». El caso
         * mixto (o sin planes de un mes), igual (G5 del lead, I-6 del revisor:
         * «Nuestros planes» presentaba dos o tres de trece como si fueran
         * todos): «Algunos de nuestros planes» si quedan vendibles sin nombrar,
         * y «Nuestros planes» solo si los nombra todos (texto nuevo, PENDIENTE
         * de la aprobación del propietario junto a «Algunos planes de un mes»).
         * Se decide sobre lo que sale de verdad: primero con el encabezado que
         * corresponde a la lista entera y, si el tope deja alguno sin nombrar,
         * otra vez con el largo, que puede soltar uno más pero nunca devolver
         * uno soltado.
         */
        $deUnMesQueHay = count(array_filter($catalogo, $deUnMes));
        $encabezadoPara = fn (int $nombrados): string => ! $todosDeUnMes
            ? ($nombrados < count($catalogo) ? 'Claro. Algunos de nuestros planes: ' : 'Claro. Nuestros planes: ')
            : ($nombrados < $deUnMesQueHay ? 'Claro. Algunos planes de un mes: ' : 'Claro. Planes de un mes: ');
        $pregunta = '¿Sobre cuál amplío la información?';
        $lista = array_values($items);
        $deLaListaEntera = $encabezadoPara(count($lista));
        $entera = $topeDeLaLista !== null;
        $ajusta = function (?int $tope) use ($deLaListaEntera, $encabezadoPara, $lista, $tambien, $pregunta, $entera): array {
            $encabezado = $deLaListaEntera;
            $layout = UltronReplyFitter::pricingLayout($encabezado, $lista, $tambien, $pregunta, $tope, $entera);
            if ($layout !== null && $encabezadoPara($layout['items']) !== $encabezado) {
                $encabezado = $encabezadoPara($layout['items']);
                $layout = UltronReplyFitter::pricingLayout($encabezado, $lista, $tambien, $pregunta, $tope, $entera);
            }

            return [$encabezado, $layout];
        };
        [$encabezado, $layout] = $ajusta($tope);
        // La lista entera que no cabe en el tope publicado, con el de la lista (comprobación 3): antes eso que soltar un plan.
        $conElDeLaLista = false;
        if ($layout === null && $entera && $tope !== null) {
            [$encabezado, $layout] = $ajusta($topeDeLaLista);
            $conElDeLaLista = $layout !== null;
        }
        if ($layout === null) {
            return null;
        }
        $entero = UltronReplyFitter::pricingLayout($deLaListaEntera, $lista, $tambien, $pregunta, null);
        $soltadas = (count($lista) - $layout['items']) + (int) ($entero['also'] && ! $layout['also']) + (int) ($entero['question'] && ! $layout['question']);

        return [
            'texto' => UltronReplyFitter::composePricing($encabezado, $lista, $tambien, $pregunta, $layout),
            'esqueleto' => UltronReplyFitter::composePricing($encabezado, array_values($esqueleto), $tambien, $pregunta, $layout),
            'planes' => array_slice($items, 0, $layout['items'], true),
            'desde' => UltronReplyFitter::measure(UltronReplyFitter::composePricing($deLaListaEntera, $lista, $tambien, $pregunta, $entero)),
            'soltadas' => $soltadas,
            'tope_de_lista' => $conElDeLaLista,
        ];
    }

    /**
     * La política de una pregunta de precios en el camino del revisor caído,
     * con la MISMA `CommercialTurnPolicy::decide()` que el camino normal: el
     * plan que la persona nombró (`hard_required_plan`) y los que dio por
     * rechazados (`forbidden_plan_ids`), para el respaldo de precios.
     *
     * @return array<string,mixed>
     */
    private function politicaDePrecios(MarketingConversation $conversation, string $inbound): array
    {
        $memoria = $this->memoryService->load($conversation);
        $resolucion = $this->references->resolve($inbound, $memoria, $this->memoryService->sellablePlansForMemory());

        return CommercialTurnPolicy::decide(
            SalesIntents::PRICING_QUESTION,
            (string) ($conversation->commercial_phase ?? ''),
            $memoria,
            $this->knowledge->activePlans(),
            $resolucion,
            $inbound,
        );
    }

    /**
     * LA MEMORIA DICE LO QUE SALIÓ (D-6). `recordSentTurn()` solo anota el
     * precio del plan del turno, y el respaldo de precios sale SIN PLAN en
     * los dos caminos (no cotiza uno: enseña varios): en `safeFallback()` el
     * plan va siempre null, y en la rama de la política el commit lo anula
     * cuando la alternativa que sale es este respaldo (F3; antes conservaba
     * el del modelo y la memoria daba por entregado un precio que no salió).
     * Sin esto, el turno siguiente no sabría que esos precios ya se dieron y
     * el revisor tumbaría la repetición sin que nadie la viera venir. Se
     * anotan solo los planes cuyo «nombre, precio» está de verdad en el texto
     * que salió.
     *
     * @param  array{planes:array<int,string>}|null  $precios
     */
    private function conPreciosEntregados(MarketingConversation $conversation, ConversationMemory $memoria, ?array $precios, string $salio, ?int $messageId): ConversationMemory
    {
        if ($precios === null) {
            return $memoria;
        }
        $entregados = array_keys(array_filter($precios['planes'], fn (string $item) => str_contains($salio, $item)));
        if ($entregados === []) {
            return $memoria;
        }
        $at = now()->toIso8601String();
        foreach ($entregados as $id) {
            $memoria->deliverPrice((int) $id, $at, (int) ($messageId ?? 0));
        }
        // Una lista de varios planes, la fija o la del modelo, no deja ninguno en foco para un «sí» suelto (igual que en el recibo).
        if (count($entregados) > 1) {
            $memoria->severalPlansListed(array_map('intval', $entregados), $at);
        }
        $conversation->forceFill(['memory' => $memoria->toArray()])->save();

        return $memoria;
    }

    private function previousMachineReplies(MarketingConversation $conversation): array
    {
        return $conversation->messages()
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->where('sender_type', MarketingMessage::SENDER_AI)
            // Ventana: repetir la dirección a quien vuelve semanas después no es repetirse.
            ->where('created_at', '>=', now()->subHours(24))
            ->latest('id')->limit(3)->pluck('body')
            ->filter(fn ($b) => is_string($b) && trim($b) !== '')
            /*
             * Sin los enlaces, porque el borrador con el que se comparan tampoco
             * los lleva todavía: la sustitución de {{APP_LINKS}} ocurre después
             * de la novedad. Comparar prosa contra prosa+URLs hundía el parecido
             * —192 caracteres de enlace bajan un Jaccard de 1.000 a 0.519, por
             * debajo del umbral de 0.85— y desactivaba la red que impide mandar
             * dos veces el mismo párrafo. Se comprobó de punta a punta.
             */
            ->map(fn (string $b) => $this->comoSeComparo($b))
            ->values()->all();
    }
}
