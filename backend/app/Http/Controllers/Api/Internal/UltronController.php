<?php

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Models\Incident;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingMessage;
use App\Services\IronGuard\IncidentRecorder;
use App\Services\Marketing\CommercialPhaseMachine;
use App\Services\Marketing\HumanHandoffAuthority;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\SalesAgentDecisionSchema;
use App\Services\Marketing\StaffReviewAuthority;
use App\Services\Marketing\Ultron\CriticContract;
use App\Services\Marketing\Ultron\Prompts\UltronPromptBase;
use App\Services\Marketing\Ultron\Prompts\UltronPromptStamp;
use App\Services\Marketing\Ultron\StrategyContract;
use App\Services\Marketing\Ultron\UltronCommitException;
use App\Services\Marketing\Ultron\UltronCommitService;
use App\Services\Marketing\Ultron\UltronDecideService;
use App\Services\Marketing\Ultron\UltronDraftCheck;
use App\Services\Marketing\Ultron\UltronDraftDefects;
use App\Services\Marketing\Ultron\UltronRegenerationNotes;
use App\Services\Marketing\Ultron\UltronScope;
use App\Services\Marketing\Ultron\UltronSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * La frontera entre ULTRON (n8n) y Laravel.
 *
 * Tres puertas y ninguna más:
 *
 *   POST /ai/decide  → lee. Devuelve contexto, decisión base, fase y listas
 *                      blancas. No crea filas ni tiene efectos de negocio:
 *                      su única escritura es la constancia `decide_outcome`
 *                      en el evento del turno cuando lo cierra sin commit
 *                      (pausa o relevo), y de ella depende el vigía.
 *   POST /ai/check   → SOLO lee. ¿Aceptaría el servidor este borrador?
 *                      («regenerar antes de sustituir», ola 4). Ni cerrojo,
 *                      ni escrituras, ni red: un aviso que el commit no lee.
 *   POST /ai/commit  → escribe. Valida, aplica guardrails, persiste, ejecuta y
 *                      envía. (Se añade en su propia fase.)
 *
 * n8n propone; Laravel decide y ejecuta. Nada que llegue por aquí puede
 * nombrar un destinatario de Meta, un precio, ni una activación de membresía:
 * esos campos no existen en el contrato, así que no es que se validen, es que
 * no se pueden expresar.
 */
class UltronController extends Controller
{
    /** Fuente en IRON GUARD. Da su propio carril en el panel. */
    private const INCIDENT_SOURCE = 'ultron';

    /** El tope de `proposal.strategy_goal`: lo usan la regla del commit y {@see boundStrategyGoal()}. */
    private const STRATEGY_GOAL_MAX = 60;

    /**
     * Las etapas del workflow, en el orden en que ocurren.
     *
     * Se corresponden una a una con los nodos de `Iron Body - ULTRON -
     * Commercial Advisor`; el Error Handler traduce el nombre del nodo que
     * murió a uno de estos.
     *
     * `unknown` existe a propósito: si aparece un nodo que esta lista no
     * contempla, el parte debe entrar igual. Un sistema de alarmas que se
     * niega a registrar lo que no esperaba deja de avisar justo cuando pasa
     * algo nuevo.
     */
    private const INCIDENT_STAGES = [
        'webhook', 'normalize', 'decide', 'strategist', 'validate_strategy',
        'composer', 'critic', 'composer_retry', 'critic_retry',
        'prepare_commit', 'commit', 'respond', 'unknown',
    ];

    public function __construct(
        private readonly UltronDecideService $decide,
    ) {}

    /**
     * POST /api/internal/marketing/ai/decide
     *
     * Sin efectos de negocio. Puede llamar al modelo —eso cuesta dinero y
     * tiempo, pero no cambia nada—; lo que no hace es crear mensajes, acciones
     * ni transiciones. Su única escritura es una constancia para el vigía:
     * cuando cierra el turno sin commit —lo cortó la pausa del agente o lo
     * relevó un mensaje más nuevo—, lo apunta en el evento del turno
     * ({@see UltronDecideService::recordOutcome()}).
     */
    public function decide(Request $request): JsonResponse
    {
        $data = $request->validate([
            'conversation_id' => ['required', 'integer', 'exists:marketing_conversations,id'],
            'message_id' => ['required', 'integer', 'exists:marketing_messages,id'],
        ]);

        $conversation = MarketingConversation::with('lead')->find($data['conversation_id']);
        $message = MarketingMessage::find($data['message_id']);

        if ($conversation === null || $message === null) {
            return response()->json(['ok' => false, 'code' => 'not_found'], 404);
        }

        if ($reason = $this->decide->ineligibleReason($conversation, $message)) {
            if ($reason === MarketingAgentSwitch::REASON) {
                // Lo cortó la pausa y aquí no queda ninguna fila: sin esta
                // constancia, el vigía no sabría distinguirlo de un turno que
                // murió en n8n.
                $this->decide->recordOutcome($message, MarketingAutomationEvent::OUTCOME_AGENT_PAUSED);
            }

            return response()->json([
                'ok' => false,
                'code' => 'not_eligible',
                'reason' => $reason,
                'conversation_id' => (int) $conversation->id,
            ], 422);
        }

        /*
         * Alguien escribió otra vez mientras esto se decidía.
         *
         * No es un error y no se trata como tal: es lo que pasa cuando una
         * persona manda «hola», «quiero información» y «cuánto vale?» en quince
         * segundos. Se responde 200 diciendo que este recorrido sobra, y ULTRON
         * corta sin componer nada. El del último mensaje sí llegará.
         */
        if ($newer = $this->decide->supersededBy($conversation, $message)) {
            // Tampoco aquí queda fila: el vigía necesita saber que este turno
            // delegó en el del mensaje nuevo, y no que se perdió.
            $this->decide->recordOutcome($message, MarketingAutomationEvent::OUTCOME_SUPERSEDED);

            return response()->json([
                'ok' => true,
                'superseded' => true,
                'superseded_by' => $newer,
                'conversation_id' => (int) $conversation->id,
                'message_id' => (int) $message->id,
            ]);
        }

        /*
         * EL TECHO, EL FRENO Y EL ALCANCE, ANTES DE OFRECER NADA (H4).
         *
         * {@see UltronScope::authorizes()} con el estado de AHORA, después de las
         * puertas de siempre —que dejan la constancia del vigía— y antes de
         * ofrecer los prompts y de que n8n llame al modelo: con el freno echado,
         * ULTRON apagado o la conversación fuera de alcance, este turno no
         * cuesta ni un token. 423 para lo pasajero de la operación (freno,
         * pausa, estado ilegible) y 403 para lo que no toca (techo, alcance),
         * con el código. `ineligibleReason()` no cambia: el vigía depende de él.
         */
        $alcance = app(UltronScope::class)->authorizes($conversation);
        if (! $alcance->allowed) {
            if ($alcance->reason === MarketingAgentSwitch::REASON) {
                // La pausa llegó entre las dos lecturas: misma constancia que arriba.
                $this->decide->recordOutcome($message, MarketingAutomationEvent::OUTCOME_AGENT_PAUSED);
            }

            return response()->json([
                'ok' => false,
                'code' => $alcance->reason,
                'reason' => $alcance->reason,
                'conversation_id' => (int) $conversation->id,
            ], self::refusalStatus($alcance->reason));
        }

        /*
         * NEGOCIACIÓN DE LOS PROMPTS (Enmienda M-1, plan de motores §B.5). El
         * campo es opcional, se lee sin validar y NUNCA produce un 422: un
         * valor desconocido (o de otro tipo) es «no negociado» y la respuesta y
         * el token son exactamente los de siempre. Así el n8n de hoy, que no lo
         * manda, no nota nada, y un n8n nuevo funciona con un backend viejo.
         */
        $negociaPrompts = $request->input('prompt_contract') === UltronPromptBase::CONTRACT;

        return response()->json(array_merge(
            $this->decide->decide($conversation, $message, $negociaPrompts,
                is_string($request->input('generation_contract')) ? $request->input('generation_contract') : null),
            ['superseded' => false],
        ));
    }

    /**
     * El estado HTTP de un «no» de {@see UltronScope::authorizes()}: 423 si es pasajero y de la operación (el freno,
     * la pausa o un estado que no se pudo leer); 403 si ULTRON no toca esta conversación (el techo o el alcance).
     */
    private static function refusalStatus(string $reason): int
    {
        return in_array($reason, ['ultron_aborted', MarketingAgentSwitch::REASON, UltronScope::REASON_UNAVAILABLE], true) ? 423 : 403;
    }

    /**
     * POST /api/internal/marketing/ai/commit
     *
     * La única vía por la que ULTRON ejecuta algo. La validación es
     * FAIL-CLOSED y por lista blanca: un campo que no esté aquí no llega al
     * servicio, así que los que n8n no puede decidir —destinatario, precio,
     * activación de membresía, saltarse el opt-out— no es que se rechacen, es
     * que no se pueden expresar.
     */
    public function commit(Request $request, UltronCommitService $commit): JsonResponse
    {
        $this->boundStrategyGoal($request);

        $data = $request->validate([
            'source_type' => ['required', 'string', Rule::in(UltronSource::V1)],
            'source_event_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'max:160', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'conversation_id' => ['required', 'integer', 'exists:marketing_conversations,id'],
            'decide_token' => ['required', 'string', 'max:2048'],

            'proposal' => ['required', 'array'],
            'proposal.strategy_goal' => ['nullable', 'string', 'max:'.self::STRATEGY_GOAL_MAX],
            'proposal.next_state' => ['required', 'string', Rule::in(CommercialPhaseMachine::PHASES)],
            'proposal.intent' => ['required', 'string', Rule::in(SalesAgentDecisionSchema::INTENTS)],
            'proposal.reply_draft' => ['nullable', 'string', 'max:4000'],
            'proposal.recommended_plan_id' => ['nullable', 'integer', 'min:1'],
            'proposal.main_barrier' => ['nullable', 'string', Rule::in(CommercialPhaseMachine::BARRIERS)],
            'proposal.next_best_action' => ['nullable', 'string', 'max:60'],
            'proposal.confidence' => ['nullable', 'numeric', 'min:0', 'max:1'],
            /*
             * DÍA DE CORTESÍA. El modelo propone el día y la hora que dijo la
             * persona, ya resueltos contra el calendario que se le da en
             * `business_time`; quien decide si eso se puede registrar es
             * {@see CourtesyAuthority}, contra el horario aprobado.
             *
             * La fecha viaja en formato cerrado a propósito: «mañana» es
             * ambiguo a las 23:50 y depende de una zona horaria que el modelo
             * no tiene por qué calcular. Si no sabe la fecha exacta, que
             * pregunte en vez de inventarla.
             */
            'proposal.courtesy_action' => ['nullable', 'string', Rule::in(['request', 'cancel'])],
            /*
             * LA FORMA DE LA FECHA Y DE LA HORA NO SE VALIDA AQUÍ, Y ES
             * DELIBERADO.
             *
             * Estaban con `date_format`, y eso hacía al controlador más
             * estricto que su propia autoridad: `date_format:H:i` rechaza
             * «9:00» —PHP no da por iguales '9:00' y '09:00'— mientras
             * {@see CourtesyAuthority::minutosDe()} lo acepta a propósito,
             * porque es como escribe la gente. Un desajuste así no degrada el
             * campo: tumba la petición entera con un 422 y la persona se queda
             * sin turno por una hora que el sistema sabía leer.
             *
             * Aquí sólo se acota el tamaño, que es lo que protege de basura.
             * Lo que se puede registrar lo decide la autoridad, que ya
             * contesta `courtesy_date_invalid` y `courtesy_time_invalid` sin
             * romper nada: la herramienta queda en `skipped` y el asesor
             * vuelve a preguntar.
             */
            'proposal.courtesy_date' => ['nullable', 'string', 'max:10'],
            'proposal.courtesy_time' => ['nullable', 'string', 'max:5'],
            /*
             * Campos de DERIVACIÓN. Son una PROPUESTA, nunca una orden: el
             * motivo tiene que estar en la allowlist para llegar siquiera al
             * servicio, y allí se corrobora contra el mensaje real antes de
             * producir un solo efecto. La evidencia la cita el modelo; la que
             * vale es la que extrae el backend del texto entrante.
             */
            /*
             * Contrato del Strategist Omega: PROPUESTAS de estrategia con enums
             * cerrados. Cualquier campo de autoridad de negocio (precio, URL,
             * estado de pago, vendibilidad) no está aquí y por tanto muere como
             * `unexpected_fields` antes de llegar al servicio.
             */
            'proposal.conversation_goal' => ['nullable', 'string', Rule::in(StrategyContract::CONVERSATION_GOALS)],
            'proposal.information_needed' => ['nullable', 'array', 'max:6', function (string $attr, mixed $v, \Closure $fail): void {
                if (is_array($v) && ! array_is_list($v)) {
                    $fail('information_needed debe ser una lista, no un objeto.');
                }
            }],
            'proposal.information_needed.*' => ['string', Rule::in(StrategyContract::ASKABLE)],
            'proposal.question_needed' => ['nullable', 'boolean'],
            'proposal.response_goal' => ['nullable', 'string', 'max:160'],
            'proposal.buying_signal' => ['nullable', 'string', Rule::in(StrategyContract::BUYING_SIGNALS)],
            'proposal.closing_opportunity' => ['nullable', 'boolean'],
            'proposal.payment_opportunity' => ['nullable', 'boolean'],
            'proposal.app_support_opportunity' => ['nullable', 'boolean'],
            'proposal.recommendation_goal' => ['nullable', 'string', Rule::in(StrategyContract::RECOMMENDATION_GOALS)],
            'proposal.human_handoff_requested' => ['nullable', 'boolean'],
            'proposal.human_handoff_reason' => ['nullable', 'string', Rule::in(HumanHandoffAuthority::ALLOWED_REASONS)],
            'proposal.human_handoff_evidence' => ['nullable', 'string', 'max:300'],
            /*
             * El tope se CUENTA, no se escribe. Estaba en 4 desde que el
             * vocabulario tenía cuatro herramientas; al añadir la quinta pasó
             * a significar «cuatro de cinco», y una propuesta con todas moría
             * en un 422 de forma que no corresponde a ninguna regla de
             * negocio. La sexta habría repetido el error en silencio.
             */
            'proposal.tools_requested' => ['nullable', 'array', 'max:'.count(UltronDecideService::TOOL_VOCABULARY)],
            'proposal.tools_requested.*' => ['string', Rule::in(UltronDecideService::TOOL_VOCABULARY)],
            /*
             * POR QUÉ pide `staff_review`. Misma forma que la derivación y por
             * el mismo motivo: pedir la herramienta no basta, hay que decir la
             * causa, y la causa está en una allowlist de uno. Lo que el backend
             * ya sabe por su cuenta —queja, lesión, reclamo de pago, petición
             * de humano— no se declara aquí: lo afirma el backend leyendo el
             * mensaje, y marcaría la conversación aunque este campo no viniera.
             */
            'proposal.staff_review_reason' => ['nullable', 'string', Rule::in(StaffReviewAuthority::MODEL_PROPOSABLE)],

            'critic' => ['nullable', 'array'],
            'critic.verdict' => ['nullable', 'string', Rule::in(['pass', 'fail'])],
            // Como mucho dos reescrituras («regenerar antes de sustituir», P-2): el tercer intento existe. Era max:2.
            'critic.attempt' => ['nullable', 'integer', 'min:1', 'max:'.CriticContract::MAX_ATTEMPTS],
            'critic.score' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'critic.notes' => ['nullable', 'string', 'max:'.CriticContract::MAX_NOTES],
            // Vocabulario cerrado del Critic, para poder medirlo (PUNTO 5).
            'critic.issues' => ['nullable', 'array', 'max:'.CriticContract::MAX_ISSUES, function (string $attr, mixed $v, \Closure $fail): void {
                if (is_array($v) && ! array_is_list($v)) {
                    $fail('issues debe ser una lista.');
                }
            }],
            'critic.issues.*' => ['string', Rule::in(CriticContract::DIMENSIONS)],
            'critic.hard_fail' => ['nullable', 'string', Rule::in(CriticContract::HARD_FAILS)],

            /*
             * RENDICIÓN. El workflow vuelve a llamar sobre el MISMO turno
             * después de que este endpoint rechazara el intento anterior, y
             * pide la salida segura de Laravel en vez de otro borrador.
             *
             * El bloque es pobre a propósito: un código y un número. No trae
             * texto, ni el borrador rechazado, ni el mensaje del cliente, y no
             * autoriza nada —todas las barreras se vuelven a comprobar—. Es una
             * ETIQUETA de auditoría: sirve para saber por qué salió el texto
             * curado, no para conseguir que salga.
             */
            'recovery' => ['nullable', 'array'],
            'recovery.reason' => ['required_with:recovery', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.:-]+$/'],
            'recovery.attempt' => ['nullable', 'integer', 'min:1', 'max:3'],

            /*
             * LO QUE n8n DICE HABER APLICADO (Enmienda M-1, plan de motores
             * §B.6). Solo lo manda si `decide` devolvió `studio_prompts`, así que
             * el n8n de hoy no lo manda nunca. `bundle_hash` es la huella que n8n
             * CALCULA sobre los cinco textos que acaba de pasar a OpenAI: una
             * observación, no un eco. Es TRAZA: nada de este commit se ramifica
             * por este bloque; solo acaba en `metadata.studio_prompts`. Sin
             * textos: códigos y huellas con la misma forma cerrada que `recovery`.
             */
            'prompts' => ['nullable', 'array'],
            'prompts.mode' => ['required_with:prompts', 'string', Rule::in([UltronPromptStamp::MODE_STUDIO, UltronPromptStamp::MODE_LEGACY])],
            'prompts.bundle_hash' => ['nullable', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'prompts.reason' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.:-]+$/'],
            'prompts.flow_rev' => ['required_with:prompts', 'string', 'max:32', 'regex:/^[A-Za-z0-9_.:-]+$/'],
            'prompts.execution_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.:-]+$/'],

            /*
             * LO QUE n8n DICE HABER HECHO PARA ESTE BORRADOR («regenerar antes de
             * sustituir», ola 4, §4.3). Solo lo manda si `decide` devolvió
             * `regeneration` con este contrato (con versión del Studio), así que
             * el n8n de hoy no lo manda nunca. Es TRAZA, como `prompts`: nada de
             * este commit se ramifica por él; acaba en `metadata.regeneration`.
             * Sin textos: números, quién pidió cada reescritura y con qué
             * códigos, del vocabulario cerrado.
             */
            'regeneration' => ['nullable', 'array'],
            'regeneration.contract' => ['required_with:regeneration', 'string', Rule::in([UltronDraftCheck::CONTRACT])],
            'regeneration.drafts' => ['required_with:regeneration', 'integer', 'min:1', 'max:'.UltronDraftCheck::MAX_DRAFTS],
            'regeneration.critics' => ['nullable', 'integer', 'min:0', 'max:'.CriticContract::MAX_ATTEMPTS],
            'regeneration.checks' => ['nullable', 'integer', 'min:0', 'max:2'],
            'regeneration.check_errors' => ['nullable', 'integer', 'min:0', 'max:2'],
            'regeneration.rewrites' => ['nullable', 'array', 'max:2', self::lista('rewrites')],
            'regeneration.rewrites.*' => ['array'],
            'regeneration.rewrites.*.by' => ['required', 'string', Rule::in(['server', 'critic'])],
            // Los códigos de UNA comprobación: como mucho los que caben en ella (ola 4b: 8, no los 10 del vocabulario).
            'regeneration.rewrites.*.codes' => ['nullable', 'array', 'max:'.UltronDraftDefects::MAX_DEFECTS, self::lista('codes')],
            'regeneration.rewrites.*.codes.*' => ['string', Rule::in(UltronRegenerationNotes::C9_CODES)],
            'regeneration.rewrites.*.issues' => ['nullable', 'array', 'max:'.CriticContract::MAX_ISSUES, self::lista('issues')],
            'regeneration.rewrites.*.issues.*' => ['string', Rule::in(CriticContract::DIMENSIONS)],
            'regeneration.tokens' => ['nullable', 'array'],
            'regeneration.tokens.input' => ['nullable', 'integer', 'min:0', 'max:2000000'],
            'regeneration.tokens.output' => ['nullable', 'integer', 'min:0', 'max:2000000'],
        ]);

        /*
         * Fail-closed sobre la FORMA, no solo sobre los valores.
         *
         * Un campo de más no se ignora en silencio: si el workflow empieza a
         * mandar `phone` o `price`, quiero que falle ruidosamente la primera vez
         * y no que alguien descubra dentro de seis meses que llevaba medio año
         * mandando algo que nadie leía.
         */
        if ($extra = $this->unexpectedKeys($request->all(), $data)) {
            return response()->json([
                'ok' => false,
                'code' => 'unexpected_fields',
                'message' => 'La petición trae campos que no pertenecen al contrato.',
                'fields' => $extra,
            ], 422);
        }

        try {
            return response()->json($commit->commit($data));
        } catch (UltronCommitException $e) {
            return response()->json(array_filter([
                'ok' => false,
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
                'detail' => $e->detail ?: null,
            ], fn ($v) => $v !== null), $e->status);
        }
    }

    /**
     * POST /api/internal/marketing/ai/check
     *
     * ¿ACEPTARÍA EL SERVIDOR ESTE BORRADOR? («regenerar antes de sustituir»,
     * ola 4; contrato `ultron-regen/1`, plan §4.1). n8n pregunta entre el
     * redactor y el revisor; si hay un defecto que el modelo puede corregir y
     * queda presupuesto, reescribe con la nota exacta.
     *
     * DE SOLO LECTURA ({@see UltronDraftCheck}): ni cerrojo, ni escrituras, ni
     * red, ni despachador. Sin `exists` en los ids: el token de `decide` ya ata
     * el par, y sin un token válido para ESE par se contesta 422
     * `invalid_token` sin ningún detalle (ni el motivo: el que importa se queda
     * en el log). Mismo secreto y mismo limitador que las otras dos.
     */
    public function check(Request $request, UltronDraftCheck $check): JsonResponse
    {
        $data = $request->validate([
            'conversation_id' => ['required', 'integer', 'min:1'],
            'message_id' => ['required', 'integer', 'min:1'],
            'decide_token' => ['required', 'string', 'max:2048'],
            'attempt' => ['required', 'integer', 'min:1', 'max:'.UltronDraftCheck::MAX_DRAFTS],
            'draft' => ['required', 'array'],
            'draft.reply_draft' => ['required', 'string', 'max:4000'],
            'draft.intent' => ['required', 'string', Rule::in(SalesAgentDecisionSchema::INTENTS)],
            'draft.recommended_plan_id' => ['nullable', 'integer', 'min:1'],
            // El tope se cuenta, como en el commit.
            'draft.tools_requested' => ['nullable', 'array', 'max:'.count(UltronDecideService::TOOL_VOCABULARY)],
            'draft.tools_requested.*' => ['string', Rule::in(UltronDecideService::TOOL_VOCABULARY)],
        ]);

        if ($extra = $this->unexpectedKeys($request->all(), $data, ['draft'])) {
            return response()->json([
                'ok' => false,
                'code' => 'unexpected_fields',
                'message' => 'La petición trae campos que no pertenecen al contrato.',
                'fields' => $extra,
            ], 422);
        }

        $resultado = $check->check($data);

        return $resultado === null
            ? response()->json(['ok' => false, 'code' => 'invalid_token'], 422)
            : response()->json($resultado);
    }

    /**
     * POST /api/internal/marketing/ai/ultron/incidents
     *
     * Por dónde avisa el workflow de que algo se le rompió.
     *
     * Existe porque un workflow que falla en silencio es peor que uno que se
     * cae con estruendo: si el Strategist se queda sin cuota o `/ai/commit`
     * rechaza sistemáticamente lo que propone, sin esto nadie se entera hasta
     * que un prospecto se queja de que nunca le contestaron.
     *
     * NO inventa observabilidad nueva: alimenta el mismo IRON GUARD que ya
     * agrupa las averías del canal por CLASE. Cien ejecuciones muertas en la
     * misma etapa por el mismo motivo son un incidente con cien ocurrencias,
     * no cien alarmas.
     *
     * El contrato es deliberadamente pobre. No se acepta el mensaje del
     * cliente, ni cabeceras, ni trazas: un parte de avería que arrastra el
     * texto de la conversación convierte el panel en un segundo sitio donde
     * vive la PII, y esta vez uno que se mira en pantalla compartida.
     */
    public function incident(Request $request, IncidentRecorder $incidents): JsonResponse
    {
        $data = $request->validate([
            'workflow_execution_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.:-]+$/'],
            'stage' => ['required', 'string', Rule::in(self::INCIDENT_STAGES)],
            /*
             * `error_code` acaba dentro del `kind` y del título que se lee en
             * el panel. Que sea un CÓDIGO y no prosa libre no es cosmética:
             * es lo que impide que un workflow mal escrito publique ahí el
             * mensaje del cliente.
             */
            'error_code' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.:-]+$/'],
            'retryable' => ['required', 'boolean'],
            // Nullable y no `sometimes`: un nodo Set de n8n emite siempre todas
            // las claves, y las que no aplican llegan en null.
            'occurred_at' => ['nullable', 'date'],
            'conversation_id' => ['nullable', 'integer', 'min:1'],
            'source_event_id' => ['nullable', 'integer', 'min:1'],
        ]);

        /*
         * La regla `boolean` acepta "1" y "0" además del booleano, y
         * `validated()` devuelve el valor TAL CUAL llegó. Se normaliza aquí
         * para que en la evidencia quede `false` y no la cadena "0": esa
         * evidencia se lee en el panel y en JSON no significan lo mismo.
         */
        $reintentable = $request->boolean('retryable');

        if ($sobran = $this->unexpectedKeys($request->all(), $data)) {
            return response()->json([
                'ok' => false,
                'code' => 'unexpected_fields',
                'message' => 'El parte de avería trae campos que no están en el contrato.',
                'fields' => $sobran,
            ], 422);
        }

        $incidente = $incidents->record([
            'source' => self::INCIDENT_SOURCE,
            // La clase: etapa + código. Nunca la ejecución concreta, o cada
            // fallo abriría su propia alarma y el panel se volvería ilegible.
            'kind' => self::INCIDENT_SOURCE.'.'.$data['stage'].'.'.$data['error_code'],
            'title' => 'ULTRON falló en '.$data['stage'].' ('.$data['error_code'].')',
            // Lo que no se puede reintentar exige a alguien despierto; lo que
            // sí, normalmente se arregla solo en el siguiente intento.
            'severity' => $reintentable ? Incident::SEVERITY_MEDIUM : Incident::SEVERITY_HIGH,
            'evidence' => [
                'stage' => $data['stage'],
                'error_code' => $data['error_code'],
                'retryable' => $reintentable,
                'occurred_at' => $data['occurred_at'] ?? now()->toIso8601String(),
            ],
            // Hilos por los que tirar al investigar: la ejecución de n8n y, si
            // venían, los ids internos. Ids, no contenido.
            'correlation_ids' => array_values(array_filter([
                'n8n:'.$data['workflow_execution_id'],
                ($data['conversation_id'] ?? null) !== null ? 'conversation:'.$data['conversation_id'] : null,
                ($data['source_event_id'] ?? null) !== null ? 'message:'.$data['source_event_id'] : null,
            ])),
            'affected_conversations' => ($data['conversation_id'] ?? null) !== null ? 1 : 0,
            'affected_messages' => ($data['source_event_id'] ?? null) !== null ? 1 : 0,
        ]);

        return response()->json([
            'ok' => true,
            'incident_id' => (int) $incidente->id,
            'occurrences' => (int) $incidente->occurrences,
            'severity' => (string) $incidente->severity,
        ]);
    }

    /**
     * Claves del request que no están en el contrato, en el primer nivel y en
     * los bloques (`proposal`/`critic`/`recovery`/`prompts`/`regeneration` del
     * commit; `draft` de la comprobación). Comparar contra lo validado y no
     * contra una lista escrita a mano evita que las dos se separen.
     *
     * La traza de las reescrituras baja un nivel más (sus `tokens` y cada una
     * de sus `rewrites`): es el único bloque con objetos dentro, y sin esto un
     * `text` dentro de una reescritura no fallaría, se perdería en silencio.
     *
     * @param  list<string>  $bloques
     * @return string[]
     */
    private function unexpectedKeys(array $enviado, array $validado, array $bloques = ['proposal', 'critic', 'recovery', 'prompts', 'regeneration']): array
    {
        $extra = array_keys(array_diff_key($enviado, $validado));

        foreach ($bloques as $bloque) {
            if (! is_array($enviado[$bloque] ?? null)) {
                continue;
            }
            foreach (array_keys(array_diff_key($enviado[$bloque], (array) ($validado[$bloque] ?? []))) as $k) {
                $extra[] = $bloque.'.'.$k;
            }
        }

        $traza = in_array('regeneration', $bloques, true) && is_array($enviado['regeneration'] ?? null) ? $enviado['regeneration'] : [];
        $trazaValidada = (array) ($validado['regeneration'] ?? []);
        if (is_array($traza['tokens'] ?? null)) {
            foreach (array_keys(array_diff_key($traza['tokens'], (array) ($trazaValidada['tokens'] ?? []))) as $k) {
                $extra[] = 'regeneration.tokens.'.$k;
            }
        }
        foreach (is_array($traza['rewrites'] ?? null) ? $traza['rewrites'] : [] as $i => $reescritura) {
            if (is_array($reescritura)) {
                foreach (array_keys(array_diff_key($reescritura, (array) ($trazaValidada['rewrites'][$i] ?? []))) as $k) {
                    $extra[] = 'regeneration.rewrites.'.$i.'.'.$k;
                }
            }
        }

        return $extra;
    }

    /** Una regla que exige una LISTA y no un objeto (el `array` de Laravel acepta los dos). */
    private static function lista(string $campo): \Closure
    {
        return function (string $attr, mixed $v, \Closure $fail) use ($campo): void {
            if (is_array($v) && ! array_is_list($v)) {
                $fail($campo.' debe ser una lista, no un objeto.');
            }
        };
    }

    /**
     * `proposal.strategy_goal` es una etiqueta DESCRIPTIVA del estratega: va a
     * los metadatos de la acción y al acta del canario, y nada decide con ella.
     * El prompt compacto del turno de lista no la acota y el esquema la deja
     * como texto libre, así que el modelo puede escribir una frase. Rechazar el
     * commit entero por su largo descartaba un borrador ya comprobado y
     * aprobado y dejaba el turno en el texto curado (quinta prueba real,
     * 29-11-2026: 75 caracteres, 422 y rendición).
     *
     * Solo se toca lo que antes se rechazaba por largo: un TEXTO de más de
     * {@see STRATEGY_GOAL_MAX} caracteres se recorta a ese tope antes de
     * validar. Lo que no es un texto sigue sin validar, y ningún otro campo de
     * la propuesta cambia: los que deciden (`intent`, `next_state`,
     * `next_best_action`, …) conservan su lista o su tope y siguen rechazando.
     */
    private function boundStrategyGoal(Request $request): void
    {
        $proposal = $request->input('proposal');
        $goal = is_array($proposal) ? ($proposal['strategy_goal'] ?? null) : null;

        if (! is_string($goal) || mb_strlen($goal) <= self::STRATEGY_GOAL_MAX) {
            return;
        }

        $proposal['strategy_goal'] = rtrim(mb_substr($goal, 0, self::STRATEGY_GOAL_MAX));
        $request->merge(['proposal' => $proposal]);
    }
}
