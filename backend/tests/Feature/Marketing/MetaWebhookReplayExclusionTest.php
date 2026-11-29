<?php

namespace Tests\Feature\Marketing;

use App\Jobs\ProcessMetaWebhookEvent;
use App\Models\MarketingMessage;
use App\Models\MetaWebhookEvent;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Chaos\ChaosTestCase;

/** Durable event recovery, real queue middleware, no external providers. */
class MetaWebhookReplayExclusionTest extends ChaosTestCase
{
    private function persistedEvent(): MetaWebhookEvent
    {
        $payload = $this->inboundMessage('573000000001', 'Hola', waid: 'wamid.replay-exclusion.synthetic');
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);

        $event = MetaWebhookEvent::create(['correlation_id' => 'synthetic-replay-exclusion',
            'payload_hash' => hash('sha256', $raw), 'object' => 'whatsapp_business_account',
            'phone_number_id' => 'PNID-CHAOS', 'payload' => $payload, 'payload_bytes' => strlen($raw),
            'messages_count' => 1, 'statuses_count' => 0, 'status' => MetaWebhookEvent::STATUS_PENDING,
            'attempts' => 0]);
        $event->forceFill(['created_at' => now()->subMinutes(30)])->save();

        return $event;
    }

    public function test_a_lost_job_enqueue_lock_does_not_suppress_recovery_or_get_force_released(): void
    {
        $event = $this->persistedEvent();
        $job = new ProcessMetaWebhookEvent($event->id);
        // A previous deployment or lost queued job may have left this key.
        // Only this fixture owns it: the recovery must not delete its lease.
        $key = UniqueLock::getKey($job);
        $abandoned = Cache::lock($key, 600);
        $this->assertTrue($abandoned->get());
        try {
            $this->artisan('marketing:replay-webhooks', ['--minutes' => 10])->assertSuccessful();
            $this->assertSame(MetaWebhookEvent::STATUS_PROCESSED, $event->fresh()->status);
            $this->assertSame(1, MarketingMessage::where('direction', 'inbound')->count());
            $this->assertFalse(Cache::lock($key, 600)->get(), 'Recovery must not force-release an existing enqueue lock.');

            $this->artisan('marketing:replay-webhooks', ['--id' => $event->id])->assertSuccessful();
            $this->assertSame(MetaWebhookEvent::STATUS_PROCESSED, $event->fresh()->status);
            $this->assertSame(1, MarketingMessage::where('direction', 'inbound')->count());
        } finally {
            $abandoned->release(); // Owner-specific cleanup, never forceRelease.
        }
    }

    public function test_recovery_respects_an_active_execution_lease_and_processes_after_its_owner_releases_it(): void
    {
        $event = $this->persistedEvent();
        $job = new ProcessMetaWebhookEvent($event->id);
        [$middleware] = $job->middleware();
        $key = $middleware->getLockKey($job);
        $running = Cache::lock($key, $middleware->expiresAfter);
        $this->assertTrue($running->get());
        try {
            $this->artisan('marketing:replay-webhooks', ['--minutes' => 10])->assertSuccessful();
            $this->assertSame(MetaWebhookEvent::STATUS_PENDING, $event->fresh()->status);
            $this->assertSame(0, $event->fresh()->attempts);
            $this->assertSame(0, MarketingMessage::where('direction', 'inbound')->count());
            $this->assertFalse(Cache::lock($key, $middleware->expiresAfter)->get(), 'Replay must not remove a running worker lease.');
        } finally {
            $running->release();
        }

        $this->artisan('marketing:replay-webhooks', ['--minutes' => 10])->assertSuccessful();
        $this->assertSame(MetaWebhookEvent::STATUS_PROCESSED, $event->fresh()->status);
        $this->assertSame(1, MarketingMessage::where('direction', 'inbound')->count());
    }
}
