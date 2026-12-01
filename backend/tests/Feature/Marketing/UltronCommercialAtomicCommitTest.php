<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\CommercialPhaseMachine;
use App\Services\Marketing\MarketingMessageDispatcher;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\ConversationMemoryService;
use App\Services\Marketing\Ultron\ReferenceResolver;
use App\Services\Marketing\Ultron\UltronCommercialCatalog;
use App\Services\Marketing\Ultron\UltronCommitService;
use App\Services\Marketing\Ultron\UltronDecideToken;
use App\Services\Marketing\Ultron\UltronReplyOrigin;
use App\Services\Marketing\WhatsappOutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;

/** API/commit simulations only: replayed drafts are not new paid model results. */
final class UltronCommercialAtomicCommitTest extends TestCase
{
    use PromptPublications;
    use RefreshDatabase;

    private const HEADERS = ['Authorization' => 'Bearer test-internal-secret'];

    private const REPLAY_235 = 'Hola, con gusto le presento los planes que tenemos disponibles en Iron Body Neiva. Aquí están sus características y beneficios principales: {{LISTA_DE_PLANES}}. ¿Le gustaría que le explique más sobre algún plan en particular o tiene alguna otra consulta?';

    private const REPLAY_173 = 'Claro, estos son los planes que tenemos disponibles actualmente con sus beneficios principales: {{LISTA_DE_PLANES}} ¿Le gustaría que le ayude a elegir el que mejor se adapte a sus necesidades?';

    /** The draft of the model-written turn the owner accepted on 29-11-2026 (PT-17): its last sentence is an offer. */
    private const ACCEPTED_TURN = 'Claro, estos son los planes que ofrecemos actualmente y su duración: {{LISTA_DE_PLANES}}. ¿Le gustaría que le ayude a elegir el que mejor se adapte a sus necesidades?';

    /**
     * The facts of the next turn that follow from the plan in focus. After a list of several plans, the fixed one or
     * the model's, there is none until someone singles one out, so only these may differ from another next turn.
     */
    private const FOCUS = ['reference', 'plan_interest', 'temperature', 'lifecycle', 'recommend_now', 'closing', 'policy'];

    private MarketingConversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-25 15:00:00', 'UTC'));
        config(['marketing.ultron.enabled' => true, 'automation.internal_secret' => 'test-internal-secret',
            'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
            'meta.enabled' => false, 'marketing.ai.enabled' => true, 'marketing.ai.driver' => 'fake',
            'marketing.inbound.auto_analyze' => false, 'marketing.ultron.payment_links_enabled' => false,
            'marketing.ultron.studio_config' => 'canary', 'marketing.ultron.studio_prompts' => 'canary',
            'automation.rate_limits.marketing_ai' => 100000]);
        Http::preventStrayRequests();
        foreach ([[3, 'Plan Valera', 65000, ['Acceso al gimnasio']],
            [4, 'Plan Mensual', 80000, ['Acceso al gimnasio', 'Clases grupales']],
            [8, 'Élite', 180000, ['Acceso al gimnasio', 'Plan nutricional personalizado']]] as $i => [$id, $name, $price, $benefits]) {
            (new Plan)->forceFill(['id' => $id, 'name' => $name, 'price' => $price, 'duration_days' => 30,
                'active' => true, 'sellable' => true, 'sort_order' => $i, 'benefits' => json_encode($benefits),
                'features' => ['classes' => $id === 4]])->save();
        }
        $this->conversation = $this->newConversation('01');
        config(['marketing.ultron.canary_conversation_id' => $this->conversation->id]);
        $this->publicaEntrada('ultron-engine-config/2', self::parteV2('b0000000-0000-4000-8000-0000000000c9',
            ['persona.tone' => 'profesional', 'persona.maxChars' => 200]), null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function newConversation(string $suffix): MarketingConversation
    {
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '31505395'.$suffix,
            'meta_user_id' => '5731505395'.$suffix, 'name' => 'Prospecto sintético '.$suffix, 'status' => MarketingLead::STATUS_NEW]);

        return MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp',
            'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false]);
    }

    private function inbound(string $text, ?MarketingConversation $conversation = null): MarketingMessage
    {
        return MarketingMessage::create(['conversation_id' => ($conversation ?? $this->conversation)->id,
            'direction' => 'inbound', 'sender_type' => 'lead', 'body' => $text,
            'meta_message_id' => 'wamid.commercial.'.uniqid(), 'status' => 'received']);
    }

    private function turn(string $text = '¿Qué planes tienen?'): array
    {
        $message = $this->inbound($text);
        $decide = $this->postJson('/api/internal/marketing/ai/decide', ['conversation_id' => $message->conversation_id,
            'message_id' => $message->id, 'prompt_contract' => 'ultron-prompts/1', 'generation_contract' => 'ultron-list-turn/1'], self::HEADERS)->assertOk()->json();
        $signed = app(UltronDecideToken::class)->peek($decide['decide_token'], (int) $message->conversation_id, (int) $message->id);
        $this->assertTrue($signed['valid']);
        $snapshot = app(UltronCommercialCatalog::class)->capture();
        $this->assertSame(UltronCommercialCatalog::stamp($snapshot), $signed['extra']['cc']);
        $memoryService = app(ConversationMemoryService::class);
        $memory = $memoryService->load($this->conversation->fresh());
        $turn = ['sp' => $signed['extra']['sp'], 'po' => $signed['extra']['po'] ?? [], 'cc' => $signed['extra']['cc'],
            'catalog' => $snapshot['plans'], 'commercial_facts' => $decide['context']['commercial_facts'],
            'inbound' => $text, 'phase' => app(CommercialPhaseMachine::class)->normalize($this->conversation->commercial_phase),
            'memory' => $memory, 'resolution' => app(ReferenceResolver::class)->resolve($text, $memory, $memoryService->sellablePlansForMemory())];

        return [$message, $decide, $turn, $signed['extra']];
    }

    private static function draft(string $raw, array $tools = []): array
    {
        return ['reply_draft' => $raw, 'intent' => SalesIntents::PRICING_QUESTION, 'recommended_plan_id' => null, 'tools_requested' => $tools];
    }

    private static function critic(int $attempt = 3, bool $softFail = false): array
    {
        return ['verdict' => $softFail ? 'fail' : 'pass', 'attempt' => $attempt, 'score' => .9,
            'notes' => $softFail ? 'Revise lo anunciado.' : '', 'issues' => $softFail ? ['relevance'] : [], 'hard_fail' => null];
    }

    private function body(MarketingMessage $message, array $decide, array $draft, array $critic): array
    {
        return ['source_type' => 'inbound_message', 'source_event_id' => $message->id,
            'idempotency_key' => $message->meta_message_id, 'conversation_id' => $message->conversation_id,
            'decide_token' => $decide['decide_token'], 'proposal' => $draft + ['strategy_goal' => 'resolve_objection',
                'next_state' => 'GOAL_DISCOVERY', 'main_barrier' => null, 'next_best_action' => 'answer', 'confidence' => .9],
            'critic' => $critic];
    }

    private function check(MarketingMessage $m, array $decide, array $draft, int $attempt): array
    {
        return $this->postJson('/api/internal/marketing/ai/check', ['conversation_id' => $m->conversation_id,
            'message_id' => $m->id, 'decide_token' => $decide['decide_token'], 'attempt' => $attempt,
            'draft' => $draft], self::HEADERS)->assertOk()->json();
    }

    private function enableSyntheticMeta(): void
    {
        config(['meta.enabled' => true, 'meta.access_token' => 'synthetic-atomic-token',
            'meta.app_secret' => 'synthetic-secret', 'meta.whatsapp_phone_number_id' => '123456']);
    }

    public function test_commit_and_outbox_are_durable_before_provider_and_receipt_uses_the_actual_body(): void
    {
        $this->enableSyntheticMeta();
        [$m, $decide] = $this->turn();
        $baseline = DB::transactionLevel();
        $observed = [];
        Http::fake(['graph.facebook.com/*' => function () use (&$observed) {
            $observed = ['level' => DB::transactionLevel(), 'actions' => MarketingAiAction::count(),
                'outbound' => MarketingMessage::where('direction', 'outbound')->count()];

            return Http::response(['messages' => [['id' => 'wamid.synthetic.atomic.accepted']]], 200);
        }]);
        $response = $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide,
            self::draft('Estos son nuestros planes: {{LISTA_DE_PLANES}}'), self::critic()), self::HEADERS)->assertSuccessful();
        $this->assertSame('sent', $response->json('outcome'), json_encode(['outbound' => MarketingAiAction::sole()->metadata['outbound'] ?? null, 'status' => MarketingMessage::where('direction', 'outbound')->sole()->status]));
        $this->assertSame(['level' => $baseline, 'actions' => 1, 'outbound' => 1], $observed);
        $action = MarketingAiAction::sole();
        $outbound = MarketingMessage::where('direction', 'outbound')->sole();
        $this->assertSame($outbound->id, $action->metadata['commercial_delivery_receipt']['message_id']);
        $this->assertSame(hash('sha256', $outbound->body), $action->metadata['commercial_delivery_context']['body_sha256']);
        $this->assertSame('pricing_question', $action->metadata['commercial_delivery_context']['intent']);
        $this->assertSame('profesional', $action->metadata['commercial_delivery_context']['tone']);
        $this->assertSame([3, 4, 8], $action->metadata['commercial_delivery_receipt']['price_plan_ids']);
        Http::assertSentCount(1);
    }

    public function test_a_stale_finaliser_cannot_regress_an_accepted_delivery_receipt(): void
    {
        $this->enableSyntheticMeta();
        [$m, $decide] = $this->turn();
        $stale = null;
        Http::fake(['graph.facebook.com/*' => function () use (&$stale) {
            $stale = MarketingAiAction::sole();

            return Http::response(['messages' => [['id' => 'wamid.synthetic.finaliser.race']]], 200);
        }]);
        $r = $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide,
            self::draft('{{LISTA_DE_PLANES}}'), self::critic()), self::HEADERS)->assertSuccessful();
        $this->assertNotNull($stale);
        (new \ReflectionMethod(UltronCommitService::class, 'finalise'))
            ->invoke(app(UltronCommitService::class), $stale, 'failed', [
                'message_id' => $r->json('message_id'), 'sent' => false, 'dry_run' => false,
                'provider_message_id' => null, 'reason' => 'delivery_in_progress',
            ]);
        $action = $stale->fresh();
        $this->assertSame('executed', $action->status);
        $this->assertTrue($action->metadata['outbound']['sent']);
        $this->assertSame('wamid.synthetic.finaliser.race', $action->metadata['outbound']['provider_message_id']);
        Http::assertSentCount(1);
    }

    public function test_an_explicit_single_price_quote_records_the_resolved_plan_without_repeating_its_name(): void
    {
        $this->enableSyntheticMeta();
        [$m, $decide] = $this->turn('¿Cuánto cuesta el Plan Valera?');
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.single.price']]], 200)]);
        $draft = self::draft('El valor es {{PLAN_PRICE}}');
        $draft['recommended_plan_id'] = 3;
        $r = $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide, $draft, self::critic()), self::HEADERS)->assertSuccessful();
        $this->assertSame('sent', $r->json('outcome'));
        $this->assertSame('El valor es $65.000 COP', $r->json('reply_final'));
        $this->assertSame(3, $r->json('price_source.plan_id'));
        $action = MarketingAiAction::sole();
        $this->assertSame(3, $action->metadata['commercial_delivery_context']['plan_id']);
        $this->assertSame([3], array_column($action->metadata['commercial_delivery_context']['plans'], 'id'));
        $memory = app(ConversationMemoryService::class)->load($this->conversation->fresh());
        $this->assertTrue($memory->priceDeliveredFor(3));
        $this->assertSame([3], $action->metadata['commercial_delivery_receipt']['price_plan_ids']);
        Http::assertSentCount(1);
    }

    public function test_a_stale_finaliser_preserves_provider_acceptance_even_before_receipt_reconciliation(): void
    {
        $this->enableSyntheticMeta();
        [$m, $decide] = $this->turn();
        $stale = null;
        Http::fake(['graph.facebook.com/*' => function () use (&$stale) {
            $stale = MarketingAiAction::sole();

            return Http::response(['messages' => [['id' => 'wamid.synthetic.receipt.pending']]], 200);
        }]);
        $r = $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide,
            self::draft('{{LISTA_DE_PLANES}}'), self::critic()), self::HEADERS)->assertSuccessful();
        // Fault injection at the durable boundary: the provider ID exists,
        // while reconciliation has not yet recorded its action receipt.
        $current = $stale->fresh();
        $metadata = $current->metadata;
        unset($metadata['commercial_delivery_receipt']);
        $metadata['outbound'] = ['message_id' => $r->json('message_id'), 'reason' => 'transaction_deferred', 'sent' => false];
        $current->forceFill(['metadata' => $metadata])->save();
        (new \ReflectionMethod(UltronCommitService::class, 'finalise'))
            ->invoke(app(UltronCommitService::class), $stale, 'failed', [
                'message_id' => $r->json('message_id'), 'sent' => false, 'dry_run' => false,
                'provider_message_id' => null, 'reason' => 'delivery_in_progress',
            ]);
        $action = $stale->fresh();
        $this->assertSame('executed', $action->status);
        $this->assertTrue($action->metadata['outbound']['sent']);
        $this->assertSame('wamid.synthetic.receipt.pending', $action->metadata['outbound']['provider_message_id']);
        $this->assertArrayNotHasKey('commercial_delivery_receipt', $action->metadata, 'A finaliser never fabricates memory reconciliation.');
        Http::assertSentCount(1);
    }

    public function test_failure_after_outbound_prepare_rolls_back_action_phase_memory_and_outbound(): void
    {
        $this->enableSyntheticMeta();
        [$m, $decide] = $this->turn();
        $before = $this->conversation->fresh()->only(['commercial_phase', 'memory']);
        $real = app(MarketingMessageDispatcher::class);
        $mock = \Mockery::mock(MarketingMessageDispatcher::class);
        $mock->shouldReceive('dispatchWhatsapp')->once()->andReturnUsing(function (...$args) use ($real) {
            $prepared = $real->dispatchWhatsapp(...$args);
            $this->assertTrue($prepared['queued']);
            throw new RuntimeException('synthetic_crash_after_preparation');
        });
        $this->app->instance(MarketingMessageDispatcher::class, $mock);
        $this->withoutExceptionHandling();
        try {
            $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide,
                self::draft('{{LISTA_DE_PLANES}}'), self::critic()), self::HEADERS);
            $this->fail('Fault injection must be reached.');
        } catch (RuntimeException $exception) {
            $this->assertSame('synthetic_crash_after_preparation', $exception->getMessage());
        }
        $this->assertSame(0, MarketingAiAction::count());
        $this->assertSame(0, MarketingMessage::where('direction', 'outbound')->count());
        $this->assertSame($before, $this->conversation->fresh()->only(['commercial_phase', 'memory']));
        Http::assertNothingSent();
    }

    public function test_crash_after_commit_before_delivery_is_recovered_from_same_outbox_without_second_action(): void
    {
        $this->enableSyntheticMeta();
        [$m, $decide] = $this->turn();
        $real = app(MarketingMessageDispatcher::class);
        $mock = \Mockery::mock(MarketingMessageDispatcher::class)->makePartial();
        $mock->shouldReceive('dispatchWhatsapp')->once()->andReturnUsing(fn (...$args) => $real->dispatchWhatsapp(...$args));
        $mock->shouldReceive('deliverPrepared')->once()->andThrow(new RuntimeException('synthetic_crash_after_commit'));
        $this->app->instance(MarketingMessageDispatcher::class, $mock);
        $this->withoutExceptionHandling();
        try {
            $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide,
                self::draft('{{LISTA_DE_PLANES}}'), self::critic()), self::HEADERS);
            $this->fail('Fault injection must be reached.');
        } catch (RuntimeException $exception) {
            $this->assertSame('synthetic_crash_after_commit', $exception->getMessage());
        }
        $this->assertSame(1, MarketingAiAction::count());
        $outbound = MarketingMessage::where('direction', 'outbound')->sole();
        $this->assertSame('queued', $outbound->status);
        $this->assertArrayNotHasKey('commercial_delivery_receipt', MarketingAiAction::sole()->metadata);
        Http::assertNothingSent();
        $this->app->instance(MarketingMessageDispatcher::class, $real);
        Carbon::setTestNow(now()->addSeconds(WhatsappOutboxService::DELIVERY_LEASE_SECONDS + 1));
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.recovered.once']]], 200)]);
        $this->assertContains($outbound->id, app(WhatsappOutboxService::class)->due()->modelKeys(), json_encode(['status' => $outbound->fresh()->status, 'metadata' => $outbound->fresh()->metadata]));
        $this->artisan('marketing:retry-outbox')->assertSuccessful();
        $this->artisan('marketing:retry-outbox')->assertSuccessful();
        $this->assertSame('sent', $outbound->fresh()->status);
        $this->assertSame(1, MarketingAiAction::count());
        $this->assertSame($outbound->id, MarketingAiAction::sole()->metadata['commercial_delivery_receipt']['message_id']);
        Http::assertSentCount(1);
    }

    // ── H-U7-1: the fixed list is a delivery too ────────────────────────────

    /** Every way the fixed list replaces the model's draft: the policy branch and the five curated fallbacks. */
    public static function fixedListFallbacks(): array
    {
        $valid = 'Estos son nuestros planes: {{LISTA_DE_PLANES}}';

        return [
            'third draft without the list (policy branch)' => ['Tenemos varios planes de un mes. ¿Le interesa alguno?', self::critic(), null],
            'commit rejected once and recovered by n8n (production, 29-11-2026)' => [$valid, self::critic(), ['reason' => 'validation_error', 'attempt' => 1]],
            'reviewer hard failure' => [$valid, ['verdict' => 'fail', 'attempt' => 3, 'score' => .2, 'notes' => 'Precio inventado.', 'issues' => ['factuality'], 'hard_fail' => 'invented_price'], null],
            'announced content absent from the draft' => [self::REPLAY_173, self::critic(), null],
            'price denied beside the list' => ['Estos son los planes: {{LISTA_DE_PLANES}}. No puedo darle precios por este medio. ¿Le ayudo a elegir?', self::critic(), null],
            'unfinished last sentence' => ['Estos son los planes: {{LISTA_DE_PLANES}}. ¿Le gustaría que le ayude a elegir el que mejor', self::critic(), null],
        ];
    }

    /**
     * The fixed list names each plan as «Name, $price COP», not with the canonical item of the model-written list
     * («Name ($price COP)»). Its prices were delivered just the same: with a deferred delivery (Meta on, as in
     * production) the journal, the receipt and the memory must say so. With Meta off the synchronous path already did.
     */
    #[DataProvider('fixedListFallbacks')]
    public function test_a_fixed_list_fallback_journals_and_remembers_the_prices_it_delivered(string $raw, array $critic, ?array $recovery): void
    {
        $this->enableSyntheticMeta();
        [$m, $decide] = $this->turn('¿Qué planes tienen y cuánto cuesta la mensualidad?');
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.fixed.list']]], 200)]);
        $listed = ['Plan Valera, $65.000 COP', 'Plan Mensual, $80.000 COP', 'Élite, $180.000 COP'];

        $response = $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide, self::draft($raw), $critic)
            + ($recovery === null ? [] : ['recovery' => $recovery]), self::HEADERS)->assertSuccessful();

        $action = MarketingAiAction::sole();
        $this->assertSame('fallback', UltronReplyOrigin::classify($action->metadata, $action->action_type)['origin']);
        $this->assertStringContainsString(implode('; ', $listed), (string) $response->json('reply_final'));
        $this->assertSame($response->json('reply_final'), MarketingMessage::where('direction', 'outbound')->sole()->body);
        $journal = $action->metadata['commercial_delivery_context'];
        $this->assertSame([3, 4, 8], array_column($journal['plans'], 'id'), 'The journal names the plans whose price the fixed list delivered.');
        $this->assertSame($listed, array_column($journal['plans'], 'listed_as'), 'With the exact text that carried each price.');
        $this->assertNull($journal['plan_id'], 'The fixed list quotes no single plan.');
        $this->assertSame([3, 4, 8], $action->metadata['commercial_delivery_receipt']['price_plan_ids']);
        $memory = app(ConversationMemoryService::class)->load($this->conversation->fresh());
        $this->assertSame([3, 4, 8], array_column((array) $memory->get('prices_delivered'), 'plan_id'));
        $this->assertSame([3, 4, 8], $memory->plansDiscussed());
        Http::assertSentCount(1);
    }

    /**
     * Two writers record a turn: the synchronous path (a dry run, and every delivery before the deferred one existed)
     * and the receipt of a deferred delivery. After the same fixed list they must leave the same memory.
     */
    #[DataProvider('fixedListFallbacks')]
    public function test_the_receipt_remembers_a_fixed_list_exactly_like_the_synchronous_path(string $raw, array $critic, ?array $recovery): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.fixed.parity']]], 200)]);

        $synchronous = $this->memoryAfterAFixedList('31', $raw, $critic, $recovery);
        Http::assertNothingSent();
        $this->enableSyntheticMeta();
        $deferred = $this->memoryAfterAFixedList('32', $raw, $critic, $recovery);
        Http::assertSentCount(1);

        $this->assertSame([3, 4, 8], $synchronous['prices']);
        $this->assertSame(['type' => 'list', 'plan_ids' => [3, 4, 8]], $synchronous['pending'], 'A list of several plans leaves the list pending, not one of its plans, whoever records the turn.');
        $this->assertSame($synchronous, $deferred);
    }

    private function memoryAfterAFixedList(string $suffix, string $raw, array $critic, ?array $recovery): array
    {
        $this->conversation = $this->newConversation($suffix);
        config(['marketing.ultron.canary_conversation_id' => $this->conversation->id]);
        [$m, $decide] = $this->turn('¿Qué planes tienen y cuánto cuesta la mensualidad?');
        $response = $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide, self::draft($raw), $critic)
            + ($recovery === null ? [] : ['recovery' => $recovery]), self::HEADERS)->assertSuccessful();
        $memory = $this->conversation->fresh()->memory;

        return ['reply' => $response->json('reply_final'),
            'prices' => array_column($memory['prices_delivered'], 'plan_id'), 'plans' => $memory['plans_discussed'],
            'benefits' => array_column($memory['benefits_delivered'], 'benefit', 'plan_id'), 'facts' => array_column($memory['facts_delivered'], 'key'),
            'answered' => array_column($memory['questions_answered'], 'key'), 'question' => $memory['last_agent_question']['text'] ?? null,
            'offer' => $memory['last_agent_offer'], 'recommended' => $memory['last_recommendation'], 'commitment' => $memory['commercial_commitment'],
            'pending' => array_intersect_key((array) $memory['pending_reference'], array_flip(['type', 'kind', 'plan_id', 'plan_ids'])),
            'greeted' => $memory['greeted'] !== null];
    }

    /** With plans of different lengths the fixed list writes «Name (7 días), $price COP»: the journal keeps that text. */
    public function test_a_fixed_list_with_mixed_durations_records_the_prices_it_delivered(): void
    {
        (new Plan)->forceFill(['id' => 2, 'name' => 'Plan Semana', 'price' => 45000, 'duration_days' => 7, 'active' => true,
            'sellable' => true, 'sort_order' => 9, 'benefits' => json_encode(['Acceso al gimnasio'])])->save();
        $this->enableSyntheticMeta();
        [$m, $decide] = $this->turn('¿Cuánto cuesta el Plan Semana?');
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.fixed.mixed']]], 200)]);

        $response = $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide, self::draft('El valor es {{PLAN_PRICE}}'), self::critic())
            + ['recovery' => ['reason' => 'validation_error', 'attempt' => 1]], self::HEADERS)->assertSuccessful();

        $this->assertStringContainsString('Plan Semana (7 días), $45.000 COP', (string) $response->json('reply_final'));
        $action = MarketingAiAction::sole();
        $delivered = array_column($action->metadata['commercial_delivery_context']['plans'], 'listed_as', 'id');
        $this->assertSame('Plan Semana (7 días), $45.000 COP', $delivered[2] ?? null);
        foreach ($delivered as $text) {
            $this->assertStringContainsString($text, (string) $response->json('reply_final'));
        }
        $prices = $action->metadata['commercial_delivery_receipt']['price_plan_ids'];
        $this->assertContains(2, $prices);
        $this->assertEqualsCanonicalizing(array_keys($delivered), $prices);
        $memory = app(ConversationMemoryService::class)->load($this->conversation->fresh());
        $this->assertEqualsCanonicalizing($prices, array_column((array) $memory->get('prices_delivered'), 'plan_id'));
    }

    /** The accepted model-written turn keeps the journal it had: its three plans with the five keys of always, no fixed-list text. */
    public function test_the_model_written_list_keeps_its_journal_without_fixed_list_text(): void
    {
        $this->enableSyntheticMeta();
        [$m, $decide] = $this->turn('¿Qué planes tienen y cuánto cuesta la mensualidad?');
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.model.list']]], 200)]);

        $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide,
            self::draft('Estos son nuestros planes: {{LISTA_DE_PLANES}}'), self::critic()), self::HEADERS)->assertSuccessful();

        $action = MarketingAiAction::sole();
        $this->assertSame('model', UltronReplyOrigin::classify($action->metadata, $action->action_type)['origin']);
        $rows = $action->metadata['commercial_delivery_context']['plans'];
        $this->assertSame([3, 4, 8], array_column($rows, 'id'));
        $this->assertSame(['Plan Valera', 'Plan Mensual', 'Élite'], array_column($rows, 'name'));
        foreach ($rows as $row) {
            // Whatever the order the database returns the keys in (jsonb sorts them).
            $this->assertEqualsCanonicalizing(['id', 'name', 'price', 'duration_days', 'benefits'], array_keys($row));
            $this->assertSame([], $row['benefits']);
        }
        $this->assertSame([3, 4, 8], $action->metadata['commercial_delivery_receipt']['price_plan_ids']);
    }

    /** A reply to a list of several plans and what it resolves to after the model's list and after the fixed list. */
    public static function repliesToTheList(): array
    {
        return ['asks for more' => ['Cuéntame más', ReferenceResolver::MORE_INFO, null, ReferenceResolver::MORE_INFO, null],
            'asks what it includes' => ['¿Qué incluye?', ReferenceResolver::MORE_INFO, null, ReferenceResolver::MORE_INFO, null],
            'asks the price' => ['¿Y cuánto vale?', ReferenceResolver::PRICE_OF_PENDING, null, ReferenceResolver::PRICE_OF_PENDING, null],
            'wants it' => ['Quiero ese', ReferenceResolver::NONE, null, ReferenceResolver::NONE, null],
            'finds it expensive' => ['Muy caro, ¿tienen otro?', ReferenceResolver::NONE, null, ReferenceResolver::NONE, null],
            'names the monthly plan' => ['El mensual', ReferenceResolver::CHOOSE_PLAN, 4, ReferenceResolver::CHOOSE_PLAN, 4],
            'names Élite' => ['Quiero el Élite', ReferenceResolver::CHOOSE_PLAN, 8, ReferenceResolver::CHOOSE_PLAN, 8],
            'declines' => ['No gracias', ReferenceResolver::DECLINE_OFFER, null, ReferenceResolver::DECLINE_OFFER, null]];
    }

    /**
     * What the NEXT turn knows cannot depend on who wrote the list. After a fallback the memory was empty: the same
     * reply lost its plan, the lead cooled down and, for «cuéntame más», the policy even forbade recommending a plan.
     * Neither list leaves a plan in focus: they present several, so none is until someone singles one out, and only a
     * plan the person names is resolved (after the model's list it was Élite, the last one). A bare «sí»:
     * {@see self::bareAffirmations()}.
     */
    #[DataProvider('repliesToTheList')]
    public function test_the_turn_after_a_fixed_list_fallback_knows_what_the_turn_after_a_model_list_knows(
        string $reply, string $afterTheModelList, ?int $planAfterTheModelList, string $afterTheFixedList, ?int $planAfterTheFixedList,
    ): void {
        $this->enableSyntheticMeta();
        $sent = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$sent) {
            return Http::response(['messages' => [['id' => 'wamid.synthetic.next.turn.'.(++$sent)]]], 200);
        }]);

        $afterTheModel = $this->nextTurnFacts('21', null, $reply);
        $afterTheFallback = $this->nextTurnFacts('22', ['reason' => 'validation_error', 'attempt' => 1], $reply);

        $this->assertSame([3, 4, 8], $afterTheFallback['prices_not_to_repeat'], 'The writer is told which prices already went out.');
        $this->assertSame([3, 4, 8], $afterTheFallback['prices_delivered_for']);
        $this->assertSame([3, 4, 8], $afterTheFallback['plans_discussed']);
        $focus = array_flip(self::FOCUS);
        $this->assertSame(array_diff_key($afterTheModel, $focus), array_diff_key($afterTheFallback, $focus), 'It knows the same.');
        // After the fixed list nothing is in focus: no plan is resolved, inferred or imposed unless the person names it.
        $this->assertSame(['type' => $afterTheFixedList, 'plan_id' => $planAfterTheFixedList, 'offer_kind' => null], $afterTheFallback['reference']);
        $this->assertSame($planAfterTheFixedList, $afterTheFallback['plan_interest']);
        $this->assertSame($planAfterTheFixedList, $afterTheFallback['policy']['required_plan_id']);
        $this->assertSame($planAfterTheFixedList, $afterTheFallback['policy']['hard_required_plan']);
        // After the model-written list as well: several plans, none in focus (it was Élite, the last one listed).
        $this->assertSame(['type' => $afterTheModelList, 'plan_id' => $planAfterTheModelList, 'offer_kind' => null], $afterTheModel['reference']);
        Http::assertSentCount(2);
    }

    /**
     * One list turn in a conversation of its own (written by the model, or replaced by the fixed list when n8n
     * recovers a rejected commit), then the person's reply: the commercial facts `decide` hands to that next turn.
     */
    private function nextTurnFacts(string $suffix, ?array $recovery, string $reply, string $raw = 'Estos son nuestros planes: {{LISTA_DE_PLANES}}'): array
    {
        $this->conversation = $this->newConversation($suffix);
        config(['marketing.ultron.canary_conversation_id' => $this->conversation->id]);
        [$m, $decide] = $this->turn('¿Qué planes tienen y cuánto cuesta la mensualidad?');
        $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide, self::draft($raw), self::critic())
            + ($recovery === null ? [] : ['recovery' => $recovery]), self::HEADERS)->assertSuccessful();
        $action = MarketingAiAction::query()->where('conversation_id', $this->conversation->id)->sole();
        $this->assertSame($recovery === null ? 'model' : 'fallback', UltronReplyOrigin::classify($action->metadata, $action->action_type)['origin']);

        [, $next] = $this->turn($reply);
        $context = $next['context'];

        return [
            'reference' => array_intersect_key($context['resolved_reference'], array_flip(['type', 'plan_id', 'offer_kind'])),
            'prices_not_to_repeat' => $context['novelty']['must_not_repeat']['price_of_plans'],
            'prices_delivered_for' => $context['customer']['known']['prices_delivered_for'],
            'plans_discussed' => $context['customer']['known']['plans_discussed'],
            'plan_interest' => $context['customer']['inferred']['plan_interest'],
            'temperature' => [$context['customer']['lead_temperature'], $context['customer']['temperature_signals']],
            'lifecycle' => $context['customer']['customer_lifecycle'],
            'learned' => array_column($context['customer']['history'], 'meaning'),
            'recommend_now' => $context['strategy_hints']['should_recommend_now'],
            'closing' => [$context['strategy_hints']['lifecycle_mode'], $context['strategy_hints']['hot_lead_fast_path']],
            'policy' => array_intersect_key($context['commercial_turn_policy'], array_flip(['required_plan_id', 'hard_required_plan',
                'allowed_plan_ids', 'forbidden_actions', 'allowed_next_actions'])),
        ];
    }

    // ── A bare «sí» after the fixed list chooses no plan ────────────────────

    /** A bare «sí» in its usual forms: each matches the resolver's affirmation rule and names no plan. */
    public static function bareAffirmations(): array
    {
        return ['yes' => ['Sí'], 'go ahead' => ['Dale'], 'ok' => ['Ok'], 'interested' => ['Me interesa'], 'that one' => ['Ese']];
    }

    /**
     * The fixed list names several plans and asks which one («¿Sobre cuál amplío la información?»). A bare «sí»
     * answers nothing: it must not be read as choosing the last plan listed (Élite) nor open the closing path, and
     * Élite is not left in focus either (O-1): the server does not make the next reply start with it.
     * Whatever else that turn knows stays what the turn after a model-written list knows.
     */
    #[DataProvider('bareAffirmations')]
    public function test_a_bare_yes_after_a_fixed_list_of_several_plans_chooses_no_plan(string $reply): void
    {
        $this->enableSyntheticMeta();
        $sent = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$sent) {
            return Http::response(['messages' => [['id' => 'wamid.synthetic.bare.yes.'.(++$sent)]]], 200);
        }]);

        $afterTheModel = $this->nextTurnFacts('23', null, $reply);
        $afterTheFallback = $this->nextTurnFacts('24', ['reason' => 'validation_error', 'attempt' => 1], $reply);

        $this->assertSame(ReferenceResolver::AFFIRMATION_WITHOUT_OFFER, $afterTheFallback['reference']['type'], 'No plan was offered alone: the «sí» chooses none.');
        $this->assertNull($afterTheFallback['reference']['offer_kind']);
        $this->assertNull($afterTheFallback['reference']['plan_id'], 'Nor points at one.');
        $this->assertNull($afterTheFallback['plan_interest']);
        $this->assertNull($afterTheFallback['policy']['required_plan_id'], 'No plan is imposed on the reply.');
        $this->assertNull($afterTheFallback['policy']['hard_required_plan']);
        $this->assertSame('WARM', $afterTheFallback['temperature'][0]);
        $this->assertNotContains('reference:choose_plan', $afterTheFallback['temperature'][1]);
        $this->assertSame('INTERESTED', $afterTheFallback['lifecycle']);
        $this->assertSame(['consultative', false], $afterTheFallback['closing'], 'Neither closing mode nor the fast path.');
        // What the memory fix (H-U7-1) recovered is still there.
        $this->assertSame([3, 4, 8], $afterTheFallback['prices_not_to_repeat']);
        $this->assertSame([3, 4, 8], $afterTheFallback['prices_delivered_for']);
        $this->assertSame([3, 4, 8], $afterTheFallback['plans_discussed']);
        // Nor after the model-written list: it presents several plans too, and its «sí» chooses none (it chose Élite).
        $this->assertSame(['type' => ReferenceResolver::AFFIRMATION_WITHOUT_OFFER, 'plan_id' => null, 'offer_kind' => null], $afterTheModel['reference']);
        $focus = array_flip(self::FOCUS);
        $this->assertSame(array_diff_key($afterTheModel, $focus), array_diff_key($afterTheFallback, $focus), 'Only what follows from the plan in focus differs.');
        Http::assertSentCount(2);
    }

    /**
     * Read as a choice, that «sí» was recorded as a commitment to Élite when its turn was confirmed, and a commitment
     * keeps every later turn ready to buy. A «sí» that chose no plan must commit the conversation to none.
     */
    public function test_confirming_a_bare_yes_after_a_fixed_list_commits_the_conversation_to_no_plan(): void
    {
        $this->enableSyntheticMeta();
        $sent = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$sent) {
            return Http::response(['messages' => [['id' => 'wamid.synthetic.confirmed.yes.'.(++$sent)]]], 200);
        }]);
        [$m, $decide] = $this->turn('¿Qué planes tienen y cuánto cuesta la mensualidad?');
        $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide, self::draft('Estos son nuestros planes: {{LISTA_DE_PLANES}}'), self::critic())
            + ['recovery' => ['reason' => 'validation_error', 'attempt' => 1]], self::HEADERS)->assertSuccessful();
        $action = MarketingAiAction::sole();
        $this->assertSame('fallback', UltronReplyOrigin::classify($action->metadata, $action->action_type)['origin']);
        $this->assertSame('list', $this->conversation->fresh()->memory['pending_reference']['type'] ?? null, 'Until the agent speaks again, the list is what is pending.');

        [$yes, $next] = $this->turn('Sí');
        $draft = ['reply_draft' => 'Con gusto. ¿Sobre cuál de los planes le gustaría recibir más información?',
            'intent' => $next['decision']['intent'], 'recommended_plan_id' => null, 'tools_requested' => []];
        $this->postJson('/api/internal/marketing/ai/commit', $this->body($yes, $next, $draft, self::critic(1)), self::HEADERS)->assertSuccessful();

        $memory = $this->conversation->fresh()->memory;
        $this->assertSame(ReferenceResolver::AFFIRMATION_WITHOUT_OFFER, $memory['last_reference_resolution']['type']);
        $this->assertNull($memory['commercial_commitment'], 'A «sí» that chose no plan commits the conversation to none.');
        $this->assertSame([3, 4, 8], array_column($memory['prices_delivered'], 'plan_id'));
        // The agent spoke again without naming a plan: the list still stands, so a second «sí» chooses none either (B-1).
        $this->assertSame(['type' => 'list', 'plan_ids' => [3, 4, 8]], array_intersect_key((array) $memory['pending_reference'], array_flip(['type', 'plan_id', 'plan_ids'])));
        Http::assertSentCount(2);
    }

    /**
     * The list stands until someone singles out a plan. An offer the agent makes meanwhile without naming one is tied
     * to none: the general rule tied it to the last plan treated (Élite), and a second «sí» accepted it with Élite (B-1).
     */
    public function test_an_offer_the_agent_makes_after_a_fixed_list_is_tied_to_no_plan(): void
    {
        $this->enableSyntheticMeta();
        $sent = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$sent) {
            return Http::response(['messages' => [['id' => 'wamid.synthetic.after.list.'.(++$sent)]]], 200);
        }]);
        [$m, $decide] = $this->turn('¿Qué planes tienen y cuánto cuesta la mensualidad?');
        $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide, self::draft('Estos son nuestros planes: {{LISTA_DE_PLANES}}'), self::critic())
            + ['recovery' => ['reason' => 'validation_error', 'attempt' => 1]], self::HEADERS)->assertSuccessful();
        $pending = array_flip(['type', 'kind', 'plan_id', 'plan_ids']);
        $this->assertSame(['type' => 'list', 'plan_ids' => [3, 4, 8]], array_intersect_key((array) $this->conversation->fresh()->memory['pending_reference'], $pending));

        [$yes, $next] = $this->turn('Sí');
        $offer = 'Con gusto. ¿Le gustaría que le ayude a elegir el que mejor se adapte a sus necesidades?';
        $this->postJson('/api/internal/marketing/ai/commit', $this->body($yes, $next, ['reply_draft' => $offer,
            'intent' => $next['decision']['intent'], 'recommended_plan_id' => null, 'tools_requested' => []], self::critic(1)), self::HEADERS)
            ->assertSuccessful()->assertJsonPath('reply_final', $offer);

        $memory = $this->conversation->fresh()->memory;
        $this->assertSame(['kind' => 'generic_offer', 'plan_id' => null], array_intersect_key((array) $memory['last_agent_offer'], array_flip(['kind', 'plan_id'])));
        $this->assertSame(['type' => 'list', 'plan_ids' => [3, 4, 8]], array_intersect_key((array) $memory['pending_reference'], $pending));
        Http::assertSentCount(2);
    }

    /** Drafts a reply to that «sí» may write: none of them starts with Élite. */
    public static function draftsAfterABareYes(): array
    {
        return ['presents the three plans' => ['Con gusto. Tenemos el Plan Valera, el Plan Mensual y el Élite. ¿Cuál le interesa?'],
            'starts with the monthly plan' => ['Perfecto. El Plan Mensual es el más equilibrado. ¿Le cuento qué incluye?']];
    }

    /**
     * With Élite left in focus the server made the reply to that «sí» start with it: `ai/check` asked for it first and
     * the commit replaced the draft with «El que más recomendamos es Élite…». With no plan in focus, nothing is imposed.
     */
    #[DataProvider('draftsAfterABareYes')]
    public function test_after_a_fixed_list_and_a_bare_yes_the_server_imposes_no_plan_on_the_reply(string $raw): void
    {
        $this->enableSyntheticMeta();
        $sent = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$sent) {
            return Http::response(['messages' => [['id' => 'wamid.synthetic.no.plan.imposed.'.(++$sent)]]], 200);
        }]);
        [$m, $decide] = $this->turn('¿Qué planes tienen y cuánto cuesta la mensualidad?');
        $this->postJson('/api/internal/marketing/ai/commit', $this->body($m, $decide, self::draft('Estos son nuestros planes: {{LISTA_DE_PLANES}}'), self::critic())
            + ['recovery' => ['reason' => 'validation_error', 'attempt' => 1]], self::HEADERS)->assertSuccessful();

        [$yes, $next] = $this->turn('Sí');
        $draft = ['reply_draft' => $raw, 'intent' => $next['decision']['intent'], 'recommended_plan_id' => null, 'tools_requested' => []];
        $check = $this->check($yes, $next, $draft, 1);
        $this->assertSame([true, []], [$check['pass'], array_column($check['defects'], 'code')], 'No plan has to come first.');
        $response = $this->postJson('/api/internal/marketing/ai/commit', $this->body($yes, $next, $draft, self::critic(1)), self::HEADERS)->assertSuccessful();

        $this->assertSame($raw, $response->json('reply_final'), 'The draft goes out as written: no «El que más recomendamos es Élite…».');
        $this->assertArrayNotHasKey('policy_violations', MarketingAiAction::query()->latest('id')->first()->metadata);
        Http::assertSentCount(2);
    }

    public static function modelWrittenLists(): array
    {
        return [
            'the accepted turn, which ends offering help' => [self::ACCEPTED_TURN, 'list',
                ['type' => ReferenceResolver::ACCEPT_OFFER, 'plan_id' => null, 'offer_kind' => 'generic_offer'], ['consultative', false]],
            'a list that asks nothing' => ['Estos son nuestros planes: {{LISTA_DE_PLANES}}', 'list',
                ['type' => ReferenceResolver::AFFIRMATION_WITHOUT_OFFER, 'plan_id' => null, 'offer_kind' => null], ['consultative', false]],
        ];
    }

    /**
     * The model-written list (the accepted PT-17 turn) presents several plans as well: a bare «sí» accepts its offer,
     * if it made one, with no plan attached, and chooses none (it accepted with Élite, or chose and closed Élite).
     */
    #[DataProvider('modelWrittenLists')]
    public function test_a_bare_yes_after_a_model_written_list_chooses_no_plan(string $raw, string $pending, array $reference, array $closing): void
    {
        $this->enableSyntheticMeta();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.model.yes']]], 200)]);

        $facts = $this->nextTurnFacts('25', null, 'Sí', $raw);

        $this->assertSame($pending, $this->conversation->fresh()->memory['pending_reference']['type']);
        $this->assertSame($reference, $facts['reference']);
        $this->assertSame($closing, $facts['closing']);
        Http::assertSentCount(1);
    }

    /** One plan listed alone IS the plan in question: both writers keep it pending, as the general rule says. */
    public function test_a_fixed_list_of_a_single_plan_keeps_that_plan_pending_for_both_writers(): void
    {
        Plan::query()->whereIn('id', [4, 8])->update(['sellable' => false]);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.fixed.single']]], 200)]);
        $raw = 'Tenemos varios planes de un mes. ¿Le interesa alguno?';

        $synchronous = $this->memoryAfterAFixedList('33', $raw, self::critic(), ['reason' => 'validation_error', 'attempt' => 1]);
        Http::assertNothingSent();
        $this->enableSyntheticMeta();
        $deferred = $this->memoryAfterAFixedList('34', $raw, self::critic(), ['reason' => 'validation_error', 'attempt' => 1]);
        Http::assertSentCount(1);

        $this->assertStringContainsString('Plan Valera, $65.000 COP', (string) $synchronous['reply']);
        $this->assertStringNotContainsString('Mensual', (string) $synchronous['reply']);
        $this->assertSame([3], $synchronous['prices']);
        $this->assertSame(['type' => 'plan', 'plan_id' => 3], $synchronous['pending']);
        $this->assertSame($synchronous, $deferred);
    }
}
