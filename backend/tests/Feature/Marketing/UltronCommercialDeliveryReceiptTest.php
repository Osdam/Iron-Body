<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\MarketingMessageDispatcher;
use App\Services\Marketing\MobileAppCatalog;
use App\Services\Marketing\Ultron\ConversationMemory;
use App\Services\Marketing\Ultron\ReferenceResolver;
use App\Services\Marketing\Ultron\UltronCommercialDeliveryReceipt;
use App\Services\Marketing\Ultron\UltronPlansOverview;
use App\Services\Marketing\WhatsappOutboxService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class UltronCommercialDeliveryReceiptTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(?string $body = null, array $overrides = []): array
    {
        config(['marketing.ultron.enabled' => true, 'marketing.ultron.canary_conversation_id' => null,
            'meta.enabled' => true, 'meta.access_token' => 'synthetic-token', 'meta.app_secret' => 'synthetic-secret',
            'meta.whatsapp_phone_number_id' => '123456']);
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3000000001',
            'name' => 'Synthetic receipt', 'status' => MarketingLead::STATUS_NEW]);
        $before = ConversationMemory::empty()->agentAsked('¿Le gustaría conocer el gimnasio?', 'book_visit', null,
            now()->subMinute()->toIso8601String(), 1)->toArray();
        $conversation = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open',
            'ai_enabled' => true, 'human_takeover' => false, 'memory' => $before]);
        $inbound = MarketingMessage::create(['conversation_id' => $conversation->id, 'direction' => 'inbound',
            'sender_type' => 'lead', 'body' => 'Quiero bajar de peso. ¿Qué planes tienen?', 'meta_message_id' => 'wamid.receipt.synthetic.'.$conversation->id]);
        $plans = [['id' => 101, 'name' => 'Plan sintético aceptado', 'price' => '65000', 'duration_days' => 30, 'benefits' => []],
            ['id' => 102, 'name' => 'Segundo sintético', 'price' => '80000', 'duration_days' => 30, 'benefits' => ['Clases grupales']]];
        $items = [];
        foreach ($plans as $plan) {
            $items[$plan['id']] = UltronPlansOverview::item((new Plan)->forceFill($plan));
        }
        $body ??= 'Opciones: '.UltronPlansOverview::compose([101, 102], $items).'. El segundo permite entrenar en grupo.';
        $context = array_replace(['contract' => UltronCommercialDeliveryReceipt::CONTRACT,
            'intent' => 'pricing_question', 'tone' => 'profesional',
            'resolution' => ['type' => ReferenceResolver::NONE, 'accepted_source' => 'fixed-before-delivery'],
            'last_resort' => false, 'plan_id' => null, 'plans' => $plans, 'before_memory' => $before,
            'app_links_delivered' => false, 'body_sha256' => hash('sha256', $body)], $overrides);
        $action = MarketingAiAction::create(['lead_id' => $lead->id, 'conversation_id' => $conversation->id, 'action_type' => 'reply',
            'status' => 'failed', 'source_type' => 'inbound_message', 'source_event_id' => $inbound->id,
            'idempotency_key' => $inbound->meta_message_id, 'metadata' => ['commercial_delivery_context' => $context]]);
        $prepared = app(MarketingMessageDispatcher::class)->dispatchWhatsapp($lead, 'whatsapp', $body,
            ['origin' => 'ultron', 'ai_action_id' => $action->id], conversation: $conversation, deferDelivery: true);

        return [$action, MarketingMessage::find($prepared['message_id']), $conversation, $lead, $context];
    }

    public function test_acceptance_records_exact_journal_once_without_reading_the_live_plan_catalogue(): void
    {
        [$action, $outbound, $conversation, $lead, $context] = $this->fixture();
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.receipt.accepted']]], 200)]);
        $first = app(MarketingMessageDispatcher::class)->deliverPrepared($outbound->id);
        $this->assertTrue($first['sent']);
        $memory = $conversation->fresh()->memory;
        $profile = $lead->fresh()->metadata;
        $this->assertSame([101, 102], array_column($memory['prices_delivered'], 'plan_id'));
        $this->assertSame([['plan_id' => 102, 'benefit' => 'Clases grupales']], array_map(fn ($b) => array_intersect_key($b, array_flip(['plan_id', 'benefit'])), $memory['benefits_delivered']));
        $this->assertSame($context['resolution'], $memory['last_reference_resolution']);
        $this->assertSame($outbound->id, $action->fresh()->metadata['commercial_delivery_receipt']['message_id']);
        $this->assertSame('executed', $action->fresh()->status);
        $this->assertSame('wamid.receipt.accepted', $action->fresh()->metadata['outbound']['provider_message_id']);
        $this->assertFalse(data_get($outbound->fresh()->metadata, 'outbox_delivery.receipt_pending'));
        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => preg_match('/\b(?:from|join)\s+["`]?plans\b/i', $sql) === 1)), 'Neither memory nor lead profile may re-read the live catalogue.');
        app(UltronCommercialDeliveryReceipt::class)->reconcile($outbound->fresh());
        app(MarketingMessageDispatcher::class)->deliverPrepared($outbound->id);
        $this->assertSame($memory, $conversation->fresh()->memory);
        $this->assertSame($profile, $lead->fresh()->metadata);
        Http::assertSentCount(1);
    }

    public function test_a_failed_receipt_keeps_the_provider_acceptance_and_can_reconcile_without_resending(): void
    {
        [$action, $outbound, $conversation] = $this->fixture();
        $fail = true;
        DB::listen(function (QueryExecuted $query) use (&$fail): void {
            if ($fail && str_contains($query->sql, 'update "marketing_conversations"') && str_contains($query->sql, '"memory"')) {
                $fail = false;
                throw new RuntimeException('synthetic receipt transaction failure');
            }
        });
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.receipt.before-crash']]], 200)]);
        $first = app(MarketingMessageDispatcher::class)->deliverPrepared($outbound->id);
        $this->assertTrue($first['sent']);
        $this->assertSame('sent', $outbound->fresh()->status);
        $this->assertSame('wamid.receipt.before-crash', $outbound->fresh()->meta_message_id);
        $this->assertTrue(data_get($outbound->fresh()->metadata, 'outbox_delivery.receipt_pending'));
        $this->assertArrayNotHasKey('commercial_delivery_receipt', $action->fresh()->metadata);
        $this->assertSame([], $conversation->fresh()->memory['prices_delivered']);
        $this->assertNotContains($outbound->id, app(WhatsappOutboxService::class)->due()->modelKeys());
        $second = app(MarketingMessageDispatcher::class)->deliverPrepared($outbound->id);
        $this->assertSame('already_delivered', $second['reason']);
        $this->assertSame([101, 102], array_column($conversation->fresh()->memory['prices_delivered'], 'plan_id'));
        $this->assertFalse(data_get($outbound->fresh()->metadata, 'outbox_delivery.receipt_pending'));
        Http::assertSentCount(1);
    }

    public function test_already_accepted_delivery_is_not_cancelled_by_later_flags_or_catalogue_state(): void
    {
        [$action, $outbound, $conversation, $lead] = $this->fixture();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.receipt.history']]], 200)]);
        app(MarketingMessageDispatcher::class)->deliverPrepared($outbound->id);
        $lead->forceFill(['do_not_contact' => true, 'phone' => null])->save();
        $conversation->forceFill(['human_takeover' => true, 'human_takeover_source' => 'manual', 'ai_enabled' => false])->save();
        $meta = $action->fresh()->metadata;
        $meta['commercial_catalog'] = ['contract' => 'ultron-commercial-catalog/1', 'hash' => str_repeat('0', 64)];
        $action->forceFill(['metadata' => $meta])->save();
        config(['marketing.ultron.enabled' => false]);
        $second = app(MarketingMessageDispatcher::class)->deliverPrepared($outbound->id);
        $this->assertTrue($second['sent']);
        $this->assertSame('already_delivered', $second['reason']);
        $this->assertSame('sent', $outbound->fresh()->status);
        Http::assertSentCount(1);
    }

    public static function nonDeliveries(): array
    {
        return ['queued' => ['queued'], 'unknown/dead' => ['dead'], 'dry run is not actual delivery' => ['dry_run']];
    }

    #[DataProvider('nonDeliveries')]
    public function test_non_deliveries_never_learn_delivered_facts(string $status): void
    {
        [$action, $outbound, $conversation] = $this->fixture();
        $outbound->forceFill(['status' => $status])->save();
        app(UltronCommercialDeliveryReceipt::class)->reconcile($outbound);
        $this->assertSame([], $conversation->fresh()->memory['prices_delivered']);
        $this->assertSame([], $conversation->fresh()->memory['benefits_delivered']);
        $this->assertArrayNotHasKey('commercial_delivery_receipt', $action->fresh()->metadata);
    }

    public function test_last_resort_preserves_the_offer_and_exact_context_without_recomputing_intent(): void
    {
        [$action, $outbound, $conversation, , $context] = $this->fixture('¿En qué más le puedo ayudar?',
            ['last_resort' => true, 'plans' => [], 'plan_id' => null, 'intent' => 'unknown']);
        $outbound->forceFill(['status' => 'sent', 'meta_message_id' => 'wamid.receipt.last-resort'])->save();
        app(UltronCommercialDeliveryReceipt::class)->reconcile($outbound);
        $this->assertSame($context['before_memory']['last_agent_offer'], $conversation->fresh()->memory['last_agent_offer']);
        $this->assertSame($context['resolution'], $conversation->fresh()->memory['last_reference_resolution']);
        $this->assertSame([], $conversation->fresh()->memory['prices_delivered']);
        $this->assertSame([], $conversation->fresh()->memory['benefits_delivered']);
        $this->assertTrue($action->fresh()->metadata['outbound']['sent']);
    }

    public function test_app_receipt_requires_both_confirmed_context_and_actual_delivered_links(): void
    {
        [$action, $outbound, $conversation] = $this->fixture('Descargue la app aquí: '.MobileAppCatalog::linksInline(),
            ['app_links_delivered' => true, 'plans' => []]);
        $outbound->forceFill(['status' => 'sent', 'meta_message_id' => 'wamid.receipt.app'])->save();
        app(UltronCommercialDeliveryReceipt::class)->reconcile($outbound);
        $this->assertNotEmpty($conversation->fresh()->memory['app_context']['links_sent_at']);
        $this->assertTrue($action->fresh()->metadata['commercial_delivery_receipt']['app_links_delivered']);
    }

    public function test_later_plan_renaming_never_changes_the_accepted_delivery_or_learned_plan_name(): void
    {
        [$action, $outbound, , $lead] = $this->fixture();
        (new Plan)->forceFill(['id' => 101, 'name' => 'Nombre vigente diferente no entregado', 'price' => 999999,
            'duration_days' => 30, 'active' => true, 'sellable' => true, 'benefits' => json_encode(['Dato vigente diferente'])])->save();
        $outbound->forceFill(['status' => 'sent', 'meta_message_id' => 'wamid.receipt.old-catalogue'])->save();
        app(UltronCommercialDeliveryReceipt::class)->reconcile($outbound);
        $profile = json_encode($lead->fresh()->metadata, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Plan sintético aceptado', $profile);
        $this->assertStringNotContainsString('Nombre vigente diferente', $profile);
        $this->assertSame([101, 102], $action->fresh()->metadata['commercial_delivery_receipt']['price_plan_ids']);
        $this->assertSame($outbound->body, $outbound->fresh()->body);
    }

    public function test_changed_body_stays_accepted_but_pending_receipt_without_learning_fabricated_content(): void
    {
        [$action, $outbound, $conversation] = $this->fixture();
        $outbound->forceFill(['status' => 'sent', 'meta_message_id' => 'wamid.receipt.changed-body', 'body' => 'Texto diferente al aceptado.'])->save();
        Http::fake();
        $result = app(WhatsappOutboxService::class)->deliver($outbound, '573000000001');
        $this->assertTrue($result['sent']);
        $this->assertSame('already_delivered', $result['reason']);
        $this->assertSame('sent', $outbound->fresh()->status);
        $this->assertTrue(data_get($outbound->fresh()->metadata, 'outbox_delivery.receipt_pending'));
        $this->assertArrayNotHasKey('commercial_delivery_receipt', $action->fresh()->metadata);
        $this->assertSame([], $conversation->fresh()->memory['prices_delivered']);
        Http::assertNothingSent();
    }

    public function test_an_already_sent_message_cannot_teach_a_different_customer_via_a_foreign_action(): void
    {
        [$action, $outbound, $conversation] = $this->fixture();
        [$otherAction, , $otherConversation] = $this->fixture();
        $outbound->forceFill(['status' => 'sent', 'meta_message_id' => 'wamid.receipt.foreign-action',
            'metadata' => array_merge($outbound->metadata, ['ai_action_id' => $otherAction->id])])->save();
        Http::fake();
        app(WhatsappOutboxService::class)->deliver($outbound, '573000000001');
        $this->assertSame([], $conversation->fresh()->memory['prices_delivered']);
        $this->assertSame([], $otherConversation->fresh()->memory['prices_delivered']);
        $this->assertArrayNotHasKey('commercial_delivery_receipt', $action->fresh()->metadata);
        $this->assertArrayNotHasKey('commercial_delivery_receipt', $otherAction->fresh()->metadata);
        $this->assertTrue(data_get($outbound->fresh()->metadata, 'outbox_delivery.receipt_pending'));
        Http::assertNothingSent();
    }

    public function test_retry_command_recovers_a_crash_after_provider_id_before_any_receipt_flag_without_resending(): void
    {
        [$action, $outbound, $conversation] = $this->fixture();
        // Durable provider acknowledgement, then process death before the hook.
        $outbound->forceFill(['status' => 'sent', 'meta_message_id' => 'wamid.receipt.crash-gap'])->save();
        $this->assertNull(data_get($outbound->metadata, 'outbox_delivery.receipt_pending'));
        $this->assertArrayNotHasKey('commercial_delivery_receipt', $action->fresh()->metadata);
        Http::fake();

        $this->artisan('marketing:retry-outbox')->assertSuccessful();
        $this->assertSame([101, 102], array_column($conversation->fresh()->memory['prices_delivered'], 'plan_id'));
        $this->assertSame($outbound->id, $action->fresh()->metadata['commercial_delivery_receipt']['message_id']);
        $memory = $conversation->fresh()->memory;
        $this->artisan('marketing:retry-outbox')->assertSuccessful();
        $this->assertSame($memory, $conversation->fresh()->memory);
        $this->assertSame('wamid.receipt.crash-gap', $outbound->fresh()->meta_message_id);
        Http::assertNothingSent();
    }

    public function test_receipt_recovery_is_bounded_respects_dry_run_and_excludes_old_generic_deliveries(): void
    {
        [$firstAction, $first, $firstConversation] = $this->fixture();
        [$secondAction, $second, $secondConversation] = $this->fixture();
        foreach ([$first, $second] as $message) {
            $message->forceFill(['status' => 'sent', 'meta_message_id' => 'wamid.receipt.bounded.'.$message->id])->save();
        }
        $old = $first->replicate()->forceFill(['meta_message_id' => 'wamid.receipt.generic-history',
            'metadata' => ['origin' => 'legacy', 'recipient' => '573000000001']]);
        $old->save();
        $oldState = $old->fresh()->getAttributes();
        Http::fake();

        $this->artisan('marketing:retry-outbox', ['--dry-run' => true, '--limit' => 1])->assertSuccessful();
        $this->assertArrayNotHasKey('commercial_delivery_receipt', $firstAction->fresh()->metadata);
        $this->assertArrayNotHasKey('commercial_delivery_receipt', $secondAction->fresh()->metadata);
        $this->artisan('marketing:retry-outbox', ['--limit' => 1])->assertSuccessful();
        $this->assertArrayHasKey('commercial_delivery_receipt', $firstAction->fresh()->metadata);
        $this->assertArrayNotHasKey('commercial_delivery_receipt', $secondAction->fresh()->metadata);
        $this->assertSame([], $secondConversation->fresh()->memory['prices_delivered']);
        $this->artisan('marketing:retry-outbox', ['--limit' => 1])->assertSuccessful();
        $this->assertArrayHasKey('commercial_delivery_receipt', $secondAction->fresh()->metadata);
        $this->assertSame([101, 102], array_column($firstConversation->fresh()->memory['prices_delivered'], 'plan_id'));
        $this->assertSame($oldState, $old->fresh()->getAttributes());
        Http::assertNothingSent();
    }

    public static function newerInboundTexts(): array
    {
        return ['with a question' => ['Quiero ganar masa muscular. ¿Cómo puedo empezar?', false],
            'without any question' => ['Quiero ganar masa muscular.', false],
            'accepted historical shape without a question or journal' => ['Quiero ganar masa muscular.', true]];
    }

    #[DataProvider('newerInboundTexts')]
    public function test_a_late_receipt_does_not_regress_newer_customer_memory_or_profile(string $newerText, bool $historicalAcceptedShape): void
    {
        [$olderAction, $older, $conversation, $lead, $context] = $this->fixture();
        $older->forceFill(['status' => 'sent', 'meta_message_id' => 'wamid.receipt.old-pending'])->save();
        $newerSource = MarketingMessage::create(['conversation_id' => $conversation->id, 'direction' => 'inbound',
            'sender_type' => 'lead', 'body' => $newerText, 'meta_message_id' => 'wamid.receipt.new-source']);
        $body = 'Puede conocer el gimnasio. ¿Le gustaría agendar una visita?';
        $newerContext = array_replace($context, ['plans' => [], 'intent' => 'unknown',
            'resolution' => ['type' => ReferenceResolver::NONE, 'accepted_source' => 'newer-turn'],
            'body_sha256' => hash('sha256', $body)]);
        $newerAction = MarketingAiAction::create(['lead_id' => $lead->id, 'conversation_id' => $conversation->id,
            'action_type' => 'reply', 'status' => 'executed', 'source_type' => 'inbound_message',
            'source_event_id' => $newerSource->id, 'idempotency_key' => $newerSource->meta_message_id,
            'metadata' => ['commercial_delivery_context' => $newerContext]]);
        $prepared = app(MarketingMessageDispatcher::class)->dispatchWhatsapp($lead, 'whatsapp', $body,
            ['origin' => 'ultron', 'ai_action_id' => $newerAction->id], conversation: $conversation, deferDelivery: true);
        $newer = MarketingMessage::find($prepared['message_id']);
        $newer->forceFill(['status' => 'sent', 'meta_message_id' => 'wamid.receipt.newer'])->save();
        app(UltronCommercialDeliveryReceipt::class)->reconcile($newer);
        if ($historicalAcceptedShape) {
            // Reproduce the durable acknowledgement shape used before this
            // journal existed, without changing the Legacy implementation.
            $metadata = $newerAction->fresh()->metadata;
            unset($metadata['commercial_delivery_receipt'], $metadata['commercial_delivery_context']);
            $newerAction->forceFill(['metadata' => $metadata])->save();
            $this->assertNull(data_get($conversation->fresh()->memory, 'last_user_question'));
        }
        $latestMemory = $conversation->fresh()->memory;
        $latestProfile = $lead->fresh()->metadata;
        if (str_contains($newerText, '?')) {
            $this->assertSame($newerSource->id, $latestMemory['last_user_question']['message_id']);
        }

        app(UltronCommercialDeliveryReceipt::class)->reconcile($older);
        $this->assertSame($latestMemory, $conversation->fresh()->memory);
        $this->assertSame($latestProfile, $lead->fresh()->metadata);
        $receipt = $olderAction->fresh()->metadata['commercial_delivery_receipt'];
        $this->assertFalse($receipt['memory_applied']);
        $this->assertSame('newer_turn_recorded', $receipt['memory_skip_reason']);
        $this->assertSame([101, 102], $receipt['price_plan_ids']);
        $this->assertSame('sent', $older->fresh()->status);
        $this->assertFalse(data_get($older->fresh()->metadata, 'outbox_delivery.receipt_pending'));
    }

    public function test_receipt_recovery_keeps_an_invalid_journal_pending_and_continues_without_resending(): void
    {
        [$invalidAction, $invalid, $conversation] = $this->fixture();
        [$validAction, $valid] = $this->fixture();
        $invalid->forceFill(['status' => 'sent', 'meta_message_id' => 'wamid.receipt.invalid', 'body' => 'Changed after acceptance'])->save();
        $valid->forceFill(['status' => 'sent', 'meta_message_id' => 'wamid.receipt.valid'])->save();
        Http::fake();

        $this->artisan('marketing:retry-outbox', ['--limit' => 1])->assertSuccessful();
        $this->assertArrayNotHasKey('commercial_delivery_receipt', $invalidAction->fresh()->metadata);
        $this->assertTrue(data_get($invalid->fresh()->metadata, 'outbox_delivery.receipt_pending'));
        $this->assertSame('sent', $invalid->fresh()->status);
        $this->assertSame([], $conversation->fresh()->memory['prices_delivered']);
        $this->assertArrayNotHasKey('commercial_delivery_receipt', $validAction->fresh()->metadata);
        // One broken journal must not monopolize a bounded batch forever.
        $this->travel(2)->minutes(); // Even after its retry becomes eligible.
        $this->artisan('marketing:retry-outbox', ['--limit' => 1])->assertSuccessful();
        $this->travelBack();
        $this->assertArrayHasKey('commercial_delivery_receipt', $validAction->fresh()->metadata);
        $this->assertSame(0, $invalid->fresh()->send_attempts);
        $this->assertSame(0, $valid->fresh()->send_attempts);
        Http::assertNothingSent();
    }

    public function test_an_accepted_individual_quote_records_its_exact_price_without_a_full_list_item(): void
    {
        [$action, $outbound, $conversation] = $this->fixture('El valor es $65.000 COP.', ['plan_id' => 101,
            'plans' => [['id' => 101, 'name' => 'Plan sintético aceptado', 'price' => '65000', 'duration_days' => 30, 'benefits' => []]]]);
        $outbound->forceFill(['status' => 'sent', 'meta_message_id' => 'wamid.receipt.individual-quote'])->save();

        app(UltronCommercialDeliveryReceipt::class)->reconcile($outbound);
        $this->assertSame([101], $action->fresh()->metadata['commercial_delivery_receipt']['price_plan_ids']);
        $this->assertSame([101], array_column($conversation->fresh()->memory['prices_delivered'], 'plan_id'));
        $this->assertTrue($action->fresh()->metadata['commercial_delivery_receipt']['memory_applied']);
    }

    public function test_a_newer_unaccepted_action_does_not_hide_facts_of_a_real_accepted_delivery(): void
    {
        [$action, $outbound, $conversation, $lead] = $this->fixture();
        $source = MarketingMessage::create(['conversation_id' => $conversation->id, 'direction' => 'inbound',
            'sender_type' => 'lead', 'body' => 'Gracias', 'meta_message_id' => 'wamid.receipt.pending-next']);
        MarketingAiAction::create(['lead_id' => $lead->id, 'conversation_id' => $conversation->id,
            'action_type' => 'reply', 'status' => 'executed', 'source_type' => 'inbound_message',
            'source_event_id' => $source->id, 'idempotency_key' => $source->meta_message_id,
            'metadata' => ['outbound' => ['sent' => false, 'provider_message_id' => null]]]);
        $outbound->forceFill(['status' => 'sent', 'meta_message_id' => 'wamid.receipt.actual-ack'])->save();

        app(UltronCommercialDeliveryReceipt::class)->reconcile($outbound);
        $this->assertTrue($action->fresh()->metadata['commercial_delivery_receipt']['memory_applied']);
        $this->assertSame([101, 102], array_column($conversation->fresh()->memory['prices_delivered'], 'plan_id'));
    }
}
