<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingAiAction;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingKnowledgeItem;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\CommercialPhaseMachine as P;
use App\Services\Marketing\HumanHandoffAuthority;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\ConversationMemoryService;
use App\Services\Marketing\Ultron\UltronListTurnContract;
use App\Services\UltronStudio\StudioListN8nFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;

/**
 * PT-12 DEL CIERRE: EL RECORRIDO DE WHATSAPP DE LA DIRECTIVA, ENCADENADO EN
 * UNA SOLA CONVERSACIÓN (directiva del propietario, §12 «WhatsApp»).
 *
 * Cada eslabón ya tenía su prueba (el puente, `decide`, `check`, `commit`, el
 * outbox, la memoria, la traza y la derivación, cada uno por su lado). Lo que
 * faltaba es el turno entero, de la entrada a la auditoría, con los datos que
 * produce un eslabón pasados de verdad al siguiente:
 *
 *   webhook firmado de Meta → evento firmado hacia n8n (el cuerpo que n8n
 *   recibe) → `decide` con la versión del Studio publicada en la canaria y el
 *   contrato del turno de lista → `check` del borrador 1 (defecto y nota de
 *   reescritura) → `check` del borrador 2 → `commit` con la traza de la
 *   regeneración → el texto que sale hacia Graph → la memoria → la fila
 *   auditada, `ultron:prompt-trace` y `ultron:origin-report` → y la derivación
 *   a una persona, que corta a ULTRON en el mensaje siguiente.
 *
 * TIPO: INTEGRACIÓN SIMULADA, EN PROCESO. Las clases y las rutas son las
 * reales; en la frontera HTTP, Meta (Graph) y n8n son `Http::fake`, y el
 * modelo NO existe: los borradores son literales que hace las veces del
 * Composer y del revisor (como `UltronFixturesTest`). Esto NO equivale a una
 * interacción real: no dice si el modelo de verdad converge en dos borradores
 * (eso lo miden el laboratorio frente al motor con el modelo real y la
 * canaria). La entrada de la cadena del Studio la escribe el andamio
 * `PromptPublications` (firmada con la firma del motor); el camino del
 * gobierno (crear, revisar, publicar por HTTP) lo prueban
 * `UltronStudioPublicationPromptsTest` y `UltronStudioPublicationLifecycleTest`.
 *
 * El turno de planes es el VIGENTE, el que el propietario aceptó el 29-11-2026
 * (PT-17: compilador 9, revisión `.8`, flujo S3 de n8n;
 * `n8n/flujos/ultron-studio-s3/`). El modelo ya no escribe un marcador por
 * plan: escribe la ranura `{{LISTA_DE_PLANES}}` y la lista, con nombres y
 * precios, la compone Laravel (Enmienda A4-9, A49-5). `decide` solo ofrece la
 * versión publicada a quien negocia el contrato de generación
 * (`generation_contract`, como hace S3); a quien no, Legacy
 * (`UltronPromptOffer::forRuntime()`). Si los borradores no dan una lista
 * válida, sale la lista fija, entera.
 *
 * El borrador que converge y el texto que sale son los del turno real aceptado
 * en la conversación canaria (la misma pregunta, el mismo borrador del modelo y
 * los mismos metadatos de `plans_overview` y `length`). El primer borrador, el
 * que tutea, es ese mismo borrador pasado a tú: en producción el modelo acertó
 * a la primera, y aquí la reescritura se fuerza para recorrerla.
 *
 * Esta prueba nació el 22-11 para el flujo S2 y un compilador anterior
 * (marcadores `{{PLAN_n}}`); sus literales de entonces están en el historial
 * (`c4459afb`). El recorrido y sus aserciones son los mismos. Lo que cambió
 * con el turno vigente: `decide` se pide con el contrato de generación; los
 * borradores llevan la ranura; la lista sale con «;» entre planes; la traza
 * de la lista dice `shape` y `slot`, y la de la longitud, el tope de la lista;
 * y el flujo observado es S3. Cuando cambie el flujo vigente, este recorrido
 * se repite: la primera aserción del primer caso lo avisa.
 *
 * Datos sintéticos: el teléfono es del rango de pruebas 300 999 01xx.
 */
class UltronRecorridoWhatsappSimuladoTest extends TestCase
{
    use PromptPublications;
    use RefreshDatabase;

    private const SECRET = 'pt12-internal-secret';

    private const N8N_SECRET = 'pt12-n8n-secret';

    private const META_SECRET = 'pt12-webhook-secret';

    private const PHONE_ID = '109999000150';

    private const WA_ID = '573009990150';

    private const VERSION = 'c0000000-0000-4000-8000-0000000012e2';

    /** Lo que el flujo S3 manda de su puño y letra: su revisión («Elegir Prompts») y el contrato que negocia («Pedir Contexto al CRM»). */
    private const FLUJO = 'S3';

    private const CONTRATO_DE_LISTA = 'ultron-list-turn/1';

    /** El catálogo vendible de producción (el de las pruebas A4): id, nombre, precio, días. */
    private const CATALOGO = [
        [25, 'PLAN DÍA', 10000, 1],
        [2, 'Plan Semana', 45000, 7],
        [3, 'Plan Valera', 65000, 30],
        [4, 'Plan Mensual', 80000, 30],
        [5, 'Trimestre', 210000, 90],
        [8, 'Élite', 180000, 30],
        [14, 'PROMO X4', 75000, 30],
    ];

    private const PANORAMA = '¿Qué planes tienen y cuánto cuesta la mensualidad?';

    /** La lista que firma `decide` para esa pregunta: los tres primeros de un mes, en el orden del catálogo. */
    private const PO = [3, 4, 8];

    /** El borrador real del modelo en el turno aceptado (29-11-2026), pasado a tú: el servidor lo devuelve. */
    private const BORRADOR_DE_TU = 'Claro, estos son los planes que ofrecemos actualmente y su duración: {{LISTA_DE_PLANES}}. ¿Te gustaría que te ayude a elegir el que mejor se adapte a tus necesidades?';

    /** El borrador real del modelo en el turno aceptado: la ranura, y la lista la pone el servidor. */
    private const BORRADOR_DE_USTED = 'Claro, estos son los planes que ofrecemos actualmente y su duración: {{LISTA_DE_PLANES}}. ¿Le gustaría que le ayude a elegir el que mejor se adapte a sus necesidades?';

    /** Lo que salió por WhatsApp en ese turno: 222 caracteres, dentro del tope de la lista (320) y por encima del publicado (200). */
    private const SALE = 'Claro, estos son los planes que ofrecemos actualmente y su duración: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). ¿Le gustaría que le ayude a elegir el que mejor se adapte a sus necesidades?';

    /** La nota literal del servidor para el tuteo con la versión «profesional» (la de `UltronCheckEndpointTest`), con las dos marcas de ese borrador. */
    private const NOTA_DE_USTED = 'REESCRIBE DE USTED: la version publicada trata a la persona de usted y el borrador tutea (te, tus). Pasa todo el mensaje a usted sin mezclar (le, su, usted, cuenteme, quiere) y conserva lo que decia.';

    /**
     * Borradores que no dan una lista válida, en la forma en que puede escribirlos el modelo con la ranura (los dos
     * modos de fallo de la cuarta prueba real: falta la lista, mezclada): un solo plan, nombrado a mano y sin ranura;
     * y la ranura junto al precio suelto del plan de la estrategia.
     */
    private const UN_SOLO_PLAN = 'Claro. Tenemos el Plan Mensual, de un mes. ¿Le interesa?';

    private const MEZCLADA = 'Claro. Estos son los planes: {{LISTA_DE_PLANES}}. La mensualidad cuesta {{PLAN_PRICE}}. ¿Cuál le interesa?';

    /** La lista fija de hoy con el tope de la canaria (la de `UltronA4ListaDelModeloTest`). */
    private const LISTA_FIJA = 'Claro. Algunos planes de un mes: Plan Valera, $65.000 COP; Plan Mensual, $80.000 COP; Élite, $180.000 COP. También hay planes por día, por semana y de varios meses. ¿Sobre cuál amplío la información?';

    private MarketingLead $lead;

    private MarketingConversation $conversation;

    private int $wamid = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Miércoles 18-11-2026, 17:47 en Bogotá (en UTC: la trampa conocida de la suite).
        Carbon::setTestNow(Carbon::parse('2026-11-18 22:47:00', 'UTC'));

        // Meta ENCENDIDO, para que el envío llegue de verdad a la frontera (Graph, simulado).
        config()->set('meta.enabled', true);
        config()->set('meta.access_token', 'pt12-token-de-prueba');
        config()->set('meta.app_secret', 'pt12-app-secret');
        config()->set('meta.webhook_secret', self::META_SECRET);
        config()->set('meta.whatsapp_phone_number_id', self::PHONE_ID);
        // ULTRON por n8n; el cerebro local, apagado (los dos nunca a la vez).
        config()->set('marketing.ai.enabled', true);
        config()->set('marketing.ai.driver', 'fake');
        config()->set('marketing.inbound.auto_analyze', false);
        config()->set('marketing.ultron.enabled', true);
        config()->set('marketing.ultron.webhook_url', 'https://n8n.example.test/webhook/iron-body-ultron');
        config()->set('marketing.ultron.payment_links_enabled', false);
        config()->set('automation.webhook_secret', self::N8N_SECRET);
        config()->set('automation.internal_secret', self::SECRET);
        config()->set('automation.rate_limits.marketing_ai', 100000);
        // El Studio gobierna solo la canaria, sello y prompts.
        config()->set('marketing.ultron.studio_config', 'canary');
        config()->set('marketing.ultron.studio_prompts', 'canary');

        Http::preventStrayRequests();
        Http::fake([
            'n8n.example.test/*' => Http::response(['ok' => true], 200),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.PT12.OUT.'.(++$this->wamid)]]], 200),
        ]);

        foreach (self::CATALOGO as $i => [$id, $nombre, $precio, $dias]) {
            (new Plan)->forceFill([
                'id' => $id, 'name' => $nombre, 'price' => $precio, 'duration_days' => $dias,
                'active' => true, 'sellable' => true, 'sort_order' => $i + 1, 'is_recommended' => false,
                'benefits' => json_encode(['Acceso total al gimnasio']),
            ])->save();
        }
        MarketingKnowledgeItem::create([
            'category' => 'schedule', 'key' => 'schedule.opening_hours', 'title' => 'Horario general de atencion',
            'content' => 'Lunes a viernes de 5:00 a. m. a 10:00 p. m. Sabados de 8:00 a. m. a 2:00 p. m.',
            'is_active' => true, 'origin' => MarketingKnowledgeItem::ORIGIN_HUMAN_PANEL,
            'review_status' => MarketingKnowledgeItem::REVIEW_APPROVED,
        ]);

        $this->lead = MarketingLead::create([
            'channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3009990150',
            'meta_user_id' => self::WA_ID, 'name' => 'Prospecta Sintetica PT12', 'status' => MarketingLead::STATUS_NEW,
        ]);
        $this->conversation = MarketingConversation::create([
            'lead_id' => $this->lead->id, 'channel' => 'whatsapp', 'status' => 'open',
            'ai_enabled' => true, 'human_takeover' => false,
        ]);
        config()->set('marketing.ultron.canary_conversation_id', $this->conversation->id);

        // La versión «profesional», tope 200, publicada SOLO en la canaria.
        $this->publicaEntrada('ultron-engine-config/2', self::parteV2(self::VERSION, ['persona.tone' => 'profesional', 'persona.maxChars' => 200]), null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── 1. El turno de planes que converge en el segundo borrador ───────────

    public function test_un_turno_de_planes_de_punta_a_punta_entrada_studio_reescritura_envio_memoria_y_auditoria(): void
    {
        // EL FLUJO VIGENTE: lo que este recorrido manda como n8n es lo de S3. Si el repositorio cambia de flujo o de contrato, se repite.
        $this->assertSame([StudioListN8nFlow::REV, UltronListTurnContract::CONTRACT], [self::FLUJO, self::CONTRATO_DE_LISTA], 'el flujo y el contrato de lista vigentes son los que simula este recorrido');

        // ENTRADA: el webhook firmado de Meta guarda el mensaje y emite UN evento firmado hacia n8n.
        $this->webhook(self::PANORAMA, 'wamid.PT12.IN.1')->assertOk();
        $entrante = MarketingMessage::query()->where('meta_message_id', 'wamid.PT12.IN.1')->sole();
        $this->assertSame([$this->conversation->id, MarketingMessage::DIRECTION_INBOUND, self::PANORAMA], [$entrante->conversation_id, $entrante->direction, $entrante->body]);
        $evento = $this->eventoHaciaN8n('wamid.PT12.IN.1');
        $this->assertSame([$this->conversation->id, $entrante->id], [$evento['conversation_id'], $evento['message_id']], 'n8n recibe la conversación y el mensaje que guardó el webhook');
        $this->assertStringNotContainsString('3009990150', (string) json_encode($evento), 'el evento no lleva el teléfono');

        // APLICACIÓN DEL STUDIO y DATOS DEL CRM: `decide` (como lo llama S3) ofrece la versión y la lista del catálogo.
        $decide = $this->decide((int) $evento['conversation_id'], (int) $evento['message_id']);
        $this->assertSame(['studio', self::VERSION], [$decide['studio_prompts']['mode'] ?? null, $decide['studio_prompts']['version'] ?? null], 'la canaria recibe los prompts de la versión publicada');
        $this->assertSame(['contract' => 'ultron-regen/1', 'max_drafts' => 3], $decide['regeneration'] ?? null);
        $lista = $decide['context']['commercial_turn_policy']['plans_overview'] ?? null;
        $this->assertSame(self::PO, array_column((array) ($lista['plans'] ?? []), 'plan_id'), 'los tres planes de un mes del catálogo, en su orden');
        $this->assertSame(['Plan Valera', 'Plan Mensual', 'Élite'], array_column((array) $lista['plans'], 'name'));
        $this->assertStringNotContainsString('65000', (string) json_encode($lista), 'la lista llega al modelo SIN precio');
        // Y con el contrato de la ranura: dónde va la lista y el único tope del turno de lista, max(publicado, 320).
        $this->assertSame([self::CONTRATO_DE_LISTA, '{{LISTA_DE_PLANES}}', 320], [
            $lista['render_contract']['contract'] ?? null, $lista['render_contract']['slot'] ?? null, $lista['render_contract']['final_limit'] ?? null,
        ]);

        // REESCRITURA: el borrador 1 tutea; el servidor lo devuelve con su nota.
        $c1 = $this->check($decide, $entrante, self::BORRADOR_DE_TU, 1)->assertOk()->json();
        $this->assertSame([false, true], [$c1['pass'], $c1['rewrite']]);
        $this->assertSame(['register_tuteo'], array_column($c1['defects'], 'code'));
        $this->assertSame(self::NOTA_DE_USTED, $c1['notes']);

        // VALIDACIÓN: el borrador 2, de usted, pasa. Y la lista válida es firme: el servidor ya no pide otra reescritura.
        $c2 = $this->check($decide, $entrante, self::BORRADOR_DE_USTED, 2)->assertOk()->json();
        $this->assertSame([true, []], [$c2['pass'], $c2['defects']]);
        $this->assertSame([false, 'list_final'], [$c2['may_rewrite'], $c2['budget']['reason'] ?? null]);

        // ENVÍO: el commit pone en la ranura la lista del catálogo, con nombre y precio, y lo manda por el outbox a Graph.
        $r = $this->commit($decide, $entrante, self::BORRADOR_DE_USTED, ['verdict' => 'pass', 'attempt' => 2, 'score' => 0.9], [
            'contract' => 'ultron-regen/1', 'drafts' => 2, 'critics' => 1, 'checks' => 2, 'check_errors' => 0,
            'rewrites' => [['by' => 'server', 'codes' => ['register_tuteo'], 'issues' => ['naturalness']]],
            'tokens' => ['input' => 12000, 'output' => 300],
        ])->assertOk()->json();
        $this->assertSame(self::SALE, $r['reply_final']);
        $this->assertSame([self::SALE], $this->textosEnviadosAMeta(), 'a Graph sale exactamente el texto final, una vez');
        $saliente = MarketingMessage::query()->where('conversation_id', $this->conversation->id)
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)->sole();
        $this->assertSame([self::SALE, MarketingMessage::SENDER_AI], [$saliente->body, $saliente->sender_type]);
        $this->assertStringStartsWith('wamid.PT12.OUT.', (string) $saliente->meta_message_id, 'el saliente guarda el id que devolvió Meta');

        // MEMORIA: los tres precios quedan entregados.
        $memoria = app(ConversationMemoryService::class)->load($this->conversation->fresh());
        $this->assertSame(self::PO, array_column((array) $memoria->get('prices_delivered'), 'plan_id'));

        // AUDITORÍA: la fila del turno lleva el sello del Studio, la regeneración y la lista; la traza y el origen lo dicen.
        $fila = MarketingAiAction::query()->findOrFail($r['ai_action_id']);
        $this->assertSame('applied', $fila->metadata['studio']['state'] ?? null, 'el sello declarado');
        $this->assertSame('applied', $fila->metadata['studio_prompts']['state'] ?? null, 'lo ofrecido = lo observado');
        $this->assertMismo(['drafts' => 2, 'consistent' => true], array_intersect_key($fila->metadata['regeneration'] ?? [], ['drafts' => 0, 'consistent' => 0]));
        // La lista la puso el servidor (`shape`) en la ranura del borrador (`slot`), con todos sus planes.
        $this->assertMismo(['offered' => self::PO, 'used' => self::PO, 'valid' => true, 'detail' => null, 'shape' => 'server', 'slot' => true], $fila->metadata['plans_overview'] ?? null);
        $this->assertSame('ok', $fila->metadata['register']['action'] ?? null);
        // Sale entero: 222 caracteres caben en el tope de la lista (320), aunque pasen del publicado (200).
        $this->assertMismo(['cap' => 200, 'action' => 'fit', 'from' => 222, 'to' => 222, 'dropped' => 0, 'list_cap' => 320], $fila->metadata['length'] ?? null);

        $traza = $this->artisanJson('ultron:prompt-trace', ['--last' => 5]);
        $this->assertSame('studio', $traza['current']['mode']);
        $this->assertCount(1, $traza['lastTurns']);
        $this->assertSame(['studio', 'studio', 'applied', self::FLUJO], [
            $traza['lastTurns'][0]['offered']['mode'], $traza['lastTurns'][0]['observed']['mode'],
            $traza['lastTurns'][0]['state'], $traza['lastTurns'][0]['observed']['flowRev'],
        ]);
        $origen = $this->artisanJson('ultron:origin-report', ['--conversation' => [$this->conversation->id]]);
        $this->assertSame([1, 1, 0], [$origen['total'], $origen['ai']['count'], $origen['fallbacks']['count']], 'escrito por el modelo (aquí, el borrador simulado), sin respaldo');
    }

    // ── 2. Si la reescritura no converge, la lista fija ─────────────────────

    public function test_si_los_tres_borradores_no_dan_una_lista_valida_sale_la_lista_fija_por_meta_y_queda_como_respaldo(): void
    {
        $this->webhook(self::PANORAMA, 'wamid.PT12.IN.2')->assertOk();
        $evento = $this->eventoHaciaN8n('wamid.PT12.IN.2');
        $entrante = MarketingMessage::query()->findOrFail($evento['message_id']);
        $decide = $this->decide((int) $evento['conversation_id'], (int) $evento['message_id']);

        $c1 = $this->check($decide, $entrante, self::UN_SOLO_PLAN, 1)->assertOk()->json();
        $this->assertSame([false, true, ['plans_overview']], [$c1['pass'], $c1['rewrite'], array_column($c1['defects'], 'code')]);
        // El segundo, con el plan de la estrategia (`recommend_plan`, como en la cuarta prueba real).
        $c2 = $this->check($decide, $entrante, self::MEZCLADA, 2, 3)->assertOk()->json();
        $this->assertSame([false, true, ['plans_overview']], [$c2['pass'], $c2['rewrite'], array_column($c2['defects'], 'code')]);
        // Los dos modos de fallo, por su detalle: falta la lista; la ranura mezclada con un precio suelto.
        $this->assertSame(['missing', 'mixed'], [$c1['defects'][0]['detail'], $c2['defects'][0]['detail']]);

        // En S3, como en S2, el tercer borrador (Composer Reintento 2) no pasa por la comprobación: va al revisor
        // (Critic Comercial 3). El revisor simulado lo aprueba; el servidor no lo acepta y manda la lista fija.
        $r = $this->commit($decide, $entrante, self::MEZCLADA, ['verdict' => 'pass', 'attempt' => 3, 'score' => 0.8], plan: 3, regeneracion: [
            'contract' => 'ultron-regen/1', 'drafts' => 3, 'critics' => 1, 'checks' => 2, 'check_errors' => 0,
            'rewrites' => [
                ['by' => 'server', 'codes' => ['plans_overview'], 'issues' => ['relevance']],
                ['by' => 'server', 'codes' => ['plans_overview'], 'issues' => ['relevance']],
            ],
            'tokens' => ['input' => 18000, 'output' => 450],
        ])->assertOk()->json();

        $this->assertSame(self::LISTA_FIJA, $r['reply_final']);
        $this->assertSame([self::LISTA_FIJA], $this->textosEnviadosAMeta());
        $fila = MarketingAiAction::query()->findOrFail($r['ai_action_id']);
        $this->assertFalse($fila->metadata['plans_overview']['valid']);
        $this->assertMismo(['drafts' => 3, 'consistent' => true], array_intersect_key($fila->metadata['regeneration'] ?? [], ['drafts' => 0, 'consistent' => 0]));
        $origen = $this->artisanJson('ultron:origin-report', ['--conversation' => [$this->conversation->id]]);
        $this->assertSame([1, 0, 1], [$origen['total'], $origen['ai']['count'], $origen['fallbacks']['count']], 'el informe lo cuenta como respaldo, no como texto del modelo');
        // MEMORIA (va la última para que su resultado no tape el del informe de origen): lo que salió, salió con sus tres precios.
        $this->assertSame(self::PO, array_column((array) app(ConversationMemoryService::class)->load($this->conversation->fresh())->get('prices_delivered'), 'plan_id'), 'la lista fija también entrega los tres precios');
    }

    // ── 3. La derivación a una persona ──────────────────────────────────────

    public function test_la_derivacion_pedida_pasa_a_una_persona_y_el_mensaje_siguiente_ya_no_llega_a_ultron(): void
    {
        $this->webhook('Quiero hablar con una persona del equipo, por favor', 'wamid.PT12.IN.3')->assertOk();
        $evento = $this->eventoHaciaN8n('wamid.PT12.IN.3');
        $entrante = MarketingMessage::query()->findOrFail($evento['message_id']);
        $decide = $this->decide((int) $evento['conversation_id'], (int) $evento['message_id']);
        $this->assertContains(P::HUMAN_HANDOFF, $decide['allowed_transitions'], 'la petición explícita abre la derivación');

        $r = $this->postJson('/api/internal/marketing/ai/commit', $this->cuerpoDelCommit($decide, $entrante, 'Claro. Ya le aviso a una persona del equipo para que le escriba por aquí.', [
            'verdict' => 'pass', 'attempt' => 1, 'score' => 0.9,
        ], null, [
            'next_state' => P::HUMAN_HANDOFF, 'intent' => SalesIntents::HUMAN_REQUEST,
            'human_handoff_requested' => true, 'human_handoff_reason' => HumanHandoffAuthority::EXPLICIT_HUMAN_REQUEST,
            'tools_requested' => [SalesIntents::TOOL_STAFF_REVIEW],
        ]), $this->interno())->assertOk()->json();

        $c = $this->conversation->fresh();
        $this->assertSame(P::HUMAN_HANDOFF, $c->commercial_phase);
        $this->assertTrue((bool) $c->staff_review_pending, 'queda la revisión pendiente para el equipo');
        $this->assertCount(1, $this->textosEnviadosAMeta(), 'el aviso a la persona sale por Graph');
        $this->assertSame((string) $r['reply_final'], $this->textosEnviadosAMeta()[0]);

        // Una persona toma la conversación en el Inbox.
        $this->postJson("/api/admin/marketing/inbox/conversations/{$this->conversation->id}/takeover", [], $this->actingAsAdmin())->assertOk();
        $this->assertTrue((bool) $this->conversation->fresh()->human_takeover);

        // El mensaje siguiente se guarda y se ve, pero no nace ningún turno de ULTRON ni sale nada automático.
        $eventosAntes = MarketingAutomationEvent::count();
        $enviadosAntes = count($this->textosEnviadosAMeta());
        $this->webhook('Gracias, quedo atenta', 'wamid.PT12.IN.4')->assertOk();
        $this->assertSame('Gracias, quedo atenta', MarketingMessage::query()->where('meta_message_id', 'wamid.PT12.IN.4')->value('body'));
        $this->assertSame($eventosAntes, MarketingAutomationEvent::count(), 'con la persona al mando, ULTRON no recibe el turno');
        $this->assertSame($enviadosAntes, count($this->textosEnviadosAMeta()), 'nada automático sale');
        Http::assertNotSent(fn (Request $q) => str_contains($q->url(), 'n8n.example.test') && $q->hasHeader('X-Idempotency-Key', 'wamid.PT12.IN.4'));
    }

    // ── Andamio ─────────────────────────────────────────────────────────────

    /** Un entrante real, firmado como lo firma Meta. */
    private function webhook(string $texto, string $wamid): TestResponse
    {
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'metadata' => ['phone_number_id' => self::PHONE_ID],
            'contacts' => [['profile' => ['name' => 'Prospecta Sintetica PT12'], 'wa_id' => self::WA_ID]],
            'messages' => [['from' => self::WA_ID, 'timestamp' => (string) now()->timestamp, 'id' => $wamid, 'type' => 'text', 'text' => ['body' => $texto]]],
        ]]]]]];
        $raw = (string) json_encode($payload);

        return $this->call('POST', '/api/webhooks/meta', [], [], [], [
            'HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $raw, self::META_SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $raw);
    }

    /**
     * El cuerpo que n8n recibió para ese mensaje, con la firma comprobada.
     *
     * @return array<string,mixed>
     */
    private function eventoHaciaN8n(string $wamid): array
    {
        $peticiones = Http::recorded(fn (Request $q) => str_contains($q->url(), 'n8n.example.test') && $q->hasHeader('X-Idempotency-Key', $wamid));
        $this->assertCount(1, $peticiones, 'un evento, y solo uno, hacia n8n');
        [$peticion] = $peticiones->first();
        $this->assertTrue($peticion->hasHeader('X-IronBody-Signature', hash_hmac('sha256', $peticion->body(), self::N8N_SECRET)), 'firmado con el secreto compartido');
        $this->assertTrue($peticion->hasHeader('X-IronBody-Event', MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED));
        $cuerpo = $peticion->data();
        $datos = is_array($cuerpo['payload'] ?? null) ? $cuerpo['payload'] : $cuerpo;
        $this->assertArrayHasKey('conversation_id', $datos);
        $this->assertArrayHasKey('message_id', $datos);

        return $datos;
    }

    /**
     * Como lo pide «Pedir Contexto al CRM» de S3: negocia los prompts y, además, el contrato de generación del turno de lista.
     *
     * @return array<string,mixed>
     */
    private function decide(int $conversacion, int $mensaje): array
    {
        return $this->postJson('/api/internal/marketing/ai/decide', [
            'conversation_id' => $conversacion, 'message_id' => $mensaje,
            'prompt_contract' => 'ultron-prompts/1', 'generation_contract' => self::CONTRATO_DE_LISTA,
        ], $this->interno())->assertOk()->json();
    }

    private function check(array $decide, MarketingMessage $m, string $borrador, int $intento, ?int $plan = null): TestResponse
    {
        return $this->postJson('/api/internal/marketing/ai/check', [
            'conversation_id' => $m->conversation_id, 'message_id' => $m->id,
            'decide_token' => $decide['decide_token'], 'attempt' => $intento,
            'draft' => ['reply_draft' => $borrador, 'intent' => SalesIntents::PRICING_QUESTION, 'recommended_plan_id' => $plan, 'tools_requested' => []],
        ], $this->interno());
    }

    private function commit(array $decide, MarketingMessage $m, string $borrador, array $critico, ?array $regeneracion, ?int $plan = null): TestResponse
    {
        return $this->postJson('/api/internal/marketing/ai/commit', $this->cuerpoDelCommit($decide, $m, $borrador, $critico, $regeneracion, ['recommended_plan_id' => $plan]), $this->interno());
    }

    /** Lo que manda «Preparar Commit» de S3: la propuesta, el revisor, el bloque `prompts` con lo observado y, si hubo, la regeneración. */
    private function cuerpoDelCommit(array $decide, MarketingMessage $m, string $borrador, array $critico, ?array $regeneracion, array $propuesta = []): array
    {
        return [
            'source_type' => 'inbound_message',
            'source_event_id' => $m->id,
            'idempotency_key' => $m->meta_message_id,
            'conversation_id' => $m->conversation_id,
            'decide_token' => $decide['decide_token'],
            'proposal' => array_merge([
                'strategy_goal' => 'resolve_objection',
                'next_state' => P::GOAL_DISCOVERY,
                'intent' => SalesIntents::PRICING_QUESTION,
                'reply_draft' => $borrador,
                'recommended_plan_id' => null,
                'main_barrier' => null,
                'next_best_action' => 'answer',
                'confidence' => 0.9,
                'tools_requested' => [],
            ], $propuesta),
            'critic' => $critico,
            'prompts' => ['mode' => 'studio', 'bundle_hash' => $decide['studio_prompts']['bundle_hash'], 'reason' => null, 'flow_rev' => self::FLUJO, 'execution_id' => 'pt12'],
        ] + ($regeneracion === null ? [] : ['regeneration' => $regeneracion]);
    }

    /** @return list<string> los textos que salieron hacia Graph (sin el visto ni el «escribiendo…») */
    private function textosEnviadosAMeta(): array
    {
        return Http::recorded(fn (Request $q) => str_contains($q->url(), 'graph.facebook.com') && ($q->data()['type'] ?? null) === 'text')
            ->map(fn (array $par) => (string) ($par[0]->data()['text']['body'] ?? ''))
            ->values()->all();
    }

    /**
     * Igual, con las claves en cualquier orden: en PostgreSQL `metadata` es jsonb y guarda las claves en su orden
     * (como `assertMismaTraza` de las pruebas A4). Los valores y las listas se comparan exactos.
     */
    private function assertMismo(array $esperado, mixed $real): void
    {
        $this->assertIsArray($real);
        $this->assertSame(self::sinOrdenDeClaves($esperado), self::sinOrdenDeClaves($real));
    }

    private static function sinOrdenDeClaves(mixed $valor): mixed
    {
        if (! is_array($valor)) {
            return $valor;
        }
        $valor = array_map(self::sinOrdenDeClaves(...), $valor);
        if (! array_is_list($valor)) {
            ksort($valor);
        }

        return $valor;
    }

    /** @return array<string,mixed> */
    private function artisanJson(string $orden, array $opciones): array
    {
        $this->assertSame(0, Artisan::call($orden, $opciones + ['--json' => true]));

        return (array) json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string,string> */
    private function interno(): array
    {
        return ['Authorization' => 'Bearer '.self::SECRET];
    }
}
