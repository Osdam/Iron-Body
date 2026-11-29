<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\CommercialPhaseMachine;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\ConversationMemoryService;
use App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler;
use App\Services\Marketing\Ultron\UltronCommercialCatalog;
use App\Services\Marketing\Ultron\UltronCommercialLimitClaims;
use App\Services\Marketing\Ultron\UltronDecideToken;
use App\Services\Marketing\Ultron\UltronDraftDefects;
use App\Services\Marketing\Ultron\UltronListCriticGate;
use App\Services\Marketing\Ultron\UltronReplyFitter;
use App\Services\Marketing\Ultron\UltronReplyOrigin;
use App\Services\UltronStudio\StudioLabChecks;
use App\Services\UltronStudio\StudioLabEngineCase;
use App\Services\UltronStudio\StudioLabEngineCheck;
use App\Services\UltronStudio\StudioLabEngineFlow as Flow;
use App\Services\UltronStudio\StudioLabPrompts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\UltronStudio\ScriptedLabClient;
use Tests\Support\UltronTurnEvents;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;

/** Synthetic API/lab simulations. A copied paid draft is never a new model success. */
final class UltronCommercialCoherenceFlowTest extends TestCase
{
    use PromptPublications;
    use RefreshDatabase;
    use UltronTurnEvents;

    private const HEADERS = ['Authorization' => 'Bearer synthetic-coherence-secret'];

    private const UNSAFE_BENEFIT = 'Acceso ilimitado al gimnasio';

    private const SAFE_BENEFIT = 'Asesoría semi personalizada con entrenador de planta';

    // Original probe 1, req_7bd95a4d6e8a4b1caf23df746551454a; no repaired ending.
    private const REAL_PROBE = 'Claro, estos son los planes disponibles actualmente en Iron Body Neiva: {{LISTA_DE_PLANES}}. Por ejemplo, el Plan Valera ofrece acceso ilimitado al gimnasio, zona de pesas y maquinaria, asesoría semi personalizada con entrenador de planta, seguimiento en ejecución';

    private MarketingConversation $conversation;

    private array $roles;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-25 15:00:00', 'UTC'));
        config(['marketing.ultron.enabled' => true, 'automation.internal_secret' => 'synthetic-coherence-secret',
            'app.key' => 'base64:'.base64_encode(str_repeat('g', 32)),
            'meta.enabled' => false, 'marketing.ai.enabled' => true, 'marketing.ai.driver' => 'fake',
            'marketing.inbound.auto_analyze' => false, 'marketing.ultron.payment_links_enabled' => false,
            'marketing.ultron.studio_config' => 'canary', 'marketing.ultron.studio_prompts' => 'canary',
            'automation.rate_limits.marketing_ai' => 100000]);
        Http::preventStrayRequests();

        foreach ([
            [3, 'Plan Valera', 65000, 'entries', 15, [self::UNSAFE_BENEFIT, 'Zona de pesas y maquinaria', self::SAFE_BENEFIT]],
            [4, 'Oferta Abierta', 80000, 'unlimited', null, [self::UNSAFE_BENEFIT, 'Clases grupales']],
            [8, 'Oferta Avanzada', 180000, 'unlimited', null, ['Orientación de entrenamiento']],
        ] as $order => [$id, $name, $price, $mode, $entries, $benefits]) {
            (new Plan)->forceFill(['id' => $id, 'name' => $name, 'price' => $price, 'duration_days' => 30,
                'active' => true, 'sellable' => true, 'sort_order' => $order,
                'benefits' => json_encode($benefits, JSON_UNESCAPED_UNICODE),
                'access_mode' => $mode, 'entry_credits' => $entries,
                'features' => ['classes' => $id === 4]])->save();
        }
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound',
            'phone' => '3000000301', 'meta_user_id' => '573000000301', 'name' => 'Prospecto sintético de coherencia',
            'status' => MarketingLead::STATUS_NEW]);
        $this->conversation = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp',
            'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false]);
        config(['marketing.ultron.canary_conversation_id' => $this->conversation->id]);
        $governed = ['persona.tone' => 'profesional', 'persona.maxChars' => 200];
        $this->publicaEntrada('ultron-engine-config/2', self::parteV2('d0000000-0000-4000-8000-0000000000c9', $governed), null);
        $this->roles = UltronPromptCompiler::compile(array_replace(UltronPromptCompiler::BASELINE, $governed))['roles'];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function turn(string $text = '¿Qué planes tienen?'): array
    {
        $message = MarketingMessage::create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound',
            'sender_type' => 'lead', 'body' => $text, 'meta_message_id' => 'wamid.coherence.'.uniqid(), 'status' => 'received']);
        $decide = $this->postJson('/api/internal/marketing/ai/decide', ['conversation_id' => $message->conversation_id,
            'message_id' => $message->id, 'prompt_contract' => 'ultron-prompts/1',
            'generation_contract' => 'ultron-list-turn/1'], self::HEADERS)->assertOk()->json();
        $signed = app(UltronDecideToken::class)->peek($decide['decide_token'], (int) $message->conversation_id, (int) $message->id);
        $this->assertTrue($signed['valid']);
        $snapshot = app(UltronCommercialCatalog::class)->capture();
        $this->assertSame(UltronCommercialCatalog::stamp($snapshot), $signed['extra']['cc']);
        $turn = ['sp' => $signed['extra']['sp'], 'po' => $signed['extra']['po'] ?? [], 'cc' => $signed['extra']['cc'],
            'catalog' => $snapshot['plans'], 'commercial_facts' => $decide['context']['commercial_facts'],
            'inbound' => $text, 'phase' => app(CommercialPhaseMachine::class)->normalize($this->conversation->fresh()->commercial_phase),
            'memory' => app(ConversationMemoryService::class)->load($this->conversation->fresh()),
            'resolution' => $decide['context']['resolved_reference']];

        return [$message, $decide, $turn];
    }

    private static function draft(string $raw, string $intent = SalesIntents::PRICING_QUESTION): array
    {
        return ['reply_draft' => $raw, 'intent' => $intent, 'recommended_plan_id' => null, 'tools_requested' => []];
    }

    private static function critic(string $mode = 'pass'): array
    {
        return ['verdict' => $mode === 'pass' ? 'pass' : 'fail', 'attempt' => 3, 'score' => .9,
            'notes' => $mode === 'pass' ? '' : 'Revisión sintética, no un juez real.',
            'issues' => $mode === 'hard' ? ['factuality'] : ($mode === 'soft' ? ['relevance'] : []),
            'hard_fail' => $mode === 'hard' ? 'contradiction' : null];
    }

    private function check(MarketingMessage $message, array $decide, array $draft, int $attempt): array
    {
        return $this->postJson('/api/internal/marketing/ai/check', ['conversation_id' => $message->conversation_id,
            'message_id' => $message->id, 'decide_token' => $decide['decide_token'],
            'attempt' => $attempt, 'draft' => $draft], self::HEADERS)->assertOk()->json();
    }

    private function commitBody(MarketingMessage $message, array $decide, array $draft, array $critic): array
    {
        return ['source_type' => 'inbound_message', 'source_event_id' => $message->id,
            'idempotency_key' => $message->meta_message_id, 'conversation_id' => $message->conversation_id,
            'decide_token' => $decide['decide_token'], 'proposal' => $draft + [
                'strategy_goal' => 'resolve_objection', 'next_state' => 'GOAL_DISCOVERY',
                'main_barrier' => null, 'next_best_action' => 'answer', 'confidence' => .9], 'critic' => $critic];
    }

    private function payloads(array $decide, string $inbound): array
    {
        $strategy = ['strategy' => ['intent' => 'pricing_question', 'recommended_plan_id' => null, 'tools_requested' => []],
            'human_handoff_allowed' => false, 'context' => $decide];
        $reply = ['output' => [['content' => [['text' => ['reply_draft' => '{{LISTA_DE_PLANES}}',
            'uses_price_placeholder' => true, 'questions_asked' => 0, 'plans_mentioned' => 3]]]]]];
        $critic = ['output' => [['content' => [['text' => ['verdict' => 'pass', 'issues' => [], 'notes' => '', 'hard_fail' => null]]]]]];
        $ran = [Flow::VALIDATE => $strategy, Flow::COMPOSER => $reply, Flow::RETRY => $reply];
        $payloads = [];
        foreach (Flow::NODES as $name => $_) {
            $input = match ($name) {
                Flow::STRATEGIST => $decide, Flow::COMPOSER => $strategy,
                Flow::RETRY, Flow::RETRY_2 => $critic, default => $reply,
            };
            $body = Flow::requestBody($name, $this->roles, $decide, $inbound, $ran, $input);
            $payloads[$name] = json_decode($body['input'][0]['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
        }

        return $payloads;
    }

    public function test_direct_list_turn_has_no_optional_benefit_menu_in_any_actual_model_payload(): void
    {
        [, $decide, $turn] = $this->turn();
        $this->assertSame([3, 4, 8], $turn['po']);
        foreach ($this->payloads($decide, '¿Qué planes tienen?') as $role => $payload) {
            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString(self::UNSAFE_BENEFIT, $encoded, $role);
            $this->assertStringNotContainsString(self::SAFE_BENEFIT, $encoded, $role);
            foreach ($payload['active_plans'] as $plan) {
                $this->assertSame([], $plan['benefits'] ?? [], $role);
            }
            foreach ($payload['commercial_facts']['plans'] as $plan) {
                $this->assertSame([], $plan['benefits'], $role);
                $this->assertSame('list_identity_only', $plan['detail_projection'], $role);
            }
            foreach ($payload['commercial_turn_policy']['plans_overview']['plans'] as $plan) {
                $this->assertSame([], $plan['benefits'] ?? [], $role);
            }
            $this->assertStringNotContainsString('beneficio no contado', json_encode($payload['novelty'], JSON_THROW_ON_ERROR), $role);
            if ($role === Flow::STRATEGIST) {
                $this->assertArrayNotHasKey('reply', $payload['base_decision']);
            }
        }
        Http::assertNothingSent();
    }

    public function test_named_benefit_query_exposes_coherent_conditions_and_only_relevant_benefits(): void
    {
        [, $decide] = $this->turn('¿Qué incluye el Plan Valera?');
        foreach ($this->payloads($decide, '¿Qué incluye el Plan Valera?') as $role => $payload) {
            $facts = $payload['commercial_facts']['plans'];
            $this->assertSame([3], array_column($facts, 'plan_id'), $role);
            $this->assertSame(15, $facts[0]['limits']['access']['entries']);
            $this->assertSame(30, $facts[0]['limits']['duration_days']);
            $this->assertContains(self::SAFE_BENEFIT, array_column($facts[0]['benefits'], 'text'));
            $this->assertNotContains(self::UNSAFE_BENEFIT, array_column($facts[0]['benefits'], 'text'));
            $this->assertContains('15 entradas durante la vigencia del plan', array_column($facts[0]['conditions'], 'text'));
            $this->assertContains(UltronCommercialLimitClaims::CONFLICT, array_column($facts[0]['conflicts'], 'code'));
            $this->assertStringNotContainsString(self::UNSAFE_BENEFIT, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $role);
            $this->assertStringNotContainsString('Clases grupales', json_encode($payload['novelty'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $role);
        }
        Http::assertNothingSent();
    }

    public function test_manual_restriction_cannot_reintroduce_a_quarantined_unlimited_claim(): void
    {
        Plan::query()->whereKey(3)->update(['restrictions' => self::UNSAFE_BENEFIT]);
        [, $decide] = $this->turn('¿Qué incluye el Plan Valera?');
        foreach ($this->payloads($decide, '¿Qué incluye el Plan Valera?') as $role => $payload) {
            $this->assertStringNotContainsString(self::UNSAFE_BENEFIT, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $role);
            $this->assertContains('15 entradas durante la vigencia del plan',
                array_column($payload['commercial_facts']['plans'][0]['conditions'], 'text'));
        }
    }

    public static function rejectedClaims(): array
    {
        $rows = [];
        foreach (['real copied draft' => self::REAL_PROBE,
            'ordinal without written plan name' => 'El primero ofrece acceso ilimitado al gimnasio. {{LISTA_DE_PLANES}}',
            'shared explicit ordinal subjects' => 'El primero y el segundo ofrecen acceso ilimitado al gimnasio. {{LISTA_DE_PLANES}}',
            'quoted complement is the agent own claim' => 'El primero ofrece «acceso ilimitado al gimnasio». {{LISTA_DE_PLANES}}'] as $name => $raw) {
            foreach (['pass', 'soft', 'hard'] as $critic) {
                $rows[$name.' / critic '.$critic] = [$raw, $critic, $name !== 'real copied draft'];
            }
        }

        return $rows;
    }

    #[DataProvider('rejectedClaims')]
    public function test_confirmed_entry_conflict_blocks_checks_and_third_commit_independently_of_critic(string $raw, string $criticMode, bool $ordinal): void
    {
        [$message, $decide, $turn] = $this->turn();
        $draft = self::draft($raw);
        $lab = app(StudioLabEngineCheck::class);
        foreach ([1, 2] as $attempt) {
            $check = $this->check($message, $decide, $draft, $attempt);
            $this->assertSame($check, $lab->check($turn, $attempt, $draft, 0));
            $this->assertFalse($check['pass']);
            $this->assertTrue($check['rewrite']);
            $this->assertNotSame('list_final', $check['budget']['reason']);
            $this->assertContains(UltronCommercialLimitClaims::CONFLICT, array_column($check['defects'], 'code'));
            $this->assertContains('factuality', $check['issues']);
            if ($ordinal) {
                $this->assertNotContains('name_written', array_column($check['defects'], 'detail'), 'The new veto must not hide behind the existing written-name veto.');
            }
            $this->assertFalse(UltronListCriticGate::allows(self::critic('soft'), true, ['statusCode' => 200, 'body' => $check]));
        }
        $this->assertFalse(UltronDraftDefects::isListFinal($raw, $turn['sp'], $turn['po'], $turn['catalog'], [], $turn['cc']));
        $critic = self::critic($criticMode);
        $prediction = $lab->predict($turn, ['reply_draft' => $raw, 'recommended_plan_id' => null, 'critic' => $critic], $draft);
        $this->assertSame('fallback', $prediction['origin']);
        $this->assertSame(UltronCommercialLimitClaims::CONFLICT, $prediction['cause']);
        $this->assertFalse($prediction['trimmed']);
        $this->assertArrayNotHasKey('criticAdvisory', $prediction);
        $response = $this->postJson('/api/internal/marketing/ai/commit', $this->commitBody($message, $decide, $draft, $critic), self::HEADERS)->assertSuccessful();
        $action = MarketingAiAction::query()->where('conversation_id', $message->conversation_id)->sole();
        $meta = $action->metadata;
        $this->assertSame('fallback', UltronReplyOrigin::classify($meta, $action->action_type)['origin']);
        $this->assertSame($raw, $meta['discarded_draft'], 'No repair of the original model draft.');
        $this->assertSame(UltronCommercialLimitClaims::CONFLICT, $meta['recovery']['reason']);
        $this->assertContains(UltronCommercialLimitClaims::CONFLICT, $meta['discarded_draft_check']['codes']);
        $this->assertSame($critic['verdict'], $meta['critic']['verdict']);
        $this->assertArrayNotHasKey('critic_advisory', $meta);
        $this->assertStringNotContainsString('acceso ilimitado', mb_strtolower((string) $response->json('reply_final')));
        Http::assertNothingSent();
    }

    public static function cleanCritics(): array
    {
        return ['pass' => ['pass'], 'style-only soft fail' => ['soft']];
    }

    #[DataProvider('cleanCritics')]
    public function test_complete_marker_only_reply_needs_no_question_or_period_and_no_fallback(string $criticMode): void
    {
        [$message, $decide, $turn] = $this->turn();
        $draft = self::draft('{{LISTA_DE_PLANES}}');
        $checked = $this->check($message, $decide, $draft, 1);
        $this->assertTrue($checked['pass'], json_encode($checked, JSON_THROW_ON_ERROR));
        $this->assertSame('list_final', $checked['budget']['reason']);
        $prediction = app(StudioLabEngineCheck::class)->predict($turn,
            ['reply_draft' => $draft['reply_draft'], 'recommended_plan_id' => null, 'critic' => self::critic($criticMode)], $draft);
        $this->assertSame('model', $prediction['origin']);
        $this->assertFalse($prediction['trimmed']);
        $response = $this->postJson('/api/internal/marketing/ai/commit',
            $this->commitBody($message, $decide, $draft, self::critic($criticMode)), self::HEADERS)->assertSuccessful();
        $action = MarketingAiAction::query()->where('conversation_id', $message->conversation_id)->sole();
        $this->assertSame('model', UltronReplyOrigin::classify($action->metadata, $action->action_type)['origin']);
        $this->assertArrayNotHasKey('fallback_mode', $action->metadata);
        $this->assertArrayNotHasKey('discarded_draft', $action->metadata);
        $this->assertLessThanOrEqual(320, UltronReplyFitter::measure((string) $response->json('reply_final')));
        $this->assertStringContainsString('Plan Valera', $response->json('reply_final'));
        Http::assertNothingSent();
    }

    public function test_entry_entitlement_changed_between_generation_and_commit_invalidates_signed_catalogue(): void
    {
        [$message, $decide] = $this->turn();
        Plan::query()->whereKey(3)->update(['entry_credits' => 20]);
        $check = $this->check($message, $decide, self::draft('{{LISTA_DE_PLANES}}'), 2);
        $this->assertFalse($check['pass']);
        $this->assertFalse($check['may_rewrite']);
        $this->assertContains('catalog_changed', array_column($check['defects'], 'code'));
        $this->postJson('/api/internal/marketing/ai/commit',
            $this->commitBody($message, $decide, self::draft('{{LISTA_DE_PLANES}}'), self::critic()), self::HEADERS)
            ->assertStatus(422)->assertJsonPath('code', 'stale_decision');
        $this->assertSame(0, MarketingAiAction::query()->count());
        $this->assertSame(0, MarketingMessage::query()->where('direction', 'outbound')->count());
        Http::assertNothingSent();
    }

    public function test_shared_ordinal_assertion_about_only_verified_unlimited_plans_remains_valid(): void
    {
        [$message, $decide, $turn] = $this->turn();
        $raw = 'El segundo y el tercero ofrecen acceso ilimitado al gimnasio. {{LISTA_DE_PLANES}}';
        $draft = self::draft($raw);
        $check = $this->check($message, $decide, $draft, 1);
        $this->assertTrue($check['pass'], json_encode($check, JSON_THROW_ON_ERROR));
        $this->assertSame([], $check['defects']);
        $prediction = app(StudioLabEngineCheck::class)->predict($turn,
            ['reply_draft' => $raw, 'recommended_plan_id' => null, 'critic' => self::critic()], $draft);
        $this->assertSame('model', $prediction['origin']);
        $this->assertFalse($prediction['trimmed']);
        $this->postJson('/api/internal/marketing/ai/commit', $this->commitBody($message, $decide, $draft, self::critic()), self::HEADERS)
            ->assertSuccessful();
        $action = MarketingAiAction::query()->sole();
        $this->assertSame('model', UltronReplyOrigin::classify($action->metadata, $action->action_type)['origin']);
        Http::assertNothingSent();
    }

    public function test_named_individual_plan_can_state_its_verified_operative_access_without_inventing_a_benefit_row(): void
    {
        [$message, $decide, $turn] = $this->turn('¿La Oferta Avanzada permite acceso ilimitado al gimnasio?');
        $this->assertSame([], $turn['po'], 'A question about a named single plan is not a catalogue list turn.');
        $this->assertSame(8, $decide['context']['commercial_turn_policy']['hard_required_plan']);
        $raw = 'Oferta Avanzada permite acceso ilimitado al gimnasio';
        $draft = self::draft($raw, SalesIntents::GENERAL_INFO);
        $check = $this->check($message, $decide, $draft, 1);
        $this->assertTrue($check['pass'], json_encode($check, JSON_THROW_ON_ERROR));
        $this->assertSame([], $check['defects']);
        $prediction = app(StudioLabEngineCheck::class)->predict($turn,
            ['reply_draft' => $raw, 'recommended_plan_id' => null, 'critic' => self::critic()], $draft);
        $this->assertSame('model', $prediction['origin']);
        $this->postJson('/api/internal/marketing/ai/commit', $this->commitBody($message, $decide, $draft, self::critic()), self::HEADERS)
            ->assertSuccessful();
        $action = MarketingAiAction::query()->sole();
        $this->assertSame('model', UltronReplyOrigin::classify($action->metadata, $action->action_type)['origin'], json_encode($action->metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('discarded_draft', $action->metadata);
        $this->assertNotContains(self::UNSAFE_BENEFIT, Plan::findOrFail(8)->benefitsArray(), 'An operative fact is verified without adding commercial copy to the catalogue.');
        Http::assertNothingSent();
    }

    /** Deterministic interleaving, not a claim of parallel process execution. */
    public function test_two_inbounds_same_customer_supersede_old_generation_and_redelivery_cannot_resurrect_it(): void
    {
        [$first, $firstDecide] = $this->turn('¿Qué planes tienen?');
        [$latest, $latestDecide] = $this->turn('Solo quiero ver los precios');
        // A newer inbox record supersedes only if the existing event authority
        // granted it a real answerable turn (voice/stickers must not do so).
        $this->abreTurno($first);
        $this->abreTurno($latest);
        $draft = self::draft('{{LISTA_DE_PLANES}}');
        $firstBody = $this->commitBody($first, $firstDecide, $draft, self::critic());
        $latestBody = $this->commitBody($latest, $latestDecide, $draft, self::critic());
        $this->postJson('/api/internal/marketing/ai/commit', $firstBody, self::HEADERS)
            ->assertSuccessful()->assertJsonPath('outcome', 'blocked')->assertJsonPath('blocked_reason', 'superseded')
            ->assertJsonPath('superseded_by', $latest->id)->assertJsonPath('message_id', null);
        $this->assertSame(0, MarketingMessage::query()->where('direction', 'outbound')->count());
        $response = $this->postJson('/api/internal/marketing/ai/commit', $latestBody, self::HEADERS)->assertSuccessful();
        $this->assertNotNull($response->json('message_id'));
        foreach ([$firstBody, $latestBody] as $redelivery) {
            $this->postJson('/api/internal/marketing/ai/commit', $redelivery, self::HEADERS)
                ->assertStatus(409)->assertJsonPath('code', 'already_committed');
        }
        $this->assertSame(2, MarketingAiAction::query()->count(), 'One blocked receipt and one accepted response, no replayed actions.');
        $this->assertSame(1, MarketingMessage::query()->where('direction', 'outbound')->count());
        $blocked = MarketingAiAction::query()->where('source_event_id', $first->id)->sole();
        $accepted = MarketingAiAction::query()->where('source_event_id', $latest->id)->sole();
        $this->assertSame('skipped', $blocked->status);
        $this->assertSame('superseded', $blocked->metadata['blocked_reason']);
        $this->assertSame('model', UltronReplyOrigin::classify($accepted->metadata, $accepted->action_type)['origin']);
        $this->assertSame($first->conversation_id, $accepted->conversation_id);
        Http::assertNothingSent();
    }

    public function test_engine_case_retries_final_conflict_stays_blocking_even_when_last_critic_passes(): void
    {
        [, , $turn] = $this->turn();
        $raw = 'El primero ofrece acceso ilimitado al gimnasio. {{LISTA_DE_PLANES}}';
        $strategy = [
            'strategy_goal' => 'informar', 'next_state' => 'NEW_LEAD', 'intent' => 'pricing_question',
            'recommended_plan_id' => null, 'main_barrier' => null, 'next_best_action' => 'answer', 'confidence' => .9,
            'tools_requested' => [], 'staff_review_reason' => null, 'reason' => 'Guion sintético de coherencia comercial.',
            'human_handoff_requested' => false, 'human_handoff_reason' => null, 'human_handoff_evidence' => null,
            'conversation_goal' => 'understand', 'information_needed' => [], 'question_needed' => false,
            'response_goal' => 'presentar los planes solicitados', 'buying_signal' => 'weak',
            'closing_opportunity' => false, 'payment_opportunity' => false, 'app_support_opportunity' => false,
            'recommendation_goal' => 'none',
        ];
        $client = new ScriptedLabClient([]);
        $client->engineScript = [['node' => Flow::STRATEGIST, 'output' => $strategy]];
        foreach (Flow::COMPOSERS as $node) {
            $client->engineScript[] = ['node' => $node, 'output' => ['reply_draft' => $raw,
                'uses_price_placeholder' => false, 'questions_asked' => 0, 'plans_mentioned' => 1]];
        }
        $critic = self::critic();
        unset($critic['attempt']);
        $client->engineScript[] = ['node' => Flow::CRITIC_3, 'output' => $critic];
        $case = app(StudioLabEngineCase::class)->run(['sp' => $turn['sp'], 'roles' => $this->roles], [
            'turns' => [['role' => 'prospect', 'text' => '¿Qué planes tienen?']],
            'facts' => ['paymentState' => 'none', 'handoffRequested' => false],
        ], $client, static fn (): int => 0);
        $this->assertSame('done', $case['status'], json_encode($case, JSON_THROW_ON_ERROR));
        $this->assertSame([Flow::STRATEGIST, Flow::COMPOSER, Flow::RETRY, Flow::RETRY_2, Flow::CRITIC_3], array_column($client->engineCalls, 'node'));
        $this->assertCount(3, $case['engine']['drafts']);
        foreach ($case['engine']['drafts'] as $draft) {
            $this->assertSame($raw, $draft['text']);
        }
        $this->assertSame('pass', $case['engine']['drafts'][2]['critic']['verdict']);
        $this->assertSame('fallback', $case['engine']['final']['origin']);
        $this->assertSame(UltronCommercialLimitClaims::CONFLICT, $case['engine']['final']['cause']);
        $this->assertFalse($case['engine']['final']['trimmed']);
        $this->assertArrayNotHasKey('criticAdvisory', $case['engine']['final']);
        $finding = collect($case['findings'])->firstWhere('id', 'motor-comprobacion-commercial-limit-conflict');
        $this->assertNotNull($finding, 'A confirmed commercial defect must survive Gate 2 reporting.');
        $this->assertSame(StudioLabChecks::LEVEL_BLOCKING, $finding['level']);
        $this->assertSame('engine', $finding['source']);
        Http::assertNothingSent();
    }

    public function test_judge_uses_the_same_coherent_catalogue_without_the_quarantined_source_text(): void
    {
        [, $decide, $turn] = $this->turn('¿Qué incluye el Plan Valera?');
        $facts = StudioLabPrompts::engineJudgeFacts($decide['context'], $turn);
        $this->assertSame($turn['cc'], $facts['commercial_catalog']);
        $this->assertSame(['plan:3'], array_column($facts['plans'], 'plan_ref'));
        $plan = $facts['plans'][0];
        $this->assertNotContains(self::UNSAFE_BENEFIT, $plan['benefits']);
        $this->assertContains(self::SAFE_BENEFIT, $plan['benefits']);
        $this->assertFalse($plan['benefits_complete'], 'Quarantining a source benefit cannot be presented as a complete source.');
        $this->assertTrue($facts['incomplete']);
        $this->assertSame(15, $plan['limits']['access']['entries']);
        $this->assertSame(30, $plan['limits']['duration_days']);
        $this->assertContains(UltronCommercialLimitClaims::CONFLICT, array_column($plan['conflicts'], 'code'));
        $this->assertStringNotContainsString(self::UNSAFE_BENEFIT, json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $this->assertLessThanOrEqual(StudioLabPrompts::ENGINE_JUDGE_FACT_BYTES, strlen(Flow::encode($facts)));
        Http::assertNothingSent();
    }
}
