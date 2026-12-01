<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingAiAction;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\MarketingMessageDispatcher;
use App\Services\Marketing\Ultron\UltronCommercialCatalog;
use App\Services\Marketing\WhatsappOutboxService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Synthetic local messages/provider only; no real WhatsApp or production DB. */
class OutboxConcurrencyRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Los salientes de estas pruebas son de la IA: el outbox pregunta a `UltronScope::authorizes()` (A.2), y
        // con el techo apagado no sale ninguno. ULTRON encendido; el alcance es el modo General de la batería.
        config()->set('marketing.ultron.enabled', true);
    }

    private function queued(array $attributes = []): MarketingMessage
    {
        config(['meta.enabled' => true, 'meta.access_token' => 'synthetic-outbox-token',
            'meta.app_secret' => 'synthetic-secret', 'meta.whatsapp_phone_number_id' => '123456']);
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound',
            'phone' => '3000000001', 'name' => 'Synthetic', 'status' => MarketingLead::STATUS_NEW]);
        $conversation = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp',
            'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false]);

        $message = MarketingMessage::create($attributes + ['conversation_id' => $conversation->id,
            'direction' => 'outbound', 'sender_type' => 'ai', 'body' => 'Respuesta sintética completa.',
            'status' => 'queued', 'metadata' => ['recipient' => '573000000001']]);
        // Timestamps are deliberately not mass assignable in the production model.
        $message->forceFill($attributes)->save();

        return $message;
    }

    private function preparedUltron(string $origin = 'ultron'): array
    {
        // El antiguo «sin canario» (sin restricción) es el modo General, el estado por defecto de la batería.
        config(['marketing.ultron.enabled' => true]);
        $seed = $this->queued();
        $conversation = $seed->conversation;
        $source = MarketingMessage::create(['conversation_id' => $conversation->id, 'direction' => 'inbound',
            'sender_type' => 'lead', 'body' => '¿Qué planes tienen?', 'meta_message_id' => 'wamid.synthetic.source.'.$seed->id]);
        $action = MarketingAiAction::create(['lead_id' => $conversation->lead_id, 'conversation_id' => $conversation->id,
            'action_type' => 'reply', 'status' => 'executed', 'source_type' => 'inbound_message',
            'source_event_id' => $source->id, 'idempotency_key' => $source->meta_message_id]);
        $prepared = app(MarketingMessageDispatcher::class)->dispatchWhatsapp($conversation->lead, 'whatsapp',
            'Respuesta preparada sintética.', ['origin' => $origin, 'ai_action_id' => $action->id],
            conversation: $conversation, deferDelivery: true);

        return [$prepared, $source, $conversation, $action];
    }

    private function newerInbound(MarketingConversation $conversation): MarketingMessage
    {
        $message = MarketingMessage::create(['conversation_id' => $conversation->id, 'direction' => 'inbound',
            'sender_type' => 'lead', 'body' => 'Cambié de intención.', 'meta_message_id' => 'wamid.synthetic.new.'.$conversation->id]);
        MarketingAutomationEvent::create(['event_type' => MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED,
            'lead_id' => $conversation->lead_id, 'conversation_id' => $conversation->id, 'message_id' => $message->id,
            'payload_json' => [], 'status' => MarketingAutomationEvent::STATUS_PENDING, 'idempotency_key' => $message->meta_message_id]);

        return $message;
    }

    public function test_two_old_instances_of_one_outbound_do_not_send_twice(): void
    {
        $message = $this->queued();
        $first = $message->fresh();
        $stale = $message->fresh();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.one']]], 200)]);
        $outbox = app(WhatsappOutboxService::class);
        $this->assertTrue($outbox->deliver($first, '573000000001')['sent']);
        $again = $outbox->deliver($stale, '573000000001');
        $this->assertSame('already_delivered', $again['reason']);
        Http::assertSentCount(1);
        $this->assertSame(1, $message->fresh()->send_attempts);
    }

    public function test_a_safe_queued_orphan_is_recoverable_without_a_second_message(): void
    {
        $message = $this->queued(['created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10),
            'metadata' => ['recipient' => '573000000001', 'outbox_deferred' => true]]);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.recovered']]], 200)]);
        $this->assertContains($message->id, app(WhatsappOutboxService::class)->due()->modelKeys());
        $this->artisan('marketing:retry-outbox')->assertSuccessful();
        $this->assertSame('sent', $message->fresh()->status);
        $this->artisan('marketing:retry-outbox')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertSame(1, MarketingMessage::where('direction', 'outbound')->count());
    }

    public function test_a_transport_timeout_has_unknown_acceptance_and_is_not_automatically_resent(): void
    {
        // Deferred advisor path only: any other outbound is retried (see OutboxDeliveryTest).
        $message = $this->queued(['metadata' => ['recipient' => '573000000001', 'outbox_deferred' => true]]);
        $requests = 0;
        Http::fake(function () use (&$requests) {
            $requests++;
            throw new ConnectionException('synthetic timeout; no network');
        });
        $result = app(WhatsappOutboxService::class)->deliver($message, '573000000001');
        $this->assertFalse($result['sent']);
        $this->assertFalse($result['retryable']);
        $this->assertSame('delivery_outcome_unknown', $result['reason']);
        $this->assertSame('dead', $message->fresh()->status);
        $this->assertNull($message->fresh()->next_attempt_at);
        $this->assertSame('unknown', data_get($message->fresh()->metadata, 'outbox_delivery.state'));
        $this->artisan('marketing:retry-outbox')->assertSuccessful();
        $this->assertSame(1, $requests);
    }

    public function test_an_exception_inside_the_send_is_unknown_only_on_the_deferred_path(): void
    {
        $deferred = $this->queued(['metadata' => ['recipient' => '573000000001', 'outbox_deferred' => true]]);
        $plain = $this->queued();
        Http::fake();
        DB::listen(function (QueryExecuted $query): void {
            if (str_contains($query->sql, 'marketing_message_attachments')) {
                throw new RuntimeException('synthetic failure inside the send block');
            }
        });
        $outbox = app(WhatsappOutboxService::class);
        $this->assertSame('delivery_outcome_unknown', $outbox->deliver($deferred, '573000000001')['reason']);
        $this->assertSame('dead', $deferred->fresh()->status);
        $thrown = null;
        try {
            $outbox->deliver($plain, '573000000001');
        } catch (RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertSame('synthetic failure inside the send block', $thrown?->getMessage(),
            'Outside the deferred path the exception reaches the caller.');
        $this->assertSame('queued', $plain->fresh()->status);
        $this->assertSame('in_flight', data_get($plain->fresh()->metadata, 'outbox_delivery.state'));
        Http::assertNothingSent();
    }

    public function test_an_accepted_post_without_a_provider_id_is_unknown_only_on_the_deferred_path(): void
    {
        $deferred = $this->queued(['metadata' => ['recipient' => '573000000001', 'outbox_deferred' => true]]);
        $plain = $this->queued();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => []], 200)]);
        $outbox = app(WhatsappOutboxService::class);
        $this->assertSame('delivery_outcome_unknown', $outbox->deliver($deferred, '573000000001')['reason']);
        $this->assertSame('unknown', data_get($deferred->fresh()->metadata, 'outbox_delivery.state'));
        $result = $outbox->deliver($plain, '573000000001');
        $this->assertSame('provider_send_failed', $result['reason']);
        $this->assertFalse($result['retryable']);
        $this->assertSame('dead', $plain->fresh()->status);
        $this->assertNotSame('unknown', data_get($plain->fresh()->metadata, 'outbox_delivery.state'));
        Http::assertSentCount(2);
    }

    public function test_an_expired_inflight_attempt_becomes_visible_unknown_without_a_new_post(): void
    {
        $message = $this->queued(['send_attempts' => 1, 'updated_at' => now()->subMinutes(10),
            'metadata' => ['recipient' => '573000000001', 'outbox_delivery' => [
                'protocol' => WhatsappOutboxService::DELIVERY_PROTOCOL,
                'state' => 'in_flight', 'started_at' => now()->subMinutes(10)->toIso8601String(),
                'claim' => 'synthetic-claim',
            ]]]);
        Http::preventStrayRequests();
        Http::fake();
        $this->assertContains($message->id, app(WhatsappOutboxService::class)->due()->modelKeys());
        $result = app(WhatsappOutboxService::class)->deliver($message, '573000000001');
        $this->assertSame('delivery_outcome_unknown', $result['reason']);
        $this->assertSame('dead', $message->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_a_live_inflight_attempt_is_not_reentered_or_overwritten(): void
    {
        $message = $this->queued(['send_attempts' => 1, 'metadata' => [
            'recipient' => '573000000001', 'outbox_delivery' => [
                'state' => 'in_flight', 'started_at' => now()->toIso8601String(), 'claim' => 'live-claim',
            ]]]);
        Http::fake();
        $result = app(WhatsappOutboxService::class)->deliver($message, '573000000001');
        $this->assertSame('delivery_in_progress', $result['reason']);
        $this->assertFalse($result['retryable']);
        $this->assertSame('in_flight', data_get($message->fresh()->metadata, 'outbox_delivery.state'));
        $this->assertSame(1, $message->fresh()->send_attempts);
        Http::assertNothingSent();
    }

    public function test_preparation_stores_one_reply_without_a_post_and_delivery_reuses_it(): void
    {
        $seed = $this->queued();
        $conversation = $seed->conversation;
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.prepared']]], 200)]);
        $dispatcher = app(MarketingMessageDispatcher::class);
        $prepared = $dispatcher->dispatchWhatsapp($conversation->lead, 'whatsapp', 'Preparada dentro de la transacción.',
            conversation: $conversation, deferDelivery: true);
        $this->assertTrue($prepared['queued']);
        $this->assertFalse($prepared['sent']);
        $this->assertFalse($prepared['dry_run']);
        $this->assertSame('transaction_deferred', $prepared['reason']);
        Http::assertNothingSent();
        $sent = $dispatcher->deliverPrepared($prepared['message_id']);
        $this->assertTrue($sent['sent']);
        $this->assertSame('wamid.synthetic.prepared', $sent['provider_message_id']);
        $again = $dispatcher->deliverPrepared($prepared['message_id']);
        $this->assertSame('already_delivered', $again['reason']);
        Http::assertSentCount(1);
        $this->assertSame(1, MarketingMessage::where('body', 'Preparada dentro de la transacción.')->count());
    }

    public function test_rollback_removes_the_prepared_outbound_without_contacting_provider(): void
    {
        $seed = $this->queued();
        Http::fake();
        DB::beginTransaction();
        try {
            $prepared = app(MarketingMessageDispatcher::class)->dispatchWhatsapp($seed->conversation->lead,
                'whatsapp', 'Esta respuesta se revierte.', conversation: $seed->conversation, deferDelivery: true);
            $this->assertNotNull(MarketingMessage::find($prepared['message_id']));
        } finally {
            DB::rollBack();
        }
        $this->assertNull(MarketingMessage::find($prepared['message_id']));
        Http::assertNothingSent();
    }

    public function test_prepared_delivery_rechecks_a_subsequent_opt_out(): void
    {
        $seed = $this->queued();
        Http::fake();
        $dispatcher = app(MarketingMessageDispatcher::class);
        $prepared = $dispatcher->dispatchWhatsapp($seed->conversation->lead, 'whatsapp', 'No debe entregarse tras opt-out.',
            conversation: $seed->conversation, deferDelivery: true);
        $seed->conversation->lead->forceFill(['do_not_contact' => true])->save();
        $result = $dispatcher->deliverPrepared($prepared['message_id']);
        $this->assertFalse($result['sent']);
        $this->assertSame('do_not_contact', $result['reason']);
        $this->assertSame('dead', MarketingMessage::find($prepared['message_id'])->status);
        Http::assertNothingSent();
    }

    public function test_orphan_recovery_reuses_the_same_opt_out_authority_as_prepared_delivery(): void
    {
        $seed = $this->queued();
        Http::fake();
        $prepared = app(MarketingMessageDispatcher::class)->dispatchWhatsapp($seed->conversation->lead,
            'whatsapp', 'No debe salir por rescate tras opt-out.', conversation: $seed->conversation, deferDelivery: true);
        $message = MarketingMessage::find($prepared['message_id']);
        $message->forceFill(['updated_at' => now()->subMinutes(10)])->save();
        $seed->conversation->lead->forceFill(['do_not_contact' => true])->save();
        $this->artisan('marketing:retry-outbox')->assertSuccessful();
        $this->assertSame('dead', $message->fresh()->status);
        $this->assertSame('do_not_contact', $message->fresh()->last_error_message);
        Http::assertNothingSent();
    }

    public function test_historical_queued_backlog_is_not_automatically_activated_by_the_new_recovery(): void
    {
        $message = $this->queued(['created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10)]);
        Http::fake();
        $this->assertNotContains($message->id, app(WhatsappOutboxService::class)->due()->modelKeys());
        $this->artisan('marketing:retry-outbox')->assertSuccessful();
        $this->assertSame('queued', $message->fresh()->status);
        $this->assertSame(0, $message->fresh()->send_attempts);
        Http::assertNothingSent();
    }

    public static function ultronOrigins(): array
    {
        return ['model reply' => ['ultron'], 'recovery fallback' => ['ultron_recovery_fallback'],
            'critic fallback' => ['ultron_critic_fallback']];
    }

    #[DataProvider('ultronOrigins')]
    public function test_deferred_reply_and_fallback_do_not_answer_a_superseded_source(string $origin): void
    {
        Http::fake();
        [$prepared, , $conversation] = $this->preparedUltron($origin);
        $this->newerInbound($conversation);
        $result = app(MarketingMessageDispatcher::class)->deliverPrepared($prepared['message_id']);
        $this->assertSame('superseded', $result['reason']);
        $this->assertFalse($result['sent']);
        $this->assertSame('dead', MarketingMessage::find($prepared['message_id'])->status);
        Http::assertNothingSent();
    }

    public function test_a_newer_message_for_another_customer_does_not_block_the_original_customer(): void
    {
        [$prepared] = $this->preparedUltron('ultron_recovery_fallback');
        $other = $this->queued();
        $this->newerInbound($other->conversation);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.only-customer-one']]], 200)]);
        $this->assertTrue(app(MarketingMessageDispatcher::class)->deliverPrepared($prepared['message_id'])['sent']);
        Http::assertSentCount(1);
    }

    public function test_a_foreign_customer_action_cannot_authorize_delivery(): void
    {
        [$prepared] = $this->preparedUltron();
        [, , , $otherAction] = $this->preparedUltron();
        $message = MarketingMessage::find($prepared['message_id']);
        $message->forceFill(['metadata' => array_merge($message->metadata, ['ai_action_id' => $otherAction->id])])->save();
        Http::fake();
        $this->assertSame('source_context_mismatch', app(MarketingMessageDispatcher::class)->deliverPrepared($message->id)['reason']);
        Http::assertNothingSent();
    }

    public static function revokedUltronPermissions(): array
    {
        return ['master' => ['master', 'ultron_disabled'], 'manual takeover' => ['human', 'human_takeover'],
            'conversation AI disabled' => ['ai', 'ai_disabled'], 'closed conversation' => ['closed', 'conversation_closed']];
    }

    #[DataProvider('revokedUltronPermissions')]
    public function test_prepared_ultron_delivery_never_grants_revoked_permissions(string $change, string $reason): void
    {
        [$prepared, , $conversation] = $this->preparedUltron();
        match ($change) {
            'master' => config(['marketing.ultron.enabled' => false]),
            'human' => $conversation->forceFill(['human_takeover' => true, 'human_takeover_source' => 'manual'])->save(),
            'ai' => $conversation->forceFill(['ai_enabled' => false])->save(),
            'closed' => $conversation->forceFill(['status' => 'closed'])->save(),
        };
        Http::fake();
        $this->assertSame($reason, app(MarketingMessageDispatcher::class)->deliverPrepared($prepared['message_id'])['reason']);
        Http::assertNothingSent();
    }

    public static function changedCatalogueValues(): array
    {
        return ['price' => ['price', '87000'], 'benefits' => ['benefits', ['Beneficio actualizado verificado']],
            'eligibility' => ['sellable', false]];
    }

    #[DataProvider('changedCatalogueValues')]
    public function test_catalogue_changes_after_prepare_are_not_sent_or_repaired(string $field, mixed $value): void
    {
        $plan = Plan::create(['name' => 'Synthetic eligible plan', 'price' => 65000, 'duration_days' => 30,
            'active' => true, 'sellable' => true, 'benefits' => json_encode(['Beneficio inicial verificado'])]);
        [$prepared, , , $action] = $this->preparedUltron();
        $stamp = UltronCommercialCatalog::stamp(app(UltronCommercialCatalog::class)->capture());
        $action->forceFill(['metadata' => ['commercial_catalog' => $stamp]])->save();
        $plan->forceFill([$field => $field === 'benefits' ? json_encode($value) : $value])->save();
        Http::fake();
        $result = app(MarketingMessageDispatcher::class)->deliverPrepared($prepared['message_id']);
        $this->assertSame('catalog_changed', $result['reason']);
        $this->assertFalse($result['sent']);
        $this->assertSame('Respuesta preparada sintética.', MarketingMessage::find($prepared['message_id'])->body);
        Http::assertNothingSent();
    }

    public function test_the_same_catalogue_stamp_still_allows_one_delivery(): void
    {
        Plan::create(['name' => 'Synthetic eligible unchanged plan', 'price' => 65000, 'duration_days' => 30,
            'active' => true, 'sellable' => true, 'benefits' => json_encode(['Beneficio verificado'])]);
        [$prepared, , , $action] = $this->preparedUltron();
        $action->forceFill(['metadata' => ['commercial_catalog' => UltronCommercialCatalog::stamp(app(UltronCommercialCatalog::class)->capture())]])->save();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.synthetic.unchanged-catalogue']]], 200)]);
        $this->assertTrue(app(MarketingMessageDispatcher::class)->deliverPrepared($prepared['message_id'])['sent']);
        Http::assertSentCount(1);
    }
}
