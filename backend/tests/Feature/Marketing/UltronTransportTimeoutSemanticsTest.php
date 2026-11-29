<?php

namespace Tests\Feature\Marketing;

use App\Jobs\SendUltronEventToN8n;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Services\Marketing\MarketingAgentSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Documents the external timeout boundary; fake n8n only, never an LLM call. */
final class UltronTransportTimeoutSemanticsTest extends TestCase
{
    use RefreshDatabase;

    private function event(): MarketingAutomationEvent
    {
        config(['marketing.ultron.enabled' => true,
            'marketing.ultron.webhook_url' => 'https://n8n.example.test/webhook/ultron-timeout',
            'automation.webhook_secret' => 'synthetic-timeout-secret',
            'marketing.inbound.auto_analyze' => false]);
        Http::preventStrayRequests();
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound',
            'phone' => '3000000001', 'name' => 'Synthetic transport', 'status' => MarketingLead::STATUS_NEW]);
        $conversation = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp',
            'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false]);
        $message = MarketingMessage::create(['conversation_id' => $conversation->id, 'direction' => 'inbound',
            'sender_type' => 'lead', 'body' => 'Consulta sintética.', 'meta_message_id' => 'wamid.synthetic.timeout']);

        return MarketingAutomationEvent::create(['event_type' => MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED,
            'lead_id' => $lead->id, 'conversation_id' => $conversation->id, 'message_id' => $message->id,
            'idempotency_key' => $message->meta_message_id, 'status' => MarketingAutomationEvent::STATUS_PENDING,
            'payload_json' => ['conversation_id' => $conversation->id, 'message_id' => $message->id]]);
    }

    public function test_sequential_retry_can_repeat_remote_inference_after_acceptance_before_timeout(): void
    {
        $event = $this->event();
        $acceptedRemoteExecutions = 0;
        $keys = [];
        Http::fake(function ($request) use (&$acceptedRemoteExecutions, &$keys) {
            $keys[] = $request->header('X-Idempotency-Key')[0];
            $acceptedRemoteExecutions++;
            if ($acceptedRemoteExecutions === 1) {
                throw new ConnectionException('Synthetic response timeout after fake remote acceptance.');
            }

            return Http::response(['ok' => true], 200);
        });
        $job = new SendUltronEventToN8n($event->id);
        try {
            $job->handle(app(MarketingAgentSwitch::class));
            $this->fail('A response timeout must remain visible to the queue worker.');
        } catch (ConnectionException) {
            $this->assertSame(MarketingAutomationEvent::STATUS_FAILED, $event->fresh()->status);
            $this->assertSame(1, $event->fresh()->attempts);
        }
        // A later sequential queue attempt has no live execution lease. The
        // same key is transmitted; that alone cannot deduplicate remote work.
        $job->handle(app(MarketingAgentSwitch::class));
        $this->assertSame([$event->idempotency_key, $event->idempotency_key], $keys);
        $this->assertSame(2, $acceptedRemoteExecutions, 'Simulated remote work, not paid model results.');
        $this->assertSame(2, $event->fresh()->attempts);
        $this->assertSame(MarketingAutomationEvent::STATUS_SENT, $event->fresh()->status);
        $this->assertSame(0, MarketingMessage::where('direction', 'outbound')->count());
    }

    public function test_a_known_success_does_not_repeat_the_remote_request(): void
    {
        $event = $this->event();
        Http::fake(['n8n.example.test/*' => Http::response(['ok' => true], 200)]);
        $job = new SendUltronEventToN8n($event->id);
        $job->handle(app(MarketingAgentSwitch::class));
        $job->handle(app(MarketingAgentSwitch::class));

        Http::assertSentCount(1);
        $this->assertSame(1, $event->fresh()->attempts);
        $this->assertSame(MarketingAutomationEvent::STATUS_SENT, $event->fresh()->status);
    }
}
