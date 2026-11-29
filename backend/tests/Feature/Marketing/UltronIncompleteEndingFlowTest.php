<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingKnowledgeItem;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\CommercialPhaseMachine;
use App\Services\Marketing\MarketingKnowledgeBaseService;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\ConversationMemoryService;
use App\Services\Marketing\Ultron\ReferenceResolver;
use App\Services\Marketing\Ultron\UltronDecideToken;
use App\Services\Marketing\Ultron\UltronReplyOrigin;
use App\Services\UltronStudio\StudioLabEngineCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;

/** c9: el original incompleto no sale ni con PASS del tercer revisor. */
class UltronIncompleteEndingFlowTest extends TestCase
{
    use PromptPublications;
    use RefreshDatabase;

    private const SECRET = 'test-internal-secret';

    private const VERSION = 'c0000000-0000-4000-8000-0000000000c5';

    /** El catálogo vendible de producción (el de `UltronCheckEndpointTest`). */
    private const CATALOGO = [
        [25, 'PLAN DÍA', 10000, 1], [2, 'Plan Semana', 45000, 7], [3, 'Plan Valera', 65000, 30], [4, 'Plan Mensual', 80000, 30],
        [5, 'Trimestre', 210000, 90], [6, 'Semestre', 390000, 180], [7, 'Anualidad', 624000, 365], [8, 'Élite', 180000, 30],
        [9, 'Pro', 499000, 90], [10, 'Prime', 950000, 180], [11, 'Evolution', 1800000, 365], [14, 'PROMO X4', 75000, 30],
        [16, 'INGRESO EMPLEADOS', 1, 360],
    ];

    private const PANORAMA = '¿Qué planes tienen y cuánto cuesta la mensualidad?';

    private const HORARIO = '¿Cuál es el horario de atención entre semana?';

    private const SALUDO = 'Hola, buenas tardes';

    private const MENSUAL = '¿Qué incluye el plan mensual?';

    private const INFORMAL = 'oye parce cuentame todo de los planes q tienen, cuanto valen y si hay clases, es q quiero empezar ya';

    private const TODO = 'Cuénteme todo: horarios, planes, clases y dónde quedan';

    private const BAJA = 'Por favor no me escriban más';

    private const TRES = 'Claro. Tenemos {{PLAN_1}}, {{PLAN_2}} y {{PLAN_3}}, todos de un mes. ¿Cuál le interesa más?';

    private const TRES_DE_TU = 'Claro. Tenemos {{PLAN_1}}, {{PLAN_2}} y {{PLAN_3}}, todos de un mes. ¿Cuál te interesa más?';

    private const LARGO = 'Claro. Tenemos {{PLAN_1}}, {{PLAN_2}} y {{PLAN_3}}, todos de un mes y con acceso total al gimnasio. Le explico con calma lo que incluye cada uno para que elija con tranquilidad. ¿Cuál le interesa más?';

    /** PT-17b (regla «tope de lista», decisión del propietario del 23-11-2026): una lista que pasa del tope aplicable (320) con y sin su pregunta (379; 356 sin ella). */
    private const LARGO_360 = 'Claro. Tenemos {{PLAN_1}}, {{PLAN_2}} y {{PLAN_3}}, todos de un mes y con acceso total al gimnasio. Le explico con calma lo que incluye cada uno para que elija con tranquilidad, sin prisa y con toda la información que necesite antes de decidir, para que empiece con buen pie y resuelva cualquier duda con el equipo. ¿Cuál le interesa más?';

    private MarketingConversation $conversation;

    private int $mundo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-18 22:47:00', 'UTC'));
        config()->set('marketing.ultron.enabled', true);
        config()->set('automation.internal_secret', self::SECRET);
        config()->set('meta.enabled', false);
        config()->set('marketing.ai.enabled', true);
        config()->set('marketing.ai.driver', 'fake');
        config()->set('marketing.inbound.auto_analyze', false);
        config()->set('marketing.ultron.payment_links_enabled', false);
        config()->set('marketing.ultron.studio_config', 'canary');
        config()->set('marketing.ultron.studio_prompts', 'canary');
        config()->set('automation.rate_limits.marketing_ai', 100000);
        Http::fake();

        foreach (self::CATALOGO as $i => [$id, $nombre, $precio, $dias]) {
            (new Plan)->forceFill([
                'id' => $id, 'name' => $nombre, 'price' => $precio, 'duration_days' => $dias,
                'active' => true, 'sellable' => true, 'sort_order' => $i + 1, 'is_recommended' => false,
                'benefits' => json_encode(['Acceso total al gimnasio']),
            ])->save();
        }
        Plan::query()->whereKey(3)->update(['benefits' => json_encode(['Acceso total al gimnasio', 'Asesoría semi personalizada'])]);
        Plan::query()->whereKey(4)->update(['benefits' => json_encode(['Acceso total al gimnasio', 'Clases grupales ilimitadas'])]);
        Plan::query()->whereKey(8)->update(['benefits' => json_encode(['Acceso total al gimnasio', 'Entrenador personal dedicado'])]);
        MarketingKnowledgeItem::create([
            'category' => 'schedule', 'key' => 'schedule.opening_hours', 'title' => 'Horario general de atencion',
            'content' => 'Lunes a viernes de 5:00 a. m. a 10:00 p. m. Sabados de 8:00 a. m. a 2:00 p. m. Domingos de 8:00 a. m. a 2:00 p. m.',
            'is_active' => true, 'origin' => MarketingKnowledgeItem::ORIGIN_HUMAN_PANEL,
            'review_status' => MarketingKnowledgeItem::REVIEW_APPROVED,
            'metadata' => ['windows' => [
                'lunes' => ['05:00', '22:00'], 'martes' => ['05:00', '22:00'], 'miercoles' => ['05:00', '22:00'],
                'jueves' => ['05:00', '22:00'], 'viernes' => ['05:00', '22:00'], 'sabado' => ['08:00', '14:00'], 'domingo' => ['08:00', '14:00'],
            ]],
        ]);
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3150539001', 'meta_user_id' => '573150539001', 'name' => 'Prospecto', 'status' => MarketingLead::STATUS_NEW]);
        $this->conversation = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false]);
        config()->set('marketing.ultron.canary_conversation_id', $this->conversation->id);
        $this->publicaEntrada('ultron-engine-config/2', self::parteV2(self::VERSION, ['persona.tone' => 'profesional', 'persona.maxChars' => 200]), null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public static function drafts(): array
    {
        return [
            'fallo real tercer intento' => ['Estos son los planes: {{LISTA_DE_PLANES}} ¿Le gustaría que le ayude a ver,', [], true, 3],
            'APP original incompleto' => ['Estos son los planes: {{LISTA_DE_PLANES}} {{APP_LINKS}} ¿Le gustaría que le ayude a ver,', [SalesIntents::TOOL_APP_LINKS_SEND], true, 3],
            'separador final sin pregunta' => ['Estos son los planes: {{LISTA_DE_PLANES}} Puede elegir:', [], true, 1],
            'sin pregunta ni punto' => ['Estos son los planes disponibles: {{LISTA_DE_PLANES}}', [], false, 3],
            'pregunta completa' => ['Estos son los planes: {{LISTA_DE_PLANES}} ¿Cuál le interesa?', [], false, 3],
            'APP completo sin pregunta' => ['Estos son los planes: {{LISTA_DE_PLANES}} Enlaces de la app: {{APP_LINKS}}', [SalesIntents::TOOL_APP_LINKS_SEND], false, 3],
        ];
    }

    #[DataProvider('drafts')]
    public function test_el_check_el_laboratorio_y_el_commit_deciden_sobre_el_original(string $raw, array $tools, bool $rejected, int $attempt): void
    {
        $m = $this->entrante(self::PANORAMA);
        $decide = $this->postJson('/api/internal/marketing/ai/decide', [
            'conversation_id' => $this->conversation->id, 'message_id' => $m->id,
            'prompt_contract' => 'ultron-prompts/1', 'generation_contract' => 'ultron-list-turn/1',
        ], $this->headers())->assertOk()->json();
        $token = $decide['decide_token'];
        $turn = $this->turnoDe($m, $token);
        $this->assertSame([9, 1], [$turn['sp']['k'], $turn['sp']['o']]);
        $draft = ['reply_draft' => $raw, 'intent' => SalesIntents::PRICING_QUESTION, 'recommended_plan_id' => null, 'tools_requested' => $tools];
        $realCheck = $this->postJson('/api/internal/marketing/ai/check', [
            'conversation_id' => $m->conversation_id, 'message_id' => $m->id, 'decide_token' => $token,
            'attempt' => $attempt, 'draft' => $draft,
        ], $this->headers())->assertOk()->json();
        $lab = app(StudioLabEngineCheck::class);
        $this->assertSame($realCheck, $lab->check($turn, $attempt, $draft, 0));
        $codes = array_column($realCheck['defects'], 'code');
        $this->assertSame($rejected, in_array('incomplete_ending', $codes, true));
        if ($rejected) {
            $this->assertFalse($realCheck['pass']);
            $ending = array_values(array_filter($realCheck['defects'], fn ($d) => $d['code'] === 'incomplete_ending'))[0];
            $this->assertSame('naturalness', $ending['issue']);
            $this->assertStringContainsString('Objetivo orientativo', $realCheck['notes']);
            $this->assertLessThanOrEqual(500, mb_strlen($realCheck['notes']));
        }
        $critic = ['verdict' => 'pass', 'attempt' => $attempt, 'score' => 0.9, 'notes' => '', 'issues' => [], 'hard_fail' => null];
        $prediction = $lab->predict($turn, ['reply_draft' => $raw, 'recommended_plan_id' => null, 'critic' => $critic], $draft);
        $this->assertSame($rejected ? 'fallback' : 'model', $prediction['origin']);
        $this->assertSame($rejected ? 'incomplete_ending' : null, $prediction['cause']);
        $this->assertFalse($prediction['trimmed']);
        $r = $this->postJson('/api/internal/marketing/ai/commit', [
            'source_type' => 'inbound_message', 'source_event_id' => $m->id, 'idempotency_key' => $m->meta_message_id,
            'conversation_id' => $this->conversation->id, 'decide_token' => $token,
            'proposal' => $draft + ['strategy_goal' => 'resolve_objection', 'next_state' => 'GOAL_DISCOVERY',
                'main_barrier' => null, 'next_best_action' => 'answer', 'confidence' => 0.9],
            'critic' => $critic,
        ], $this->headers());
        $this->assertContains($r->status(), [200, 201], $r->getContent());
        $action = MarketingAiAction::query()->where('conversation_id', $this->conversation->id)->latest('id')->firstOrFail();
        $meta = $action->metadata;
        $origin = UltronReplyOrigin::classify($meta, (string) $action->action_type);
        $this->assertSame($prediction['origin'], $origin['origin']);
        if ($rejected) {
            $this->assertSame($raw, $meta['discarded_draft'], 'No reparación ni recorte del original');
            $this->assertSame('incomplete_ending', $meta['recovery']['reason']);
            $this->assertSame('recovery', $origin['fallback_reason']);
            $this->assertSame('incomplete_ending', $origin['recovery_reason']);
            $this->assertContains('incomplete_ending', $meta['discarded_draft_check']['codes']);
            $this->assertSame('pass', $meta['critic']['verdict'], 'No falsear el veredicto del modelo');
            $this->assertStringNotContainsString('¿Le gustaría que le ayude a ver,', (string) $r->json('reply_final'));
            if ($tools !== []) {
                $this->assertSame($tools, $meta['tools_not_run_on_fallback']);
            }
        } else {
            $this->assertArrayNotHasKey('fallback_mode', $meta);
            $this->assertTrue($prediction['withinCap']);
        }
        Http::assertNothingSent();
    }

    private function turnoDe(MarketingMessage $m, string $token): array
    {
        $firmado = app(UltronDecideToken::class)->peek($token, (int) $m->conversation_id, (int) $m->id);
        $this->assertTrue($firmado['valid']);
        $conversacion = $this->conversation->fresh();
        $memoria = app(ConversationMemoryService::class);
        $leida = $memoria->load($conversacion);

        return [
            'sp' => $firmado['extra']['sp'],
            'po' => $firmado['extra']['po'] ?? [],
            'catalog' => app(MarketingKnowledgeBaseService::class)->activePlans(),
            'inbound' => (string) $m->body,
            'phase' => app(CommercialPhaseMachine::class)->normalize($conversacion->commercial_phase),
            'memory' => $leida,
            'resolution' => app(ReferenceResolver::class)->resolve((string) $m->body, $leida, $memoria->sellablePlansForMemory()),
        ];
    }

    private function entrante(string $texto): MarketingMessage
    {
        return MarketingMessage::create([
            'conversation_id' => $this->conversation->id,
            'direction' => MarketingMessage::DIRECTION_INBOUND,
            'sender_type' => MarketingMessage::SENDER_LEAD,
            'body' => $texto, 'meta_message_id' => 'wamid.lab.'.(++$this->mundo).'.'.uniqid(), 'status' => 'received',
        ]);
    }

    /** @return array<string,string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.self::SECRET];
    }
}
