<?php

namespace Tests\Unit\Marketing\Ultron;

use App\Jobs\ProcessMetaWebhookEvent;
use App\Jobs\SendUltronEventToN8n;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UltronDeliveryJobExclusionTest extends TestCase
{
    public static function eventJobs(): array
    {
        return ['meta ingestion' => [ProcessMetaWebhookEvent::class], 'ultron notification' => [SendUltronEventToN8n::class]];
    }

    public function test_n8n_unique_contract_rejects_duplicate_enqueue_but_allows_another_event(): void
    {
        $class = SendUltronEventToN8n::class;
        $job = new $class(999001);
        $duplicate = new $class(999001);
        $other = new $class(999002);
        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $lock = new UniqueLock(Cache::store());
        $this->assertTrue($lock->acquire($job));
        try {
            $this->assertFalse($lock->acquire($duplicate));
            $this->assertTrue($lock->acquire($other));
        } finally {
            $lock->release($job);
            $lock->release($other);
        }
        $this->assertTrue($lock->acquire($duplicate), 'The standard worker can release its completed/failed unique job.');
        $lock->release($duplicate);
    }

    public function test_meta_ingestion_keeps_recovery_enqueue_available_and_excludes_at_execution_instead(): void
    {
        $job = new ProcessMetaWebhookEvent(999001);
        $this->assertNotInstanceOf(ShouldBeUnique::class, $job);
        $this->assertInstanceOf(WithoutOverlapping::class, $job->middleware()[0]);
        $this->assertSame('meta-webhook-event:999001', $job->uniqueId());
    }

    #[DataProvider('eventJobs')]
    public function test_the_real_queue_middleware_excludes_overlap_and_does_not_block_another_event(string $class): void
    {
        $job = (new $class(999011))->withFakeQueueInteractions();
        $duplicate = (new $class(999011))->withFakeQueueInteractions();
        $other = (new $class(999012))->withFakeQueueInteractions();
        [$middleware] = $job->middleware();
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware);
        $ran = [];
        $middleware->handle($job, function () use ($duplicate, $other, &$ran): void {
            $ran[] = 'first';
            $duplicate->middleware()[0]->handle($duplicate, function () use (&$ran): void {
                $ran[] = 'duplicate';
            });
            $other->middleware()[0]->handle($other, function () use (&$ran): void {
                $ran[] = 'other';
            });
        });
        $this->assertSame(['first', 'other'], $ran);
        $duplicate->assertReleased(10);
        $job->assertNotReleased();
        $other->assertNotReleased();
        $this->assertGreaterThan(0, $middleware->expiresAfter);
    }

    #[DataProvider('eventJobs')]
    public function test_the_execution_lease_expires_before_the_lane_redelivers_a_job_whose_worker_died(string $class): void
    {
        $job = new $class(999021);
        [$middleware] = $job->middleware();
        $lane = collect(config('queue.lanes'))->firstWhere('queue', $job->queue);
        $this->assertNotNull($lane, 'The job must be born on a configured lane.');
        $retryAfter = (int) config('queue.connections.'.$lane['connection'].'.retry_after');
        $this->assertGreaterThan(0, $retryAfter);
        // A dead worker never releases its lease. If the lease outlived the
        // lane's retry_after, the queue's own redeliveries would find it held
        // and burn the job's tries before the lease expires.
        $this->assertLessThan($retryAfter, $middleware->expiresAfter,
            "The lease must expire before the {$lane['connection']} lane redelivers the job (retry_after {$retryAfter} s).");
    }
}
