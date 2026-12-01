<?php

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingFollowup;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\MarketingAiDoctorService;
use App\Services\Marketing\MarketingKnowledgeBaseService;
use App\Services\Marketing\MarketingMessageDispatcher;
use App\Services\Marketing\OutboundContentGuard;
use App\Services\Marketing\SalesAgentOrchestratorService;
use App\Services\Marketing\SalesGuardrailException;
use App\Services\Marketing\SalesPaymentGuardrailService;
use App\Services\Marketing\Ultron\ComposerStyleGuard;
use App\Services\Marketing\Ultron\UltronScope;
use App\Services\Marketing\WompiPaymentLinkService;
use App\Services\Meta\MetaDoctorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoints INTERNOS del asesor comercial IA (F3), disparados por n8n y
 * firmados HMAC (middleware automation.internal). Laravel es la fuente de
 * verdad: registra decisiones, gestiona follow-ups y el escalado a humano.
 *
 * SEGURO con META_ENABLED=false: NO se envían mensajes vivos a Meta; el envío
 * queda en dry_run (mensaje preparado y registrado, pero no entregado). Todo lo
 * demás (registrar acción IA, follow-up, human takeover, contexto) opera sobre
 * las tablas marketing_* locales. Nunca activa membresías ni toca facturación.
 */
class InternalMarketingController extends Controller
{
    public function __construct(
        private readonly MarketingMessageDispatcher $dispatcher,
    ) {}

    /**
     * GET /api/internal/marketing/meta/doctor — readiness de Meta/WhatsApp para
     * n8n/operación. JSON SIN secretos (solo SET/MISSING y decisiones derivadas).
     */
    public function metaDoctor(MetaDoctorService $doctor): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $doctor->report()]);
    }

    /**
     * GET /api/internal/marketing/ai/doctor — readiness del cerebro comercial IA
     * (driver, OpenAI, responder efectivo) para n8n/operación. JSON SIN secretos.
     */
    public function aiDoctor(MarketingAiDoctorService $doctor): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $doctor->report()]);
    }

    /**
     * POST /api/internal/marketing/ai/analyze-message — CEREBRO comercial (Fase 2).
     * Clasifica intención, calcula temperatura/etapa, detecta riesgos, propone
     * respuesta humana y recomienda acciones. SIEMPRE registra la decisión.
     *
     * - auto_execute=false (default): solo devuelve la decisión (no ejecuta nada).
     * - auto_execute=true: ejecuta SOLO acciones seguras (link en dry_run si Meta
     *   off, marcar do_not_contact, escalar a humano, programar seguimiento).
     * NUNCA activa membresía ni marca un pago como aprobado.
     */
    public function analyzeMessage(Request $request, SalesAgentOrchestratorService $orchestrator): JsonResponse
    {
        $data = $request->validate([
            'marketing_lead_id' => 'required|integer|exists:marketing_leads,id',
            'body' => 'required|string|max:4000',
            'channel' => 'nullable|string|in:whatsapp',
            'conversation_id' => 'nullable|integer|exists:marketing_conversations,id',
            'auto_execute' => 'nullable|boolean',
            'plan_id' => 'nullable|integer|exists:plans,id',
        ]);

        $lead = MarketingLead::findOrFail($data['marketing_lead_id']);
        $channel = $data['channel'] ?? 'whatsapp';
        $autoExecute = (bool) ($data['auto_execute'] ?? false);
        $plan = isset($data['plan_id']) ? Plan::find($data['plan_id']) : null;

        // Conversación + registro del mensaje entrante del lead.
        $conversation = isset($data['conversation_id'])
            ? MarketingConversation::findOrFail($data['conversation_id'])
            : MarketingConversation::firstOrCreate(
                ['lead_id' => $lead->id, 'channel' => $channel],
                ['status' => 'open', 'ai_enabled' => true, 'human_takeover' => false, 'last_message_at' => now()],
            );

        $inbound = MarketingMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => MarketingMessage::DIRECTION_INBOUND,
            'sender_type' => MarketingMessage::SENDER_LEAD,
            'body' => $data['body'],
            'status' => 'received',
        ]);
        $conversation->update(['last_message_at' => now()]);

        // Decisión + persistencia + ejecución (compartido con el webhook entrante).
        // Se pasa el plan (si llegó plan_id) para la respuesta DETERMINISTA de precio.
        $result = $orchestrator->handle($lead, $conversation, $inbound->id, $data['body'], $plan, $autoExecute);

        return response()->json([
            'ok' => true,
            'lead_id' => $lead->id,
            'conversation_id' => $conversation->id,
            'message_id' => $inbound->id,
            'ai_action_id' => $result['ai_action_id'],
            'auto_execute' => $result['auto_execute'],
            'decision' => $result['decision'],
            'executed' => $result['executed'],
        ]);
    }

    /** POST /api/internal/marketing/ai-action — registra la decisión del asesor IA. */
    public function aiAction(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lead_id' => 'required|integer|exists:marketing_leads,id',
            'conversation_id' => 'nullable|integer|exists:marketing_conversations,id',
            'action_type' => 'required|string|max:60',
            'reason' => 'nullable|string|max:1000',
            'confidence' => 'nullable|numeric|min:0|max:1',
            'status' => 'nullable|string|in:proposed,executed,skipped,failed',
            'intent' => 'nullable|string|max:40',
            'objection' => 'nullable|string|max:40',
            'temperature' => 'nullable|string|in:hot,warm,cold,unqualified',
        ]);

        $action = MarketingAiAction::create([
            'lead_id' => $data['lead_id'],
            'conversation_id' => $data['conversation_id'] ?? null,
            'action_type' => $data['action_type'],
            'reason' => $data['reason'] ?? null,
            'confidence' => $data['confidence'] ?? null,
            'status' => $data['status'] ?? 'proposed',
            'metadata' => array_filter([
                'intent' => $data['intent'] ?? null,
                'objection' => $data['objection'] ?? null,
                'temperature' => $data['temperature'] ?? null,
            ]),
        ]);

        // Refleja intención/temperatura en el lead (alimenta Mercadeo CRM).
        if (! empty($data['temperature'])) {
            $lead = MarketingLead::find($data['lead_id']);
            $lead?->forceFill(['temperature' => $data['temperature']])->save();
        }

        return response()->json(['ok' => true, 'ai_action_id' => $action->id]);
    }

    /**
     * POST /api/internal/marketing/send-message — envío saliente controlado.
     *
     * Recibe `marketing_lead_id` + `body` (+ canal, payment_*). Respeta
     * do_not_contact y exige teléfono para WhatsApp. Con META deshabilitado/sin
     * credenciales → dry_run (registra el mensaje pero NO lo entrega). Nunca 500
     * por falta de configuración Meta. No activa membresías.
     *
     * El cuerpo lo escribe una automatización, así que el autor queda fijado en
     * `ai` —no se acepta del request— y el texto pasa por
     * {@see OutboundContentGuard} antes de registrarse: un precio inventado,
     * una promesa prohibida o un intento de acción vetada se rechazan con 422 y
     * no llegan a crear mensaje ni a tocar Meta.
     */
    public function sendMessage(Request $request, OutboundContentGuard $guard): JsonResponse
    {
        $data = $request->validate([
            'marketing_lead_id' => 'required_without:conversation_id|integer|exists:marketing_leads,id',
            'conversation_id' => 'nullable|integer|exists:marketing_conversations,id',
            'channel' => 'nullable|string|in:whatsapp',
            'body' => 'required|string|max:4000',
            'payment_transaction_id' => 'nullable|integer|exists:payment_transactions,id',
            'payment_url' => 'nullable|url|max:2048',
        ]);

        /*
         * `X-Idempotency-Key` se acepta y se valida, pero TODAVÍA NO deduplica.
         *
         * Se valida ahora para fijar el formato antes de que haya llamadores, y
         * la respuesta dice explícitamente `deduplicated: false`: un endpoint
         * que acepta una clave de idempotencia y la ignora en silencio es peor
         * que uno que no la acepta, porque invita a reintentar creyendo que
         * está protegido y entrega el mensaje dos veces.
         *
         * PENDIENTE (fase M2, /ai/commit): índice UNIQUE sobre
         * marketing_ai_actions.idempotency_key y respuesta 409 con el
         * ai_action_id original. No se implementa aquí porque la unicidad tiene
         * que vivir en la fila de la decisión, no en este endpoint.
         */
        $idempotencyKey = $this->idempotencyKey($request);

        [$lead, $conversationPedida] = $this->resolveLeadForSend($data);
        if ($lead === null) {
            return response()->json(['ok' => false, 'reason' => 'lead_not_found', 'sent' => false, 'safe_to_send' => false], 404);
        }

        /*
         * Este endpoint es la puerta de las automatizaciones: el cuerpo lo
         * escribe una máquina que NO es Laravel. El autor se fija aquí y no se
         * acepta del request —fingirse humano saltaría el filtro— y el texto
         * pasa por el guard antes de existir como mensaje.
         */
        $senderType = MarketingMessage::SENDER_AI;
        $channel = $data['channel'] ?? 'whatsapp';

        /*
         * EL TECHO, EL FRENO Y EL ALCANCE, TAMBIÉN AQUÍ (H5). El autor es `ai`,
         * así que esta puerta responde a las mismas tres preguntas que el commit
         * ({@see UltronScope::authorizes()}), sobre la conversación por la que
         * saldría el mensaje: la nombrada o, si no, la que elegiría el
         * despachador, que se le pasa ya resuelta para que se compruebe y se use
         * la misma. En General sin plaza, además, solo donde ULTRON tiene un
         * turno admitido y reciente y no atiende una persona (M2,
         * {@see UltronScope::authorizesMachineSend()}). 423 si es pasajero
         * (freno, estado ilegible); 403 si ULTRON no toca esa conversación. La
         * pausa sigue siendo del despachador, como siempre (`agent_paused`, sin
         * mensaje).
         */
        $conversationPedida ??= $this->liveConversation($lead, $channel);
        $refusal = $this->sendRefusal($conversationPedida);
        if ($refusal !== null) {
            return response()->json([
                'ok' => false,
                'code' => $refusal,
                'reason' => $refusal,
                'sent' => false,
                'safe_to_send' => false,
                'dry_run' => false,
                'message_id' => null,
                'provider_message_id' => null,
            ], in_array($refusal, ['ultron_aborted', UltronScope::REASON_UNAVAILABLE], true) ? 423 : 403);
        }

        try {
            $guard->assertSafe($data['body'], $senderType, [
                'endpoint' => 'internal.marketing.send_message',
                'lead_id' => $lead->id,
            ]);
            // Mismo criterio de tono que /ai/commit: las DOS puertas por las que
            // entra texto de máquina comparten filtro y código de error.
            $estilo = app(ComposerStyleGuard::class)->inspect(
                $data['body'],
                Plan::query()->sellable()->get(['id', 'name'])->map(fn (Plan $p) => ['id' => (int) $p->id, 'name' => (string) $p->name])->all(),
                approvedClaims: app(MarketingKnowledgeBaseService::class)->approvedBrandCopy(),
            );
            if ($estilo['hard'] !== []) {
                throw SalesGuardrailException::make(ComposerStyleGuard::CODE_PRESSURE, 'La respuesta presiona a la persona: urgencia o escasez inventadas, culpa o testimonios sin fuente.', escalate: true);
            }
        } catch (SalesGuardrailException $e) {
            return response()->json([
                'ok' => false,
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
                'escalate' => $e->escalate,
                'sent' => false,
                'safe_to_send' => false,
                'dry_run' => false,
                'message_id' => null,
                'provider_message_id' => null,
            ], $e->httpStatus);
        }

        // Si quien llama nombró la conversación, es esa. Si no la nombró, la
        // viva por la regla del despachador (resuelta arriba); sin ninguna, la
        // crea el despachador.
        $result = $this->dispatcher->dispatchWhatsapp($lead, $channel, $data['body'], array_filter([
            'kind' => isset($data['payment_url']) ? 'payment_link' : 'text',
            'payment_transaction_id' => $data['payment_transaction_id'] ?? null,
            'idempotency_key' => $idempotencyKey,
        ], fn ($v) => $v !== null), $senderType, conversation: $conversationPedida);

        // Eco del cuerpo preparado (útil para n8n; sin secretos).
        return response()->json(array_merge($result, [
            'body' => $data['body'],
            'sender_type' => $senderType,
            'idempotency' => [
                'key' => $idempotencyKey,
                // Honestidad explícita: hoy NO se deduplica. Ver el bloque de arriba.
                'deduplicated' => false,
            ],
        ]));
    }

    /**
     * Clave de idempotencia del llamante, si la manda y tiene forma razonable.
     *
     * El dominio cubre las dos fuentes previstas sin abrir la puerta a texto
     * arbitrario: el `wamid.…` de Meta y el `followup:{id}:{intento}` propio.
     * Una clave con forma inválida se descarta en vez de rechazar el envío:
     * hoy no decide nada, así que tumbar un mensaje por ella sería un daño sin
     * contrapartida.
     */
    private function idempotencyKey(Request $request): ?string
    {
        $raw = trim((string) $request->header('X-Idempotency-Key', ''));

        if ($raw === '' || mb_strlen($raw) > 160) {
            return null;
        }

        return preg_match('/^[A-Za-z0-9._:-]+$/', $raw) === 1 ? $raw : null;
    }

    /**
     * POST /api/internal/marketing/payment-links/send — flujo completo:
     * genera/reutiliza el link de pago y lo envía por WhatsApp en un mensaje
     * humano corto. Con META deshabilitado devuelve el mensaje PREPARADO y
     * dry_run=true. Nunca activa membresía ni marca pago aprobado.
     *
     * Quien llama aquí es una MÁQUINA: el secreto de automatización no es una
     * persona, aunque lo teclee una. Por eso el origen es el automático y la
     * bandera del negocio lo gobierna igual que a ULTRON —hasta este cierre no
     * lo hacía, y este endpoint acuñaba cobros reales con la bandera apagada—.
     * El permiso lo decide {@see SalesPaymentGuardrailService}; aquí solo se
     * traduce el «no» a un 403 con su código.
     */
    public function paymentLinksSend(
        Request $request,
        SalesPaymentGuardrailService $guardrail,
    ): JsonResponse {
        $data = $request->validate([
            'marketing_lead_id' => 'required|integer|exists:marketing_leads,id',
            'plan_id' => 'required|integer|exists:plans,id',
            'channel' => 'nullable|string|in:whatsapp',
            'wants_invoice' => 'nullable|boolean',
            'invoice_email' => 'nullable|email|max:160',
        ]);

        $lead = MarketingLead::findOrFail($data['marketing_lead_id']);
        $plan = Plan::findOrFail($data['plan_id']);
        $channel = $data['channel'] ?? 'whatsapp';

        // Guardrails de pago (do_not_contact, monto prohibido, plan activo/precio).
        try {
            $guardrail->assertCanGeneratePaymentLink($lead, $plan, $request->all());
        } catch (SalesGuardrailException $e) {
            return response()->json([
                'ok' => false,
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
                'escalate' => $e->escalate,
                'sent' => false,
            ], $e->httpStatus);
        }

        $link = WompiPaymentLinkService::make()->generateForLead($lead, $plan, [
            'channel' => $channel,
            'wants_invoice' => (bool) ($data['wants_invoice'] ?? false),
            'invoice_email' => $data['invoice_email'] ?? null,
        ]);

        // Sin autoridad para acuñar el cobro → 403 y nada enviado. El guardrail
        // de arriba ya lo habría cazado; esto cubre el caso de que el embudo
        // deniegue por algo que el controlador no preguntó, en vez de responder
        // un 200 con `payment_url: null` que parecería un éxito.
        if (($link['authorized'] ?? true) === false) {
            return response()->json([
                'ok' => false,
                'code' => $link['error'] ?? 'payment_links_disabled',
                'message' => $link['message'] ?? 'No se puede generar un enlace de pago ahora mismo.',
                'escalate' => (bool) ($link['escalate'] ?? true),
                'sent' => false,
            ], (int) ($link['http_status'] ?? 403));
        }

        // Falta config Wompi Web Checkout → 503 controlado (no 500, sin enviar).
        if (($link['configured'] ?? false) === false) {
            return response()->json([
                'ok' => false,
                'code' => $link['error'] ?? 'wompi_checkout_not_configured',
                'message' => $link['message'] ?? 'Link de pago no disponible.',
                'missing' => $link['missing'] ?? [],
                'sent' => false,
            ], 503);
        }

        $linkSafe = ($link['already_paid'] ?? false) === false && ! empty($link['payment_url']);

        // Trazabilidad de la generación (igual que /payment-links).
        $this->recordPaymentLinkTrace($lead, null, $link, $linkSafe);

        // Si no es seguro mandar el link (ya pagó / sin URL), no se envía.
        if (! $linkSafe) {
            return response()->json([
                'ok' => true,
                'lead_id' => $lead->id,
                'payment_url' => $link['payment_url'] ?? null,
                'reference' => $link['reference'] ?? null,
                'already_paid' => (bool) ($link['already_paid'] ?? false),
                'sent' => false,
                'dry_run' => false,
                'safe_to_send' => false,
                'reason' => ($link['already_paid'] ?? false) ? 'already_paid' : 'link_not_safe_to_send',
            ]);
        }

        // Mensaje humano corto (precio REAL del backend; nunca inventado).
        $body = $this->buildPaymentLinkMessage($plan, (float) $link['amount'], $link['payment_url']);

        $send = $this->dispatcher->dispatchWhatsapp($lead, $channel, $body, [
            'kind' => 'payment_link',
            'reference' => $link['reference'] ?? null,
        ]);

        return response()->json(array_merge($send, [
            'lead_id' => $lead->id,
            'payment_url' => $link['payment_url'],
            'reference' => $link['reference'] ?? null,
            'amount' => $link['amount'] ?? null,
            'currency' => $link['currency'] ?? null,
            'prepared_body' => $body,
        ]));
    }

    /**
     * La conversación viva del lead en el canal, por la MISMA regla del dominio que
     * {@see MarketingMessageDispatcher::dispatchWhatsapp()} (abierta primero, luego la del último mensaje, luego la de
     * id mayor), sin crear ninguna. Null si no tiene: entonces la crea el despachador.
     */
    private function liveConversation(MarketingLead $lead, string $channel): ?MarketingConversation
    {
        return MarketingConversation::query()
            ->where('lead_id', $lead->id)
            ->where('channel', $channel)
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
            ->orderByRaw('CASE WHEN last_message_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * El «no» de {@see UltronScope::authorizesMachineSend()} para un envío de máquina, o null. Con plaza es el de
     * `authorizes()`; en General sin plaza, además, exige un turno de ULTRON admitido y reciente en esa conversación y
     * que no la atienda una persona (M2): `authorizes()` solo admitía cualquier conversación del resto. La pausa no se
     * devuelve aquí: la aplica el despachador como siempre (`agent_paused`, sin mensaje); con la pausa puesta
     * `authorizes()` no llega a mirar la pertenencia, así que se pregunta aparte. Sin conversación todavía (la crearía
     * el despachador): nadie en Canarios, `no_conversation` en General.
     */
    private function sendRefusal(?MarketingConversation $conversation): ?string
    {
        $scope = app(UltronScope::class);
        $objetivo = $conversation ?? 0;
        $alcance = $scope->authorizesMachineSend($conversation);
        if ($alcance->allowed) {
            return null;
        }
        if ($alcance->reason !== MarketingAgentSwitch::REASON) {
            return $alcance->reason;
        }

        return $scope->membership($objetivo) === null ? UltronScope::REASON_NOT_IN_SCOPE : null;
    }

    /**
     * Resuelve el lead por marketing_lead_id o, retrocompat, por conversation_id.
     *
     * Devuelve TAMBIÉN la conversación cuando quien llama la nombró. Antes se
     * cargaba, se le sacaba el `lead_id` y se tiraba el objeto, así que n8n
     * podía decir «la conversación 19» y el mensaje acababa archivado en otra:
     * el despachador la resolvía por su cuenta. Nombrarla y no usarla es peor
     * que no pedirla.
     *
     * @return array{0: ?MarketingLead, 1: ?MarketingConversation}
     */
    private function resolveLeadForSend(array $data): array
    {
        if (! empty($data['conversation_id'])) {
            $conversation = MarketingConversation::find($data['conversation_id']);
            if ($conversation === null) {
                return [null, null];
            }
            $lead = ! empty($data['marketing_lead_id'])
                ? MarketingLead::find($data['marketing_lead_id'])
                : MarketingLead::find($conversation->lead_id);

            return [$lead, $lead !== null && (int) $conversation->lead_id === (int) $lead->id ? $conversation : null];
        }

        if (! empty($data['marketing_lead_id'])) {
            return [MarketingLead::find($data['marketing_lead_id']), null];
        }

        return [null, null];
    }

    /** Mensaje humano corto con el link (precio REAL; nunca inventado). */
    private function buildPaymentLinkMessage(Plan $plan, float $amount, string $url): string
    {
        $price = '$'.number_format($amount, 0, ',', '.').' COP';

        return "¡Hola! 💪 Aquí tienes tu link para activar tu membresía {$plan->name} ({$price}) en Iron Body Neiva. "
            ."Pagas seguro desde acá y tu acceso queda listo al confirmarse el pago: {$url}";
    }

    /** POST /api/internal/marketing/human-takeover — escala a humano. */
    public function humanTakeover(Request $request): JsonResponse
    {
        $data = $request->validate([
            'conversation_id' => 'required|integer|exists:marketing_conversations,id',
            'reason' => 'nullable|string|max:500',
        ]);

        $conversation = MarketingConversation::findOrFail($data['conversation_id']);
        // Takeover MANUAL (desde CRM): es la ÚNICA forma de pausar la IA. Se marca
        // el origen para que el router lo respete (y no lo recupere como automático).
        $conversation->update([
            'human_takeover' => true,
            'human_takeover_source' => 'manual',
            'ai_enabled' => false,
        ]);

        // Trazabilidad: queda registrado como acción IA.
        MarketingAiAction::create([
            'lead_id' => $conversation->lead_id,
            'conversation_id' => $conversation->id,
            'action_type' => 'human_takeover',
            'reason' => $data['reason'] ?? null,
            'status' => 'executed',
        ]);

        return response()->json(['ok' => true, 'conversation_id' => $conversation->id, 'human_takeover' => true]);
    }

    /** POST /api/internal/marketing/followups — crea seguimiento idempotente. */
    public function followups(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lead_id' => 'required|integer|exists:marketing_leads,id',
            'due_at' => 'nullable|date',
            'type' => 'nullable|string|in:message,call,task',
            'message_template' => 'nullable|string|max:2000',
        ]);

        // Idempotencia: no duplica un follow-up pendiente del mismo lead/tipo/vencimiento.
        $followup = MarketingFollowup::firstOrCreate(
            [
                'lead_id' => $data['lead_id'],
                'type' => $data['type'] ?? 'message',
                'due_at' => $data['due_at'] ?? null,
                'status' => MarketingFollowup::STATUS_PENDING,
            ],
            ['message_template' => $data['message_template'] ?? null],
        );

        return response()->json([
            'ok' => true,
            'followup_id' => $followup->id,
            'created' => $followup->wasRecentlyCreated,
        ]);
    }

    /**
     * POST /api/internal/marketing/payment-links — genera un link de pago Wompi
     * para enviar por WhatsApp/Meta cuando el lead no quiere pagar desde la app.
     *
     * SEGURO: el monto es autoritativo del backend (Plan::price); el cliente/n8n
     * NUNCA lo envía. Generar el link NO activa membresía: la activación sigue
     * siendo exclusiva del webhook Wompi aprobado. Respeta do_not_contact.
     *
     * Y respeta la bandera del negocio, que es lo que faltaba: este endpoint es
     * anterior a ULTRON y solo consultaba los guardrails de venta, así que el
     * secreto interno podía acuñar un cobro real con
     * `MARKETING_ULTRON_PAYMENT_LINKS_ENABLED=false`. Ahora pasa por la misma
     * autoridad central que todos los demás caminos.
     */
    public function paymentLinks(
        Request $request,
        SalesPaymentGuardrailService $guardrail,
    ): JsonResponse {
        $data = $request->validate([
            'marketing_lead_id' => 'required|integer|exists:marketing_leads,id',
            'plan_id' => 'required|integer|exists:plans,id',
            'channel' => 'nullable|string|max:40',
            'conversation_id' => 'nullable|integer|exists:marketing_conversations,id',
            'wants_invoice' => 'nullable|boolean',
            'invoice_email' => 'nullable|email|max:160',
        ]);

        $lead = MarketingLead::findOrFail($data['marketing_lead_id']);
        $plan = Plan::findOrFail($data['plan_id']);

        // Guardrails de pago (do_not_contact, monto prohibido en payload, plan
        // activo y con precio válido). Violación → JSON controlado (sin crear datos).
        try {
            $guardrail->assertCanGeneratePaymentLink($lead, $plan, $request->all());
        } catch (SalesGuardrailException $e) {
            return response()->json([
                'ok' => false,
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
                'escalate' => $e->escalate,
            ], $e->httpStatus);
        }

        $result = WompiPaymentLinkService::make()->generateForLead($lead, $plan, [
            'conversation_id' => $data['conversation_id'] ?? null,
            'channel' => $data['channel'] ?? null,
            'wants_invoice' => (bool) ($data['wants_invoice'] ?? false),
            'invoice_email' => $data['invoice_email'] ?? null,
        ]);

        // Sin autoridad para acuñar el cobro → 403 distinguible, sin traza de
        // «link generado» (no se generó nada) y sin datos creados.
        if (($result['authorized'] ?? true) === false) {
            return response()->json([
                'ok' => false,
                'code' => $result['error'] ?? 'payment_links_disabled',
                'message' => $result['message'] ?? 'No se puede generar un enlace de pago ahora mismo.',
                'escalate' => (bool) ($result['escalate'] ?? true),
            ], (int) ($result['http_status'] ?? 403));
        }

        // Falta configuración Wompi Web Checkout → 503 controlado, sin link falso.
        if (($result['configured'] ?? false) === false) {
            return response()->json([
                'ok' => false,
                'code' => $result['error'] ?? 'wompi_checkout_not_configured',
                'message' => $result['message'] ?? 'Link de pago no disponible.',
                'missing' => $result['missing'] ?? [],
            ], 503);
        }

        $safeToSend = ($result['already_paid'] ?? false) === false
            && ! empty($result['payment_url']);

        // Trazabilidad: registra la generación como acción IA y, si hay
        // conversación, un mensaje saliente (sender=system) con el link.
        $this->recordPaymentLinkTrace($lead, $data['conversation_id'] ?? null, $result, $safeToSend);

        return response()->json([
            'ok' => true,
            'lead_id' => $lead->id,
            'payment_url' => $result['payment_url'] ?? null,
            'reference' => $result['reference'] ?? null,
            'amount' => $result['amount'] ?? null,
            'currency' => $result['currency'] ?? null,
            'expires_at' => $result['expires_at'] ?? null,
            'transaction_id' => $result['transaction_id'] ?? null,
            'already_paid' => (bool) ($result['already_paid'] ?? false),
            'safe_to_send' => $safeToSend,
        ]);
    }

    /** Registra trazabilidad del link generado (no envía nada a Meta aquí). */
    private function recordPaymentLinkTrace(MarketingLead $lead, ?int $conversationId, array $result, bool $safeToSend): void
    {
        MarketingAiAction::create([
            'lead_id' => $lead->id,
            'conversation_id' => $conversationId,
            'action_type' => 'payment_link_generated',
            'reason' => $result['already_paid'] ?? false ? 'already_paid' : null,
            'status' => 'executed',
            'metadata' => array_filter([
                'reference' => $result['reference'] ?? null,
                'transaction_id' => $result['transaction_id'] ?? null,
                'amount' => $result['amount'] ?? null,
                'safe_to_send' => $safeToSend,
            ], fn ($v) => $v !== null),
        ]);

        if ($conversationId !== null && $safeToSend) {
            MarketingMessage::create([
                'conversation_id' => $conversationId,
                'direction' => MarketingMessage::DIRECTION_OUTBOUND,
                'sender_type' => MarketingMessage::SENDER_SYSTEM,
                'body' => 'Link de pago: '.$result['payment_url'],
                'status' => 'generated',
                'metadata' => array_filter([
                    'kind' => 'payment_link',
                    'reference' => $result['reference'] ?? null,
                ], fn ($v) => $v !== null),
            ]);
        }
    }

    /** GET /api/internal/marketing/context/{lead} — contexto mínimo saneado para la IA. */
    public function context(int $lead): JsonResponse
    {
        $model = MarketingLead::with(['campaign:id,name,objective'])->find($lead);
        if ($model === null) {
            return response()->json(['ok' => false, 'message' => 'Lead no encontrado.'], 404);
        }

        $conversation = MarketingConversation::where('lead_id', $lead)->latest('last_message_at')->first();
        $lastMessages = $conversation
            ? MarketingMessage::where('conversation_id', $conversation->id)
                ->latest('created_at')->limit(10)->get()
                ->map(fn (MarketingMessage $m) => [
                    'direction' => $m->direction,
                    'sender_type' => $m->sender_type,
                    'body' => $m->body,
                    'created_at' => $m->created_at?->toIso8601String(),
                ])->reverse()->values()
            : [];

        // Planes reales (evita que la IA invente precios).
        $plans = Plan::query()->sellable()->get(['id', 'name', 'price', 'duration_days'])
            ->map(fn (Plan $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'price' => (float) $p->price,
                'duration_days' => $p->duration_days,
            ]);

        return response()->json([
            'ok' => true,
            'data' => [
                'lead' => [
                    'id' => $model->id,
                    'name' => $model->name,
                    'channel' => $model->channel,
                    'status' => $model->status,
                    'temperature' => $model->temperature,
                    'objective' => $model->objective,
                    'instagram_username' => $model->instagram_username,
                ],
                'conversation' => $conversation ? [
                    'id' => $conversation->id,
                    'channel' => $conversation->channel,
                    'human_takeover' => (bool) $conversation->human_takeover,
                    'ai_enabled' => (bool) $conversation->ai_enabled,
                ] : null,
                'last_messages' => $lastMessages,
                'campaign' => $model->campaign ? [
                    'id' => $model->campaign->id,
                    'name' => $model->campaign->name,
                    'objective' => $model->campaign->objective,
                ] : null,
                'membership_plans' => $plans,
                'business_info' => [
                    'name' => 'Iron Body Neiva',
                    'whatsapp' => config('meta.whatsapp_display_phone'),
                ],
            ],
        ]);
    }
}
