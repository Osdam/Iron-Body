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
use App\Services\Marketing\Ultron\UltronListedPriceDenial;
use App\Services\Marketing\Ultron\UltronReplyEnding;
use App\Services\Marketing\Ultron\UltronReplyOrigin;
use App\Services\UltronStudio\StudioLabEngineCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;
use Tests\Unit\Marketing\Ultron\Pt17MedicionC97;

/**
 * PT-17, revisión `.8` · c9: el original que niega dar precios junto a la
 * lista que los muestra, o que acaba en una palabra sin cierre, no sale ni
 * con PASS del tercer revisor. `ai/check`, su espejo del laboratorio y el
 * commit deciden lo mismo sobre el ORIGINAL firmado, con los borradores reales
 * de la medición de la `.7` ({@see Pt17MedicionC97}).
 *
 * Mismo andamio que {@see UltronIncompleteEndingFlowTest}, la prueba de la
 * regla hermana.
 */
class UltronListedPriceDeniedFlowTest extends TestCase
{
    use PromptPublications;
    use RefreshDatabase;

    private const SECRET = 'test-internal-secret';

    private const VERSION = 'c0000000-0000-4000-8000-0000000000c8';

    /** El catálogo vendible de producción (el de `UltronCheckEndpointTest`). */
    private const CATALOGO = [
        [25, 'PLAN DÍA', 10000, 1], [2, 'Plan Semana', 45000, 7], [3, 'Plan Valera', 65000, 30], [4, 'Plan Mensual', 80000, 30],
        [5, 'Trimestre', 210000, 90], [6, 'Semestre', 390000, 180], [7, 'Anualidad', 624000, 365], [8, 'Élite', 180000, 30],
        [9, 'Pro', 499000, 90], [10, 'Prime', 950000, 180], [11, 'Evolution', 1800000, 365], [14, 'PROMO X4', 75000, 30],
        [16, 'INGRESO EMPLEADOS', 1, 360],
    ];

    private const HORARIO = '¿Cuál es el horario de atención entre semana?';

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

    /**
     * [el original, los dos códigos que debe dar `ai/check`, la causa del
     * respaldo (o null si sale el texto del modelo), el motivo del detector
     * que anota la fila, una frase del original que no puede salir, el intento].
     *
     * @return array<string,array{string,list<string>,?string,?string,?string,int}>
     */
    public static function drafts(): array
    {
        $b = Pt17MedicionC97::BORRADORES;

        return [
            // Caso 14: cierra bien y niega. La `.7` lo envió como respuesta válida.
            'niega con cierre completo, tercer intento con PASS' => [$b[21]['texto'], ['listed_price_denied'], 'listed_price_denied', 'price_withheld', 'no puedo compartir los precios', 3],
            // Caso 19 (final): cierra bien y remite a la app y al gimnasio.
            'remite a la app, primer intento' => [$b[27]['texto'], ['listed_price_denied'], 'listed_price_denied', 'price_redirected', 'puede consultar nuestra app', 1],
            // Caso 2: «En este mensaje no incluyo precios específicos».
            'este mensaje no los incluye, segundo intento' => [$b[1]['texto'], ['listed_price_denied'], 'listed_price_denied', 'price_withheld', 'no incluyo precios', 2],
            // Caso 3: cortado en una palabra Y niega. Gana el cierre, que va primero; `ai/check` dice los dos.
            'cortado y niega: los dos códigos, el respaldo por el cierre' => [$b[2]['texto'], ['incomplete_ending', 'listed_price_denied'], 'incomplete_ending', 'unterminated_sentence', 'no podemos brindar cifras', 3],
            // Escribe a mano el nombre de un plan (defecto de la lista) Y niega, con cierre completo. `ai/check` dice
            // primero la lista; el commit veta antes por el precio, y la predicción del laboratorio tiene que decir lo
            // mismo que el commit, no el primer código de la comprobación.
            'nombre a mano y niega: la causa es el precio, como en el commit' => ['Estos son los planes: {{LISTA_DE_PLANES}}. El Plan Mensual es el más pedido. No puedo compartir los precios por este medio.', ['plans_overview', 'listed_price_denied'], 'listed_price_denied', 'price_withheld', 'No puedo compartir los precios', 3],
            // Cortado en una palabra sin negar nada: la regla nueva del cierre, sola.
            'cortado en una palabra, sin negar' => ['Estos son los planes: {{LISTA_DE_PLANES}}. Cada uno tiene su precio y con gusto puedo orientarle si me comenta su objetivo', ['incomplete_ending'], 'incomplete_ending', 'unterminated_sentence', 'si me comenta su objetivo', 3],
            // Caso 22: «Los precios de la mensualidad varían según el plan seleccionado.» No niega ni remite.
            'los precios varían: sale el texto del modelo' => [$b[30]['texto'], [], null, null, null, 3],
            // Caso 5 (final): «su precio varía según el plan elegido».
            'su precio varía: sale el texto del modelo' => [$b[6]['texto'], [], null, null, null, 2],
        ];
    }

    /** @param list<string> $expectedCodes */
    #[DataProvider('drafts')]
    public function test_el_check_el_laboratorio_y_el_commit_deciden_sobre_el_original(string $raw, array $expectedCodes, ?string $cause, ?string $reason, ?string $forbidden, int $attempt): void
    {
        $this->assertSame($raw, trim($raw), 'El borde HTTP recorta los textos: aquí solo van originales sin espacios en los extremos.');
        $m = $this->entrante(Pt17MedicionC97::PREGUNTA_PRINCIPAL);
        $decide = $this->postJson('/api/internal/marketing/ai/decide', [
            'conversation_id' => $this->conversation->id, 'message_id' => $m->id,
            'prompt_contract' => 'ultron-prompts/1', 'generation_contract' => 'ultron-list-turn/1',
        ], $this->headers())->assertOk()->json();
        $token = $decide['decide_token'];
        $turn = $this->turnoDe($m, $token);
        $this->assertSame([9, 1], [$turn['sp']['k'], $turn['sp']['o']]);
        $this->assertSame([3, 4, 8], $turn['po'], 'la lista firmada de la medición: Plan Valera, Plan Mensual y Élite');

        $draft = ['reply_draft' => $raw, 'intent' => SalesIntents::PRICING_QUESTION, 'recommended_plan_id' => null, 'tools_requested' => []];
        $realCheck = $this->postJson('/api/internal/marketing/ai/check', [
            'conversation_id' => $m->conversation_id, 'message_id' => $m->id, 'decide_token' => $token,
            'attempt' => $attempt, 'draft' => $draft,
        ], $this->headers())->assertOk()->json();
        $lab = app(StudioLabEngineCheck::class);
        $this->assertSame($realCheck, $lab->check($turn, $attempt, $draft, 0), 'el espejo del laboratorio da lo mismo que el servidor real');
        $this->assertSame($expectedCodes, array_column($realCheck['defects'], 'code'));
        $this->assertSame($expectedCodes === [], $realCheck['pass']);
        if (in_array('listed_price_denied', $expectedCodes, true)) {
            $defect = array_values(array_filter($realCheck['defects'], fn ($d) => $d['code'] === 'listed_price_denied'))[0];
            $this->assertSame([null, 'relevance'], [$defect['detail'], $defect['issue']]);
            $this->assertContains('relevance', $realCheck['issues']);
            $this->assertStringContainsString('PRECIO NEGADO: la lista ya muestra el precio de cada plan. No digas que no puedes darlo ni remitas a otro canal.', $realCheck['notes']);
        }
        if (in_array('incomplete_ending', $expectedCodes, true)) {
            // La nota del cierre es la de la revisión `.7`, sin frases nuevas.
            $this->assertStringContainsString('CIERRE INCOMPLETO: reescribe entero sin reparar. {{LISTA_DE_PLANES}} una vez.', $realCheck['notes']);
        }
        if ($expectedCodes !== []) {
            // El presupuesto de la lista, una vez: en la nota del único defecto o en la del primero de los dos.
            $this->assertSame(1, substr_count($realCheck['notes'], 'Limite 320; lista 75; prosa maximo 245/199 sin/con APP.'));
            $this->assertLessThanOrEqual(500, mb_strlen($realCheck['notes']));
            $this->assertSame($attempt < 3, $realCheck['rewrite'], 'se pide reescribir mientras queden intentos');
        }

        $critic = ['verdict' => 'pass', 'attempt' => $attempt, 'score' => 0.9, 'notes' => '', 'issues' => [], 'hard_fail' => null];
        $prediction = $lab->predict($turn, ['reply_draft' => $raw, 'recommended_plan_id' => null, 'critic' => $critic], $draft);
        $this->assertSame($cause === null ? 'model' : 'fallback', $prediction['origin']);
        $this->assertSame($cause, $prediction['cause']);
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
        $this->assertSame($prediction['origin'], $origin['origin'], 'la predicción del laboratorio coincide con lo que hace el commit');
        $final = (string) $r->json('reply_final');
        if ($cause !== null) {
            $this->assertSame($raw, $meta['discarded_draft'], 'No reparación ni recorte del original');
            $this->assertSame($cause, $meta['recovery']['reason']);
            $this->assertSame(['code' => $cause, 'reason' => $reason], $meta['quality']);
            $this->assertSame('recovery', $origin['fallback_reason']);
            $this->assertSame($cause, $origin['recovery_reason']);
            $this->assertSame([$cause], $meta['risk_flags'], 'la bandera de la fila es el código del veto');
            $this->assertSame($cause, $action->reason);
            foreach ($expectedCodes as $code) {
                // `código` o `código/detalle` (la lista lleva su detalle).
                $this->assertNotSame([], array_filter($meta['discarded_draft_check']['codes'], fn (string $c): bool => $c === $code || str_starts_with($c, $code.'/')), $code);
            }
            $this->assertSame('pass', $meta['critic']['verdict'], 'No falsear el veredicto del modelo');
            $this->assertStringNotContainsString($forbidden, $final, 'el original no sale');
            // Lo que sale es la lista fija del servidor, con sus precios: a quien pregunta el precio se le da.
            $this->assertSame('Claro. Algunos planes de un mes: Plan Valera, $65.000 COP; Plan Mensual, $80.000 COP; Élite, $180.000 COP. También hay planes por día, por semana y de varios meses. ¿Sobre cuál amplío la información?', $final);
            $this->assertSame('SAFE_CURATED_REPLY', $meta['fallback_mode']);
        } else {
            $this->assertArrayNotHasKey('fallback_mode', $meta);
            $this->assertArrayNotHasKey('quality', $meta);
            $this->assertTrue($prediction['withinCap']);
            $this->assertStringContainsString(Pt17MedicionC97::LISTA_OFICIAL, $final, 'el texto del modelo, con la lista oficial en su ranura');
            $this->assertSame(str_replace('{{LISTA_DE_PLANES}}', Pt17MedicionC97::LISTA_OFICIAL, $raw), $final);
        }
        Http::assertNothingSent();
    }

    /**
     * Cualquier otro turno conserva sus reglas: sin la lista firmada (aquí,
     * una pregunta por el horario) no hay lista oficial al lado, así que
     * mandar a la app por los precios no contradice nada y esta regla no mira.
     * Tampoco la del cierre: el texto acaba en una palabra y sale igual.
     */
    public function test_en_un_turno_sin_la_lista_firmada_ninguna_de_las_dos_reglas_se_aplica(): void
    {
        $raw = 'Con gusto. Abrimos de lunes a viernes de 5:00 a. m. a 10:00 p. m. Para conocer los precios, puede consultar nuestra app';
        // La premisa, a la vista: junto a la lista firmada este mismo borrador caería por las dos reglas. Sin ella la prueba pasaría sin probar nada.
        $this->assertSame(UltronListedPriceDenial::PRICE_REDIRECTED, UltronListedPriceDenial::defect($raw));
        $this->assertSame(UltronReplyEnding::UNTERMINATED_SENTENCE, UltronReplyEnding::defect($raw));
        $m = $this->entrante(self::HORARIO);
        $decide = $this->postJson('/api/internal/marketing/ai/decide', [
            'conversation_id' => $this->conversation->id, 'message_id' => $m->id,
            'prompt_contract' => 'ultron-prompts/1', 'generation_contract' => 'ultron-list-turn/1',
        ], $this->headers())->assertOk()->json();
        $token = $decide['decide_token'];
        $turn = $this->turnoDe($m, $token);
        $this->assertSame([9, 1], [$turn['sp']['k'], $turn['sp']['o']], 'la misma versión del Studio y el mismo compilador');
        $this->assertSame([], $turn['po'], 'no es un turno de lista: nada firmado');

        $draft = ['reply_draft' => $raw, 'intent' => SalesIntents::SCHEDULE_QUESTION, 'recommended_plan_id' => null, 'tools_requested' => []];
        $realCheck = $this->postJson('/api/internal/marketing/ai/check', [
            'conversation_id' => $m->conversation_id, 'message_id' => $m->id, 'decide_token' => $token,
            'attempt' => 3, 'draft' => $draft,
        ], $this->headers())->assertOk()->json();
        $lab = app(StudioLabEngineCheck::class);
        $this->assertSame($realCheck, $lab->check($turn, 3, $draft, 0));
        $codes = array_column($realCheck['defects'], 'code');
        $this->assertNotContains('listed_price_denied', $codes);
        $this->assertNotContains('incomplete_ending', $codes);

        $critic = ['verdict' => 'pass', 'attempt' => 3, 'score' => 0.9, 'notes' => '', 'issues' => [], 'hard_fail' => null];
        $prediction = $lab->predict($turn, ['reply_draft' => $raw, 'recommended_plan_id' => null, 'critic' => $critic], $draft);
        $this->assertNotContains($prediction['cause'], ['listed_price_denied', 'incomplete_ending']);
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
        $this->assertNotContains($meta['recovery']['reason'] ?? null, ['listed_price_denied', 'incomplete_ending']);
        $this->assertNotContains('listed_price_denied', (array) ($meta['risk_flags'] ?? []));
        $this->assertNotContains('incomplete_ending', (array) ($meta['risk_flags'] ?? []));
        $this->assertSame($prediction['origin'], UltronReplyOrigin::classify($meta, (string) $action->action_type)['origin']);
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
