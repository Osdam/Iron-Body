<?php

namespace App\Services\Marketing\Ultron;

use App\Models\MarketingConversation;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\MarketingKnowledgeBaseService;
use App\Services\Marketing\SalesAgentDecisionSchema;
use App\Services\Marketing\SalesConversationReplyService;
use App\Services\Marketing\SalesIntents;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Carga y actualiza la {@see ConversationMemory} de una conversación.
 *
 * La actualización ocurre en commit, con el texto que DE VERDAD salió y el
 * plan real que se cotizó: la memoria registra lo entregado, no lo propuesto.
 * La carga en decide es pura (sin escrituras) y añade lo que se puede derivar
 * de los mensajes sin guardarlo: la pregunta del usuario que sigue sin
 * respuesta porque ningún mensaje nuestro la siguió.
 */
final class ConversationMemoryService
{
    /** Preguntas que el CRM sabe que ya respondió, por intención. */
    private const INTENT_TO_FACT = [
        SalesIntents::LOCATION_QUESTION => 'location',
        SalesIntents::PRICING_QUESTION => 'price',
        SalesIntents::SCHEDULE_QUESTION => 'schedule',
    ];

    public const GOAL_COURTESY = 'courtesy_request';

    public const GOAL_COLLECTING = 'collecting';

    public const GOAL_REQUESTED = 'requested';

    /** Horas que una visita a medio concretar sigue siendo el tema de la conversación. */
    public const GOAL_COLLECTING_HOURS = 24;

    private const OFERTAS = [
        'explain_how_to_start' => '/(como (empezar|iniciar|seguir|inscribirte|arrancar)|los pasos|siguiente paso)/u',
        'send_payment_link' => '/(link|enlace).{0,20}(pago|pagar)|pago.{0,20}(link|enlace)/u',
        'book_visit' => '/(visita|valoracion|cita|agendar|agendemos|pases a conocer)/u',
        'plan_details' => '/(detalles|te cuente mas|te explique (los|las) (planes|opciones)|te cuente sobre|te cuente como|te explique como|profundi)/u',
        'plan_recommendation' => '/(te recomiende|te recomiendo|que plan|cual plan|opciones)/u',
    ];

    /**
     * Las mismas ofertas, DE USTED (cierre V2, apartado 4, H4-9; añadido del
     * lead del 19-11), clase por clase y en el mismo orden. Solo con la
     * versión del Studio en «profesional»: entonces «¿Quiere que le cuente
     * cómo empezar?» se anota como oferta igual que su forma de tú, y un «sí»
     * posterior se resuelve contra ella. Sin ese tono no se miran.
     */
    private const OFERTAS_DE_USTED = [
        'explain_how_to_start' => '/(como (empezar|iniciar|seguir|inscribirse|arrancar)|los pasos|siguiente paso)/u',
        'send_payment_link' => '/(link|enlace).{0,20}(pago|pagar)|pago.{0,20}(link|enlace)/u',
        'book_visit' => '/(visita|valoracion|cita|agendar|agendemos|pase a conocer)/u',
        'plan_details' => '/(detalles|le cuente mas|le explique (los|las) (planes|opciones)|le cuente sobre|le cuente como|le explique como|profundi)/u',
        'plan_recommendation' => '/(le recomiende|le recomiendo|que plan|cual plan|opciones)/u',
    ];

    /** El verbo que hace de una pregunta una oferta: de tú (siempre) y de usted (solo con «profesional»). */
    private const VERBO_DE_OFERTA = '/\b(quieres|te gustaria|te interesa|prefieres|deseas|te parece)\b/u';

    /**
     * La oferta de usted es una CONSTRUCCIÓN dirigida a la persona, al abrir la
     * pregunta (G7 del lead, S-7 de `security`): «¿Quiere que le…?», «¿Le
     * gustaría…?», «¿Le interesa…?», «¿Prefiere…?», «¿Desea…?», «¿Le
     * parece…?». La mera presencia del verbo no basta, porque de usted
     * coincide con la tercera persona: «¿Sabe qué quiere decir el enlace de
     * pago?» o «¿El equipo desea revisar su pago?» no ofrecen nada, y anotarlas
     * como oferta de cobro abría la vía rápida de compra a un «sí» posterior.
     */
    private const VERBO_DE_OFERTA_DE_USTED = '/^\s*¿?\s*((y|o|entonces|bueno|listo|perfecto|claro)\s*,?\s+)?(usted\s+)?(quiere\s+que\s+le|le\s+gustaria|le\s+interesa|prefiere|desea|le\s+parece)\b/u';

    /** La recomendación que se le hace a la persona: de tú (siempre) y de usted (solo con «profesional»; m-6). */
    private const RECOMIENDA = '/(te recomiendo|te recomendaria|lo que mejor te (sirve|encaja)|el ideal para ti)/u';

    private const RECOMIENDA_DE_USTED = '/\b(le recomiendo|le recomendaria|lo que mejor le (sirve|encaja)|el ideal para usted)\b/u';

    /**
     * Cómo empezar, contado: neutro o de tú (siempre) y de usted (solo con
     * «profesional»; m-6). De usted, solo construcciones dirigidas a la
     * persona: «viene con SU documento», «llega y…», «se inscribe»; «el plan
     * viene con acceso…» (tercera persona) no es cómo empezar.
     */
    private const COMO_EMPEZAR = '/(para empezar|para iniciar|el primer paso|los pasos|vienes con|llegas y|te inscribes)/u';

    private const COMO_EMPEZAR_DE_USTED = '/\b(viene con su|llega y|se inscribe)\b/u';

    /**
     * ¿El ENTRANTE pregunta cómo empezar? La misma regla {@see self::COMO_EMPEZAR}
     * con la que la memoria reconoce que se contó, sobre el texto de la persona
     * en minúsculas (IM-OC-1 (b): «¿Cómo hago para empezar?»).
     */
    public static function preguntaComoEmpezar(string $inbound): bool
    {
        return preg_match(self::COMO_EMPEZAR, mb_strtolower($inbound)) === 1;
    }

    /**
     * Con varios planes en juego, una pregunta de ELECCIÓN no deja en foco ni el plan del turno (B-1, corrección final de
     * la unidad 7, 30-11-2026: «ante varios planes o ambigüedad, ninguno»): «¿Prefiere el mensual o el Élite?» es ambigua
     * aunque los detectores solo vean el Élite. Es de elección, sobre el texto normalizado, si lleva la disyunción («o»,
     * «u») como palabra suelta o el interrogativo de elección («cuál», «cuáles»).
     */
    private const PREGUNTA_DE_ELECCION = '/\b(o|u|cual|cuales)\b/u';

    /**
     * Ni una pregunta que COORDINA planes: «y» seguida de artículo («¿Le gustaría conocer el Plan Día y el mensual?»),
     * aunque uno vaya en una forma que no ve ningún detector (B-1, medido en b1).
     */
    private const COORDINA_PLANES = '/\by\s+(el|la|los|las|del)\b/u';

    public function __construct(
        private readonly MarketingKnowledgeBaseService $knowledge,
    ) {}

    public function load(MarketingConversation $conversation): ConversationMemory
    {
        $memory = ConversationMemory::fromArray(is_array($conversation->memory) ? $conversation->memory : null);

        // Derivado, no guardado: la última pregunta de la persona a la que no
        // siguió ningún mensaje nuestro sigue sin responder.
        $memory = $this->withUnresolvedQuestion($conversation, $memory);

        return $this->withoutStaleGoal($memory);
    }

    /**
     * Un objetivo en recogida de datos caduca solo.
     *
     * «Te faltaba decirme la hora» tiene sentido al minuto siguiente y es
     * absurdo tres días después: quien vuelve tras un fin de semana no está
     * retomando una visita, está empezando otra vez. Se decide al LEER y no
     * se persiste, igual que la pregunta sin resolver: el hecho sigue en la
     * fila por si hace falta auditarlo, pero el turno no lo ve.
     */
    private function withoutStaleGoal(ConversationMemory $memory): ConversationMemory
    {
        $goal = $memory->activeGoal();
        if ($goal === null || $goal['status'] !== self::GOAL_COLLECTING || $goal['since'] === null) {
            return $memory;
        }

        try {
            $desde = Carbon::parse($goal['since']);
        } catch (Throwable) {
            // Una fecha ilegible no es un objetivo vigente ni caducado: se deja como está.
            return $memory;
        }

        if ($desde->diffInHours(now()) < self::GOAL_COLLECTING_HOURS) {
            return $memory;
        }

        $data = $memory->toArray();
        $data['active_goal'] = null;

        return ConversationMemory::fromArray($data);
    }

    /**
     * Registra un turno cuya respuesta SALIÓ.
     *
     * @param  array<string,mixed>  $resolution  lo que decidió {@see ReferenceResolver} para este mensaje
     * @param  array<int,array<string,mixed>>|null  $acceptedPlans  los planes que el texto puede dar por tratados (el recibo: los de su diario)
     * @param  array<int,array<string,mixed>>|null  $namedPlans  los planes cuyos nombres se buscan para saber si el texto nombra varios; por defecto, los mismos
     */
    public function recordSentTurn(
        MarketingConversation $conversation,
        MarketingMessage $inbound,
        string $replyFinal,
        ?Plan $plan,
        string $intent,
        array $resolution,
        ?int $outboundMessageId,
        bool $esUltimoRecurso = false,
        ?string $tono = null,
        ?array $acceptedPlans = null,
        ?array $namedPlans = null,
    ): ConversationMemory {
        $m = ConversationMemory::fromArray(is_array($conversation->memory) ? $conversation->memory : null);
        $at = now()->toIso8601String();
        $mid = (int) ($outboundMessageId ?? 0);
        $reply = SalesAgentDecisionSchema::normalize($replyFinal);

        // Lo que la persona preguntó y a qué se refería. Redactado: la memoria
        // vive más que la ventana de mensajes y el modelo la lee cada turno.
        $m->userAsked(MemoryRedactor::lead($this->questionIn((string) $inbound->body)), $at, (int) $inbound->id);
        $m->referenceResolved($resolution);
        if (in_array($resolution['type'] ?? null, [ReferenceResolver::ACCEPT_OFFER, ReferenceResolver::DECLINE_OFFER], true)) {
            $m->offerResolved();
        }
        if (($resolution['type'] ?? null) === ReferenceResolver::CHOOSE_PLAN && ($resolution['plan_id'] ?? null) !== null) {
            $m->commitTo((int) $resolution['plan_id'], $at);
        }
        if (in_array($intent, [SalesIntents::HIGH_INTENT_CLOSE, SalesIntents::PAYMENT_LINK_REQUEST], true) && $plan !== null) {
            $m->commitTo($plan->id, $at);
        }

        // Lo que se entregó de verdad.
        $recomienda = false;
        if ($plan !== null) {
            if (preg_match('/\$\s?\d|\d{2,3}[.,]\d{3}|cop\b/u', $reply) === 1) {
                $m->deliverPrice($plan->id, $at, $mid);
            }
            foreach ($plan->benefitsArray() as $benefit) {
                if ($this->mentions($reply, (string) $benefit)) {
                    $m->deliverBenefit($plan->id, (string) $benefit, $at);
                }
            }
            $m->discussPlan($plan->id);
            if (preg_match(self::RECOMIENDA, $reply) === 1 || (UltronFormalReplies::aplica($tono) && preg_match(self::RECOMIENDA_DE_USTED, $reply) === 1)) {
                $m->recommend([$plan->id], $at);
                $recomienda = true;
            }
        }
        $planes = $acceptedPlans ?? $this->knowledge->activePlans();
        foreach ($this->plansNamedIn($reply, $planes) as $id) {
            $m->discussPlan($id);
        }
        foreach ($this->knowledge->activeItems() as $item) {
            $content = SalesAgentDecisionSchema::normalize(trim((string) $item->content));
            if (mb_strlen($content) >= 12 && str_contains($reply, mb_substr($content, 0, min(25, mb_strlen($content))))) {
                $m->deliverFact('kb:'.$item->category.':'.$item->id, $at, $mid);
                if ($item->category === 'location') {
                    $m->deliverFact('location', $at, $mid);
                }
            }
        }
        if (preg_match('/\b(\d+|dos|tres|cuatro|cinco|seis)\s+entrenador/u', $reply) === 1) {
            $m->deliverFact('trainers_count', $at, $mid);
        }
        if (preg_match(self::COMO_EMPEZAR, $reply) === 1 || (UltronFormalReplies::aplica($tono) && preg_match(self::COMO_EMPEZAR_DE_USTED, $reply) === 1)) {
            $m->deliverFact('how_to_start', $at, $mid);
        }
        if (isset(self::INTENT_TO_FACT[$intent])) {
            $m->answerQuestion(self::INTENT_TO_FACT[$intent], $at);
        }
        if (in_array($intent, [SalesIntents::PRICE_OBJECTION, SalesIntents::DELAY_OBJECTION], true)) {
            $m->seeObjection($intent, $at);
        }

        // Lo que el agente dejó abierto: su última pregunta y, si era una oferta,
        // cuál. Sin cifras: el texto final lleva el precio puesto y el modelo no
        // debe volver a verlo por esta vía.
        $question = $this->lastQuestionIn($replyFinal);
        $offerKind = $question === null ? null : $this->offerKindOf($question, $tono);

        /*
         * UN TEXTO DE RELLENO NO BORRA LO QUE SÍ SE OFRECIÓ.
         *
         * El último recurso es lo que sale cuando el texto del modelo no puede
         * salir: pregunta qué necesitas y no ofrece nada. Sin esta excepción
         * pisaba la oferta viva —`agentAsked` sobreescribe siempre— y un «sí,
         * por favor» posterior dejaba de resolverse contra «te explico cómo
         * empezar». Lo cazó el arco de memoria, que guarda un incidente real.
         *
         * La pregunta sí se anota: es la última que hizo el agente. Lo que no
         * se toca es la OFERTA.
         */
        if ($esUltimoRecurso && $offerKind === null && $m->get('last_agent_offer') !== null) {
            $m->touch($at);
            $conversation->forceFill(['memory' => $m->toArray()])->save();

            return $m;
        }

        /*
         * VARIOS PLANES EN JUEGO: LA PREGUNTA FINAL NO FIJA NINGUNO ({@see ConversationMemory::severalPlansListed()}).
         *
         * Hay varios planes en juego si el texto de este turno nombra varios —también por el nombre corto
         * ({@see self::plansNamedForFocus()})— o si sigue en pie una lista de un turno anterior. Entonces la pregunta final
         * no fija ningún plan, sea oferta o no y lleve el conector que lleve: un nombre que ningún detector ve («el
         * mensual», «la promo») bastaba para que «¿Le gustaría comparar el Plan Mensual con la promo?» pareciera de un solo
         * plan, y un «sí» lo imponía (B-1, corrección final de la unidad 7, autorizada por el propietario el 30-11-2026:
         * «ante varios planes o ambigüedad, ninguno»). Lo que señala la persona ya lo resolvió
         * {@see ConversationMemory::referenceResolved()}. Del agente solo queda en foco el plan de su turno: si el texto lo
         * nombra o lleva SU precio —como lo prueba el recibo: el recibo ya descarta el plan que el texto no nombra
         * ({@see UltronCommitService}), el escritor síncrono no—, en el mismo turno solo si además lo recomienda, y nunca
         * con una pregunta de elección ni con una que coordina planes. Si no, ninguno: queda la marca, o la lista que había.
         * Con un solo plan en juego, la regla de siempre.
         */
        $nombrados = $this->plansNamedForFocus($replyFinal, $namedPlans ?? $planes);
        $varios = count($nombrados) > 1;
        $planId = $plan?->id ?? $m->pendingPlanId();
        if ($varios || $m->hasListInFocus()) {
            $normalizada = SalesAgentDecisionSchema::normalize((string) $question);
            $sostiene = $plan !== null && ($recomienda || ! $varios)
                && (in_array((int) $plan->id, $nombrados, true) || str_contains($replyFinal, (new SalesConversationReplyService)->formatCop((float) $plan->price)))
                && preg_match(self::PREGUNTA_DE_ELECCION, $normalizada) !== 1 && preg_match(self::COORDINA_PLANES, $normalizada) !== 1;
            $planId = $sostiene ? (int) $plan->id : null;
        }
        $m->agentAsked(MemoryRedactor::agent($question), $offerKind, $planId, $at, $mid);
        if ($varios && $planId === null) {
            sort($nombrados);
            $m->severalPlansListed($nombrados, $at);
        }

        /*
         * OFRECER LA VISITA ABRE UN OBJETIVO; DECIR QUE NO LO CIERRA.
         *
         * `last_agent_offer` no sirve para esto: la siguiente pregunta del
         * agente la pisa. Así se perdió la cortesía en la prueba física —se
         * ofreció, la persona dio el día, y el turno siguiente vendió un plan
         * porque para entonces la oferta viva era otra—. El objetivo dura
         * hasta que se registra, se rechaza o caduca.
         */
        if ($offerKind === 'book_visit' && ! $m->hasActiveGoal(self::GOAL_COURTESY)) {
            $conocido = (array) ($m->get('courtesy_request') ?? []);
            $m->setActiveGoal(self::GOAL_COURTESY, self::GOAL_COLLECTING, [
                'date' => $conocido['date'] ?? null,
                'time' => $conocido['time'] ?? null,
            ], $at);
        }
        if ($m->hasActiveGoal(self::GOAL_COURTESY, self::GOAL_COLLECTING)
            && (($resolution['type'] ?? null) === ReferenceResolver::DECLINE_OFFER
                || CommercialTurnPolicy::declinesVisit((string) $inbound->body))) {
            $m->clearActiveGoal();
        }

        /*
         * Ya saludamos. Esto es un HECHO del CRM, no una instrucción.
         *
         * El prompt pedía no repetir el saludo y el segundo turno de una
         * prueba física volvió a abrir con «Buenas tardes»: no había nada que
         * consultar. Se marca en cuanto sale el primer mensaje nuestro, salga
         * con saludo o sin él, porque a partir de ahí la conversación ya
         * empezó.
         */
        if ($outboundMessageId !== null) {
            $m->greeted($at, $outboundMessageId, true);
        }

        $m->touch($at);
        $conversation->forceFill(['memory' => $m->toArray()])->save();

        return $m;
    }

    /**
     * La persona dijo que no a un plan: queda anotado para no insistir.
     *
     * «Menciona otro plan» y «está muy caro» son un no a ESE plan, y volver a
     * ofrecérselo en el turno siguiente es no haber escuchado.
     */
    public function recordPlanRejected(MarketingConversation $conversation, int $planId): ConversationMemory
    {
        $m = ConversationMemory::fromArray(is_array($conversation->memory) ? $conversation->memory : null);
        $m->rejectPlan($planId)->touch(now()->toIso8601String());
        $conversation->forceFill(['memory' => $m->toArray()])->save();

        return $m;
    }

    /**
     * Los planes cuyo NOMBRE está en el texto, en el orden de `$plans`: lo que la memoria da por tratado y lo que el
     * diario del commit anota como nombrado, con la misma regla.
     *
     * Un nombre que también es palabra del calendario sólo cuenta ESCRITO ENTERO. «¿Qué días tienes disponibles en la
     * semana?» anotaba el Plan Semana como discutido; a partir de ahí era el plan pendiente, la novedad ofrecía sus
     * beneficios como «lo fresco» y el redactor lo nombró. Así entró «Plan Semana» en una conversación donde nadie
     * había hablado de planes.
     *
     * @param  iterable<array<string,mixed>>  $plans  con `id` y `name`
     * @return int[]
     */
    public function plansNamedIn(string $text, iterable $plans): array
    {
        $texto = SalesAgentDecisionSchema::normalize($text);
        $ids = [];
        foreach ($plans as $p) {
            $full = SalesAgentDecisionSchema::normalize((string) ($p['name'] ?? ''));
            $core = trim(preg_replace('/^plan\s+/u', '', $full) ?? '');
            if ($core === '') {
                continue;
            }
            $patron = ReferenceResolver::isCalendarWord($core) ? $full : $core;
            if (preg_match('/\b'.preg_quote($patron, '/').'\b/u', $texto) === 1) {
                $ids[] = (int) $p['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Los planes nombrados que cuentan para el FOCO y para las filas del diario del commit: los de
     * {@see self::plansNamedIn()} más los de la política ({@see CommercialTurnPolicy::plansNamedIn()}), que lee también
     * el nombre corto con mayúscula («el Mensual»). Con solo el primero, «El Mensual y el Élite incluyen…, ¿cuál
     * prefiere?» nombraba un plan, el Élite, y un «sí» lo elegía. Lo que se da por tratado sigue con la regla estricta.
     *
     * @param  array<int,array<string,mixed>>  $plans  con `id` y `name`
     * @return int[]
     */
    public function plansNamedForFocus(string $text, array $plans): array
    {
        return array_values(array_unique([...$this->plansNamedIn($text, $plans), ...CommercialTurnPolicy::plansNamedIn($text, $plans)]));
    }

    /** Un turno sin respuesta nuestra deja constancia de a qué se refería la persona. */
    public function recordSilentTurn(MarketingConversation $conversation, MarketingMessage $inbound, array $resolution): ConversationMemory
    {
        $m = ConversationMemory::fromArray(is_array($conversation->memory) ? $conversation->memory : null);
        $at = now()->toIso8601String();
        $m->userAsked(MemoryRedactor::lead($this->questionIn((string) $inbound->body)), $at, (int) $inbound->id);
        $m->referenceResolved($resolution)->touch($at);
        $conversation->forceFill(['memory' => $m->toArray()])->save();

        return $m;
    }

    /**
     * Planes vendibles con nombre y beneficios: la forma que consumen el
     * resolutor y la guía de novedad. Sin precios.
     *
     * @return array<int, array{id:int, name:string, benefits:string[]}>
     */
    public function sellablePlansForMemory(): array
    {
        $out = [];
        /*
         * EN EL ORDEN DEL NEGOCIO, no por duración.
         *
         * Por duración, el primero era el Plan Semana (siete días), y la guía
         * de novedad tomaba sus beneficios como «lo fresco que contar» desde
         * el primer turno, sin que nadie hubiera hablado de planes. Así llegó
         * «Plan Semana» a la boca del redactor en una prueba física. El
         * insignia va primero, igual que en `activePlans()`.
         */
        foreach (Plan::query()->sellable()->orderByDesc('is_recommended')->orderBy('sort_order')->get() as $p) {
            $out[] = ['id' => (int) $p->id, 'name' => (string) $p->name, 'benefits' => array_values($p->benefitsArray())];
        }

        return $out;
    }

    private function withUnresolvedQuestion(MarketingConversation $conversation, ConversationMemory $memory): ConversationMemory
    {
        $recent = $conversation->messages()->latest('id')->limit(6)->get()->reverse()->values();
        $pending = null;
        foreach ($recent as $msg) {
            if ($msg->direction === MarketingMessage::DIRECTION_INBOUND) {
                $q = MemoryRedactor::lead($this->questionIn((string) $msg->body));
                if ($q !== null) {
                    $pending = ['source' => 'lead_verbatim', 'text' => $q, 'at' => optional($msg->created_at)->toIso8601String(), 'message_id' => (int) $msg->id];
                }
            } elseif ($msg->sender_type === MarketingMessage::SENDER_AI || $msg->sender_type === MarketingMessage::SENDER_HUMAN) {
                $pending = null;
            }
        }

        $data = $memory->toArray();
        $data['unresolved_question'] = $pending;

        return ConversationMemory::fromArray($data);
    }

    /** El texto es una pregunta si lleva «?» o empieza como una. */
    private function questionIn(string $text): ?string
    {
        $t = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($t === '') {
            return null;
        }
        $n = SalesAgentDecisionSchema::normalize($t);
        if (str_contains($t, '?') || preg_match('/^(que|cual|cuales|cuanto|cuantos|cuanta|cuantas|como|donde|cuando|quien|tienes|tienen|hay|puedo|se puede|me (puedes|podrias))\b/u', $n) === 1) {
            return mb_substr($t, 0, 200);
        }

        return null;
    }

    private function lastQuestionIn(string $reply): ?string
    {
        // «…te queda en [precio], ¿quieres que te explique cómo empezar?» son
        // dos frases: la pregunta empieza en el «¿».
        $sentences = preg_split('/(?<=[.!?])\s+|,\s*(?=¿)/u', trim($reply)) ?: [];
        for ($i = count($sentences) - 1; $i >= 0; $i--) {
            $s = trim($sentences[$i]);
            if ($s !== '' && str_ends_with($s, '?')) {
                return mb_substr($s, 0, 200);
            }
        }

        return null;
    }

    /**
     * Anota la solicitud de cortesía en la memoria de la conversación.
     *
     * El dato nace de un EFECTO —la fila que se acaba de escribir—, no de
     * leer el texto, así que sigue el patrón de `recordPaymentLink()`: cargar,
     * tocar una sola clave y guardar. Sirve para dos cosas concretas: no
     * volver a preguntar un día que la persona ya dijo, y saber que hay algo
     * vivo cuando diga «mejor el domingo» o «cancélalo».
     *
     * @param  array<string,mixed>  $datos
     */
    public function recordCourtesyRequest(MarketingConversation $conversation, array $datos): void
    {
        $m = $this->load($conversation);
        $d = $m->toArray();
        $d['courtesy_request'] = $datos;

        $m = ConversationMemory::fromArray($d);
        $m->setActiveGoal(self::GOAL_COURTESY, self::GOAL_REQUESTED, [
            'date' => $datos['date'] ?? null,
            'time' => $datos['time'] ?? null,
            // La cita solicitada de la Agenda comercial (`marketing_appointments`).
            'appointment_id' => $datos['appointment_id'] ?? null,
        ], (string) ($datos['at'] ?? now()->toIso8601String()));

        $conversation->forceFill(['memory' => $m->toArray()])->save();
    }

    /**
     * La visita se ofreció o se pidió, pero todavía faltan el día o la hora.
     *
     * Es el estado que no existía: la herramienta se pedía sin hora, la
     * autoridad la rechazaba —correcto— y de ese rechazo no quedaba nada. El
     * turno siguiente no tenía forma de saber que había una visita a medio
     * concretar, y se ponía a vender. Lo que ya se sabe (el día, si lo dio)
     * se guarda para no volver a preguntarlo.
     *
     * @param  array{date?:?string,time?:?string}  $conocido
     */
    public function recordCourtesyCollecting(MarketingConversation $conversation, array $conocido): void
    {
        $m = $this->load($conversation);
        $previo = $m->activeGoal();
        /*
         * Sólo se suma a lo que se estaba RECOGIENDO. Los datos de una visita ya
         * solicitada son el hueco registrado: heredarlos dejaba «mejor el
         * viernes» con la hora de la visita vieja, y el turno siguiente la
         * registraba sin que nadie la hubiera dicho para el viernes.
         */
        $data = array_merge(
            $previo !== null && $previo['kind'] === self::GOAL_COURTESY && ($previo['status'] ?? null) === self::GOAL_COLLECTING ? $previo['data'] : [],
            array_filter(['date' => $conocido['date'] ?? null, 'time' => $conocido['time'] ?? null]),
        );
        $m->setActiveGoal(self::GOAL_COURTESY, self::GOAL_COLLECTING, $data, now()->toIso8601String());

        $conversation->forceFill(['memory' => $m->toArray()])->save();
    }

    /**
     * Laravel preguntó «¿a. m. o p. m.?» para la visita: queda PENDIENTE la
     * aclaración —el día y las lecturas— para que la respuesta («7 p. m.») la
     * resuelva Laravel, no la etiqueta que ponga el modelo.
     *
     * No toca lo demás del objetivo. Una visita ya solicitada sigue solicitada
     * con su día, su hora y su cita: la agenda no cambió, y el objetivo dice lo
     * mismo que la agenda. Medido en el canario (2026-10-04): pasarla a
     * «recogida» perdía la cita del objetivo justo cuando la persona pedía
     * moverla. Sin visita solicitada, el objetivo queda en recogida con ese día.
     *
     * @param  array<int,string>  $opciones
     */
    public function recordCourtesyHourQuestion(MarketingConversation $conversation, string $fecha, array $opciones): void
    {
        $m = $this->load($conversation);
        $previo = $m->activeGoal();
        $pendiente = ['date' => $fecha, 'options' => array_values($opciones), 'at' => now()->toIso8601String()];
        $deVisita = $previo !== null && $previo['kind'] === self::GOAL_COURTESY;

        if ($deVisita && $previo['status'] === self::GOAL_REQUESTED) {
            $m->setActiveGoal(self::GOAL_COURTESY, self::GOAL_REQUESTED, array_merge($previo['data'], ['pending_hour' => $pendiente]), now()->toIso8601String());
        } else {
            // La hora es justo lo que se aclara: una recogida antes ya no vale.
            $recogido = $deVisita && $previo['status'] === self::GOAL_COLLECTING ? array_diff_key($previo['data'], ['time' => true]) : [];
            $m->setActiveGoal(self::GOAL_COURTESY, self::GOAL_COLLECTING, array_merge($recogido, ['date' => $fecha, 'pending_hour' => $pendiente]), now()->toIso8601String());
        }

        $conversation->forceFill(['memory' => $m->toArray()])->save();
    }

    /** Cancelar la visita cierra el objetivo; la fila de la solicitud queda, cancelada, para auditar. */
    public function recordCourtesyCancelled(MarketingConversation $conversation): void
    {
        $m = $this->load($conversation);
        $d = $m->toArray();
        if (is_array($d['courtesy_request'] ?? null)) {
            $d['courtesy_request']['status'] = 'cancelled';
        }
        $m = ConversationMemory::fromArray($d)->clearActiveGoal();

        $conversation->forceFill(['memory' => $m->toArray()])->save();
    }

    /**
     * La clase de oferta de la última pregunta del agente, o null si no ofrece.
     * Con `$tono` = «profesional» también las de usted ({@see self::OFERTAS_DE_USTED}),
     * solo si la pregunta abre con una construcción de oferta dirigida a la
     * persona ({@see self::VERBO_DE_OFERTA_DE_USTED}, G7); sin él, exactamente
     * como siempre.
     */
    private function offerKindOf(string $question, ?string $tono = null): ?string
    {
        $q = SalesAgentDecisionSchema::normalize($question);
        $deUsted = UltronFormalReplies::aplica($tono);
        if (preg_match(self::VERBO_DE_OFERTA, $q) !== 1 && ! ($deUsted && preg_match(self::VERBO_DE_OFERTA_DE_USTED, $q) === 1)) {
            return null;
        }
        foreach (self::OFERTAS as $kind => $rx) {
            if (preg_match($rx, $q) === 1 || ($deUsted && preg_match(self::OFERTAS_DE_USTED[$kind], $q) === 1)) {
                return $kind;
            }
        }

        return 'generic_offer';
    }

    private function mentions(string $normalizedReply, string $benefit): bool
    {
        $b = SalesAgentDecisionSchema::normalize(trim($benefit));
        if (mb_strlen($b) < 6) {
            return false;
        }
        // Los beneficios se redactan a mano: basta con que aparezcan sus dos
        // primeras palabras significativas seguidas.
        $words = array_values(array_filter(preg_split('/\s+/u', $b) ?: [], fn ($w) => mb_strlen($w) >= 4));
        if (count($words) >= 2) {
            return str_contains($normalizedReply, $words[0].' '.$words[1]) || str_contains($normalizedReply, $b);
        }

        return str_contains($normalizedReply, $b);
    }

    /**
     * El motor de pagos deja constancia del link vivo: referencia, plan, vigencia y
     * cuándo salió. Nunca la URL: esa vive en la transacción.
     *
     * @param  array<string,mixed>  $context
     */
    public function recordPaymentLink(MarketingConversation $conversation, array $context): void
    {
        $data = ConversationMemory::fromArray(is_array($conversation->memory) ? $conversation->memory : null)->toArray();
        $data['payment_context'] = array_filter($context, fn ($v) => $v !== null) + ['updated_at' => now()->toIso8601String()];
        $conversation->forceFill(['memory' => ConversationMemory::fromArray($data)->toArray()])->save();
    }

    /** El pago cambió de estado (aprobado, rechazado, vencido): la memoria lo sabe antes del siguiente turno. */
    public function recordPaymentOutcome(MarketingConversation $conversation, string $outcome, string $reference): void
    {
        $data = ConversationMemory::fromArray(is_array($conversation->memory) ? $conversation->memory : null)->toArray();
        $ctx = is_array($data['payment_context'] ?? null) ? $data['payment_context'] : [];
        $data['payment_context'] = array_filter($ctx + ['reference' => $reference], fn ($v) => $v !== null) + ['status' => $outcome, $outcome.'_at' => now()->toIso8601String(), 'updated_at' => now()->toIso8601String()];
        $conversation->forceFill(['memory' => ConversationMemory::fromArray($data)->toArray()])->save();
    }

    /** Los enlaces de la app ya se enviaron: el siguiente turno no los vuelve a anunciar como novedad. */
    public function recordAppLinksSent(MarketingConversation $conversation): void
    {
        $data = ConversationMemory::fromArray(is_array($conversation->memory) ? $conversation->memory : null)->toArray();
        $ctx = is_array($data['app_context'] ?? null) ? $data['app_context'] : [];
        // array_merge y no `+`: la unión de arrays de PHP conserva la clave
        // existente, y la marca quedaba congelada en el primer envío; el freno
        // de execAppLinks la lee y solo frenaba durante la primera hora.
        $data['app_context'] = array_merge($ctx, ['links_sent_at' => now()->toIso8601String()]);
        $conversation->forceFill(['memory' => ConversationMemory::fromArray($data)->toArray()])->save();
    }
}
