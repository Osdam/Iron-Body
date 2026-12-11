<?php

namespace Tests\Feature\Outreach\Offers;

use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization as Authority;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Facts\Support\FactsWorld;
use Tests\Feature\Outreach\Offers\Support\ApprovedOfferWorld;
use Tests\Feature\UltronStudio\MetaTemplates\MetaTemplateFixtures;
use Tests\TestCase;

/** No database transaction: independent PHP processes read confirmed synthetic records. */
class ApprovedOfferPostgresRaceTest extends TestCase
{
    use ApprovedOfferWorld, FactsWorld, MetaTemplateFixtures;

    private array $people;

    private string $directory;

    private array $children = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Real QA PostgreSQL processes.');
        }
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame('55432', (string) config('database.connections.pgsql.port'));
        $this->assertMatchesRegularExpression('/^subs_bea_qa_r02_[a-z0-9_]+$/D', config('database.connections.pgsql.database'));
        $this->assertSame(0, DB::table(Authority::TABLE)->count());
        $this->assertSame(0, DB::table('members')->count());
        Carbon::setTestNow(Carbon::parse('2026-12-11T20:00:00Z'));
        Http::preventStrayRequests();
        $this->strategyFlags();
        $this->grantStrategyPermissions();
        $this->people = $this->bootstrapPair();
        $this->plan(['id' => 15, 'active' => false, 'sellable' => false]);
        $this->plan(['id' => 22, 'active' => false, 'sellable' => false]);
        config(['outreach_offers.enabled' => true]);
        $this->directory = sys_get_temp_dir().'/r02-qa-pg-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach ($this->children as [$process,$pipes]) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            } foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
        }
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function waitFor(string $path): void
    {
        $end = microtime(true) + 20;
        while (! is_file($path)) {
            if (microtime(true) > $end) {
                $this->fail('QA barrier timeout: '.basename($path));
            } usleep(10000);
        }
    }

    private function worker(string $context, string $operation, string $name): int
    {
        $marker = $this->directory.'/'.$name;
        $process = proc_open([PHP_BINARY, __DIR__.'/Support/offer-worker.php', $context, $operation, $marker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), getenv());
        $this->assertIsResource($process);
        fclose($pipes[0]);
        unset($pipes[0]);
        $this->children[] = [$process, $pipes, $marker];
        $index = array_key_last($this->children);
        $this->waitFor($marker.'.ready');

        return $index;
    }

    private function go(int $worker): void
    {
        touch($this->children[$worker][2].'.go');
    }

    private function workerResult(int $worker): array
    {
        [$process,$pipes] = $this->children[$worker];
        $out = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }$exit = proc_close($process);
        unset($this->children[$worker]);
        $this->assertSame(0, $exit, $out.' '.$error);
        $this->assertSame('', $error);
        $value = json_decode($out, true, 32, JSON_THROW_ON_ERROR);
        $this->assertIsArray($value);

        return $value;
    }

    private function race(int $a, int $b): void
    {
        DB::selectOne('SELECT pg_advisory_lock(20261212,913)');
        try {
            $this->go($a);
            $this->go($b);
            $this->waitFor($this->children[$a][2].'.attempting');
            $this->waitFor($this->children[$b][2].'.attempting');
            usleep(100000);
            $this->assertTrue(proc_get_status($this->children[$a][0])['running']);
            $this->assertTrue(proc_get_status($this->children[$b][0])['running']);
        } finally {
            DB::selectOne('SELECT pg_advisory_unlock(20261212,913)');
        }
    }

    public function test_process_idempotency_and_revocation_intent_precede_fence_ack(): void
    {
        $context = ['author' => $this->people[0]->id, 'reviewer' => $this->people[1]->id, 'request' => (string) Str::uuid(), 'proposal' => $this->proposal(), 'evidence' => $this->evidence()];
        $path = $this->directory.'/context.json';
        file_put_contents($path, json_encode($context, JSON_THROW_ON_ERROR));
        chmod($path, 0600);
        $a = $this->worker($path, 'prepare', 'prepare-a');
        $b = $this->worker($path, 'prepare', 'prepare-b');
        $this->race($a, $b);
        $ra = $this->workerResult($a);
        $rb = $this->workerResult($b);
        $this->assertTrue($ra['ok'], json_encode($ra));
        $this->assertTrue($rb['ok'], json_encode($rb));
        $this->assertSame($ra['result']['uuid'], $rb['result']['uuid']);
        $this->assertSame(1, DB::table(Authority::TABLE)->count());
        $this->assertSame(1, DB::table(Authority::EVENTS)->count());
        $context['offer_uuid'] = $ra['result']['uuid'];
        file_put_contents($path, json_encode($context, JSON_THROW_ON_ERROR));
        $a = $this->worker($path, 'approve', 'approve-a');
        $b = $this->worker($path, 'approve', 'approve-b');
        $this->race($a, $b);
        $this->assertTrue($this->workerResult($a)['ok']);
        $this->assertTrue($this->workerResult($b)['ok']);
        $this->assertSame(2, DB::table(Authority::EVENTS)->count());
        $hold = $this->worker($path, 'hold-fence', 'http');
        $this->go($hold);
        $this->waitFor($this->children[$hold][2].'.http_started');
        $revoke = $this->worker($path, 'revoke', 'revoke');
        $this->go($revoke);
        $this->waitFor($this->children[$revoke][2].'.attempting');
        $end = microtime(true) + 10;
        while (DB::table(Authority::TABLE)->value('status') !== 'revoked') {
            if (microtime(true) > $end) {
                $this->fail('Revocation intent did not commit');
            }usleep(10000);
        }
        $this->assertFileDoesNotExist($this->children[$revoke][2].'.finished', 'Revocation ACK must await active fake HTTP');
        $this->assertTrue(proc_get_status($this->children[$revoke][0])['running']);
        $verify = $this->worker($path, 'context', 'verify');
        $this->go($verify);
        $this->assertFalse($this->workerResult($verify)['result']['allowed'], 'Current source guard refuses before revocation ACK');
        touch($this->children[$hold][2].'.release');
        $held = $this->workerResult($hold);
        $revoked = $this->workerResult($revoke);
        $this->assertSame(0, $held['result']['transaction_level']);
        $this->assertTrue($revoked['ok']);
        $this->assertSame('revoked', $revoked['result']['status']);
        $this->assertSame(3, DB::table(Authority::EVENTS)->count());
        $this->assertSame(0, DB::table('marketing_messages')->count());
        $this->assertSame(0, DB::table('outreach_jobs')->count());
        Http::assertNothingSent();
        echo "\nR02 PG: 2 prepare + 2 approve processes = 1 source/1 approval; revoke intent committed before neutral fence ACK; new context denied; 0 HTTP, jobs or messages.\n";
    }
}
