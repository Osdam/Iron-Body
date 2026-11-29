<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\CommercialPhaseMachine;
use App\Services\Marketing\Ultron\ConversationMemoryService;
use App\Services\Marketing\Ultron\ReferenceResolver;
use App\Services\Marketing\Ultron\UltronCommercialCatalog;
use App\Services\Marketing\Ultron\UltronDecideToken;
use App\Services\Marketing\Ultron\UltronDraftCheck;
use App\Services\UltronStudio\StudioLabEngineCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;

/** Simulated candidates and actual local endpoints; never model acceptance. */
final class UltronIndividualPlanBindingTest extends TestCase
{
    use PromptPublications;
    use RefreshDatabase;

    private const HEADERS = ['Authorization' => 'Bearer synthetic-binding-secret'];

    private MarketingConversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32)),
            'automation.internal_secret' => 'synthetic-binding-secret', 'marketing.ultron.enabled' => true,
            'meta.enabled' => false, 'marketing.ai.driver' => 'fake', 'marketing.ai.enabled' => true,
            'marketing.inbound.auto_analyze' => false, 'marketing.ultron.payment_links_enabled' => false,
            'marketing.ultron.studio_config' => 'canary', 'marketing.ultron.studio_prompts' => 'canary',
            'automation.rate_limits.marketing_ai' => 100000]);
        Http::preventStrayRequests();
        Http::fake();
        foreach ([[101, 'Plan Base Sintético', 40000, false], [102, 'Plan Clases Sintético', 60000, true]] as $i => [$id, $name, $price, $classes]) {
            (new Plan)->forceFill(['id' => $id, 'name' => $name, 'price' => $price, 'duration_days' => 30,
                'active' => true, 'sellable' => true, 'is_recommended' => false, 'sort_order' => $i,
                'features' => ['classes' => $classes], 'benefits' => '["Acceso al gimnasio"]'])->save();
        }
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3000000001',
            'name' => 'Synthetic binding', 'status' => MarketingLead::STATUS_NEW]);
        $this->conversation = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp',
            'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false]);
        config(['marketing.ultron.canary_conversation_id' => $this->conversation->id]);
        $this->publicaEntrada('ultron-engine-config/2', self::parteV2('d0000000-0000-4000-8000-0000000000c9',
            ['persona.tone' => 'profesional', 'persona.maxChars' => 200]), null);
    }

    private function turn(string $text = '¿Cuánto cuesta entrenar?'): array
    {
        $message = MarketingMessage::create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound',
            'sender_type' => 'lead', 'body' => $text, 'meta_message_id' => 'wamid.synthetic.binding']);
        $decide = $this->postJson('/api/internal/marketing/ai/decide', ['conversation_id' => $this->conversation->id,
            'message_id' => $message->id, 'prompt_contract' => 'ultron-prompts/1', 'generation_contract' => 'ultron-list-turn/1'], self::HEADERS)->assertOk()->json();
        $signed = app(UltronDecideToken::class)->peek($decide['decide_token'], $this->conversation->id, $message->id)['extra'];
        $snapshot = app(UltronCommercialCatalog::class)->capture();
        $this->assertSame([], $signed['po'] ?? []);
        $memoryService = app(ConversationMemoryService::class);
        $memory = $memoryService->load($this->conversation->fresh());
        $turn = ['sp' => $signed['sp'], 'po' => [], 'cc' => $signed['cc'], 'catalog' => $snapshot['plans'],
            'inbound' => $text, 'memory' => $memory,
            'phase' => app(CommercialPhaseMachine::class)->normalize($this->conversation->commercial_phase),
            'resolution' => app(ReferenceResolver::class)->resolve($text, $memory, $snapshot['plans'])];

        return [$message, $decide, $turn];
    }

    private static function draft(string $raw, ?int $planId): array
    {
        return ['reply_draft' => $raw, 'intent' => 'pricing_question', 'recommended_plan_id' => $planId, 'tools_requested' => []];
    }

    public static function unbound(): array
    {
        return [['La tarifa es {{PLAN_PRICE}}', null, 'plan_required_for_placeholder'],
            ['La opción es {{PLAN_NAME}}', null, 'plan_required_for_placeholder'],
            ['La vigencia es {{PLAN_DURATION}}', null, 'plan_required_for_placeholder'],
            ['La tarifa es {{PLAN_PRICE}}', 999, 'plan_not_found']];
    }

    #[DataProvider('unbound')]
    public function test_unbound_individual_markers_are_not_deliverable_model_results(string $raw, ?int $id, string $commitCode): void
    {
        [$message, $decide, $turn] = $this->turn();
        $draft = self::draft($raw, $id);
        $check = $this->postJson('/api/internal/marketing/ai/check', ['conversation_id' => $this->conversation->id,
            'message_id' => $message->id, 'decide_token' => $decide['decide_token'], 'attempt' => 1, 'draft' => $draft], self::HEADERS)->assertOk()->json();
        $this->assertFalse($check['pass']);
        $this->assertContains('unsupported_commercial_claim', array_column($check['defects'], 'code'));
        $this->assertSame($check, app(StudioLabEngineCheck::class)->check($turn, 1, $draft, $check['budget']['elapsed_s']));
        $critic = ['verdict' => 'pass', 'attempt' => 3, 'score' => .9, 'notes' => '', 'issues' => [], 'hard_fail' => null];
        $prediction = app(StudioLabEngineCheck::class)->predict($turn, $draft + ['critic' => $critic], $draft);
        $this->assertSame('fallback', $prediction['origin'], 'Non-deliverable prediction, not evidence that a fallback was actually sent.');
        $this->assertContains('unsupported_commercial_claim', $prediction['codes']);
        $this->assertSame($raw, app(StudioLabEngineCheck::class)->judgeText($turn, $raw, $draft, $id));
        $this->postJson('/api/internal/marketing/ai/commit', ['conversation_id' => $this->conversation->id,
            'source_type' => 'inbound_message', 'source_event_id' => $message->id, 'idempotency_key' => $message->meta_message_id,
            'decide_token' => $decide['decide_token'], 'proposal' => $draft + ['strategy_goal' => 'resolve_objection',
                'next_state' => 'GOAL_DISCOVERY', 'main_barrier' => null, 'next_best_action' => 'answer', 'confidence' => .9],
            'critic' => $critic], self::HEADERS)->assertStatus(422)->assertJsonPath('code', $commitCode);
        $this->assertSame(0, MarketingAiAction::count());
        $this->assertSame(0, MarketingMessage::where('direction', 'outbound')->count());
        Http::assertNothingSent();
    }

    public function test_bound_quote_uses_one_capture_without_a_second_live_plan_or_default_query(): void
    {
        [$message, , $turn] = $this->turn('¿Cuánto cuesta el Plan Clases Sintético?');
        $raw = '{{PLAN_NAME}}: {{PLAN_PRICE}}, {{PLAN_DURATION}}';
        $draft = self::draft($raw, 102);
        $planQueries = [];
        DB::listen(function ($query) use (&$planQueries): void {
            if (preg_match('/\bfrom\s+["`]?plans["`]?\b/i', $query->sql)) {
                $planQueries[] = $query->sql;
            }
        });
        $inspection = app(UltronDraftCheck::class)->inspect($this->conversation->id, $message->id, $turn['sp'], [], $draft, $turn['cc']);
        $this->assertCount(1, $planQueries, 'One capture; individual price/name must come from those same rows.');
        $this->assertSame([], $inspection['defects']);
        $lab = app(StudioLabEngineCheck::class);
        $rendered = $lab->judgeText($turn, $raw, $draft, 102);
        $this->assertStringContainsString('Plan Clases Sintético: $60.000 COP', $rendered);
        $this->assertStringNotContainsString('$40.000', $rendered);
        $this->assertSame(mb_strlen($rendered), $inspection['length']);
        Plan::query()->whereKey(102)->update(['price' => 99999, 'name' => 'Nombre posterior sintético']);
        $this->assertSame($rendered, $lab->judgeText($turn, $raw, $draft, 102), 'Historical rendered evidence retains its captured values.');
        $this->assertSame('catalog_changed', $lab->check($turn, 1, $draft, 0)['defects'][0]['code']);
        Http::assertNothingSent();
    }

    public function test_historical_c8_and_c9_without_cc_keep_their_original_default_rendering(): void
    {
        [$message, , $turn] = $this->turn();
        unset($turn['cc']);
        foreach ([8, 9] as $compiler) {
            $turn['sp']['k'] = $compiler;
            $raw = 'La tarifa es {{PLAN_PRICE}}';
            $rendered = app(StudioLabEngineCheck::class)->judgeText($turn, $raw, self::draft($raw, null), null);
            $this->assertSame('La tarifa es $40.000 COP', $rendered);
            $inspection = app(UltronDraftCheck::class)->inspect($this->conversation->id, $message->id, $turn['sp'], [], self::draft($raw, null));
            $this->assertSame(mb_strlen($rendered), $inspection['length']);
            $this->assertNotContains('unsupported_commercial_claim', array_column($inspection['defects'], 'code'));
        }
        Http::assertNothingSent();
    }

    public function test_app_only_and_answers_without_individual_markers_do_not_require_a_plan(): void
    {
        [, , $turn] = $this->turn();
        foreach (['Enlaces de descarga: {{APP_LINKS}}', 'Puede consultar los planes disponibles.'] as $raw) {
            $this->assertNull(UltronDraftCheck::individualPlanDefect($raw, null, $turn['sp'], $turn['cc'], $turn['catalog']));
        }
        Http::assertNothingSent();
    }
}
