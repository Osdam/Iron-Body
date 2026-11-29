<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\Ultron\UltronCommercialCatalog as C;
use App\Services\Marketing\Ultron\UltronDecideToken;
use App\Services\Marketing\Ultron\UltronListTurnContract;
use App\Services\UltronStudio\StudioLabEngineContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;

final class UltronCommercialCatalogSnapshotTest extends TestCase
{
    use PromptPublications;
    use RefreshDatabase;

    private MarketingConversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        config(['marketing.ultron.enabled' => true, 'automation.internal_secret' => 'test-internal-secret',
            'meta.enabled' => false, 'marketing.ai.enabled' => true, 'marketing.ai.driver' => 'fake',
            'marketing.inbound.auto_analyze' => false, 'marketing.ultron.payment_links_enabled' => false,
            'marketing.ultron.studio_config' => 'canary', 'marketing.ultron.studio_prompts' => 'canary',
            'automation.rate_limits.marketing_ai' => 100000]);
        Http::fake();
        foreach ([3, 4, 8] as $i => $id) {
            (new Plan)->forceFill(['id' => $id, 'name' => 'Oferta '.$id, 'price' => 50000 + $i * 10000,
                'duration_days' => 30, 'active' => true, 'sellable' => true, 'sort_order' => $i,
                'visible_in_app' => $id !== 3, 'benefits' => json_encode(['Beneficio original '.$id])])->save();
        }
        (new Plan)->forceFill(['id' => 99, 'name' => 'No debe viajar', 'price' => 1, 'duration_days' => 30,
            'active' => true, 'sellable' => false, 'counter_sellable' => true, 'benefits' => '["Dato reservado"]'])->save();
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3150539555',
            'meta_user_id' => '573150539555', 'name' => 'Prospecto', 'status' => MarketingLead::STATUS_NEW]);
        $this->conversation = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp',
            'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false]);
        config(['marketing.ultron.canary_conversation_id' => $this->conversation->id]);
        $this->publicaEntrada('ultron-engine-config/2', self::parteV2('a0000000-0000-4000-8000-0000000000c9',
            ['persona.tone' => 'profesional', 'persona.maxChars' => 200]), null);
    }

    private function decide(bool $negotiate = true, string $text = '¿Qué planes tienen?'): array
    {
        $m = MarketingMessage::create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound',
            'sender_type' => 'lead', 'body' => $text, 'meta_message_id' => 'wamid.catalog.'.uniqid()]);
        $response = $this->postJson('/api/internal/marketing/ai/decide', ['conversation_id' => $this->conversation->id,
            'message_id' => $m->id] + ($negotiate ? ['prompt_contract' => 'ultron-prompts/1',
                'generation_contract' => UltronListTurnContract::CONTRACT] : []), ['Authorization' => 'Bearer test-internal-secret']);
        $response->assertOk();

        return [$m, $response->json()];
    }

    public function test_decide_and_lab_share_the_exact_price_free_snapshot_and_signed_provenance(): void
    {
        [$m, $real] = $this->decide();
        $token = app(UltronDecideToken::class)->peek($real['decide_token'], (int) $this->conversation->id, (int) $m->id);
        $this->assertTrue($token['valid']);
        $snapshot = app(C::class)->capture();
        $this->assertSame(C::stamp($snapshot), $token['extra']['cc']);
        $this->assertSame([3, 4, 8], array_column($real['context']['active_plans'], 'id'));
        $facts = $real['context']['commercial_facts'];
        $this->assertSame($snapshot['hash'], $facts['catalog_hash']);
        $this->assertSame([3, 4, 8], array_column($facts['plans'], 'plan_id'));
        $this->assertStringNotContainsString('Dato reservado', json_encode($real, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('No debe viajar', json_encode($real, JSON_THROW_ON_ERROR));
        foreach ($real['context']['active_plans'] as $plan) {
            $this->assertArrayNotHasKey('price', $plan);
        }
        $lab = app(StudioLabEngineContext::class)->build(['turns' => [['role' => 'prospect', 'text' => '¿Qué planes tienen?']]], $token['extra']['sp']);
        $this->assertSame($facts, $lab['decide']['context']['commercial_facts']);
        $this->assertSame($token['extra']['cc'], $lab['turn']['cc']);
        $this->assertSame($real['context']['active_plans'], $lab['decide']['context']['active_plans']);
        $this->assertSame(UltronListTurnContract::fromPayload($real['context']), UltronListTurnContract::fromPayload($lab['decide']['context']));
        Http::assertNothingSent();
    }

    public function test_a_mid_generation_edit_cannot_mix_one_capture_budget_with_later_model_facts(): void
    {
        $before = app(C::class)->capture();
        $mutated = false;
        DB::listen(function (QueryExecuted $query) use (&$mutated): void {
            if (! $mutated && str_contains(strtolower($query->sql), 'select')
                && str_contains($query->sql, 'access_windows') && str_contains($query->sql, 'plans')) {
                $mutated = true;
                DB::table('plans')->where('id', 3)->update(['price' => 500000, 'benefits' => '["Beneficio posterior"]']);
            }
        });
        // Benefits now travel only when requested. Keep this concurrency
        // assertion over both price budget and requested descriptive facts.
        [$m, $real] = $this->decide(true, '¿Qué planes tienen y cuánto cuesta la mensualidad? ¿Qué beneficios incluye cada uno?');
        $this->assertTrue($mutated);
        $token = app(UltronDecideToken::class)->peek($real['decide_token'], (int) $this->conversation->id, (int) $m->id);
        $this->assertSame(C::stamp($before), $token['extra']['cc']);
        $this->assertSame('Beneficio original 3', $real['context']['active_plans'][0]['benefits'][0]);
        $this->assertSame('Beneficio original 3', $real['context']['commercial_facts']['plans'][0]['benefits'][0]['text']);
        $this->assertSame(UltronListTurnContract::build($token['extra']['sp'], [3, 4, 8], $before['plans'], 'pricing_question'),
            UltronListTurnContract::fromPayload($real['context']));
        $this->assertSame('catalog_changed', app(C::class)->assertCurrent($token['extra']['cc']));
    }

    public function test_legacy_does_not_gain_catalogue_contract_or_structured_fact_keys(): void
    {
        [$m, $real] = $this->decide(false);
        $token = app(UltronDecideToken::class)->peek($real['decide_token'], (int) $this->conversation->id, (int) $m->id);
        $this->assertArrayNotHasKey('cc', $token['extra']);
        $this->assertArrayNotHasKey('commercial_facts', $real['context']);
        Http::assertNothingSent();
    }

    public function test_locking_capture_requires_and_reuses_a_transaction_and_detects_new_values(): void
    {
        $catalog = app(C::class);
        $initial = $catalog->capture();
        DB::transaction(function () use ($catalog, $initial): void {
            $this->assertNull(C::mismatch(C::stamp($initial), $catalog->capture(true)));
            Plan::query()->whereKey(3)->update(['benefits' => '["Nuevo beneficio autorizado"]']);
            $this->assertSame('catalog_changed', $catalog->assertCurrent(C::stamp($initial), true));
        });
        // This is a deterministic value-change test; SQLite does not certify
        // PostgreSQL row-lock scheduling or prevent catalogue phantoms.
    }
}
