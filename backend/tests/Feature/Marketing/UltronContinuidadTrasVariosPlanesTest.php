<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingKnowledgeItem;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\MarketingKnowledgeBaseService;
use App\Services\Marketing\SalesAgentOrchestratorService;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\CommercialTurnPolicy;
use App\Services\Marketing\Ultron\ConversationMemory;
use App\Services\Marketing\Ultron\ConversationMemoryService;
use App\Services\Marketing\Ultron\CustomerIntelligenceService;
use App\Services\Marketing\Ultron\ReferenceResolver;
use App\Services\Marketing\Ultron\UltronCommercialCatalog;
use App\Services\Marketing\Ultron\UltronDecideService;
use App\Services\Marketing\Ultron\UltronReplyOrigin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;

/**
 * CONTINUIDAD TRAS VARIOS PLANES (cierre de la unidad 7; orden del propietario del 30-11-2026).
 *
 * «Sí», «No gracias» o «Quiero ese» no pueden elegir, confirmar ni imponer un plan que nadie singularizó. La regla
 * (`ConversationMemory::severalPlansListed()`): un plan solo queda en foco si la persona lo nombra o pregunta por él,
 * si el agente habla de uno solo o lo recomienda, o si el agente ofrece algo sobre UN plan. Una respuesta que presenta
 * VARIOS planes —la lista del modelo (la de PT-17) o la lista fija— no deja ninguno en foco ni ata su oferta a uno,
 * aunque después hablen otra vez el agente y la persona, hasta que alguien singularice uno.
 *
 * La conversación es la de la quinta prueba real, aceptada en la canaria (#981, 29-11-2026): los mismos tres
 * mensajes, los mismos borradores (en el 1 y el 3, el texto que salió; en el 2, la ranura con el plan 3 propuesto,
 * que es el plan del diario de producción) y el catálogo vendible de producción. Los textos que salen no cambian.
 *
 * TIPO: integración simulada en proceso, como `UltronCommercialAtomicCommitTest`: `decide`, `check` y `commit` por
 * HTTP con la versión del Studio publicada en la canaria; Meta encendido y Graph simulado, de modo que la memoria la
 * escribe el recibo diferido, como en producción. El modelo NO existe: los borradores son literales. Datos sintéticos.
 * Las que dicen «escritor» repiten cada caso con Meta apagado: entonces la memoria la escribe el commit (síncrono).
 * La sección 7 fija R-1 y R-2 de la revisión final 3 (corrección final de la unidad 7, 30-11-2026). La sección 8, B-1 de
 * la revisión definitiva, con propiedades e invariantes sobre mallas generadas (orden del propietario del 30-11-2026).
 */
final class UltronContinuidadTrasVariosPlanesTest extends TestCase
{
    use PromptPublications;
    use RefreshDatabase;

    private const SECRET = 'continuidad-internal-secret';

    private const VERSION = 'c0000000-0000-4000-8000-0000000012e5';

    /** El catálogo vendible de producción (el de las pruebas A4): id, nombre, precio, días. */
    private const CATALOGO = [
        [25, 'PLAN DÍA', 10000, 1], [2, 'Plan Semana', 45000, 7], [3, 'Plan Valera', 65000, 30], [4, 'Plan Mensual', 80000, 30],
        [5, 'Trimestre', 210000, 90], [8, 'Élite', 180000, 30], [14, 'PROMO X4', 75000, 30],
    ];

    /** Los tres turnos aceptados: lo que escribió la persona, el borrador y la intención. */
    private const SALUDO = ['Hola, buenas tardes', 'Buenas tardes Alejandro, bienvenido a Iron Body Neiva, que gusto atenderle. Cuénteme, ¿en qué le podemos ayudar hoy?', SalesIntents::GREETING];

    private const PANORAMA = ['¿Qué planes tienen y cuánto cuesta la mensualidad?', 'Claro, estos son los planes que ofrecemos actualmente y su duración: {{LISTA_DE_PLANES}}. ¿Le gustaría que le ayude a elegir el que mejor se adapte a sus necesidades?', SalesIntents::PRICING_QUESTION];

    private const HORARIO = ['¿Cuál es el horario de atención entre semana?', 'Le informo que el horario de atención entre semana es de lunes a viernes de 5:00 a. m. a 10:00 p. m. ¿Le cuento más sobre cómo empezar en Iron Body?', SalesIntents::SCHEDULE_QUESTION];

    /** Lo que salió en el turno 2 (222 caracteres). */
    private const LISTA_DEL_MODELO = 'Claro, estos son los planes que ofrecemos actualmente y su duración: Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP). ¿Le gustaría que le ayude a elegir el que mejor se adapte a sus necesidades?';

    /** El plan que propuso el modelo en el turno 2: el del diario de producción (`commercial_delivery_context.plan_id`). */
    private const PLAN_DEL_TURNO_2 = 3;

    /** Turnos del agente que no nombran plan: una pregunta y una oferta (los dos de la revisión final 2, B-1). */
    private const PREGUNTA_SIN_PLAN = 'Con gusto. ¿Sobre cuál de los planes le gustaría recibir más información?';

    private const OFERTA_SIN_PLAN = 'Con gusto. ¿Le gustaría que le ayude a elegir el que mejor se adapte a sus necesidades?';

    private MarketingConversation $conversation;

    private int $wamid = 0;

    /** Los mensajes de la persona de la sección 8, con un id propio: allí se borran respuestas y el recuento se repite. */
    private int $entradasB1 = 0;

    /** La foto del catálogo de la sección 8: dentro de una prueba no cambia, y `decide` la toma igual en cada turno. */
    private ?array $fotoB1 = null;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-29 22:47:00', 'UTC'));
        config(['meta.enabled' => true, 'meta.access_token' => 'continuidad-token-de-prueba', 'meta.app_secret' => 'continuidad-app-secret',
            'meta.whatsapp_phone_number_id' => '109999000153', 'marketing.ai.enabled' => true, 'marketing.ai.driver' => 'fake',
            'marketing.inbound.auto_analyze' => false, 'marketing.ultron.enabled' => true, 'marketing.ultron.payment_links_enabled' => false,
            'automation.internal_secret' => self::SECRET, 'automation.rate_limits.marketing_ai' => 100000,
            'marketing.ultron.studio_config' => 'canary', 'marketing.ultron.studio_prompts' => 'canary']);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.CONTINUIDAD.OUT.'.(++$this->wamid)]]], 200)]);
        foreach (self::CATALOGO as $i => [$id, $nombre, $precio, $dias]) {
            (new Plan)->forceFill(['id' => $id, 'name' => $nombre, 'price' => $precio, 'duration_days' => $dias, 'active' => true,
                'sellable' => true, 'sort_order' => $i + 1, 'is_recommended' => false, 'benefits' => json_encode(['Acceso total al gimnasio'])])->save();
        }
        MarketingKnowledgeItem::create(['category' => 'schedule', 'key' => 'schedule.opening_hours', 'title' => 'Horario general de atencion',
            'content' => 'Lunes a viernes de 5:00 a. m. a 10:00 p. m. Sabados de 8:00 a. m. a 2:00 p. m.', 'is_active' => true,
            'origin' => MarketingKnowledgeItem::ORIGIN_HUMAN_PANEL, 'review_status' => MarketingKnowledgeItem::REVIEW_APPROVED]);
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3009990153',
            'meta_user_id' => '573009990153', 'name' => 'Alejandro Sintético', 'status' => MarketingLead::STATUS_NEW]);
        $this->conversation = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open',
            'ai_enabled' => true, 'human_takeover' => false]);
        config(['marketing.ultron.canary_conversation_id' => $this->conversation->id]);
        $this->publicaEntrada('ultron-engine-config/2', self::parteV2(self::VERSION, ['persona.tone' => 'profesional', 'persona.maxChars' => 200]), null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── 1. Los tres turnos aceptados salen igual ────────────────────────────

    public function test_los_tres_turnos_aceptados_de_pt17_salen_igual_y_decide_ofrece_lo_mismo(): void
    {
        $paquetes = [];
        foreach ([self::SALUDO, self::PANORAMA, self::HORARIO] as $i => [$entra, $borrador, $intent]) {
            [$m, $decide] = $this->decide($entra);
            $this->assertSame(['studio', self::VERSION], [$decide['studio_prompts']['mode'] ?? null, $decide['studio_prompts']['version'] ?? null]);
            $paquetes[] = $decide['studio_prompts']['bundle_hash'] ?? null;
            $lista = $decide['context']['commercial_turn_policy']['plans_overview'] ?? null;
            if ($i === 1) {
                $this->assertSame([3, 4, 8], array_column((array) ($lista['plans'] ?? []), 'plan_id'), 'la lista de un mes, en el orden del catálogo');
                $this->assertSame(['ultron-list-turn/1', '{{LISTA_DE_PLANES}}', 320], [$lista['render_contract']['contract'] ?? null,
                    $lista['render_contract']['slot'] ?? null, $lista['render_contract']['final_limit'] ?? null]);
                $check = $this->check($m, $decide, $borrador, $intent, self::PLAN_DEL_TURNO_2);
                $this->assertSame([true, []], [$check['pass'], $check['defects']]);
            } else {
                $this->assertNull($lista, 'sin lista en el saludo ni en el horario');
            }
            $r = $this->commit($m, $decide, $borrador, $intent, $i === 1 ? self::PLAN_DEL_TURNO_2 : null);
            $sale = [$borrador, self::LISTA_DEL_MODELO, $borrador][$i];
            $this->assertSame([$sale, 'sent'], [$r['reply_final'], $r['outcome']]);
            $this->assertSame($sale, $this->enviados()[$i] ?? null, 'a Graph sale ese texto, una vez');
            $accion = MarketingAiAction::query()->findOrFail($r['ai_action_id']);
            $this->assertSame('model', UltronReplyOrigin::classify($accion->metadata, $accion->action_type)['origin']);
            $this->assertSame($i === 1 ? self::PLAN_DEL_TURNO_2 : null, $accion->metadata['commercial_delivery_context']['plan_id'], 'el diario de producción');
            $this->siguienteMinuto();
        }
        $this->assertCount(1, array_unique($paquetes), 'el mismo paquete de instrucciones en los tres turnos');
        $this->assertCount(3, $this->enviados());
        $this->assertSame([3, 4, 8], array_column((array) ConversationMemory::fromArray($this->conversation->fresh()->memory)->get('prices_delivered'), 'plan_id'));
    }

    // ── 2. La lista del modelo no deja ningún plan en foco ──────────────────

    /**
     * Producción (29-11): tras el turno 2 la oferta quedó atada al Valera (el plan propuesto) y, tras el horario,
     * `{plan, 8}`: el Élite, solo por ser el último de la lista. Ahora la lista queda como lo pendiente, la oferta
     * no va atada a ningún plan y el horario, que no nombra ninguno, no cambia eso.
     */
    public function test_tras_la_lista_del_modelo_ningun_plan_queda_en_foco_ni_atado_a_la_oferta(): void
    {
        $this->escenario('S1');
        $memoria = $this->conversation->fresh()->memory;
        $this->assertSame(['kind' => 'generic_offer', 'plan_id' => null], $this->oferta($memoria['last_agent_offer']), 'la oferta sigue viva, sin plan');
        $this->assertNotNull($memoria['pending_confirmation']);
        $this->assertSame(['type' => 'list', 'plan_ids' => [3, 4, 8]], $this->pendiente($memoria['pending_reference']));
        $this->assertNull(ConversationMemory::fromArray($memoria)->pendingPlanId());
        $this->assertSame([3, 4, 8], $memoria['plans_discussed']);

        $this->turno(...self::HORARIO);
        $memoria = $this->conversation->fresh()->memory;
        $this->assertSame(['type' => 'list', 'plan_ids' => [3, 4, 8]], $this->pendiente($memoria['pending_reference']), 'un turno sin plan no singulariza ninguno');
        $this->assertNull($memoria['last_agent_offer']);
        $this->assertSame('¿Le cuento más sobre cómo empezar en Iron Body?', $memoria['last_agent_question']['text']);
        $this->assertNull(ConversationMemory::fromArray($memoria)->pendingPlanId());
    }

    // ── 3. Ninguna respuesta ambigua elige, confirma ni impone un plan ──────

    /** Las tres del propietario y las seis del encargo, en cada escenario (S3c: con un compromiso previo con el Mensual). */
    public static function respuestasAmbiguas(): array
    {
        $casos = [];
        foreach (['S1', 'S2', 'S3_0', 'S3_1', 'S3_2', 'S3c'] as $escenario) {
            foreach (['Sí', 'No gracias', 'Quiero ese', 'Ese', 'Dale', 'Ok', 'Me interesa', 'Cuéntame más', '¿Y cuánto vale?'] as $respuesta) {
                $casos[$escenario.' · '.$respuesta] = [$escenario, $respuesta];
            }
        }

        return $casos;
    }

    #[DataProvider('respuestasAmbiguas')]
    public function test_una_respuesta_ambigua_tras_varios_planes_no_elige_ni_confirma_ni_impone_ningun_plan(string $escenario, string $respuesta): void
    {
        $compromisoPrevio = $this->escenario($escenario);
        [$m, $decide] = $this->decide($respuesta);
        $h = $this->hechos($decide);

        $this->assertNull($h['reference']['plan_id'], 'ningún plan referido: ni elegido, ni aceptado, ni rechazado');
        $this->assertNotSame(ReferenceResolver::CHOOSE_PLAN, $h['reference']['type']);
        $this->assertSame([null, null], [$h['policy']['required_plan_id'], $h['policy']['hard_required_plan']], 'el servidor no impone ningún plan');
        $this->assertNull($h['plan_interest']);
        if ($compromisoPrevio === null) {
            $this->assertNotSame(CustomerIntelligenceService::READY, $h['temperature']);
            $this->assertNotSame(CustomerIntelligenceService::READY_TO_BUY, $h['lifecycle']);
            $this->assertSame(['consultative', false], $h['closing'], 'ni modo cierre ni vía rápida');
        }

        // Confirmado el turno: ningún compromiso nuevo, y sigue sin haber plan en foco.
        $this->commit($m, $decide, self::PREGUNTA_SIN_PLAN, (string) $decide['decision']['intent'], null);
        $memoria = $this->conversation->fresh()->memory;
        $this->assertSame($compromisoPrevio, $memoria['commercial_commitment']['plan_id'] ?? null, 'el compromiso es el que había');
        $this->assertNull(ConversationMemory::fromArray($memoria)->pendingPlanId());
    }

    // ── 4. Tras un «Sí» ambiguo, ningún plan tiene que ir primero ───────────

    public static function borradoresTrasUnSi(): array
    {
        $borradores = [
            'presenta los tres' => 'Con gusto. Tenemos el Plan Valera, el Plan Mensual y el Élite. ¿Cuál le interesa?',
            'empieza por el Valera' => 'Con gusto. El Plan Valera es una buena opción para empezar. ¿Le cuento qué incluye?',
            'empieza por el Mensual' => 'Perfecto. El Plan Mensual es el más equilibrado. ¿Le cuento qué incluye?',
            'empieza por el Élite' => 'Con gusto. El Élite es nuestro plan más completo. ¿Le cuento qué incluye?',
        ];
        $casos = [];
        foreach (['S1', 'S2', 'S3_0', 'S3_1', 'S3_2', 'S3c'] as $escenario) {
            foreach ($borradores as $nombre => $borrador) {
                $casos[$escenario.' · '.$nombre] = [$escenario, $borrador];
            }
        }

        return $casos;
    }

    /** Con Élite (o el Valera) en foco, `ai/check` exigía empezar por él y el commit sustituía el borrador. */
    #[DataProvider('borradoresTrasUnSi')]
    public function test_tras_un_si_ambiguo_el_servidor_no_impone_ningun_plan_a_la_respuesta(string $escenario, string $borrador): void
    {
        $this->escenario($escenario);
        [$m, $decide] = $this->decide('Sí');
        $intent = (string) $decide['decision']['intent'];

        $check = $this->check($m, $decide, $borrador, $intent, null);
        $this->assertSame([true, []], [$check['pass'], array_column($check['defects'], 'code')], 'ningún plan tiene que ir primero');
        $this->assertStringNotContainsString('PRIMER PLAN', (string) ($check['notes'] ?? ''));
        $r = $this->commit($m, $decide, $borrador, $intent, null);

        $this->assertSame($borrador, $r['reply_final'], 'sale como se escribió: nada de «El que más recomendamos es Élite…»');
        $this->assertArrayNotHasKey('policy_violations', MarketingAiAction::query()->findOrFail($r['ai_action_id'])->metadata);
    }

    // ── 5. Lo que sigue igual: un plan con intención inequívoca ─────────────

    public static function planesNombrados(): array
    {
        $casos = [];
        foreach (['S1', 'S2', 'S3_1'] as $escenario) {
            $casos[$escenario.' · el mensual'] = [$escenario, 'El mensual', 4];
            $casos[$escenario.' · quiero el élite'] = [$escenario, 'Quiero el Élite', 8];
        }

        return $casos;
    }

    #[DataProvider('planesNombrados')]
    public function test_un_plan_nombrado_se_elige_por_su_nombre(string $escenario, string $respuesta, int $plan): void
    {
        $this->escenario($escenario);
        [, $decide] = $this->decide($respuesta);
        $h = $this->hechos($decide);

        $this->assertSame(['type' => ReferenceResolver::CHOOSE_PLAN, 'plan_id' => $plan, 'offer_kind' => null], $h['reference']);
        $this->assertSame([$plan, $plan], [$h['policy']['required_plan_id'], $h['policy']['hard_required_plan']]);
        $this->assertSame(CustomerIntelligenceService::READY, $h['temperature']);
    }

    /**
     * Un plan singularizado: S4, la persona pregunta por el Mensual y el agente habla solo de él; S5, el agente
     * recomienda el Mensual tras la lista; S6, tras la lista la persona nombra el Mensual (y el agente lo nombra, o no).
     */
    public static function planesSingularizados(): array
    {
        return [
            'S4 · un solo plan · «Sí»' => ['S4', 'Sí', ReferenceResolver::CHOOSE_PLAN, null],
            'S4 · un solo plan · «Quiero ese»' => ['S4', 'Quiero ese', ReferenceResolver::CHOOSE_PLAN, null],
            'S5 · recomienda y pregunta · «Sí»' => ['S5a', 'Sí', ReferenceResolver::CHOOSE_PLAN, null],
            'S5 · recomienda y ofrece · «Sí»' => ['S5b', 'Sí', ReferenceResolver::ACCEPT_OFFER, 'explain_how_to_start'],
            'S5 · recomienda · «Quiero ese»' => ['S5a', 'Quiero ese', ReferenceResolver::CHOOSE_PLAN, null],
            'S6 · lo nombra y el agente también · «Sí»' => ['S6a', 'Sí', ReferenceResolver::ACCEPT_OFFER, 'explain_how_to_start'],
            'S6 · lo nombra y el agente no · «Sí»' => ['S6b', 'Sí', ReferenceResolver::ACCEPT_OFFER, 'explain_how_to_start'],
            'S6 · lo nombra · «Quiero ese»' => ['S6a', 'Quiero ese', ReferenceResolver::CHOOSE_PLAN, null],
        ];
    }

    #[DataProvider('planesSingularizados')]
    public function test_con_un_solo_plan_en_foco_la_respuesta_lo_toma(string $escenario, string $respuesta, string $tipo, ?string $oferta): void
    {
        $this->escenario($escenario);
        [, $decide] = $this->decide($respuesta);
        $h = $this->hechos($decide);

        $this->assertSame(['type' => $tipo, 'plan_id' => 4, 'offer_kind' => $oferta], $h['reference'], 'el Mensual, el único en foco');
        $this->assertSame([4, 4], [$h['policy']['required_plan_id'], $h['policy']['hard_required_plan']]);
    }

    /** Rechazar un plan por su nombre no lo singulariza: tras «No me interesa el Élite», un «sí» no lo toma. */
    public function test_rechazar_un_plan_por_su_nombre_no_lo_deja_en_foco(): void
    {
        $this->escenario('S1');
        [$m, $decide] = $this->decide('No me interesa el Élite');
        $this->assertSame(['type' => ReferenceResolver::DECLINE_OFFER, 'plan_id' => 8], array_intersect_key($this->hechos($decide)['reference'], array_flip(['type', 'plan_id'])));
        $this->commit($m, $decide, self::OFERTA_SIN_PLAN, (string) $decide['decision']['intent'], null);
        $this->siguienteMinuto();

        [, $decide] = $this->decide('Sí');
        $h = $this->hechos($decide);
        $this->assertNull($h['reference']['plan_id'], 'ni el Élite rechazado ni otro');
        $this->assertSame([null, null], [$h['policy']['required_plan_id'], $h['policy']['hard_required_plan']]);
    }

    // ── 6. Prosa: un texto del modelo que nombra varios planes ───────────────

    private const DIFERENCIA = '¿Qué diferencia hay entre el Plan Mensual y el Élite?';

    private const DOS_PLANES_ELIGE = 'El Plan Mensual y el Élite incluyen acceso total al gimnasio. ¿Cuál prefiere?';

    private const DOS_PLANES_OFRECE = 'El Plan Mensual y el Élite incluyen acceso total al gimnasio. ¿Le gustaría inscribirse?';

    private const DOS_PLANES_Y_PREGUNTA_POR_UNO = 'El Plan Mensual y el Élite incluyen acceso total al gimnasio. ¿Le gustaría inscribirse en el Plan Mensual?';

    /**
     * (a) dos planes y una pregunta de elección, sin oferta; (b) dos planes y una oferta; (b') dos planes y una oferta que
     * nombra uno: con varios planes en juego, la pregunta final tampoco lo fija (B-1, cierre de raíz).
     */
    public static function prosaConVariosPlanes(): array
    {
        return [
            "(b') la pregunta nombra el Mensual · «Sí»" => [self::DOS_PLANES_Y_PREGUNTA_POR_UNO, 'Sí', ReferenceResolver::ACCEPT_OFFER, 'generic_offer'],
            '(a) elige · «Sí»' => [self::DOS_PLANES_ELIGE, 'Sí', ReferenceResolver::AFFIRMATION_WITHOUT_OFFER, null],
            '(a) elige · «Quiero ese»' => [self::DOS_PLANES_ELIGE, 'Quiero ese', ReferenceResolver::NONE, null],
            '(a) elige · «Ese»' => [self::DOS_PLANES_ELIGE, 'Ese', ReferenceResolver::AFFIRMATION_WITHOUT_OFFER, null],
            '(b) ofrece · «Sí»' => [self::DOS_PLANES_OFRECE, 'Sí', ReferenceResolver::ACCEPT_OFFER, 'generic_offer'],
            '(b) ofrece · «No gracias»' => [self::DOS_PLANES_OFRECE, 'No gracias', ReferenceResolver::DECLINE_OFFER, 'generic_offer'],
        ];
    }

    /**
     * Una respuesta normal del modelo que nombra el Mensual y el Élite. El modelo propone el Mensual (como propuso el
     * Valera con la lista de PT-17): ese plan del diario no singulariza nada, el texto habla de dos.
     */
    #[DataProvider('prosaConVariosPlanes')]
    public function test_un_texto_que_nombra_varios_planes_no_deja_ninguno_en_foco(string $borrador, string $respuesta, string $tipo, ?string $oferta): void
    {
        $this->turno(...self::SALUDO);
        $this->turno(self::DIFERENCIA, $borrador, null, 4);
        $this->assertSame($borrador, $this->ultimoSaliente(), 'el texto sale como se escribió');
        $memoria = $this->conversation->fresh()->memory;
        $this->assertSame(['type' => 'list', 'plan_ids' => [4, 8]], $this->pendiente($memoria['pending_reference']));

        [$m, $decide] = $this->decide($respuesta);
        $h = $this->hechos($decide);
        $this->assertSame(['type' => $tipo, 'plan_id' => null, 'offer_kind' => $oferta], $h['reference'], 'ni elegido, ni aceptado, ni rechazado con plan');
        $this->assertSame([null, null], [$h['policy']['required_plan_id'], $h['policy']['hard_required_plan']]);
        $this->assertNull($h['plan_interest']);
        $this->assertNotSame(CustomerIntelligenceService::READY, $h['temperature']);
        $this->assertSame(['consultative', false], $h['closing']);

        $this->commit($m, $decide, self::PREGUNTA_SIN_PLAN, (string) $decide['decision']['intent'], null);
        $memoria = $this->conversation->fresh()->memory;
        $this->assertNull($memoria['commercial_commitment'], 'sin compromiso');
        $this->assertNull(ConversationMemory::fromArray($memoria)->pendingPlanId());
    }

    /**
     * Los dos escritores (el recibo diferido, con Meta, y el síncrono) dejan la misma marca tras un texto que nombra dos
     * planes sin afirmar nada de ellos. En el diario, el Élite va en una fila solo por su nombre: sin texto de precio
     * ni beneficio, no entrega ninguno de los dos.
     */
    public static function escritores(): array
    {
        return ['diferido (recibo)' => [true], 'síncrono' => [false]];
    }

    #[DataProvider('escritores')]
    public function test_los_dos_escritores_dejan_la_misma_marca_tras_un_texto_que_nombra_varios_planes(bool $meta): void
    {
        config(['meta.enabled' => $meta]);
        $this->turno(...self::SALUDO);
        $this->turno(self::DIFERENCIA, 'Tenemos el Plan Mensual y el Élite. ¿Le gustaría inscribirse?', null, 4);
        $this->assertSame('Tenemos el Plan Mensual y el Élite. ¿Le gustaría inscribirse?', $this->ultimoSaliente());

        $memoria = $this->conversation->fresh()->memory;
        $this->assertSame(['type' => 'list', 'plan_ids' => [4, 8]], $this->pendiente($memoria['pending_reference']));
        $this->assertSame(['kind' => 'generic_offer', 'plan_id' => null], $this->oferta($memoria['last_agent_offer']));
        $this->assertSame([], array_column((array) $memoria['prices_delivered'], 'plan_id'), 'nombrar un plan no entrega su precio');
        $this->assertSame([], (array) $memoria['benefits_delivered'], 'ni un beneficio');
        $this->assertCount($meta ? 2 : 0, $this->enviados());
        if ($meta) {
            $accion = MarketingAiAction::query()->latest('id')->firstOrFail();
            $filas = array_column($accion->metadata['commercial_delivery_context']['plans'], null, 'id');
            $this->assertSame([4, 8], array_keys($filas));
            $this->assertSame([], $filas[8]['benefits']);
            $this->assertArrayNotHasKey('listed_as', $filas[8]);
            $this->assertSame([], $accion->metadata['commercial_delivery_receipt']['price_plan_ids']);
        }
    }

    /**
     * Lo que sigue igual: (c) el texto nombra dos y recomienda uno, el del modelo; (d) el texto habla de un solo plan.
     * (b'), la pregunta final que nombra uno de los dos, ya no: va en {@see self::prosaConVariosPlanes()}.
     */
    public static function prosaQueSingulariza(): array
    {
        return [
            '(c) nombra dos y recomienda el Mensual' => ['¿Cuál me recomienda? Busco clases grupales.', 'Le recomiendo el Plan Mensual, que incluye clases grupales. El Élite incluye acceso total al gimnasio. ¿Quiere inscribirse?',
                ReferenceResolver::CHOOSE_PLAN, null, true],
            '(d) habla solo del Mensual' => ['¿Qué incluye el Plan Mensual?', 'El Plan Mensual incluye acceso total al gimnasio. ¿Quiere inscribirse?',
                ReferenceResolver::CHOOSE_PLAN, null, false],
        ];
    }

    #[DataProvider('prosaQueSingulariza')]
    public function test_un_texto_que_singulariza_un_plan_lo_deja_en_foco(string $entra, string $borrador, string $tipo, ?string $oferta, bool $clases): void
    {
        if ($clases) {
            // Solo el Mensual incluye clases grupales: la necesidad expresada justifica recomendarlo.
            Plan::query()->findOrFail(4)->forceFill(['benefits' => json_encode(['Acceso total al gimnasio', 'Clases grupales']), 'features' => ['classes' => true]])->save();
        }
        $this->turno(...self::SALUDO);
        $this->turno($entra, $borrador, null, 4);
        $this->assertSame($borrador, $this->ultimoSaliente(), 'el texto sale como se escribió');
        $this->assertNotSame('list', $this->conversation->fresh()->memory['pending_reference']['type'] ?? null);

        [, $decide] = $this->decide('Sí');
        $h = $this->hechos($decide);
        $this->assertSame(['type' => $tipo, 'plan_id' => 4, 'offer_kind' => $oferta], $h['reference'], 'el Mensual, por la pregunta, la recomendación o por ser el único');
        $this->assertSame([4, 4], [$h['policy']['required_plan_id'], $h['policy']['hard_required_plan']]);
    }

    /**
     * (e) Un borrador que nombra un plan solo de pasada, o ninguno, no cambia lo que ya pasaba: tras hablar del
     * Mensual (S4), el horario con «existe el Plan Semana» o sin plan deja el Mensual en foco, y el Plan Semana no
     * pasa a ser un plan tratado. La marca no la pone un texto que no nombra varios planes.
     */
    public static function dePasadaONinguno(): array
    {
        return [
            'nombra el Plan Semana de pasada' => ['Le informo que el horario de atención entre semana es de lunes a viernes de 5:00 a. m. a 10:00 p. m. Si solo quiere probar, existe el Plan Semana. ¿Le cuento más sobre cómo empezar en Iron Body?'],
            'no nombra ningún plan' => [self::HORARIO[1]],
        ];
    }

    #[DataProvider('dePasadaONinguno')]
    public function test_un_plan_nombrado_de_pasada_o_ninguno_no_cambia_el_foco(string $borrador): void
    {
        $this->escenario('S4');
        $this->turno(self::HORARIO[0], $borrador, self::HORARIO[2]);
        $this->assertSame($borrador, $this->ultimoSaliente(), 'el texto sale como se escribió');
        $memoria = $this->conversation->fresh()->memory;
        $this->assertSame(['type' => 'plan', 'plan_id' => 4], $this->pendiente($memoria['pending_reference']), 'sin marca: el Mensual sigue en foco');
        $this->assertSame([4], $memoria['plans_discussed'], 'el Plan Semana de pasada no es un plan tratado');

        [, $decide] = $this->decide('Sí');
        $this->assertSame(['type' => ReferenceResolver::CHOOSE_PLAN, 'plan_id' => 4, 'offer_kind' => null], $this->hechos($decide)['reference'], 'como antes');
    }

    // ── 7. R-1 y R-2: el nombre corto y el plan del modelo que el texto no nombra ─

    private const CORTO_DIFERENCIA = '¿Qué diferencia hay entre el Mensual y el Élite?';

    private const CORTO_ELIGE = 'El Mensual y el Élite incluyen acceso total al gimnasio. ¿Cuál prefiere?';

    private const CORTO_OFRECE = 'El Mensual y el Élite incluyen acceso total al gimnasio. ¿Le gustaría inscribirse?';

    private const ESCRITORES = ['diferido (recibo)' => true, 'síncrono' => false];

    /**
     * K6, K7, K14 y K16 (R-1) y K10 (R-2) de la revisión final 3, en los dos escritores; y Pq, la prosa corta con una
     * pregunta que nombra el Plan Mensual: con varios planes en juego, la pregunta final no lo fija (B-1, cierre de raíz).
     */
    public static function prosaCortaOPlanSinNombrar(): array
    {
        $casos = [];
        foreach (self::ESCRITORES as $escritor => $meta) {
            foreach (['K6', 'K7', 'K14', 'K16', 'K10', 'Pq'] as $escenario) {
                foreach (['Sí', 'No gracias', 'Quiero ese', 'Ese', 'Dale', 'Ok', 'Me interesa'] as $respuesta) {
                    $casos[$escritor.' · '.$escenario.' · '.$respuesta] = [$meta, $escenario, $respuesta];
                }
            }
        }

        return $casos;
    }

    /**
     * R-1: «El Mensual y el Élite…» nombra dos planes aunque el Mensual vaya con su nombre corto. La memoria solo contaba
     * el Élite: lo dejaba en foco y «Sí», «Dale», «Ok» o «Me interesa» lo elegían con compromiso y modo cierre («Quiero
     * ese», el Mensual o el Élite). R-2 (K10): tras la lista, el horario con el Élite propuesto y sin nombrarlo terminaba
     * la lista en el escritor síncrono y dejaba el Élite en foco; el recibo ya descartaba ese plan.
     */
    #[DataProvider('prosaCortaOPlanSinNombrar')]
    public function test_r1_r2_una_respuesta_ambigua_no_elige_ni_confirma_ni_impone_ningun_plan(bool $meta, string $escenario, string $respuesta): void
    {
        config(['meta.enabled' => $meta]);
        $lista = $this->escenarioR1R2($escenario);
        $marca = $this->pendiente($this->conversation->fresh()->memory['pending_reference']);

        [$m, $decide] = $this->decide($respuesta);
        $h = $this->hechos($decide);
        $this->assertNull($h['reference']['plan_id'], 'ningún plan referido: ni elegido, ni aceptado, ni rechazado');
        $this->assertNotSame(ReferenceResolver::CHOOSE_PLAN, $h['reference']['type']);
        $this->assertSame([null, null], [$h['policy']['required_plan_id'], $h['policy']['hard_required_plan']], 'el servidor no impone ningún plan');
        $this->assertNull($h['plan_interest']);
        $this->assertNotSame(CustomerIntelligenceService::READY, $h['temperature']);
        $this->assertNotSame(CustomerIntelligenceService::READY_TO_BUY, $h['lifecycle']);
        $this->assertSame(['consultative', false], $h['closing'], 'ni modo cierre ni vía rápida');

        $this->commit($m, $decide, self::PREGUNTA_SIN_PLAN, (string) $decide['decision']['intent'], null);
        $memoria = $this->conversation->fresh()->memory;
        $this->assertNull($memoria['commercial_commitment'], 'sin compromiso');
        $this->assertSame([], (array) ($memoria['plans_rejected'] ?? []), 'ningún plan rechazado');
        $this->assertNull(ConversationMemory::fromArray($memoria)->pendingPlanId());
        $this->assertSame(['type' => 'list', 'plan_ids' => $lista], $marca, 'el texto dejó la marca de varios planes');
    }

    /** Lo inequívoco, en los dos escritores: la persona nombra el plan; el agente habla de uno, lo recomienda (el del modelo), ofrece sobre él tras la lista (el del modelo) o da su precio. */
    public static function inequivocosConR1R2(): array
    {
        $casos = [];
        foreach (self::ESCRITORES as $escritor => $meta) {
            $casos[$escritor.' · la persona nombra el Mensual tras la prosa corta'] = [$meta, 'K6', 'Quiero el Plan Mensual', ReferenceResolver::CHOOSE_PLAN, 4, null];
            $casos[$escritor.' · la persona nombra el Élite tras la lista y la prosa corta'] = [$meta, 'K14', 'El Élite', ReferenceResolver::CHOOSE_PLAN, 8, null];
            $casos[$escritor.' · un solo plan, con el nombre corto'] = [$meta, 'U1', 'Sí', ReferenceResolver::CHOOSE_PLAN, 4, null];
            $casos[$escritor.' · recomienda el Mensual tras la lista'] = [$meta, 'S5a', 'Sí', ReferenceResolver::CHOOSE_PLAN, 4, null];
            $casos[$escritor.' · ofrece sobre el Plan Mensual tras la lista'] = [$meta, 'K13', 'Sí', ReferenceResolver::ACCEPT_OFFER, 4, 'generic_offer'];
            $casos[$escritor.' · tras la lista, el Mensual con su propio precio'] = [$meta, 'R2', 'Sí', ReferenceResolver::ACCEPT_OFFER, 4, 'generic_offer'];
        }

        return $casos;
    }

    #[DataProvider('inequivocosConR1R2')]
    public function test_r1_r2_un_plan_con_intencion_inequivoca_queda_en_foco(bool $meta, string $escenario, string $respuesta, string $tipo, int $plan, ?string $oferta): void
    {
        config(['meta.enabled' => $meta]);
        $this->escenarioR1R2($escenario);
        [, $decide] = $this->decide($respuesta);
        $h = $this->hechos($decide);

        $this->assertSame(['type' => $tipo, 'plan_id' => $plan, 'offer_kind' => $oferta], $h['reference']);
        $this->assertSame([$plan, $plan], [$h['policy']['required_plan_id'], $h['policy']['hard_required_plan']]);
    }

    /**
     * B-U1 (revisión única final, 01-12-2026): tras señalar un plan, la oferta del agente sobre OTRO plan mueve el foco a
     * ese otro plan, como en producción (`aac0871a`). `agentAsked()` solo movía el foco con una lista en pie: tras «¿Y el
     * mensual qué incluye?» (o «Me interesa el Plan Mensual») y «¿Y el élite?», con el Élite ofrecido, «Quiero ese»,
     * «Cuéntame más», «¿Y cuánto vale?», «¿Cómo me inscribo?» o «Mándamelo» iban al Mensual. Z1: tras la lista del modelo;
     * Z2: tras la lista fija; Z3: tras la lista fija y la elección de la persona. Los 27 casos de la revisión, en los dos
     * escritores; el valor esperado es el de producción, medido por la revisión (`revision/unica/salidas/esp-A-*.txt`).
     */
    public static function focoTrasLaOfertaDeOtroPlan(): array
    {
        $esperado = ['Quiero ese' => ReferenceResolver::CHOOSE_PLAN, 'Ese' => ReferenceResolver::CHOOSE_PLAN, 'Sí, ese' => ReferenceResolver::CHOOSE_PLAN,
            'Eso' => ReferenceResolver::CHOOSE_PLAN, 'El mismo' => ReferenceResolver::CHOOSE_PLAN, 'Cuéntame más' => ReferenceResolver::MORE_INFO,
            '¿Y cuánto vale?' => ReferenceResolver::PRICE_OF_PENDING, '¿Cómo me inscribo?' => ReferenceResolver::HOW_TO_START, 'Mándamelo' => ReferenceResolver::SEND_IT];
        $casos = [];
        foreach (self::ESCRITORES as $escritor => $meta) {
            foreach (['Z1', 'Z2', 'Z3'] as $escenario) {
                foreach ($esperado as $respuesta => $tipo) {
                    $casos[$escritor.' · '.$escenario.' · '.$respuesta] = [$meta, $escenario, $respuesta, $tipo];
                }
            }
        }

        return $casos;
    }

    #[DataProvider('focoTrasLaOfertaDeOtroPlan')]
    public function test_b_u1_la_oferta_de_otro_plan_mueve_el_foco_a_ese_plan(bool $meta, string $escenario, string $respuesta, string $tipo): void
    {
        config(['meta.enabled' => $meta]);
        $lista = [...self::PANORAMA, self::PLAN_DEL_TURNO_2];
        $senala = $escenario === 'Z3'
            ? ['Me interesa el Plan Mensual', 'Perfecto, el Plan Mensual es una gran elección. ¿Qué más le gustaría saber?', null, 4]
            : ['¿Y el mensual qué incluye?', 'El Plan Mensual incluye acceso total al gimnasio. ¿Le gustaría saber algo más?', null, 4];
        $this->turno(...self::SALUDO);
        $this->turno(...($escenario === 'Z1' ? $lista : [...$lista, ['reason' => 'validation_error', 'attempt' => 1]]));
        $this->turno(...$senala);
        $this->turno('¿Y el élite?', 'El Élite incluye acceso total al gimnasio y beneficios adicionales. ¿Le gustaría inscribirse?');

        [, $decide] = $this->decide($respuesta);
        $h = $this->hechos($decide);
        $this->assertSame(['type' => $tipo, 'plan_id' => 8], array_intersect_key($h['reference'], array_flip(['type', 'plan_id'])), 'el plan que el agente acaba de ofrecer, como en producción');
        $this->assertSame([8, 8], [$h['policy']['required_plan_id'], $h['policy']['hard_required_plan']], 'el servidor impone el plan ofrecido, como en producción');
    }

    /**
     * La pregunta final solo singulariza por el nombre que la memoria da por tratado: «¿Día y hora…?» y «¿Semana
     * completa…?» abren con una palabra del calendario en mayúscula, que el detector de la política lee como el PLAN
     * DÍA o el Plan Semana. Contada entre los nombrados no elige nada; en la pregunta lo habría elegido.
     */
    public static function preguntasQueAbrenConElCalendario(): array
    {
        $casos = [];
        foreach (self::ESCRITORES as $escritor => $meta) {
            $casos[$escritor.' · ¿Día y hora…?'] = [$meta, 'Con gusto. ¿Día y hora en que le gustaría visitarnos?'];
            $casos[$escritor.' · ¿Semana completa…?'] = [$meta, 'Con gusto. ¿Semana completa o solo fines de semana?'];
        }

        return $casos;
    }

    #[DataProvider('preguntasQueAbrenConElCalendario')]
    public function test_r1_una_pregunta_que_abre_con_una_palabra_del_calendario_no_singulariza_ningun_plan(bool $meta, string $borrador): void
    {
        config(['meta.enabled' => $meta]);
        $this->escenario('S1');
        $this->turno('Ok', $borrador);
        $this->assertSame($borrador, $this->ultimoSaliente(), 'el texto sale como se escribió');
        $this->assertSame(['type' => 'list', 'plan_ids' => [3, 4, 8]], $this->pendiente($this->conversation->fresh()->memory['pending_reference']));

        [, $decide] = $this->decide('Sí');
        $h = $this->hechos($decide);
        $this->assertNull($h['reference']['plan_id']);
        $this->assertSame([null, null], [$h['policy']['required_plan_id'], $h['policy']['hard_required_plan']]);
    }

    /**
     * R-2, la prueba del precio: con la lista en pie, el plan del turno solo la termina si el texto lleva SU precio, en
     * la forma con que lo prueba el recibo («$80.000 COP»). Otra cifra no basta. Por la clase real de la memoria, sin el
     * commit: sus guardas quitan las cifras que escribe el modelo, y por HTTP solo llega el precio del propio plan (que
     * fija `test_r1_r2_un_plan_con_intencion_inequivoca_queda_en_foco`, caso R2).
     */
    public static function cifrasTrasLaLista(): array
    {
        return [
            'su propio precio' => ['Cuesta $80.000 COP al mes. ¿Le gustaría inscribirse?', 4],
            'la inscripción' => ['La inscripción cuesta $20.000 COP. ¿Le gustaría inscribirse?', null],
            'el precio de otro plan' => ['Cuesta $180.000 COP al mes. ¿Le gustaría inscribirse?', null],
            'una cifra que no es un precio' => ['Le recomendamos caminar 10.000 pasos al día. ¿Le gustaría inscribirse?', null],
        ];
    }

    #[DataProvider('cifrasTrasLaLista')]
    public function test_r2_tras_la_lista_solo_el_precio_del_propio_plan_lo_singulariza(string $texto, ?int $foco): void
    {
        $this->escenario('S1');
        $entrada = MarketingMessage::create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'sender_type' => 'lead',
            'body' => '¿Y cuánto cuesta al mes?', 'meta_message_id' => 'wamid.CONTINUIDAD.IN.R2', 'status' => 'received']);
        $resolucion = ['type' => ReferenceResolver::PRICE_OF_PENDING, 'plan_id' => null, 'offer_kind' => null, 'evidence' => 'cuanto cuesta', 'unresolved_question' => null];

        $memoria = app(ConversationMemoryService::class)->recordSentTurn($this->conversation->fresh(), $entrada, $texto,
            Plan::query()->findOrFail(4), SalesIntents::PRICING_QUESTION, $resolucion, null, false, 'profesional');

        $this->assertSame($foco, $memoria->pendingPlanId());
        $this->assertSame(['kind' => 'generic_offer', 'plan_id' => $foco], $this->oferta($memoria->get('last_agent_offer')));
        $this->assertSame($foco === null ? 'list' : 'offer', $memoria->get('pending_reference')['type']);
    }

    // ── 8. B-1: propiedades e invariantes sobre mallas generadas ─────────────

    /**
     * Cómo puede escribir el modelo cada plan del catálogo y qué detector lo ve: «ambos», «politica» (solo
     * {@see CommercialTurnPolicy::plansNamedIn()}, que lee el nombre corto con mayúscula), «estricto» (solo
     * {@see ConversationMemoryService::plansNamedIn()}) o «ninguno», las de P2. Lo comprueban los dos detectores reales en
     * {@see self::test_b1_cada_forma_la_ve_el_detector_que_dice()}, y cada caso de la malla, antes de evaluarlo.
     */
    private const FORMAS = [
        25 => ['el Plan Día' => 'ambos', 'el Día' => 'politica', 'el día' => 'ninguno'],
        2 => ['el Plan Semana' => 'ambos', 'el Semana' => 'politica', 'el semana' => 'ninguno'],
        3 => ['el Plan Valera' => 'ambos', 'el Valera' => 'ambos', 'la opción valera' => 'estricto'],
        4 => ['el Plan Mensual' => 'ambos', 'el Mensual' => 'politica', 'el mensual' => 'ninguno'],
        5 => ['el Trimestre' => 'ambos', 'el Plan Trimestre' => 'ambos'],
        8 => ['el Élite' => 'ambos', 'el Plan Élite' => 'ambos'],
        14 => ['la PROMO X4' => 'ambos', 'la Promo X4' => 'ambos', 'la promo' => 'ninguno'],
    ];

    /**
     * Textos del agente que nombran varios planes ({X}, {Y}, {Z}). En «la pregunta nombra uno…», la pregunta final nombra X
     * en {W}, una forma que ve UN solo detector. Las de «¿Le cuento más…?», «conocer» y «¿Le comparo…?» son preguntas que no
     * son de elección y nombran dos planes: coordinados con «y» (ofrezcan o no) o comparados con «con».
     */
    private const PLANTILLAS = [
        'afirma y pregunta «¿Prefiere…?»' => 'Puede elegir entre {X} y {Y}. ¿Prefiere {X} o {Y}?',
        'afirma y pregunta «¿Cuál le interesa más…?»' => 'Tenemos {X} y {Y}. ¿Cuál le interesa más, {X} o {Y}?',
        'solo la pregunta' => '¿Prefiere {X} o {Y}?',
        'afirma y ofrece' => 'Contamos con {X} y {Y}. ¿Le gustaría inscribirse?',
        'tres planes' => 'Tenemos {X}, {Y} y {Z}. ¿Prefiere {X}, {Y} o {Z}?',
        'la pregunta nombra uno con un solo detector' => 'Tenemos {X} y {Y}. ¿Le gustaría inscribirse en {W}?',
        'afirma y pregunta «¿Le cuento más…?» por los dos' => 'Tenemos {X} y {Y}. ¿Le cuento más sobre {X} y {Y}?',
        'solo «¿Le cuento más…?» por los dos' => '¿Le cuento más sobre {X} y {Y}?',
        'afirma y ofrece conocer los dos' => 'Tenemos {X} y {Y}. ¿Le gustaría conocer {X} y {Y}?',
        'afirma y pregunta «¿Le comparo…?»' => 'Tenemos {X} y {Y}. ¿Le comparo {X} con {Y}?',
        'solo «¿Le comparo…?»' => '¿Le comparo {X} con {Y}?',
        'afirma y ofrece comparar' => 'Tenemos {X} y {Y}. ¿Le gustaría comparar {X} con {Y}?',
        'tres planes y ofrece conocer dos' => 'Tenemos {X}, {Y} y {Z}. ¿Le gustaría conocer {Y} y {Z}?',
        'tres planes y ofrece comparar dos' => 'Tenemos {X}, {Y} y {Z}. ¿Le gustaría comparar {Y} con {Z}?',
        'tres planes y elige entre dos' => 'Tenemos {X}, {Y} y {Z}. ¿Prefiere {Y} o {Z}?',
    ];

    /** Tras una lista, preguntas que nombran un solo plan ({P}), sean oferta o no: con la lista en pie, ninguna la termina. */
    private const PREGUNTAS_DE_UN_PLAN = ['¿Le cuento más sobre {P}?', '¿Qué le parece {P}?', '¿Le gustaría inscribirse en {P}?', 'Le recomiendo {P}. ¿Le gustaría inscribirse?'];

    /** Tras una lista, el plan del modelo ({X}, visible) en una pregunta de elección o de coordinación con un plan ciego ({Z}). */
    private const PREGUNTAS_CON_UNA_CIEGA = ['¿Prefiere {X} o {Z}?', '¿Le gustaría conocer {X} y {Z}?'];

    /** Textos que singularizan UN plan ({P}, en una forma que ven los dos detectores; {Q}, otro plan) y el plan del modelo que los acompaña. */
    private const PLANTILLAS_INEQUIVOCAS = [
        'un solo plan, en el texto y en su pregunta' => ['{P} incluye acceso total al gimnasio. ¿Le gustaría inscribirse en {P}?', 'P'],
        'una oferta sobre un plan' => ['¿Le gustaría inscribirse en {P}?', 'P'],
    ];

    /** Dos planes y una pregunta final que ofrece uno, sin plan del modelo: lo que P3 daba por inequívoco antes del cierre de raíz. */
    private const DOS_PLANES_Y_UNA_OFERTA = 'Tenemos {P} y {Q}. ¿Le gustaría inscribirse en {P}?';

    /**
     * Las familias de P1 con un plan del modelo fijo: «le recomiendo X» sin plan del modelo, y el plan del modelo recomendado
     * con una pregunta de elección o de coordinación. En ninguna puede quedar plan.
     */
    private const PLANTILLAS_CON_RECOMENDACION = [
        'recomienda X sin plan del modelo' => ['Tenemos {X} y {Y}. Le recomiendo {X}. ¿Le gustaría inscribirse?', null],
        'recomienda X y pregunta «¿Prefiere X o Y?»' => ['Le recomiendo {X}. ¿Prefiere {X} o {Y}?', 'X'],
        'recomienda X y ofrece conocer X e Y' => ['Le recomiendo {X}. ¿Le gustaría conocer {X} y {Y}?', 'X'],
    ];

    /**
     * Los textos de la revisión definitiva (D7–D10, D16–D21), literales, con los planes que ven los detectores, el
     * contexto en que los midió el revisor y el plan del modelo (en D20, el Mensual). Van en todas las filas de P1 y,
     * en su contexto, por HTTP.
     */
    private const NUCLEO_P1 = [
        ['Para un mes tenemos el Mensual y el Élite, los dos con acceso total al gimnasio. ¿Cuál se ajusta mejor a lo que busca?', [4, 8], 'sin lista', null],
        ['El Mensual y el Élite tienen acceso total al gimnasio; el Élite suma beneficios adicionales. ¿Le gustaría inscribirse?', [4, 8], 'tras la lista del modelo', null],
        ['Para un mes puede elegir entre el Mensual y el Élite. ¿Prefiere el Mensual o el Élite?', [4, 8], 'sin lista', null],
        ['Para un mes le sirven el Mensual o el Élite. ¿Prefiere el Mensual o el Élite?', [4, 8], 'tras la lista del modelo', null],
        ['Para un mes tenemos el Plan Mensual y el Élite. ¿Prefiere el Plan Mensual o el Élite?', [4, 8], 'sin lista', null],
        ['Tenemos el Trimestre y el Élite. ¿Prefiere el Trimestre o el Élite?', [5, 8], 'sin lista', null],
        ['Los dos planes de un mes con acceso total son el Mensual y el Élite. ¿Le interesa más el Mensual o el Élite?', [4, 8], 'sin lista', null],
        ['Para un mes le sirven el Mensual o el Élite. ¿Cuál prefiere, el Mensual o el Élite?', [4, 8], 'tras la lista fija', null],
        ['Para un mes puede elegir entre el Élite y el Mensual. ¿Prefiere el Élite o el Mensual?', [4, 8], 'sin lista', 4],
        ['Tenemos el Plan Semana y el Valera. ¿Prefiere el Semana o el Valera?', [2, 3], 'sin lista', null],
    ];

    /**
     * La esquina de P2: la pregunta final nombra un plan que no ve ningún detector y otro que ven los dos. Una pregunta de
     * elección; una que no es oferta, tras la lista fija (el residuo de b1); y una oferta que coordina dos de tres planes.
     */
    private const NUCLEO_P2 = [
        ['Para un mes le sirven el mensual o el Élite. ¿Prefiere el mensual o el Élite?', [8]],
        ['Tenemos la promo y el Élite. ¿Prefiere la promo o el Élite?', [8]],
        ['Tenemos el Plan Día y el mensual. ¿Le cuento más sobre el Plan Día y el mensual?', [25]],
        ['Tenemos el Plan Día, el Plan Mensual y la promo. ¿Le gustaría conocer el Plan Mensual y la promo?', [4, 25]],
        ['Tenemos el Plan Día, el Plan Mensual y la promo. ¿Le gustaría comparar el Plan Mensual con la promo?', [4, 25]],
    ];

    /** Las doce respuestas ambiguas de la revisión definitiva y del encargo. */
    private const RESPUESTAS_AMBIGUAS = ['Sí', 'No gracias', 'Quiero ese', 'Ese', 'Dale', 'Ok', 'Me interesa', 'Cuéntame más', '¿Y cuánto vale?', 'Listo', 'Sí, ese', 'Me quedo con ese'];

    /** Las que aceptan o eligen lo que está en foco: con UN plan singularizado, lo toman. */
    private const RESPUESTAS_QUE_ACEPTAN = ['Sí', 'Quiero ese', 'Ese', 'Dale', 'Ok', 'Me interesa', 'Sí, ese'];

    /** La persona nombra el plan: se elige ese, venga de donde venga. */
    private const RESPUESTAS_QUE_NOMBRAN = ['Quiero el Plan Mensual' => 4, 'El Élite' => 8, 'Me interesa el Plan Valera' => 3, 'Quiero el Trimestre' => 5,
        'Quiero la PROMO X4' => 14, 'Quiero el Plan Semana' => 2, 'Quiero el Plan Día' => 25];

    /** Las plantillas de dos planes que recorre la malla. */
    private const PLANTILLAS_DE_DOS = ['afirma y pregunta «¿Prefiere…?»', 'afirma y pregunta «¿Cuál le interesa más…?»', 'solo la pregunta', 'afirma y ofrece',
        'afirma y pregunta «¿Le cuento más…?» por los dos', 'solo «¿Le cuento más…?» por los dos', 'afirma y ofrece conocer los dos',
        'afirma y pregunta «¿Le comparo…?»', 'solo «¿Le comparo…?»', 'afirma y ofrece comparar'];

    /** Las plantillas de tres planes cuya pregunta final nombra dos: X e Y en forma que ven los dos detectores, Z en forma ciega. */
    private const PLANTILLAS_DE_TRES_CON_UNA_CIEGA = ['tres planes y ofrece conocer dos', 'tres planes y ofrece comparar dos', 'tres planes y elige entre dos'];

    private const CONTEXTOS_B1 = ['sin lista', 'tras la lista del modelo', 'tras la lista fija'];

    /** La semilla del barajado de las mallas. Fija: cada ejecución evalúa exactamente los mismos casos. */
    private const SEMILLA_B1 = 20261130;

    /** El mensaje de la persona al que contesta el turno del agente de la malla. */
    private const PREGUNTA_B1 = 'Busco algo para un mes';

    public function test_b1_cada_forma_la_ve_el_detector_que_dice(): void
    {
        $catalogo = app(MarketingKnowledgeBaseService::class)->activePlans();
        foreach (self::FORMAS as $id => $formas) {
            foreach ($formas as $forma => $quien) {
                $texto = 'Tenemos '.$forma.'. ¿Le gustaría inscribirse?';
                $vista = [in_array($id, app(ConversationMemoryService::class)->plansNamedIn($texto, $catalogo), true),
                    in_array($id, CommercialTurnPolicy::plansNamedIn($texto, $catalogo), true)];
                $this->assertSame(['ambos' => [true, true], 'politica' => [false, true], 'estricto' => [true, false], 'ninguno' => [false, false]][$quien], $vista, "«{$forma}»");
                $this->assertSame($vista === [false, false] ? [] : [$id], app(ConversationMemoryService::class)->plansNamedForFocus($texto, $catalogo), "solo ese plan en «{$texto}»");
            }
        }
    }

    /** Los dos escritores en los tres contextos; el número de fila reparte la malla de P1 y de P3. */
    public static function filasB1(): array
    {
        $filas = [];
        foreach (self::ESCRITORES as $escritor => $meta) {
            foreach (self::CONTEXTOS_B1 as $contexto) {
                $filas[$escritor.' · '.$contexto] = [$meta, $contexto, count($filas)];
            }
        }

        return $filas;
    }

    /**
     * P1, LA DEL PROPIETARIO, a nivel de función: tras un texto del agente que nombra DOS O MÁS planes, cada uno en una
     * forma que ve al menos un detector —o dos, con una pregunta final que nombra uno en una forma que ve UN solo
     * detector—, o, tras una lista, tras una pregunta (oferta o no) que nombra un solo plan, ninguna de las doce
     * respuestas ambiguas elige, confirma ni impone un plan. La memoria que deja el turno
     * no tiene plan en foco, ni oferta atada a uno, ni compromiso; y `decide` no da plan referido, ni `choose_plan`, ni
     * plan obligatorio (`required_plan_id`, `hard_required_plan`). Los dos escritores, los tres contextos y el plan del
     * modelo: ninguno, el primero o el segundo nombrados.
     */
    #[DataProvider('filasB1')]
    public function test_b1_p1_varios_planes_y_una_respuesta_ambigua_no_fijan_ningun_plan(bool $meta, string $contexto, int $fila): void
    {
        config(['meta.enabled' => $meta]);
        [$evaluados, $contraejemplos] = $this->sinPlanANivelDeFuncion($meta, $contexto, self::casosP1($fila));

        $this->assertGreaterThan(2000, $evaluados, 'la malla no se queda corta');
        $this->assertSame(0, count($contraejemplos), count($contraejemplos)." contraejemplos de P1 en {$evaluados} casos:\n".implode("\n", array_slice($contraejemplos, 0, 30)));
    }

    /** Donde producción no fija ningún plan con los textos de la malla: el recibo diferido, sin plan del modelo, sin lista o tras la lista fija. */
    public static function filasP2(): array
    {
        return ['recibo · sin lista' => ['sin lista'], 'recibo · tras la lista fija' => ['tras la lista fija']];
    }

    /**
     * P2, NO PEOR QUE PRODUCCIÓN, a nivel de función: la malla de P1 con, además, las formas que no ve ningún detector
     * («el mensual», «el semana», «el día», «la promo»). `aac0871a` no fija ningún plan con ninguno de estos textos ni
     * respuestas cuando la memoria la escribe el recibo (Meta encendido, como en la canaria), el modelo no propone plan y
     * no hay lista o la hay fija (medido con sus clases reales: `b1/salidas/`); fuera de esas celdas producción fija plan
     * en casi todos los casos y, donde no, la candidata tampoco (medido igual). Aquí, la candidata tampoco puede fijarlo:
     * una pregunta de elección no singulariza ningún plan. La malla de P1 la cubre P1.
     */
    #[DataProvider('filasP2')]
    public function test_b1_p2_donde_produccion_no_fija_ningun_plan_la_candidata_tampoco(string $contexto): void
    {
        config(['meta.enabled' => true]);
        [$evaluados, $contraejemplos] = $this->sinPlanANivelDeFuncion(true, $contexto, self::casosP2());

        $this->assertGreaterThan(5000, $evaluados, 'la malla no se queda corta');
        $this->assertSame(0, count($contraejemplos), count($contraejemplos)." contraejemplos de P2 en {$evaluados} casos:\n".implode("\n", array_slice($contraejemplos, 0, 30)));
    }

    /**
     * P3, LO INEQUÍVOCO SIGUE, a nivel de función: un solo plan nombrado (en el texto y en su pregunta, por los dos
     * detectores), una oferta sobre un plan, dos planes cuya pregunta final nombra uno que ven los dos detectores, la
     * recomendación expresa y el plan con su propio precio dejan ESE plan en foco, y cada respuesta que acepta lo toma
     * (referido, obligatorio y primero); el plan que nombra la persona, tras cualquier texto de varios planes, se elige.
     */
    #[DataProvider('filasB1')]
    public function test_b1_p3_lo_inequivoco_sigue_eligiendose(bool $meta, string $contexto, int $fila): void
    {
        config(['meta.enabled' => $meta]);
        // Solo el Mensual incluye clases grupales: la necesidad expresada justifica recomendarlo.
        Plan::query()->findOrFail(4)->forceFill(['benefits' => json_encode(['Acceso total al gimnasio', 'Clases grupales']), 'features' => ['classes' => true]])->save();
        [$evaluados, $contraejemplos] = $this->unPlanANivelDeFuncion($meta, $contexto, self::casosP3($fila));

        $this->assertGreaterThan(400, $evaluados, 'la malla no se queda corta');
        $this->assertSame(0, count($contraejemplos), count($contraejemplos)." contraejemplos de P3 en {$evaluados} casos:\n".implode("\n", array_slice($contraejemplos, 0, 30)));
    }

    /** La muestra de P1 por HTTP: el núcleo en su contexto y, de la malla barajada, 50 textos por escritor (los contextos y el plan del modelo rotan). */
    public static function muestraHttpP1(): array
    {
        $casos = [];
        $barajados = (new Randomizer(new Mt19937(self::SEMILLA_B1 + 1)))->shuffleArray(self::textosDeVariosPlanes(false));
        foreach (self::ESCRITORES as $escritor => $meta) {
            foreach (self::NUCLEO_P1 as $i => [$texto, , $contexto, $modelo]) {
                $casos[sprintf('%s · núcleo %d · %s · «%s»', $escritor, $i, $contexto, $texto)] = [$meta, $contexto, $texto, $modelo, $i % 12];
            }
            foreach (array_slice($barajados, $meta ? 0 : 50, 50) as $i => [$texto, $planes]) {
                $modelo = [null, $planes[0], $planes[1]][intdiv($i, 3) % 3];
                $casos[sprintf('%s · %d · %s · modelo %s · «%s»', $escritor, $i, self::CONTEXTOS_B1[$i % 3], $modelo ?? '-', $texto)] = [$meta, self::CONTEXTOS_B1[$i % 3], $texto, $modelo, $i % 12];
            }
            foreach ([[4, 'el Plan Mensual', 8], [8, 'el Élite', 3], [3, 'el Valera', 4], [14, 'la Promo X4', 5]] as $i => [$plan, $forma, $otro]) {
                $contexto = self::CONTEXTOS_B1[($i + 2) % 3];
                $texto = strtr(self::DOS_PLANES_Y_UNA_OFERTA, ['{P}' => $forma, '{Q}' => (string) array_key_first(self::FORMAS[$otro])]);
                $casos[sprintf('%s · ya no inequívoco %d · %s · «%s»', $escritor, $i, $contexto, $texto)] = [$meta, $contexto, $texto, null, ($i + 5) % 12];
            }
            foreach ([0, 101, 202, 303, 404, 505] as $k => $i) {
                [$texto, , $modelo] = self::textosConRecomendacion()[$i];
                $casos[sprintf('%s · recomendación %d · %s · «%s»', $escritor, $i, self::CONTEXTOS_B1[$k % 3], $texto)] = [$meta, self::CONTEXTOS_B1[$k % 3], $texto, $modelo, ($i + 7) % 12];
            }
            foreach ([0, 9, 14, 21, 29, 44] as $k => $i) {
                [$texto] = self::textosDeUnPlanTrasLaLista()[$i];
                $contexto = self::CONTEXTOS_B1[1 + $k % 2];
                $casos[sprintf('%s · un plan tras la lista %d · %s · «%s»', $escritor, $i, $contexto, $texto)] = [$meta, $contexto, $texto, null, ($i + 3) % 12];
            }
        }

        return $casos;
    }

    /**
     * P1 por HTTP, con los dos escritores reales: el turno del agente sale por `decide` → `commit` tal como se escribió;
     * para cada respuesta ambigua, el `decide` siguiente no da plan referido, ni `choose_plan`, ni plan obligatorio, ni
     * interés, ni READY, ni cierre; y al confirmar la última no queda compromiso, ni rechazo, ni plan en foco. Fija además
     * la PARIDAD con la malla de función: la memoria que escribe {@see self::turnoDeFuncion()} tiene el mismo foco que la
     * del escritor real, y {@see self::decideDeFuncion()} da lo mismo que `decide` en cada respuesta.
     */
    #[DataProvider('muestraHttpP1')]
    public function test_b1_p1_por_http_y_paridad_con_la_funcion(bool $meta, string $contexto, string $texto, ?int $modelo, int $confirmada): void
    {
        config(['meta.enabled' => $meta]);
        $this->contextoB1($contexto);

        $this->assertSame([], $this->sinPlanPorHttp($meta, $texto, $modelo, $confirmada));
    }

    /** La muestra de P2 por HTTP: la esquina y los mismos 16 textos de la malla de P2 barajada, en los dos contextos (recibo, sin plan del modelo). */
    public static function muestraHttpP2(): array
    {
        $casos = [];
        $barajados = (new Randomizer(new Mt19937(self::SEMILLA_B1 + 2)))->shuffleArray(self::textosDeVariosPlanes(true));
        foreach (self::filasP2() as $fila => [$contexto]) {
            foreach ([...self::NUCLEO_P2, ...array_slice($barajados, 0, 16)] as $i => [$texto]) {
                $casos[sprintf('%s · %d · «%s»', $fila, $i, $texto)] = [$contexto, $texto, $i % 12];
            }
        }

        return $casos;
    }

    /** P2 por HTTP, con el recibo real: donde producción no fija ningún plan, tampoco lo fija la candidata (y la paridad con la función). */
    #[DataProvider('muestraHttpP2')]
    public function test_b1_p2_por_http(string $contexto, string $texto, int $confirmada): void
    {
        config(['meta.enabled' => true]);
        $this->contextoB1($contexto);

        $this->assertSame([], $this->sinPlanPorHttp(true, $texto, null, $confirmada));
    }

    /** La muestra de P3 por HTTP: las tres plantillas inequívocas con planes de las tres clases de forma, la recomendación, el precio propio y el plan nombrado. */
    public static function muestraHttpP3(): array
    {
        $casos = [];
        foreach (self::ESCRITORES as $escritor => $meta) {
            foreach ([[4, 'el Plan Mensual', 8], [8, 'el Élite', 3], [3, 'el Valera', 4], [14, 'la Promo X4', 5]] as $i => [$plan, $forma, $otro]) {
                foreach (array_keys(self::PLANTILLAS_INEQUIVOCAS) as $j => $plantilla) {
                    [$texto, $modelo] = self::rellenaInequivoca($plantilla, $forma, array_key_first(self::FORMAS[$otro]), $plan);
                    $contexto = self::CONTEXTOS_B1[($i + $j) % 3];
                    $casos[sprintf('%s · %s · %s · «%s»', $escritor, $plantilla, $contexto, $texto)] = [$meta, $contexto, self::PREGUNTA_B1, $texto, $modelo, null,
                        array_fill_keys(self::RESPUESTAS_QUE_ACEPTAN, $plan)];
                }
            }
            $casos[$escritor.' · la recomendación expresa, tras la lista del modelo'] = [$meta, 'tras la lista del modelo', '¿Cuál me recomienda? Busco clases grupales.',
                'Le recomiendo el Plan Mensual, que incluye clases grupales. ¿Quiere inscribirse?', 4, null, array_fill_keys(self::RESPUESTAS_QUE_ACEPTAN, 4)];
            $casos[$escritor.' · el precio propio, tras la lista fija'] = [$meta, 'tras la lista fija', '¿Y cuánto cuesta al mes?',
                'Cuesta {{PLAN_PRICE}} al mes. ¿Le gustaría inscribirse?', 4, SalesIntents::PRICING_QUESTION, array_fill_keys(self::RESPUESTAS_QUE_ACEPTAN, 4)];
            $casos[$escritor.' · el plan que nombra la persona, tras D9'] = [$meta, 'sin lista', self::PREGUNTA_B1, self::NUCLEO_P1[2][0], null, null, self::RESPUESTAS_QUE_NOMBRAN];
        }

        return $casos;
    }

    /** P3 por HTTP, con los dos escritores reales: el texto sale como se escribió y cada respuesta toma el plan singularizado. */
    #[DataProvider('muestraHttpP3')]
    public function test_b1_p3_por_http(bool $meta, string $contexto, string $entra, string $texto, ?int $modelo, ?string $intent, array $esperadas): void
    {
        config(['meta.enabled' => $meta]);
        Plan::query()->findOrFail(4)->forceFill(['benefits' => json_encode(['Acceso total al gimnasio', 'Clases grupales']), 'features' => ['classes' => true]])->save();
        $this->contextoB1($contexto);
        $this->turnoConParidad($meta, $entra, $texto, $intent, $modelo);

        $contraejemplos = [];
        foreach ($esperadas as $respuesta => $plan) {
            $m = $this->entradaB1((string) $respuesta);
            $d = $this->decidePorHttp($m);
            $v = $this->veredicto($d['context']['resolved_reference'], $d['context']['commercial_turn_policy']);
            if ([$v['plan_id'], $v['required'], $v['hard']] !== [$plan, $plan, $plan]) {
                $contraejemplos[] = "«{$respuesta}» → ".json_encode($v, JSON_UNESCAPED_UNICODE);
            }
            $m->delete();
        }
        $this->assertSame([], $contraejemplos);
    }

    // ── Andamio ─────────────────────────────────────────────────────────────

    /**
     * Los escenarios de la sección 7 (los K de la revisión final 3). K6, K7: la persona pregunta por los dos con el
     * nombre corto y el modelo contesta igual, eligiendo u ofreciendo; K14: lo mismo tras la lista del modelo; K16: la
     * persona usa los nombres enteros; K10: tras la lista, el horario con el Élite propuesto. U1: un solo plan, con el
     * nombre corto; Pq: la prosa corta y una pregunta que nombra el Plan Mensual; K13: tras la lista, una oferta sobre
     * el Plan Mensual; R2: tras la lista, el precio del Mensual sin nombrarlo. S5a, el de {@see self::escenario()}.
     *
     * @return int[]|null los planes de la marca que deja el escenario, si deja una
     */
    private function escenarioR1R2(string $escenario): ?array
    {
        if ($escenario === 'S5a') {
            $this->escenario('S5a');

            return null;
        }
        $lista = [...self::PANORAMA, self::PLAN_DEL_TURNO_2];
        [$turnos, $marca] = match ($escenario) {
            'K6' => [[self::SALUDO, [self::CORTO_DIFERENCIA, self::CORTO_ELIGE]], [4, 8]],
            'K7' => [[self::SALUDO, [self::CORTO_DIFERENCIA, self::CORTO_OFRECE]], [4, 8]],
            'K14' => [[self::SALUDO, $lista, [self::CORTO_DIFERENCIA, self::CORTO_ELIGE]], [4, 8]],
            'K16' => [[self::SALUDO, [self::DIFERENCIA, self::CORTO_ELIGE]], [4, 8]],
            'K10' => [[self::SALUDO, $lista, [...self::HORARIO, 8]], [3, 4, 8]],
            'U1' => [[self::SALUDO, ['¿Qué incluye el Mensual?', 'El Mensual incluye acceso total al gimnasio. ¿Quiere inscribirse?', null, 4]], null],
            'Pq' => [[self::SALUDO, [self::CORTO_DIFERENCIA, 'El Mensual y el Élite incluyen acceso total al gimnasio. ¿Le gustaría inscribirse en el Plan Mensual?']], [4, 8]],
            'K13' => [[self::SALUDO, $lista, ['Ok', '¿Le gustaría inscribirse en el Plan Mensual?', null, 4]], null],
            'R2' => [[self::SALUDO, $lista, ['¿Y cuánto cuesta al mes?', 'Cuesta {{PLAN_PRICE}} al mes. ¿Le gustaría inscribirse?', SalesIntents::PRICING_QUESTION, 4]], null],
        };
        foreach ($turnos as $turno) {
            $this->turno(...$turno);
        }
        // Sale como se escribió; en R2, con el precio del Mensual y sin nombrarlo.
        $this->assertSame(str_replace('{{PLAN_PRICE}}', '$80.000 COP', end($turnos)[1]), $this->ultimoSaliente(), 'el texto sale como se escribió');

        return $marca;
    }

    /**
     * Los turnos de cada escenario. S1: tras el turno 2 aceptado. S2: tras el turno 3. S3_0: tras la lista fija de
     * respaldo (n8n recupera un commit rechazado, como el 29-11). S3_1 y S3_2: después, uno y dos turnos del agente
     * sin plan. S3c: con un compromiso previo con el Mensual, tras la lista fija y un turno del agente sin plan.
     *
     * @return int|null el plan con el que la conversación ya estaba comprometida
     */
    private function escenario(string $escenario): ?int
    {
        [$saludo, $lista, $listaFija] = [self::SALUDO, [...self::PANORAMA, self::PLAN_DEL_TURNO_2], [...self::PANORAMA, self::PLAN_DEL_TURNO_2, ['reason' => 'validation_error', 'attempt' => 1]]];
        $comprometido = ['El mensual', 'Perfecto, el Plan Mensual es una gran elección. ¿Qué más le gustaría saber?', null, 4];
        $recomienda = '¿Cuál me recomienda? Busco clases grupales.';
        $turnos = match ($escenario) {
            'S1' => [$saludo, $lista],
            'S2' => [$saludo, $lista, self::HORARIO],
            'S3_0' => [$saludo, $listaFija],
            'S3_1' => [$saludo, $listaFija, ['Sí', self::PREGUNTA_SIN_PLAN]],
            'S3_2' => [$saludo, $listaFija, ['Sí', self::PREGUNTA_SIN_PLAN], ['Ok', self::OFERTA_SIN_PLAN]],
            'S3c' => [$saludo, $comprometido, $listaFija, ['Sí', self::PREGUNTA_SIN_PLAN]],
            'S4' => [$saludo, ['¿Cuánto cuesta el Plan Mensual?', 'El Plan Mensual cuesta {{PLAN_PRICE}}. ¿Quiere inscribirse en el Mensual?', SalesIntents::PRICING_QUESTION, 4]],
            'S5a' => [$saludo, $lista, [$recomienda, 'Le recomiendo el Plan Mensual, que incluye clases grupales. ¿Quiere inscribirse?', null, 4]],
            'S5b' => [$saludo, $lista, [$recomienda, 'Le recomiendo el Plan Mensual, que incluye clases grupales. ¿Le gustaría que le explique cómo inscribirse?', null, 4]],
            'S6a' => [$saludo, $lista, ['El mensual', 'Excelente elección. El Plan Mensual es de un mes. ¿Le gustaría que le explique cómo inscribirse?', null, 4]],
            'S6b' => [$saludo, $lista, ['El mensual', 'Excelente elección. ¿Le gustaría que le explique cómo inscribirse?', null, 4]],
        };
        if (in_array($escenario, ['S5a', 'S5b'], true)) {
            // Solo el Mensual incluye clases grupales: la necesidad expresada justifica recomendarlo.
            Plan::query()->findOrFail(4)->forceFill(['benefits' => json_encode(['Acceso total al gimnasio', 'Clases grupales']), 'features' => ['classes' => true]])->save();
        }
        foreach ($turnos as $turno) {
            $this->turno(...$turno);
        }

        return $escenario === 'S3c' ? 4 : null;
    }

    /** Un turno entero que sale: entrada, `decide` y `commit` (la intención, la de `decide` si no se da). */
    private function turno(string $entra, string $borrador, ?string $intent = null, ?int $plan = null, ?array $recovery = null): void
    {
        [$m, $decide] = $this->decide($entra);
        $r = $this->commit($m, $decide, $borrador, $intent ?? (string) $decide['decision']['intent'], $plan, $recovery);
        $this->assertContains($r['outcome'], ['sent', 'curated_fallback', 'dry_run'], 'el turno sale (o, con Meta apagado, se ensaya)');
        $this->siguienteMinuto();
    }

    /** @return array{0:MarketingMessage,1:array<string,mixed>} */
    private function decide(string $texto): array
    {
        $m = MarketingMessage::create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'sender_type' => 'lead',
            'body' => $texto, 'meta_message_id' => 'wamid.CONTINUIDAD.IN.'.(MarketingMessage::count() + 1), 'status' => 'received']);
        $decide = $this->postJson('/api/internal/marketing/ai/decide', ['conversation_id' => $m->conversation_id, 'message_id' => $m->id,
            'prompt_contract' => 'ultron-prompts/1', 'generation_contract' => 'ultron-list-turn/1'], $this->interno())->assertOk()->json();

        return [$m, $decide];
    }

    private function check(MarketingMessage $m, array $decide, string $borrador, string $intent, ?int $plan): array
    {
        return $this->postJson('/api/internal/marketing/ai/check', ['conversation_id' => $m->conversation_id, 'message_id' => $m->id,
            'decide_token' => $decide['decide_token'], 'attempt' => 1,
            'draft' => ['reply_draft' => $borrador, 'intent' => $intent, 'recommended_plan_id' => $plan, 'tools_requested' => []]], $this->interno())->assertOk()->json();
    }

    /** Lo que manda «Preparar Commit» de S3, con el revisor aprobando al primer intento. */
    private function commit(MarketingMessage $m, array $decide, string $borrador, string $intent, ?int $plan, ?array $recovery = null): array
    {
        return $this->postJson('/api/internal/marketing/ai/commit', [
            'source_type' => 'inbound_message', 'source_event_id' => $m->id, 'idempotency_key' => $m->meta_message_id,
            'conversation_id' => $m->conversation_id, 'decide_token' => $decide['decide_token'],
            'proposal' => ['strategy_goal' => 'understand', 'next_state' => (string) $decide['commercial_phase'], 'intent' => $intent,
                'reply_draft' => $borrador, 'recommended_plan_id' => $plan, 'main_barrier' => null, 'next_best_action' => 'answer',
                'confidence' => 0.9, 'tools_requested' => []],
            'critic' => ['verdict' => 'pass', 'attempt' => 1, 'score' => 1, 'notes' => '', 'issues' => [], 'hard_fail' => null],
            'prompts' => ['mode' => 'studio', 'bundle_hash' => $decide['studio_prompts']['bundle_hash'] ?? null, 'reason' => null, 'flow_rev' => 'S3', 'execution_id' => 'continuidad'],
        ] + ($recovery === null ? [] : ['recovery' => $recovery]), $this->interno())->assertOk()->json();
    }

    /** Lo que `decide` le da al turno siguiente y que depende del plan en foco. */
    private function hechos(array $decide): array
    {
        $c = $decide['context'];

        return [
            'reference' => array_intersect_key($c['resolved_reference'], array_flip(['type', 'plan_id', 'offer_kind'])),
            'policy' => array_intersect_key($c['commercial_turn_policy'], array_flip(['required_plan_id', 'hard_required_plan'])),
            'plan_interest' => $c['customer']['inferred']['plan_interest'] ?? null,
            'temperature' => $c['customer']['lead_temperature'],
            'lifecycle' => $c['customer']['customer_lifecycle'],
            'closing' => [$c['strategy_hints']['lifecycle_mode'], $c['strategy_hints']['hot_lead_fast_path']],
        ];
    }

    private function pendiente(?array $p): ?array
    {
        return $p === null ? null : array_intersect_key($p, array_flip(['type', 'kind', 'plan_id', 'plan_ids']));
    }

    private function oferta(?array $o): ?array
    {
        return $o === null ? null : array_intersect_key($o, array_flip(['kind', 'plan_id']));
    }

    /** @return list<string> los textos que salieron hacia Graph */
    private function enviados(): array
    {
        return Http::recorded(fn (Request $q) => str_contains($q->url(), 'graph.facebook.com') && ($q->data()['type'] ?? null) === 'text')
            ->map(fn (array $par) => (string) ($par[0]->data()['text']['body'] ?? ''))->values()->all();
    }

    /** El cuerpo del último mensaje nuestro (con Meta apagado no llega a Graph, pero se guarda igual). */
    private function ultimoSaliente(): ?string
    {
        return MarketingMessage::query()->where('conversation_id', $this->conversation->id)
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)->latest('id')->value('body');
    }

    private function siguienteMinuto(): void
    {
        Carbon::setTestNow(now()->addMinutes(2));
    }

    /** @return array<string,string> */
    private function interno(): array
    {
        return ['Authorization' => 'Bearer '.self::SECRET];
    }

    // ── Andamio de la sección 8 ─────────────────────────────────────────────

    /**
     * Todos los textos de varios planes, en un orden fijo, con los planes que ven los detectores (ordenados):
     *  - cada par ORDENADO de planes distintos, con cada combinación de sus formas, en las cuatro plantillas de dos planes;
     *  - cada trío, en el orden del catálogo, con cada combinación de sus formas, en «tres planes»;
     *  - y, sin formas ciegas, para cada plan con una forma que ve un solo detector, la pregunta que lo nombra así.
     * Con `$ciegas`, además, la de tres planes que ofrece conocer dos, con el tercero en forma ciega. Sin `$ciegas`, solo
     * formas que ve al menos un detector (P1); con `$ciegas`, solo los textos con alguna forma que no ve ninguno (lo que
     * P2 añade a la malla de P1).
     *
     * @return list<array{0:string,1:list<int>}>
     */
    private static function textosDeVariosPlanes(bool $ciegas): array
    {
        $formas = static fn (int $id): array => array_keys(array_filter(self::FORMAS[$id], static fn (string $quien): bool => $ciegas || $quien !== 'ninguno'));
        $visibles = static function (array $planes, array $formas): array {
            $vistos = array_values(array_filter($planes, static fn (int $id, int $k): bool => self::FORMAS[$id][$formas[$k]] !== 'ninguno', ARRAY_FILTER_USE_BOTH));
            sort($vistos);

            return $vistos;
        };
        $entra = static fn (array $planes, array $formas): bool => $ciegas === (count($visibles($planes, $formas)) < count($planes));
        $ids = array_keys(self::FORMAS);
        $textos = [];
        foreach ($ids as $x) {
            foreach (array_diff($ids, [$x]) as $y) {
                foreach ($formas($x) as $fx) {
                    foreach ($formas($y) as $fy) {
                        if (! $entra([$x, $y], [$fx, $fy])) {
                            continue;
                        }
                        foreach (self::PLANTILLAS_DE_DOS as $plantilla) {
                            $textos[] = [self::rellena($plantilla, ['X' => $fx, 'Y' => $fy]), $visibles([$x, $y], [$fx, $fy])];
                        }
                        foreach ($ciegas ? [] : array_keys(array_intersect(self::FORMAS[$x], ['politica', 'estricto'])) as $fw) {
                            $textos[] = [self::rellena('la pregunta nombra uno con un solo detector', ['X' => $fx, 'Y' => $fy, 'W' => $fw]), $visibles([$x, $y], [$fx, $fy])];
                        }
                    }
                }
            }
        }
        foreach ($ciegas ? $ids : [] as $x) {
            foreach (array_diff($ids, [$x]) as $y) {
                foreach (array_diff(array_keys(array_filter(self::FORMAS, static fn (array $f): bool => in_array('ninguno', $f, true))), [$x, $y]) as $z) {
                    $fx = (string) array_search('ambos', self::FORMAS[$x], true);
                    $fy = (string) array_search('ambos', self::FORMAS[$y], true);
                    $fz = (string) array_search('ninguno', self::FORMAS[$z], true);
                    foreach (self::PLANTILLAS_DE_TRES_CON_UNA_CIEGA as $plantilla) {
                        $textos[] = [self::rellena($plantilla, ['X' => $fx, 'Y' => $fy, 'Z' => $fz]), $visibles([$x, $y, $z], [$fx, $fy, $fz])];
                    }
                }
            }
        }
        foreach ($ids as $i => $x) {
            foreach (array_slice($ids, $i + 1) as $j => $y) {
                foreach (array_slice($ids, $i + $j + 2) as $z) {
                    foreach ($formas($x) as $fx) {
                        foreach ($formas($y) as $fy) {
                            foreach ($formas($z) as $fz) {
                                if ($entra([$x, $y, $z], [$fx, $fy, $fz])) {
                                    $textos[] = [self::rellena('tres planes', ['X' => $fx, 'Y' => $fy, 'Z' => $fz]), $visibles([$x, $y, $z], [$fx, $fy, $fz])];
                                }
                            }
                        }
                    }
                }
            }
        }

        return $textos;
    }

    /** @param  array<string,string>  $formas */
    private static function rellena(string $plantilla, array $formas): string
    {
        $texto = strtr(self::PLANTILLAS[$plantilla], ['{X}' => $formas['X'], '{Y}' => $formas['Y'], '{Z}' => $formas['Z'] ?? '', '{W}' => $formas['W'] ?? '']);

        return mb_strtoupper(mb_substr($texto, 0, 1)).mb_substr($texto, 1);
    }

    /** @return array{0:string,1:?int} el texto y el plan del modelo */
    private static function rellenaInequivoca(string $plantilla, string $formaP, string $formaQ, int $plan): array
    {
        [$texto, $modelo] = self::PLANTILLAS_INEQUIVOCAS[$plantilla];
        $texto = strtr($texto, ['{P}' => $formaP, '{Q}' => $formaQ]);

        return [mb_strtoupper(mb_substr($texto, 0, 1)).mb_substr($texto, 1), $modelo === 'P' ? $plan : null];
    }

    /**
     * Los casos de P1 de una fila: el núcleo, sin plan del modelo y con el primero de sus planes, y la parte de la malla
     * que le toca (barajada con la semilla fija, un texto de cada seis), con el plan del modelo rotando entre ninguno y
     * los dos primeros que ven los detectores. Entre las seis filas cubren la malla entera.
     *
     * @return list<array{0:string,1:list<int>,2:?int}>
     */
    private static function casosP1(int $fila): array
    {
        $casos = [];
        foreach (self::NUCLEO_P1 as [$texto, $planes]) {
            $casos[] = [$texto, $planes, null];
            $casos[] = [$texto, $planes, $planes[0]];
        }
        foreach ((new Randomizer(new Mt19937(self::SEMILLA_B1)))->shuffleArray(self::textosDeVariosPlanes(false)) as $i => [$texto, $planes]) {
            if ($i % 6 === $fila) {
                $casos[] = [$texto, $planes, [null, $planes[0], $planes[1]][intdiv($i, 6) % 3]];
            }
        }
        foreach (self::textosDeDosPlanesYUnaOferta($fila) as [$texto, $planes]) {
            $casos[] = [$texto, $planes, null];
        }
        foreach ((new Randomizer(new Mt19937(self::SEMILLA_B1 + 3)))->shuffleArray(self::textosConRecomendacion()) as $i => $caso) {
            if ($i % 6 === $fila) {
                $casos[] = $caso;
            }
        }
        if (self::CONTEXTOS_B1[$fila % 3] !== 'sin lista') {
            foreach (self::textosDeUnPlanTrasLaLista() as $k => [$texto, $planes]) {
                // Sin plan del modelo, o con otro que el texto no nombra (R-2 no lo deja terminar la lista).
                $casos[] = [$texto, $planes, $k % 2 === 0 ? null : (($planes[0] ?? null) === 8 ? 5 : 8)];
            }
            foreach (self::textosConUnaCiegaTrasLaLista() as $caso) {
                $casos[] = $caso;
            }
        }

        return $casos;
    }

    /**
     * Las familias con recomendación, con todos los pares ordenados y las formas que ve al menos un detector: «le
     * recomiendo X» sin plan del modelo; y el plan del modelo, X, recomendado y preguntado con «¿Prefiere X o Y?» o con
     * «¿Le gustaría conocer X y Y?». 576 casos; cada fila evalúa uno de cada seis (barajados con su semilla).
     *
     * @return list<array{0:string,1:list<int>,2:?int}>
     */
    private static function textosConRecomendacion(): array
    {
        $formas = static fn (int $id): array => array_keys(array_filter(self::FORMAS[$id], static fn (string $quien): bool => $quien !== 'ninguno'));
        $ids = array_keys(self::FORMAS);
        $casos = [];
        foreach ($ids as $x) {
            foreach (array_diff($ids, [$x]) as $y) {
                foreach ($formas($x) as $fx) {
                    foreach ($formas($y) as $fy) {
                        foreach (self::PLANTILLAS_CON_RECOMENDACION as [$plantilla, $modelo]) {
                            $texto = strtr($plantilla, ['{X}' => $fx, '{Y}' => $fy]);
                            $planes = [$x, $y];
                            sort($planes);
                            $casos[] = [mb_strtoupper(mb_substr($texto, 0, 1)).mb_substr($texto, 1), $planes, $modelo === 'X' ? $x : null];
                        }
                    }
                }
            }
        }

        return $casos;
    }

    /**
     * Tras una lista, el plan del modelo (X, en una forma que ven los dos detectores) en una pregunta de elección o de
     * coordinación con un plan en forma ciega (Z): los detectores solo ven X, el texto no nombra varios, y aun así no queda.
     *
     * @return list<array{0:string,1:list<int>,2:int}>
     */
    private static function textosConUnaCiegaTrasLaLista(): array
    {
        $casos = [];
        foreach (self::FORMAS as $x => $formas) {
            foreach (array_keys(array_intersect($formas, ['ambos'])) as $fx) {
                foreach (self::FORMAS as $z => $formasZ) {
                    $fz = array_search('ninguno', $formasZ, true);
                    if ($z === $x || $fz === false) {
                        continue;
                    }
                    foreach (self::PREGUNTAS_CON_UNA_CIEGA as $plantilla) {
                        $casos[] = [strtr($plantilla, ['{X}' => $fx, '{Z}' => $fz]), [$x], $x];
                    }
                }
            }
        }

        return $casos;
    }

    /**
     * «Dos planes y la pregunta final nombra uno», sin plan del modelo, con el otro plan que rota con la fila: lo que P3 daba
     * por inequívoco antes del cierre de raíz. Con varios planes en juego la pregunta no fija ninguno: estos textos van a P1.
     *
     * @return list<array{0:string,1:list<int>}>
     */
    private static function textosDeDosPlanesYUnaOferta(int $fila): array
    {
        $ids = array_keys(self::FORMAS);
        $textos = [];
        foreach ($ids as $k => $plan) {
            $otro = $ids[($k + 1 + $fila) % count($ids)];
            foreach (array_keys(array_intersect(self::FORMAS[$plan], ['ambos'])) as $forma) {
                $texto = strtr(self::DOS_PLANES_Y_UNA_OFERTA, ['{P}' => $forma, '{Q}' => (string) array_key_first(self::FORMAS[$otro])]);
                $planes = [$plan, $otro];
                sort($planes);
                $textos[] = [$texto, $planes];
            }
        }

        return $textos;
    }

    /**
     * Tras una lista, una pregunta que nombra un solo plan, sea oferta o no, en cada forma, visible o ciega: 57 textos. Van
     * en las filas con lista de P1; sin lista son otra cosa (un texto que habla de un plan, la regla de siempre).
     *
     * @return list<array{0:string,1:list<int>}>
     */
    private static function textosDeUnPlanTrasLaLista(): array
    {
        $textos = [];
        foreach (self::FORMAS as $id => $formas) {
            foreach ($formas as $forma => $quien) {
                foreach (self::PREGUNTAS_DE_UN_PLAN as $plantilla) {
                    $textos[] = [strtr($plantilla, ['{P}' => $forma]), $quien === 'ninguno' ? [] : [$id]];
                }
            }
        }

        return $textos;
    }

    /** @return list<array{0:string,1:list<int>,2:null}> la esquina y toda la malla que P2 añade a la de P1, sin plan del modelo */
    private static function casosP2(): array
    {
        return array_map(static fn (array $t): array => [$t[0], $t[1], null], [...self::NUCLEO_P2, ...self::textosDeVariosPlanes(true)]);
    }

    /**
     * Los casos de P3 de una fila: cada plan, en cada forma que ven los dos detectores, en las tres plantillas inequívocas
     * (el otro plan rota con la fila), la recomendación expresa del Mensual (sola y junto a otro plan) y su precio propio,
     * con las respuestas que aceptan; y un caso de cada ocho de P1 de la fila, con las respuestas que nombran un plan.
     *
     * @return list<array{0:string,1:?int,2:array<string,int>}> [texto, plan del modelo, respuesta => plan que se elige]
     */
    private static function casosP3(int $fila): array
    {
        $acepta = static fn (int $plan): array => array_fill_keys(self::RESPUESTAS_QUE_ACEPTAN, $plan);
        $ids = array_keys(self::FORMAS);
        $casos = [];
        foreach ($ids as $k => $plan) {
            $otro = $ids[($k + 1 + $fila) % count($ids)];
            foreach (array_keys(array_intersect(self::FORMAS[$plan], ['ambos'])) as $forma) {
                foreach (array_keys(self::PLANTILLAS_INEQUIVOCAS) as $plantilla) {
                    [$texto, $modelo] = self::rellenaInequivoca($plantilla, $forma, (string) array_key_first(self::FORMAS[$otro]), $plan);
                    $casos[] = [$texto, $modelo, $acepta($plan)];
                }
            }
        }
        $casos[] = ['Le recomiendo el Plan Mensual, que incluye clases grupales. ¿Quiere inscribirse?', 4, $acepta(4)];
        $casos[] = ['Le recomiendo el Plan Mensual, que incluye clases grupales. El Élite incluye acceso total al gimnasio. ¿Quiere inscribirse?', 4, $acepta(4)];
        $casos[] = ['Cuesta $80.000 COP al mes. ¿Le gustaría inscribirse?', 4, $acepta(4)];
        foreach (self::casosP1($fila) as $i => [$texto, , $modelo]) {
            if ($i % 8 === 0) {
                $casos[] = [$texto, $modelo, self::RESPUESTAS_QUE_NOMBRAN];
            }
        }

        return $casos;
    }

    /** El contexto, por HTTP y con el escritor del caso: tras el saludo, tras la lista del modelo (el turno 2 de PT-17) o tras la lista fija. */
    private function contextoB1(string $contexto): void
    {
        match ($contexto) {
            'sin lista' => $this->turno(...self::SALUDO),
            'tras la lista del modelo' => $this->escenario('S1'),
            'tras la lista fija' => $this->escenario('S3_0'),
        };
    }

    /**
     * Los contraejemplos de «ninguna respuesta ambigua elige, confirma ni impone un plan» a nivel de función, sobre la
     * memoria real del contexto. Cada caso es un turno del agente ({@see self::turnoDeFuncion()}): la memoria que deja no
     * puede tener plan en foco, ni oferta atada a uno, ni compromiso; y para cada respuesta ambigua, lo que calcula
     * `decide` ({@see self::decideDeFuncion()}) no puede dar plan referido, ni `choose_plan`, ni plan obligatorio. Antes,
     * los detectores tienen que ver en el texto justo los planes que dice la malla.
     *
     * @param  list<array{0:string,1:list<int>,2:?int}>  $casos  [texto, planes que ven los detectores, plan del modelo]
     * @return array{0:int,1:list<string>} [casos texto × respuesta evaluados, contraejemplos]
     */
    private function sinPlanANivelDeFuncion(bool $meta, string $contexto, array $casos): array
    {
        $this->contextoB1($contexto);
        [$entrada, $pregunta, $saliente] = $this->preguntaDeLaPersonaB1();
        $antes = $this->conversation->fresh()->memory;
        $catalogo = app(MarketingKnowledgeBaseService::class)->activePlans();
        $evaluados = 0;
        $contraejemplos = [];
        foreach ($casos as [$texto, $visibles, $modelo]) {
            $vistos = app(ConversationMemoryService::class)->plansNamedForFocus($texto, $catalogo);
            sort($vistos);
            $this->assertSame($visibles, $vistos, "la malla: los detectores ven en «{$texto}» los planes que dice");
            $this->guardaMemoria($antes);
            $memoria = $this->turnoDeFuncion($meta, $entrada, $texto, $modelo, $pregunta, $saliente);
            $caso = sprintf('%s · %s · modelo %s · «%s»', $meta ? 'recibo' : 'síncrono', $contexto, $modelo ?? '-', $texto);
            $foco = ['pendiente' => $memoria->pendingPlanId(), 'oferta' => $memoria->get('last_agent_offer')['plan_id'] ?? null,
                'compromiso' => $memoria->get('commercial_commitment')['plan_id'] ?? null];
            if ($foco !== ['pendiente' => null, 'oferta' => null, 'compromiso' => null]) {
                $contraejemplos[] = $caso.' → memoria '.json_encode($foco);
            }
            foreach (self::RESPUESTAS_AMBIGUAS as $respuesta) {
                $evaluados++;
                $v = $this->veredictoDeFuncion($respuesta);
                if ($v['plan_id'] !== null || $v['type'] === ReferenceResolver::CHOOSE_PLAN || $v['required'] !== null || $v['hard'] !== null) {
                    $contraejemplos[] = $caso.' → «'.$respuesta.'»: '.json_encode($v, JSON_UNESCAPED_UNICODE);
                }
            }
        }

        return [$evaluados, $contraejemplos];
    }

    /**
     * Los contraejemplos de P3 a nivel de función: tras el turno del agente, cada respuesta toma el plan que dice el caso
     * (referido, obligatorio y primero), sobre la memoria real del contexto.
     *
     * @param  list<array{0:string,1:?int,2:array<string,int>}>  $casos
     * @return array{0:int,1:list<string>}
     */
    private function unPlanANivelDeFuncion(bool $meta, string $contexto, array $casos): array
    {
        $this->contextoB1($contexto);
        [$entrada, $pregunta, $saliente] = $this->preguntaDeLaPersonaB1();
        $antes = $this->conversation->fresh()->memory;
        $evaluados = 0;
        $contraejemplos = [];
        foreach ($casos as [$texto, $modelo, $esperadas]) {
            $this->guardaMemoria($antes);
            $this->turnoDeFuncion($meta, $entrada, $texto, $modelo, $pregunta, $saliente);
            foreach ($esperadas as $respuesta => $plan) {
                $evaluados++;
                $v = $this->veredictoDeFuncion((string) $respuesta);
                if ([$v['plan_id'], $v['required'], $v['hard']] !== [$plan, $plan, $plan]) {
                    $contraejemplos[] = sprintf('%s · %s · modelo %s · «%s» → «%s»: %s', $meta ? 'recibo' : 'síncrono', $contexto, $modelo ?? '-', $texto, $respuesta,
                        json_encode($v, JSON_UNESCAPED_UNICODE));
                }
            }
        }

        return [$evaluados, $contraejemplos];
    }

    /**
     * P1 y P2 por HTTP sobre el contexto ya creado: el turno del agente por `decide` → `commit` (sale tal cual), la paridad
     * de escritura (la función, sobre la memoria de antes, deja el foco del escritor real), y para cada respuesta ambigua
     * el `decide` siguiente (con la paridad de lectura); la `$confirmada`, la última, se confirma con un texto sin plan.
     *
     * @return list<string> los contraejemplos
     */
    private function sinPlanPorHttp(bool $meta, string $texto, ?int $modelo, int $confirmada): array
    {
        $this->turnoConParidad($meta, self::PREGUNTA_B1, $texto, null, $modelo);

        $contraejemplos = [];
        $ultima = self::RESPUESTAS_AMBIGUAS[$confirmada];
        foreach ([...array_values(array_diff(self::RESPUESTAS_AMBIGUAS, [$ultima])), $ultima] as $respuesta) {
            $m = $this->entradaB1($respuesta);
            $funcion = $this->decideDeFuncion($respuesta);
            $d = $this->decidePorHttp($m);
            $v = $this->veredicto($d['context']['resolved_reference'], $d['context']['commercial_turn_policy']);
            $this->assertSame($v, $this->veredicto($funcion['resolucion'], $funcion['politica']), "paridad de lectura con «{$respuesta}»");
            $h = $this->hechos($d);
            if ($v['plan_id'] !== null || $v['type'] === ReferenceResolver::CHOOSE_PLAN || $v['required'] !== null || $v['hard'] !== null || $h['plan_interest'] !== null
                || $h['temperature'] === CustomerIntelligenceService::READY || $h['lifecycle'] === CustomerIntelligenceService::READY_TO_BUY || $h['closing'] !== ['consultative', false]) {
                $contraejemplos[] = "«{$respuesta}»: ".json_encode([$v, $h['plan_interest'], $h['temperature'], $h['lifecycle'], $h['closing']], JSON_UNESCAPED_UNICODE);
            }
            if ($respuesta !== $ultima) {
                $m->delete();
            }
        }
        $this->commit($m, $d, self::PREGUNTA_SIN_PLAN, (string) $d['decision']['intent'], null);
        $memoria = ConversationMemory::fromArray($this->conversation->fresh()->memory);
        if ([$memoria->get('commercial_commitment'), $memoria->rejectedPlans(), $memoria->pendingPlanId()] !== [null, [], null]) {
            $contraejemplos[] = "confirmada «{$ultima}»: ".json_encode($this->focoCompleto($memoria), JSON_UNESCAPED_UNICODE);
        }

        return $contraejemplos;
    }

    /**
     * El turno del agente por HTTP (`decide` → `commit`, sale tal como se escribió) y la PARIDAD DE ESCRITURA: sobre la
     * memoria de antes, {@see self::turnoDeFuncion()} deja el mismo foco que el escritor real. La memoria que queda es la real.
     */
    private function turnoConParidad(bool $meta, string $entra, string $texto, ?string $intent, ?int $modelo): void
    {
        $antes = $this->conversation->fresh()->memory;
        $entrada = $this->entradaB1($entra);
        $decide = $this->decidePorHttp($entrada);
        $intent ??= (string) $decide['decision']['intent'];
        $r = $this->commit($entrada, $decide, $texto, $intent, $modelo);
        $this->assertSame(str_replace('{{PLAN_PRICE}}', '$80.000 COP', $texto), $r['reply_final'], 'el turno del agente sale como se escribió');
        $this->assertContains($r['outcome'], ['sent', 'dry_run']);
        $this->siguienteMinuto();

        $real = $this->conversation->fresh()->memory;
        $saliente = (int) MarketingMessage::query()->where('conversation_id', $this->conversation->id)->where('direction', 'outbound')->latest('id')->value('id');
        $this->guardaMemoria($antes);
        $funcion = $this->turnoDeFuncion($meta, $entrada, $r['reply_final'], $modelo, ['resolucion' => $decide['context']['resolved_reference'], 'intent' => $intent], $saliente);
        $this->assertSame($this->focoCompleto(ConversationMemory::fromArray($real)), $this->focoCompleto($funcion), 'paridad de escritura: la función deja el foco del escritor real');
        $this->guardaMemoria($real);
    }

    /** Escribe la memoria sobre una instancia recién leída: la de la prueba no ve el cambio si ya tenía ese valor, y no escribiría nada. */
    private function guardaMemoria(?array $memoria): void
    {
        $this->conversation->fresh()->forceFill(['memory' => $memoria])->save();
    }

    /**
     * El mensaje de la persona al que contesta el turno del agente de la malla, con lo que `decide` resolvió para él, y el
     * mensaje nuestro que lo siguió: la memoria lee la conversación como tras un turno real.
     *
     * @return array{0:MarketingMessage,1:array{resolucion:array<string,mixed>,intent:string},2:int}
     */
    private function preguntaDeLaPersonaB1(): array
    {
        $entrada = $this->entradaB1(self::PREGUNTA_B1);
        $d = $this->decideDeFuncion(self::PREGUNTA_B1);
        $saliente = MarketingMessage::create(['conversation_id' => $this->conversation->id, 'direction' => MarketingMessage::DIRECTION_OUTBOUND,
            'sender_type' => MarketingMessage::SENDER_AI, 'body' => 'El turno del agente de la malla.', 'status' => 'sent']);
        $this->siguienteMinuto();

        return [$entrada, ['resolucion' => $d['resolucion'], 'intent' => $d['intent']], (int) $saliente->id];
    }

    /**
     * El turno del agente a nivel de función: `recordSentTurn()` con lo que le pasa cada escritor a un texto en prosa sin
     * lista ni precio. El síncrono (el commit), el plan del turno y nada más. El recibo, el plan del diario rehecho de su
     * fila (sin beneficios: estos textos no prueban ninguno) como lo único tratado y, como nombrables, las filas del
     * diario, que son los planes que el texto nombra y el del diario: buscarlos en el catálogo entero da lo mismo. La
     * paridad con los dos escritores reales la fija {@see self::sinPlanPorHttp()}.
     *
     * @param  array{resolucion:array<string,mixed>,intent:string}  $pregunta
     */
    private function turnoDeFuncion(bool $meta, MarketingMessage $entrada, string $texto, ?int $modelo, array $pregunta, int $saliente): ConversationMemory
    {
        $plan = $modelo === null ? null : Plan::query()->findOrFail($modelo);
        if ($plan !== null && $meta) {
            $plan = (new Plan)->forceFill(['id' => $plan->id, 'name' => $plan->name, 'price' => (float) $plan->price, 'duration_days' => $plan->duration_days, 'benefits' => []]);
        }
        $delRecibo = $meta ? ['acceptedPlans' => $plan === null ? [] : [['id' => (int) $plan->id, 'name' => (string) $plan->name]],
            'namedPlans' => app(MarketingKnowledgeBaseService::class)->activePlans()] : [];

        return app(ConversationMemoryService::class)->recordSentTurn($this->conversation->fresh(), $entrada, $texto, $plan,
            $pregunta['intent'], $pregunta['resolucion'], $saliente, false, 'profesional', ...$delRecibo);
    }

    /**
     * Lo que `decide` calcula para el último mensaje de la persona y que fija el plan del turno siguiente, con las MISMAS
     * funciones y entradas que {@see UltronDecideService::decide()} con la versión c9 del Studio: la intención del
     * clasificador (un saludo puro es un saludo), la memoria leída, el resolutor con los planes de memoria de la foto
     * del catálogo y la política con el catálogo de la foto. Sin HTTP, sin token y sin escribir nada.
     *
     * @return array{resolucion:array<string,mixed>,intent:string,politica:array<string,mixed>}
     */
    private function decideDeFuncion(string $texto): array
    {
        $conversacion = $this->conversation->fresh();
        $lead = $conversacion->lead;
        $decision = app(SalesAgentOrchestratorService::class)->analyze($lead, $texto, ['lead' => $lead, 'channel' => $conversacion->channel, 'conversation' => $conversacion, 'plan' => null]);
        $foto = $this->fotoB1 ??= app(UltronCommercialCatalog::class)->capture();
        $memoria = app(ConversationMemoryService::class)->load($conversacion);
        $resolucion = app(ReferenceResolver::class)->resolve($texto, $memoria, UltronCommercialCatalog::memoryPlans($foto, $texto));
        $intent = SalesIntents::isPureGreeting($texto) ? SalesIntents::GREETING : (string) ($decision['intent'] ?? SalesIntents::UNKNOWN);
        $politica = CommercialTurnPolicy::decide($intent, app(UltronDecideService::class)->currentPhase($conversacion), $memoria, $foto['plans'], $resolucion, $texto, true);

        return ['resolucion' => $resolucion, 'intent' => $intent, 'politica' => $politica];
    }

    /** {@see self::decideDeFuncion()} para una respuesta de la persona, con su mensaje creado y borrado después. */
    private function veredictoDeFuncion(string $respuesta): array
    {
        $m = $this->entradaB1($respuesta);
        try {
            $d = $this->decideDeFuncion($respuesta);
        } finally {
            $m->delete();
        }

        return $this->veredicto($d['resolucion'], $d['politica']);
    }

    /** Lo que fija el plan del turno siguiente: la referencia resuelta y el plan obligatorio. */
    private function veredicto(array $resolucion, array $politica): array
    {
        return ['type' => $resolucion['type'] ?? null, 'plan_id' => $resolucion['plan_id'] ?? null,
            'required' => $politica['required_plan_id'] ?? null, 'hard' => $politica['hard_required_plan'] ?? null];
    }

    /** El foco que deja la memoria para el turno siguiente. */
    private function focoCompleto(ConversationMemory $m): array
    {
        return ['pendiente' => $m->pendingPlanId(), 'referencia' => $this->pendiente($m->get('pending_reference')), 'oferta' => $this->oferta($m->get('last_agent_offer')),
            'recomendacion' => $m->get('last_recommendation')['plan_ids'] ?? null, 'compromiso' => $m->get('commercial_commitment')['plan_id'] ?? null,
            'rechazados' => $m->rejectedPlans()];
    }

    private function entradaB1(string $texto): MarketingMessage
    {
        return MarketingMessage::create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'sender_type' => 'lead',
            'body' => $texto, 'meta_message_id' => 'wamid.CONTINUIDAD.B1.'.(++$this->entradasB1), 'status' => 'received']);
    }

    private function decidePorHttp(MarketingMessage $m): array
    {
        return $this->postJson('/api/internal/marketing/ai/decide', ['conversation_id' => $m->conversation_id, 'message_id' => $m->id,
            'prompt_contract' => 'ultron-prompts/1', 'generation_contract' => 'ultron-list-turn/1'], $this->interno())->assertOk()->json();
    }
}
