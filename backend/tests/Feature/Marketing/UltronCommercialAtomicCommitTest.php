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
use App\Services\Marketing\WhatsappOutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
}
