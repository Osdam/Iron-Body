<?php

namespace App\Services\Marketing\Ultron;

use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Services\Commercial\Tools\Commercial\EscalateToHumanTool;
use App\Services\Marketing\CommercialPhaseMachine;
use App\Services\Marketing\HumanHandoffAuthority;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\MarketingKnowledgeBaseService;
use App\Services\Marketing\MobileAppCatalog;
use App\Services\Marketing\OutboundContentGuard;
use App\Services\Marketing\SalesAgentDecisionSchema;
use App\Services\Marketing\SalesAgentOrchestratorService;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\SalesPaymentReadinessService;
use App\Services\Marketing\StaffReviewAuthority;
use App\Services\Marketing\Ultron\Prompts\UltronListTurnPrompts;
use App\Services\Marketing\Ultron\Prompts\UltronPromptOffer;
use App\Services\Marketing\Ultron\Prompts\UltronPromptStamp;

/**
 * Lo que ULTRON necesita saber para proponer una respuesta, y nada más.
 *
 * Es la mitad sin efectos de negocio del contrato: aquí no se crea una fila, y
 * la única escritura es la constancia {@see recordOutcome()}, que el vigía
 * necesita cuando el decide cierra un turno sin commit. Llama
 * al cerebro que ya existe —`SalesAgentOrchestratorService::analyze()`, que
 * está documentado como puro— y le añade el estado de la máquina comercial y
 * las listas blancas con las que ULTRON tiene que jugar.
 *
 * Dos omisiones son deliberadas y son la mitad del diseño:
 *
 *  - **Sin PII.** Ni teléfono, ni wa_id, ni meta_user_id, ni identificadores de
 *    Meta. ULTRON contesta por `conversation_id`; no necesita saber a quién le
 *    escribe, y lo que no viaja no se filtra.
 *  - **Sin precios.** Los planes van con nombre, duración y beneficios, pero
 *    sin `price`. ULTRON elige el plan; Laravel lo cotiza al escribir el
 *    mensaje, leyendo `Plan::price` en ese momento. Un modelo que nunca ve una
 *    cifra no puede inventarse una.
 */
class UltronDecideService
{
    /**
     * Herramientas siempre permitidas en v1 (no dependen de ninguna configuración).
     * El menú real de cada turno lo da {@see allowedTools()}: `payment_link_send`
     * entra solo cuando Wompi está productivo Y el negocio autorizó el link automático.
     */
    public const V1_ALLOWED_TOOLS = [
        SalesIntents::TOOL_STAFF_REVIEW,
        SalesIntents::TOOL_MARK_DNC,
        SalesIntents::TOOL_APP_LINKS_SEND,
        // La cortesía se puede ofrecer siempre: no mueve dinero, y lo único
        // que escribe es una solicitud que confirma una persona.
        SalesIntents::TOOL_COURTESY_REQUEST,
    ];

    /**
     * Todo lo que el modelo puede NOMBRAR como herramienta (vocabulario del
     * endpoint). Pedir una que hoy no está permitida no es un error de forma:
     * commit la descarta y lo anota en tools_rejected. El PERMISO lo da
     * {@see allowedTools()}, turno a turno.
     */
    public const TOOL_VOCABULARY = [
        SalesIntents::TOOL_STAFF_REVIEW,
        SalesIntents::TOOL_MARK_DNC,
        SalesIntents::TOOL_APP_LINKS_SEND,
        SalesIntents::TOOL_PAYMENT_LINK_SEND,
        SalesIntents::TOOL_COURTESY_REQUEST,
    ];

    public function __construct(
        private readonly SalesAgentOrchestratorService $orchestrator,
        private readonly CommercialPhaseMachine $phases,
        private readonly MarketingKnowledgeBaseService $knowledge,
        private readonly SalesPaymentReadinessService $paymentReadiness,
        private readonly UltronDecideToken $tokens,
        private readonly ConversationMemoryService $memoryService,
        private readonly ReferenceResolver $references,
        private readonly NoveltyGuard $novelty,
        private readonly CustomerIntelligenceService $customers,
        private readonly GymFactsProvider $gym,
        private readonly PaymentStatusProvider $payments,
        private readonly MobileAppCatalog $appCatalog,
        private readonly MembershipFactsProvider $membership,
        private readonly HumanHandoffAuthority $handoff = new HumanHandoffAuthority,
        private readonly MarketingAgentSwitch $agentSwitch = new MarketingAgentSwitch,
        private readonly UltronPromptOffer $promptOffer = new UltronPromptOffer,
        private readonly UltronCommercialCatalog $commercialCatalog = new UltronCommercialCatalog,
    ) {}

    /**
     * Motivo por el que este mensaje no es decidible, o null si lo es.
     *
     * Se comprueba aquí y se vuelve a comprobar en el commit: entre las dos
     * llamadas pasa tiempo, y el estado que importa es el de después.
     */
    public function ineligibleReason(MarketingConversation $conversation, MarketingMessage $message): ?string
    {
        $lead = $conversation->lead;

        if ($lead === null) {
            return 'lead_missing';
        }
        if ((int) $message->conversation_id !== (int) $conversation->id) {
            return 'message_not_in_conversation';
        }
        if ($message->direction !== MarketingMessage::DIRECTION_INBOUND) {
            return 'message_not_inbound';
        }
        if ($message->sender_type !== MarketingMessage::SENDER_LEAD) {
            return 'message_not_from_lead';
        }
        if ($conversation->status === 'closed') {
            return 'conversation_closed';
        }
        if (! $lead->canReplyReactively()) {
            return 'do_not_contact';
        }
        if ($conversation->human_takeover && $conversation->human_takeover_source === 'manual') {
            return 'human_takeover';
        }
        if (! $conversation->ai_enabled) {
            return 'ai_disabled';
        }

        /*
         * El agente pausado desde el CRM, contra el INICIO del turno (el
         * entrante): basta con que estuviera pausado en algún momento desde que
         * empezó. Un turno así no se confirma nunca, aunque su respuesta llegue
         * con el agente ya reactivado: durante la pausa pudo contestar una
         * persona. Por esta misma función pasan el decide (422), el commit
         * (turno bloqueado, con fila: un reintento recibe 409) y el vigía.
         *
         * Va la ÚLTIMA de los hechos de la conversación a propósito: si sale
         * este motivo, ninguno de ellos aplica, y el vigía puede decidir solo
         * con la pausa si fue ella la que cortó el turno o si el turno ya
         * estaba muerto antes. Solo la sigue `human_replied`, que no la tapa.
         */
        if ($this->agentSwitch->pausedSince($message->created_at)) {
            return MarketingAgentSwitch::REASON;
        }

        /*
         * Una persona del equipo contestó DESPUÉS de este entrante (G-1): desde
         * el Inbox o, en coexistencia, desde la app WhatsApp Business o WhatsApp
         * Web (el eco `smb_message_echoes`, que se guarda como saliente humano).
         * La respuesta de la máquina saldría a la vez que la suya: no sale. Es
         * el hecho que mira la cortesía de la admisión
         * (`UltronScope::recentHumanIntervention()`), aplicado al turno que ya
         * estaba en vuelo; por aquí pasan el decide, el commit (turno
         * bloqueado, con fila) y el envío diferido.
         *
         * Por id y no por reloj: solo cuenta lo escrito después del mensaje
         * que este turno contesta. Va DETRÁS de la pausa: con las dos, el
         * motivo sigue siendo la pausa y su constancia. El vigía no necesita
         * este motivo: un saliente posterior ya excusa el turno
         * (`SilentTurns::respondidaDespues()`).
         */
        if (MarketingMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)
            ->where('sender_type', MarketingMessage::SENDER_HUMAN)
            ->where('id', '>', (int) $message->id)
            ->exists()) {
            return 'human_replied';
        }

        return null;
    }

    /**
     * ¿Llegó algo más nuevo de esta persona mientras pensábamos?
     *
     * El caso real: alguien escribe «hola», «quiero información» y «cuánto
     * vale?» en quince segundos. Son tres eventos y tres recorridos de ULTRON;
     * sin esto, la persona recibiría tres respuestas, y las dos primeras
     * contestarían a preguntas que ella misma ya superó.
     *
     * Gana el último. Los anteriores se descartan sin ruido.
     *
     * PERO sólo puede ceder el turno a quien va a tener turno propio. Ésa es la
     * condición que faltaba y que producía silencio absoluto: una nota de voz,
     * una foto sin pie, un sticker o una reacción 👍 crean fila INBOUND/LEAD en
     * `MetaConversationService::recordInbound()`, y el enrutador las aparta
     * ANTES de `UltronEventEmitter::emit()`. Contando esas filas, la pregunta
     * anterior se descartaba «porque llegó algo más nuevo» y lo más nuevo no lo
     * iba a contestar nadie: cero respuestas a una persona que sí preguntó.
     *
     * El criterio no se reimplementa: el que manda es el evento. Existe fila en
     * `marketing_automation_events` ⇔ Laravel consideró ese mensaje atendible y
     * lo mandó a ULTRON. Si no la hay, ese mensaje no es un relevo, es ruido del
     * inbox. Tampoco releva un evento `failed` (n8n no llegó a recibirlo tras
     * sus tres reintentos) ni uno `skipped`: prometen un turno que no habrá.
     * Y en el empate —el evento del mensaje nuevo todavía no existe— se falla
     * del lado de contestar, que es el lado seguro.
     */
    public function supersededBy(MarketingConversation $conversation, MarketingMessage $message): ?int
    {
        $ultimo = MarketingMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MarketingMessage::DIRECTION_INBOUND)
            ->where('sender_type', MarketingMessage::SENDER_LEAD)
            ->where('id', '>', (int) $message->id)
            ->whereExists(fn ($q) => $q->selectRaw('1')
                ->from('marketing_automation_events')
                ->whereColumn('marketing_automation_events.message_id', 'marketing_messages.id')
                ->whereIn('marketing_automation_events.status', [
                    MarketingAutomationEvent::STATUS_PENDING,
                    MarketingAutomationEvent::STATUS_SENT,
                ])
            )
            ->max('id');

        return $ultimo !== null ? (int) $ultimo : null;
    }

    /**
     * Deja constancia, en el evento del turno, de cómo lo cerró el decide
     * cuando lo cerró sin commit: lo cortó la pausa del agente o lo relevó un
     * mensaje más nuevo. El decide no crea filas, y sin esta marca el vigía no
     * distinguiría un turno cerrado a propósito de uno que murió en n8n.
     *
     * Va en su propia columna, que solo escribe este método: el job que
     * entrega el evento reescribe `status` y `last_error` al terminar, al
     * fallar y al reintentar, y n8n le responde DESPUÉS del decide.
     */
    public function recordOutcome(MarketingMessage $message, string $outcome): void
    {
        MarketingAutomationEvent::query()
            ->where('event_type', MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED)
            ->where('message_id', (int) $message->id)
            ->update(['decide_outcome' => $outcome]);
    }

    /** Fase actual de la conversación, normalizada. */
    public function currentPhase(MarketingConversation $conversation): string
    {
        return $this->phases->normalize($conversation->commercial_phase);
    }

    /**
     * Hechos que condicionan las transiciones. Los decide Laravel; ULTRON los
     * recibe ya resueltos y no puede discutirlos.
     *
     * @return array<string,mixed>
     */
    /**
     * ¿Se le puede ofrecer el cobro automático a ESTA conversación?
     *
     * Lleva el id porque el permiso ya no es global: mientras la bandera del
     * negocio esté apagada, la única puerta es el canario, y el canario es una
     * conversación concreta. Sin id se responde con la bandera global, que
     * estando apagada significa «no»: falla cerrado.
     */
    public function canOfferLink(?int $conversationId = null): bool
    {
        return $this->paymentReadiness->canGenerateForConversation($conversationId);
    }

    /**
     * La política del turno, recortada a lo que sirve para redactar.
     *
     * La lista blanca es explícita y no un `except()`: si mañana la política
     * gana un campo nuevo —y ya le ha pasado—, no se filtra solo al prompt por
     * el hecho de existir. Aquí entra lo que alguien decidió que entre.
     *
     * Recibe la política ENTERA ({@see CommercialTurnPolicy::decide()}, la
     * calcula `decide()` una vez): la lista del panorama
     * ({@see self::listaDelPanorama()}) necesita campos que no viajan.
     *
     * @param  array<string,mixed>  $politica
     * @return array<string,mixed>
     */
    private function politicaDelTurno(array $politica): array
    {
        $expuestos = [
            'intent', 'commercial_phase', 'greet_required', 'welcome_required',
            'answer_first', 'required_plan_id', 'allowed_plan_ids',
            'forbidden_actions', 'required_facts', 'allowed_next_actions',
            /*
             * Lo que OBLIGA frente a lo que el negocio PREFIERE, la duda de
             * precio y el objetivo que la conversación tiene entre manos.
             * Sin esto el redactor no tenía forma de saber que había una
             * visita a medias, y se puso a vender.
             */
            'hard_required_plan', 'preferred_commercial_plan', 'price_verification',
            'active_goal', 'resume_goal_after_answer', 'reception_mode', 'memory_mode',
        ];

        $recorte = [];
        foreach ($expuestos as $campo) {
            $recorte[$campo] = $politica[$campo] ?? null;
        }

        if (isset($politica['commercial_policy'])) {
            $recorte['commercial_policy'] = $politica['commercial_policy'];
        }

        return $recorte;
    }

    /**
     * LA LISTA DE PLANES QUE REDACTARÁ EL MODELO («regenerar antes de
     * sustituir», ola 3; plan del arquitecto §3 P-3 y §4.2).
     *
     * A «¿qué planes tienen y cuánto cuestan?» el modelo no puede contestar
     * con un solo marcador de precio (se resuelve contra un plan). Aquí el
     * servidor ELIGE los planes, con la misma selección que la lista fija
     * ({@see UltronPlansOverview::select()}), y se los da al modelo con sus
     * marcadores `{{PLAN_1}}`…`{{PLAN_3}}`, el id, el nombre, la duración y
     * los beneficios (22-11-2026, corrección (3): junto a su marcador, para
     * que el modelo no tenga que pasar de la posición al id), SIN PRECIO: el
     * nombre y los beneficios ya viajan en `active_plans`, no hay exposición
     * nueva. Los id, en orden, van firmados en el token (`po`): el commit
     * sustituye cada marcador por el plan de esa posición, así que el modelo
     * solo puede nombrar planes que eligió el servidor.
     *
     * Con el compilador 8 (`sp.k` ≥ 8; PT-17, puerta 2, L1) la lista la
     * compone Laravel: los mismos planes, en el mismo orden y firmados igual,
     * pero SIN `marker` ({@see UltronPlansOverview::items()}): el modelo pone
     * la ranura `{{LISTA_DE_PLANES}}` o nada.
     *
     * Solo si se cumplen las tres cosas; si no, null y el turno sale como hoy:
     *  - la oferta de prompts es del Studio y lleva el parche del motor que
     *    enseña los marcadores (`sp.o = 1`, {@see UltronPromptOffer}): una
     *    versión con todos los valores por defecto, Legacy o sin negociar, no;
     *  - la persona pide los planes o los precios en general, con la política
     *    de ESTE `decide` ({@see CommercialTurnPolicy::pideElPanorama()});
     *  - hay al menos dos planes que elegir
     *    ({@see UltronPlansOverview::MIN_MARKERS}).
     *
     * `price_asked`: la intención del turno es de precio o la persona pregunta
     * un precio con sus palabras (dos de las tres condiciones con las que el
     * commit exige la lista; la tercera mira el borrador, que aún no existe).
     *
     * @param  array<string,mixed>|null  $prompts  la oferta de prompts del turno, o null sin negociar
     * @param  array<string,mixed>  $politica  la política ENTERA del turno
     * @param  array<string,mixed>  $resolution
     * @param  array<int,array<string,mixed>>  $activePlans
     * @return array{po:list<int>,overview:array{plans:list<array<string,mixed>>,price_asked:bool}}|null
     */
    private function listaDelPanorama(?array $prompts, array $politica, array $resolution, array $activePlans, string $intent, string $inbound, ?array $commercialSnapshot = null): ?array
    {
        $sp = is_array($prompts['sp'] ?? null) ? $prompts['sp'] : [];
        if (($sp['m'] ?? null) !== UltronPromptStamp::MODE_STUDIO || ($sp['o'] ?? null) !== 1
            || ! CommercialTurnPolicy::pideElPanorama($inbound, $politica, $resolution)) {
            return null;
        }
        $po = UltronPlansOverview::select($politica, $activePlans);
        if (count($po) < UltronPlansOverview::MIN_MARKERS) {
            return null;
        }

        $renderContract = UltronListTurnContract::build($sp, $po, $activePlans, $intent);
        $overviewPlans = $commercialSnapshot === null ? $activePlans
            : UltronCommercialCatalog::plansWithoutPrice($commercialSnapshot, $politica['commercial_policy'] ?? [], $inbound, $po);

        return ['po' => $po, 'overview' => [
            // Con la lista del servidor (`k` ≥ 8; PT-17, puerta 2, L1), sin `marker`: el modelo ve un solo sistema, la ranura (causa C3).
            'plans' => UltronPlansOverview::items($po, $overviewPlans, ! UltronPlansOverview::serverList($sp)),
            'price_asked' => $intent === SalesIntents::PRICING_QUESTION || CommercialTurnPolicy::preguntaPorPrecio($inbound),
        ] + ($renderContract === null ? [] : ['render_contract' => $renderContract])];
    }

    public function phaseContext(MarketingConversation $conversation, MarketingMessage $message): array
    {
        $lead = $conversation->lead;

        return [
            'do_not_contact' => $lead !== null && ! $lead->canReplyReactively(),
            'human_takeover' => (bool) $conversation->human_takeover,
            'can_offer_link' => $this->canOfferLink((int) $conversation->id),
            'needs_human' => $this->needsHuman($conversation, $message),
        ];
    }

    /**
     * ¿Está autorizada HOY la derivación a una persona en esta conversación?
     *
     * Son HECHOS de Laravel, nunca la etiqueta del modelo:
     *
     *   1. Ya hay una persona al mando (`human_takeover`).
     *   2. El lead está en `needs_human`. Ese estado NO lo pone el router de
     *      entrada (que ante queja o lesión solo marca
     *      `conversation.staff_review_pending`): lo escribe el subsistema
     *      Commercial ({@see EscalateToHumanTool})
     *      o una persona desde el CRM. Lesión y queja, por tanto, NO abren
     *      esta puerta por sí solas.
     *   3. La persona PIDIÓ un humano en el mensaje de este turno, corroborado
     *      contra el texto real por {@see HumanHandoffAuthority}.
     *
     * Se calcula sobre `(conversación, mensaje)`, los mismos dos objetos que
     * tienen decide y commit, y el mensaje es OBLIGATORIO a propósito: el
     * token de decide firma la lista de transiciones y commit la recalcula.
     * Un llamador que lo omitiera obtendría `needs_human = false`, y toda
     * derivación legítima moriría como `stale_decision`.
     */
    private function needsHuman(MarketingConversation $conversation, MarketingMessage $message): bool
    {
        if ((bool) $conversation->human_takeover) {
            return true;
        }

        $lead = $conversation->lead;
        if ($lead !== null && (string) $lead->status === MarketingLead::STATUS_NEEDS_HUMAN) {
            return true;
        }

        return $this->handoff->peticionDeHumanoEn((string) $message->body) !== null;
    }

    /**
     * El paquete completo. SIN efectos: la llamada al modelo puede ocurrir, la
     * escritura de negocio no.
     *
     * @param  bool  $negotiatePrompts  n8n pidió `prompt_contract: "ultron-prompts/1"`
     *                                  (Enmienda M-1, §B.5). Sin negociar, la respuesta
     *                                  y el token son exactamente los de siempre.
     * @return array<string,mixed>
     */
    public function decide(MarketingConversation $conversation, MarketingMessage $message, bool $negotiatePrompts = false, ?string $generationContract = null): array
    {
        $lead = $conversation->lead;

        // El cerebro de siempre. No se reimplementa el clasificador, ni el
        // override de precio, ni el scoring, ni los guardrails: se llaman.
        $decision = $this->orchestrator->analyze($lead, (string) $message->body, [
            'lead' => $lead,
            'channel' => $conversation->channel,
            'conversation' => $conversation,
            'plan' => null,
        ]);

        $phase = $this->currentPhase($conversation);
        $transitions = $this->phases->allowedTransitions($phase, $this->phaseContext($conversation, $message));

        // The current Studio offer owns the opt-in. Legacy/c8 retain their
        // original readers; c9 captures one value for references, selection,
        // rendering budget and every model-facing catalogue projection.
        $prompts = $negotiatePrompts ? $this->promptOffer->forConversation((int) $conversation->id) : null;
        if ($prompts !== null) {
            $prompts = UltronPromptOffer::forRuntime($prompts, $generationContract);
        }
        $commercialSnapshot = UltronCommercialCatalog::enabled((array) ($prompts['sp'] ?? []))
            ? $this->commercialCatalog->capture() : null;
        $commercialRuntime = $commercialSnapshot === null ? null
            : UltronListTurnPrompts::runtimeAuthority((array) $prompts['sp'], UltronCommercialCatalog::stamp($commercialSnapshot));

        /*
         * MEMORIA ESTRUCTURADA Y REFERENTE. Tres hechos que Laravel calcula y
         * el modelo recibe resueltos: qué se entregó ya (para no repetirlo), a
         * qué se refiere este mensaje («sí por favor» = la oferta de la última
         * frase del agente) y qué queda por contar. Sin esto el modelo tenía
         * que adivinar el referente en diez mensajes crudos, y adivinó
         * «traspaso» donde la persona había dicho «sí, explícame cómo empezar».
         */
        $memory = $this->memoryService->load($conversation);
        $plansForMemory = $commercialSnapshot === null ? $this->memoryService->sellablePlansForMemory()
            : UltronCommercialCatalog::memoryPlans($commercialSnapshot, (string) $message->body);
        $resolved = $this->references->resolve((string) $message->body, $memory, $plansForMemory);
        $novelty = $commercialSnapshot === null ? $this->novelty->guidance($memory, $plansForMemory, $resolved) : [];
        /*
         * UN SALUDO Y NADA MÁS ES UN SALUDO, diga lo que diga el clasificador
         * y traiga lo que traiga la memoria del lead. Se detecta aquí, con el
         * texto, y manda sobre el intent base para la política, el perfil y
         * las pistas: ese turno entra en modo recepción.
         */
        $saludoPuro = SalesIntents::isPureGreeting((string) $message->body);
        $intentTurno = $saludoPuro ? SalesIntents::GREETING : (string) ($decision['intent'] ?? SalesIntents::UNKNOWN);

        $customer = $this->customers->profile($conversation, $message, $memory, $resolved, $intentTurno);
        $payment = $this->payments->forLead($conversation->lead, (string) $message->body);
        $canOfferLink = $this->canOfferLink((int) $conversation->id);
        $membershipFacts = $this->membership->forPrompt($conversation->lead);
        // Y una pregunta de memoria sobre la visita tampoco se decide con la temperatura del lead.
        $memoriaPura = ! $saludoPuro && CommercialTurnPolicy::esTurnoDeMemoria($intentTurno, (string) $message->body, $commercialSnapshot['plans'] ?? $this->knowledge->activePlans(), $resolved);
        $strategyHints = StrategyContract::hints($customer, $resolved, $canOfferLink, $intentTurno, $payment, $membershipFacts, $saludoPuro, $memoriaPura);
        // El objetivo activo también como pista del estratega: es quien
        // decide la acción, y una visita a medias cambia la acción.
        $objetivoVivo = $memory->activeGoal();
        $strategyHints['active_goal'] = $objetivoVivo === null ? null : ['kind' => $objetivoVivo['kind'], 'status' => $objetivoVivo['status']];
        // El MENÚ del que ULTRON puede elegir, no un filtrado de lo que Laravel
        // ya propuso: lo que la decisión base pidiera viaja aparte, dentro de
        // `decision`. Mezclar las dos cosas haría que el techo dependiera de la
        // propuesta, que es justo al revés de como debe funcionar un techo.
        $tools = $this->allowedTools((int) $conversation->id);
        $knowledgeVersion = $this->knowledge->version();

        /*
         * LOS PROMPTS DE LA VERSIÓN PUBLICADA (Enmienda M-1, plan de motores
         * §B.5), solo si n8n los negoció. La oferta nunca lanza: o los cinco
         * prompts compilados cuya huella es la firmada al publicar, o Legacy
         * con su motivo. Lo ofrecido viaja además FIRMADO en el token (`sp`),
         * para que el commit lo compare con lo que n8n dice haber aplicado.
         * Sin negociar no se llama: ni una consulta, ni una clave de más.
         */
        /*
         * Y LA PREGUNTA SUGERIDA, EN EL REGISTRO PUBLICADO (apartado 4 del
         * cierre V2, H4-9, T-5): con la versión ofrecida en «profesional», de
         * usted. El tono sale de la oferta que se acaba de calcular para este
         * turno (`sp.t`), sin otra lectura de la cadena; sin oferta, Legacy o
         * con otro tono, las pistas no cambian.
         */
        $strategyHints = StrategyContract::conElRegistro($strategyHints, $prompts['sp'] ?? null);

        /*
         * LA POLÍTICA DEL TURNO, una vez: la recortada viaja al redactor
         * (`commercial_turn_policy`) y la entera decide si este turno lleva la
         * lista de planes que redacta el modelo, firmada en el token (`po`;
         * «regenerar antes de sustituir», ola 3). Sin oferta del Studio con el
         * parche del motor, no hay lista y el turno es el de siempre.
         */
        $catalogo = $commercialSnapshot['plans'] ?? $this->knowledge->activePlans();
        $politica = CommercialTurnPolicy::decide($intentTurno, $phase, $memory, $catalogo, $resolved, (string) $message->body, $commercialSnapshot !== null);
        $panorama = $this->listaDelPanorama($prompts, $politica, $resolved, $catalogo, $intentTurno, (string) $message->body, $commercialSnapshot);
        $politica = CommercialTurnPolicy::withOfferedPlans($politica, $panorama['po'] ?? []);
        $commercialIds = $commercialSnapshot === null ? [] : UltronCommercialCatalog::relevantIds(
            $commercialSnapshot, $panorama['po'] ?? [], (string) $message->body, $resolved, $politica['commercial_policy'] ?? []);
        if ($commercialSnapshot !== null) {
            $novelty = $this->novelty->guidance($memory,
                UltronCommercialCatalog::memoryPlans($commercialSnapshot, (string) $message->body, $commercialIds), $resolved);
        }
        // Con la lista ofrecida, el turno responde con ella: ni recomendar uno ni preguntar (PT-17, L3; lo mismo en el laboratorio).
        $strategyHints = StrategyContract::conLaLista($strategyHints, $panorama !== null);

        $token = $this->tokens->issue(
            (int) $conversation->id,
            (int) $message->id,
            $phase,
            $transitions,
            $knowledgeVersion,
            // Lo que commit no puede recalcular sin volver a salir a la red (el
            // estado del pago) o sin fiarse de la etiqueta del modelo (las
            // pistas) viaja aquí, firmado: es el mundo que decide vio.
            ['hints' => [
                'hot_lead_fast_path' => $strategyHints['hot_lead_fast_path'],
                'lifecycle_mode' => $strategyHints['lifecycle_mode'],
            ], 'payment_state' => (string) ($payment['state'] ?? 'none')] + ($prompts === null ? [] : ['sp' => $prompts['sp']])
                // La lista que eligió el servidor, firmada: el commit sustituye `{{PLAN_k}}` por el plan k de ESTA lista.
                + ($panorama === null ? [] : ['po' => $panorama['po']])
                + ($commercialSnapshot === null ? [] : ['cc' => UltronCommercialCatalog::stamp($commercialSnapshot)]),
        );

        return [
            'ok' => true,
            'source' => [
                'source_type' => UltronSource::INBOUND_MESSAGE,
                'source_event_id' => (int) $message->id,
                'idempotency_key' => $message->meta_message_id,
            ],
            'decision' => $decision,
            'context' => [
                'lead' => [
                    'name' => $lead->name,
                    'objective' => $lead->objective,
                    'temperature' => $lead->temperature,
                    'do_not_contact' => (bool) $lead->do_not_contact,
                    'is_member' => $lead->member_id !== null,
                ],
                'memory' => [
                    'summary' => $conversation->summary,
                    'detected_objective' => $conversation->detected_objective,
                    'primary_intent' => $conversation->primary_intent,
                    'last_intent' => $conversation->last_intent,
                    'lead_score' => (int) ($conversation->lead_score ?? 0),
                    'lead_stage' => $conversation->lead_stage,
                    'commercial_phase' => $phase,
                    'main_barrier' => $conversation->main_barrier,
                    'structured' => $memory->toArray(),
                ],
                'resolved_reference' => $resolved,
                'novelty' => $novelty,
                /*
                 * Quién es la persona, con honestidad: KNOWN (hechos del CRM),
                 * INFERRED (lo que sugiere la conversación) y UNKNOWN (lo que
                 * se puede preguntar). Temperatura por señales, ciclo de vida
                 * por hechos. A quien ya pagó no se le vende lo mismo.
                 */
                'customer' => $customer,
                /*
                 * El pago, como hecho del CRM: none | pending | approved | declined |
                 * expired, si la persona dice que pagó y si se consultó a Wompi en
                 * vivo. Nunca la URL ni la referencia.
                 */
                'payment' => $payment,
                /*
                 * Lo que el estratega no tiene que adivinar: si la persona ya
                 * quiere pagar (nada de descubrimiento), en qué modo está la
                 * relación, si ya hay con qué recomendar y qué se puede preguntar.
                 */
                'strategy_hints' => $strategyHints,
                'recent_messages' => $this->recentMessages($conversation),
                'knowledge_base' => $this->knowledge->groupedForPrompt(),
                'active_plans' => $commercialSnapshot === null ? $this->plansWithoutPrice()
                    : UltronCommercialCatalog::plansWithoutPrice($commercialSnapshot, $politica['commercial_policy'] ?? [], (string) $message->body, $commercialIds),
                /*
                 * Hechos del gimnasio que el modelo puede afirmar: clases con día y
                 * hora, cuántos entrenadores y de qué (nunca quiénes), y horario de
                 * apertura solo si existe. Lo que el CRM no tiene va como
                 * SOURCE_NOT_AVAILABLE, para que se diga que el dato no está
                 * confirmado —no que lo confirmará alguien: prometer una persona
                 * que nadie autorizó es otra forma de mentir— y se siga con lo
                 * que sí existe. Los cupos no se afirman.
                 */
                'gym' => $this->gym->forPrompt(),
                /*
                 * QUÉ HORA ES, YA INTERPRETADA.
                 *
                 * El contexto no llevaba la hora por ninguna vía, así que un
                 * saludo por franja salía de lo que el modelo se imaginara, y
                 * «buenos días» a las nueve de la noche es de las cosas que más
                 * delatan a un bot. Va con la franja y el saludo resueltos, y
                 * con el día de la semana escrito: calcular no es su trabajo, y
                 * es donde se equivoca.
                 *
                 * En hora del gimnasio, no del servidor: la aplicación corre en
                 * UTC y aquí son cinco horas menos, así que a las 02:00 UTC del
                 * martes en Neiva todavía es lunes por la noche.
                 */
                'business_time' => BusinessClock::forPrompt(),
                /*
                 * La app, desde su código: qué hace de verdad, cómo se entra y se
                 * registra uno, y los enlaces oficiales (que envía Laravel, nunca el
                 * modelo). account.has_account es hecho del CRM.
                 */
                'app' => $this->appCatalog->forPrompt((bool) data_get($customer, 'known.has_app_account', false)),
                /*
                 * La membresía de quien escribe, como hecho del CRM y solo con
                 * identidad (lead.member_id): estado, plan, fecha de fin, días,
                 * asistencia y cobro automático; sin datos personales. Lo que el
                 * asistente no resuelve solo va en team_only (staff_review).
                 */
                'membership' => $membershipFacts,
                /*
                 * Cuál cotizar cuando la pregunta es genérica («¿cuánto vale?»).
                 *
                 * Sin esto ULTRON tiene que ADIVINARLO, y adivinar mal no es un
                 * detalle: hay cuatro planes activos de 30 días, así que la
                 * elección no se deduce de `active_plans`. El id sale de la
                 * misma regla de negocio que ya usa el cerebro local
                 * (`defaultMonthlyPlan`), para que no existan dos respuestas
                 * distintas a «cuánto vale» según quién conteste.
                 *
                 * Va el id, nunca el precio: ULTRON sigue sin ver una cifra.
                 */
                'default_plan_id' => $commercialSnapshot === null ? $this->knowledge->defaultMonthlyPlan()?->id : UltronCommercialCatalog::defaultPlanId($commercialSnapshot),
                /*
                 * LO QUE EL TURNO YA TIENE DECIDIDO, ANTES DE REDACTAR.
                 *
                 * `CommercialTurnPolicy` ya existía y ya mandaba, pero sólo en
                 * `/ai/commit`: el modelo escribía a ciegas y se enteraba de la
                 * regla cuando su borrador ya había sido corregido o rechazado.
                 * Eso gasta un turno entero y produce respuestas recortadas.
                 * Aquí va la MISMA política, calculada por el mismo método,
                 * para que el redactor sepa antes de escribir si toca saludar,
                 * si hay que responder antes de preguntar y qué plan es el
                 * obligatorio de este turno.
                 *
                 * NO cambia quién manda. Commit la vuelve a calcular con la
                 * intención final que proponga el modelo y sigue siendo la
                 * autoridad; si las dos intenciones difieren, la que se aplica
                 * es la de commit. Esto es un aviso, no un permiso, y por eso
                 * viaja aquí y no como una orden que el modelo pueda editar.
                 *
                 * Sólo los diez campos que sirven para redactar. Se quedan
                 * fuera `required_plan_source` y `forbidden_plan_ids`, que son
                 * de la mecánica interna de commit —uno decide si la política
                 * puede PISAR al plan del modelo, el otro es el complemento de
                 * `allowed_plan_ids`—, y lo que no viaja no se malinterpreta.
                 */
                /*
                 * Y, solo en un turno del Studio que pide el panorama, la lista
                 * que el modelo tiene que nombrar con `{{PLAN_1}}`…`{{PLAN_3}}`
                 * (`plans_overview`, sin precio), FUERA de la lista blanca de
                 * arriba: es lo único que llega entero al redactor de S1 sin
                 * tocar n8n (plan del arquitecto §3 P-3, cambio 2).
                 */
                ...($commercialSnapshot === null ? [] : ['commercial_facts' => UltronCommercialCatalog::forPrompt($commercialSnapshot,
                    $commercialIds, $politica['commercial_policy'] ?? [], (string) $message->body)]),
                ...($commercialRuntime === null ? [] : ['commercial_runtime' => $commercialRuntime]),
                'commercial_turn_policy' => $this->politicaDelTurno($politica)
                    + ($panorama === null ? [] : ['plans_overview' => $panorama['overview']]),
                /*
                 * CÓMO vender en esta fase. No qué decir.
                 *
                 * El agente era correcto y plano: contestaba bien y no vendía.
                 * Esto le da la técnica que toca —preguntar antes de proponer,
                 * traducir en beneficio, callarse cuando la persona ya decidió—
                 * y el piso ético entero en cada turno. Son directrices de
                 * lenguaje: no traen un plan, ni una cifra, ni una herramienta,
                 * porque eso lo sigue decidiendo {@see CommercialTurnPolicy}.
                 *
                 * Las señales salen de hechos que ya están en este mismo
                 * contexto; la más importante apaga el cierre cuando la persona
                 * rechazó un plan o declaró una barrera, porque la fase la
                 * calcula la intención del último mensaje y «me interesa pero
                 * está caro» puede aterrizar en BUYING_SIGNAL.
                 */
                'sales_playbook' => UltronSalesPlaybook::forPhase($phase, UltronSalesPlaybook::signalsFrom(
                    $memory,
                    $lead->member_id !== null,
                    $conversation->main_barrier,
                    $conversation->summary,
                )),
                /*
                 * Las ÚNICAS frases comparativas que el negocio autorizó.
                 *
                 * «El mejor gimnasio de Neiva» no es una opinión de estilo: es
                 * una afirmación sobre un ranking que nadie ha medido, y un
                 * redactor no puede deducirla. Por eso {@see ComposerStyleGuard}
                 * mata el turno si aparece un superlativo con alcance geográfico
                 * o competitivo que no esté literalmente en esta lista, y por eso
                 * la lista viaja: para que el modelo sepa qué SÍ puede decir en
                 * vez de tener que adivinar dónde está la raya.
                 *
                 * Sale de la base de conocimiento (categoría `brand_copy`), así
                 * que solo la llena el negocio y solo cuenta lo aprobado. Vacía
                 * por defecto: sin aprobación, ningún superlativo pasa.
                 */
                'approved_brand_copy' => $this->knowledge->approvedBrandCopy(),
                'flags' => [
                    'can_offer_link' => $this->paymentReadiness->canGenerateAutomaticLink(),
                    'payment_readiness' => $this->paymentReadiness->state(),
                    'ultron_payment_links_enabled' => (bool) config('marketing.ultron.payment_links_enabled', false),
                ],
            ],
            'commercial_phase' => $phase,
            'allowed_transitions' => $transitions,
            'allowed_tools' => $tools,
            /*
             * Los motivos que el modelo puede alegar para pedir `staff_review`.
             * Va aquí, junto al menú de herramientas, y no sólo en el prompt,
             * por la misma razón que `allowed_tools`: un prompt se reescribe y
             * se olvida, un contrato que viaja en cada turno no. La lista es de
             * uno a propósito; lo demás lo afirma el backend.
             */
            'allowed_staff_review_reasons' => StaffReviewAuthority::MODEL_PROPOSABLE,
            'knowledge_version' => $knowledgeVersion,
            'decide_token' => $token['token'],
            'expires_at' => $token['expires_at'],
        ] + ($prompts === null ? [] : ['studio_prompts' => $prompts['response']])
            /*
             * «REGENERAR ANTES DE SUSTITUIR» (ola 4, §4.2): solo con la versión
             * del Studio aplicada, el contrato de la comprobación. Es lo que hace
             * que n8n pregunte a `ai/check`, pida hasta dos reescrituras y mande
             * la traza en el commit. Sin él (Legacy, sin negociar, la llave
             * apagada) n8n sigue el camino de hoy, con las mismas llamadas.
             */
            + (($prompts['sp']['m'] ?? null) === UltronPromptStamp::MODE_STUDIO
                ? ['regeneration' => ['contract' => UltronDraftCheck::CONTRACT, 'max_drafts' => UltronDraftCheck::MAX_DRAFTS]]
                : []);
    }

    /**
     * Últimos mensajes con el rol, el texto y la hora. Ni identificadores de
     * Meta, ni adjuntos, ni metadatos: ULTRON necesita el hilo, no el expediente.
     *
     * @return array<int, array{role:string, body:?string, at:?string}>
     */
    private function recentMessages(MarketingConversation $conversation): array
    {
        return $conversation->messages()
            ->latest('id')->limit(10)->get()
            ->map(fn (MarketingMessage $m) => [
                'role' => $m->sender_type,
                // Un mensaje de máquina con URL (el link de pago) no vuelve al modelo
                // ni al historial de n8n: la URL es pagable por quien la tenga.
                'body' => $this->redactedBody($m),
                'at' => optional($m->created_at)->toIso8601String(),
            ])->reverse()->values()->all();
    }

    /**
     * Planes activos SIN `price`.
     *
     * No es cosmético: es lo que hace imposible que ULTRON escriba una cifra
     * «de memoria». Elige un id; el precio lo pone Laravel al redactar.
     *
     * @return array<int, array<string,mixed>>
     */
    private function plansWithoutPrice(): array
    {
        return array_map(
            fn (array $p) => array_filter([
                'id' => $p['id'],
                'name' => $p['name'],
                'duration_days' => $p['duration_days'],
                'benefits' => $p['benefits'],
                // Lo que permite distinguir un plan de otro. Sin esto los
                // beneficios son idénticos dentro de cada gama y no hay con qué
                // recomendar: ULTRON acababa cotizando siempre el mismo.
                'tier' => $p['tier'] ?? null,
                'is_recommended' => $p['is_recommended'] ?? null,
                'badge' => $p['badge'] ?? null,
                'access_classes' => $p['access_classes'] ?? null,
                'restrictions' => $p['restrictions'] ?? null,
                // Rebaja REAL tomada de la fila, no una promoción inventada.
                // Va sin cifra: sólo dice que existe, y Laravel pone el número.
                'has_discount' => ! empty($p['original_price']),
            ], fn ($v) => $v !== null && $v !== []),
            $this->knowledge->activePlans(),
        );
    }

    /**
     * El menú de herramientas de este turno. `payment_link_send` solo entra cuando
     * Wompi está productivo Y el negocio autorizó el link automático
     * ({@see SalesPaymentReadinessService::canGenerateAutomaticLink()}): el modelo
     * no puede pedir lo que el sistema no puede cumplir.
     *
     * @return string[]
     */
    public function allowedTools(?int $conversationId = null): array
    {
        return array_values(array_merge(self::V1_ALLOWED_TOOLS, $this->canOfferLink($conversationId) ? [SalesIntents::TOOL_PAYMENT_LINK_SEND] : []));
    }

    /**
     * Lo que el modelo ve donde había una cifra.
     *
     * Deliberadamente NO es el marcador que Laravel sustituye
     * ({@see UltronDraftPlaceholders::PRICE}). Reutilizarlo parecía elegante
     * —el modelo lee lo mismo que puede escribir— y era un arma: «esto parece
     * un precio» es una heurística, así que un año, un teléfono o un NIT del
     * historial se convertirían en el precio REAL del plan en cuanto el modelo
     * copiara la frase. Un marcador que nadie resuelve no puede fabricar una
     * cifra: en el peor caso el texto queda raro, y eso se ve.
     */
    private const PRICE_MARK = '[precio]';

    /**
     * Un mensaje del historial tal y como PUEDE verlo el modelo.
     *
     * Lo que dice la PERSONA va intacto: «tengo 50.000» es el dato con el que se
     * la entiende, y sin él no hay forma de responderle. Lo que escribió la
     * MÁQUINA pierde dos cosas:
     *
     *  - la URL (el link de pago es pagable por quien lo tenga), y
     *  - la CIFRA, que es la que cierra la puerta de atrás: el precio entra en el
     *    mensaje DESPUÉS de validar ({@see UltronDraftPlaceholders}), sale por
     *    WhatsApp, queda guardado y volvía al modelo en el turno siguiente. Un
     *    modelo que lee su propia cifra la repite, y su propio guard de salida
     *    la rechaza (`machine_reply_invented_price`): la persona se quedaba sin
     *    respuesta ese turno por un número que le dimos nosotros.
     */
    private function redactedBody(MarketingMessage $m): ?string
    {
        if ($m->sender_type === MarketingMessage::SENDER_LEAD) {
            return $m->body;
        }

        if (OutboundContentGuard::containsUrl((string) $m->body)) {
            // El link de pago es pagable por quien lo tenga: el mensaje entero
            // desaparece, incluida la frase que lo anunciaba.
            if (data_get($m->metadata, 'kind') === 'payment_link') {
                return '[link de pago enviado]';
            }

            /*
             * Los enlaces de la app viajan DENTRO de la respuesta desde que
             * dejaron de salir en un mensaje aparte. Taparla entera le borraría
             * al modelo lo que acaba de decir —y un modelo que no recuerda su
             * último mensaje se repite—, así que se tapan sólo las URLs. Si la
             * limpieza no queda convincente, se cae al texto opaco de siempre.
             */
            $limpio = OutboundContentGuard::withoutUrls((string) $m->body);

            return $limpio === null ? '[enlace enviado por el CRM]' : $this->withoutPrices($limpio);
        }

        return $this->withoutPrices($m->body);
    }

    /**
     * El texto sin cifras de precio, todavía legible.
     *
     * «Esto parece un precio» se pregunta con la definición que YA existe
     * ({@see SalesAgentDecisionSchema::PRICE_PATTERN}, la misma del validador y
     * del guard de salida). Dos regex distintas para la misma pregunta son dos
     * reglas que se separan el día que cambie una, y la que se quedara corta
     * sería precisamente la fuga.
     */
    private function withoutPrices(?string $body): ?string
    {
        if ($body === null || ! SalesAgentDecisionSchema::containsPrice($body)) {
            return $body;
        }

        $masked = preg_replace(SalesAgentDecisionSchema::PRICE_PATTERN, self::PRICE_MARK, $body);

        if ($masked === null) {
            // Fail-closed: si la sustitución falla no se devuelve el original,
            // que es justo el texto con la cifra dentro.
            return '[mensaje del CRM]';
        }

        /*
         * El patrón detecta, no delimita: sobre «$80.000 COP» acierta tres veces
         * («$8», «0.000», «COP») y dejaría el marcador tartamudeando. El caso que
         * importa de verdad es el formato que el CRM genera para los planes de
         * siete cifras —«$1.770.000 COP», {@see formatCop()}—, donde los grupos de
         * miles quedan separados por el punto: sin juntar también por ahí, el
         * modelo leía «[precio].[precio]» y podía copiarlo tal cual.
         */
        $mark = preg_quote(self::PRICE_MARK, '/');

        return preg_replace('/'.$mark.'(?:[\s.,]*'.$mark.'|[.,]\d{3})+/', self::PRICE_MARK, $masked) ?? '[mensaje del CRM]';
    }
}
