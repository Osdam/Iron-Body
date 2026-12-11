<?php

namespace Tests\Feature\Outreach\Campaigns;

use App\Models\MarketingMessage;
use App\Services\Outreach\Run\Campaigns\CampaignSendAuthorization as Authority;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Campaigns\Support\CampaignSendWorld;
use Tests\TestCase;

/** No wrapping transaction: independent workers share only committed synthetic data. */
class CampaignSendPostgresRaceTest extends TestCase
{
    use CampaignSendWorld;

    private array $children = [];

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Real QA PostgreSQL processes.');
        }
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame('55432', (string) config('database.connections.pgsql.port'));
        $this->assertMatchesRegularExpression('/^subs_bea_qa_campaign_send_race_[a-z0-9_]+$/D', config('database.connections.pgsql.database'));
        $this->assertSame(0, DB::table(Authority::AUTH)->count());
        $this->directory = sys_get_temp_dir().'/campaign-send-pg-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach ($this->children as [$process,$pipes]) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }foreach ($pipes as $pipe) {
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
                $this->fail('QA barrier timed out: '.basename($path));
            }usleep(10000);
        }
    }

    private function worker(string $path, string $operation, string $name): int
    {
        $marker = $this->directory.'/'.$name;
        $process = proc_open([PHP_BINARY, __DIR__.'/Support/send-worker.php', $path, $operation, $marker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), getenv());
        $this->assertIsResource($process);
        fclose($pipes[0]);
        unset($pipes[0]);
        $this->children[] = [$process, $pipes, $marker];
        $i = array_key_last($this->children);
        $this->waitFor($marker.'.ready');

        return $i;
    }

    private function go(int $i): void
    {
        touch($this->children[$i][2].'.go');
    }

    private function workerResult(int $i): mixed
    {
        [$process,$pipes] = $this->children[$i];
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        $exit = proc_close($process);
        unset($this->children[$i]);
        $this->assertSame(0, $exit, $out.' '.$err);
        $this->assertSame('', $err);
        $r = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($r['ok'], json_encode($r));

        return $r['result'];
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

    public function test_concurrent_grants_delivery_and_revocation_share_one_durable_scope(): void
    {
        $w = $this->campaignWorld();
        $this->campaignShadowStart();
        Carbon::setTestNow(Carbon::parse('2026-12-12T15:00:00Z'));
        $this->campaignPlanner()->sweep(now(), true);
        $context = ['config' => collect(['app.key', 'outreach', 'outreach_consents', 'outreach_offers', 'outreach_campaign_send', 'ultron_studio', 'commercial', 'meta'])->mapWithKeys(fn ($key) => [$key => config($key)])->all(),
            'now' => now()->toIso8601String(), 'author' => $w['author']->id, 'reviewer' => $w['reviewer']->id, 'offer_id' => $w['offer']['id'],
            'members' => array_column($w['members'], 'member'), 'request' => (string) Str::uuid(), 'approval' => $this->campaignApproval($w)];
        $path = $this->directory.'/context.json';
        file_put_contents($path, json_encode($context, JSON_THROW_ON_ERROR));
        chmod($path, 0600);
        $a = $this->worker($path, 'prepare', 'prepare-a');
        $b = $this->worker($path, 'prepare', 'prepare-b');
        $this->race($a, $b);
        $ra = $this->workerResult($a);
        $rb = $this->workerResult($b);
        $this->assertSame($ra['uuid'], $rb['uuid']);
        $this->assertSame(1, DB::table(Authority::AUTH)->count());
        $this->assertSame(3, DB::table(Authority::TARGETS)->count());
        $this->assertSame(1, DB::table(Authority::EVENTS)->count());
        $context['grant_uuid'] = $ra['uuid'];
        file_put_contents($path, json_encode($context, JSON_THROW_ON_ERROR));
        $a = $this->worker($path, 'approve', 'approve-a');
        $b = $this->worker($path, 'approve', 'approve-b');
        $this->race($a, $b);
        $this->assertSame('approved', $this->workerResult($a)['status']);
        $this->assertSame('approved', $this->workerResult($b)['status']);
        $this->assertSame(2, DB::table(Authority::EVENTS)->count());
        config(['outreach.mode' => 'live', 'outreach.whatsapp.enabled' => true]);
        $p = $this->campaignPlanner();
        $p->sweep(now(), true);
        $this->assertSame(3, $p->planDue(now())['planned']);
        Carbon::setTestNow(now()->addMinutes(15));
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'QA rate limit', 'code' => 130429]], 429)]);
        $r = $this->campaignDispatcher()->dispatch(now(), 1, true);
        $this->assertSame(['started' => 1], $r['results'], json_encode($r));
        $message = MarketingMessage::query()->sole();
        $this->assertSame(1, DB::table(Authority::CLAIMS)->where('state', 'reserved')->count());
        Carbon::setTestNow(now()->addMinutes(2));
        $context['now'] = now()->toIso8601String();
        $context['config']['outreach'] = config('outreach');
        $context += ['message_id' => $message->id, 'to' => data_get($message->metadata, 'recipient'), 'job_uuid' => $message->correlation_id, 'hold_http' => true];
        file_put_contents($path, json_encode($context, JSON_THROW_ON_ERROR));
        $a = $this->worker($path, 'deliver', 'deliver-a');
        $b = $this->worker($path, 'deliver', 'deliver-b');
        $this->race($a, $b);
        $end = microtime(true) + 20;
        while (! is_file($this->children[$a][2].'.http_started') && ! is_file($this->children[$b][2].'.http_started')) {
            if (microtime(true) > $end) {
                $this->fail('No concurrent worker reached fake HTTP.');
            }usleep(10000);
        }
        $first = is_file($this->children[$a][2].'.http_started') ? $a : $b;
        $second = $first === $a ? $b : $a;
        $this->assertFileDoesNotExist($this->children[$second][2].'.http_started', 'Second retry cannot enter fake HTTP concurrently.');
        $rev = $this->worker($path, 'revoke', 'revoke');
        $this->go($rev);
        $this->waitFor($this->children[$rev][2].'.attempting');
        $end = microtime(true) + 10;
        while (DB::table(Authority::AUTH)->value('status') !== 'revoked') {
            if (microtime(true) > $end) {
                $this->fail('Revocation intent failed to commit.');
            }usleep(10000);
        }
        $this->assertFileDoesNotExist($this->children[$rev][2].'.finished', 'Revocation ACK must wait for already-started fake HTTP.');
        touch($this->children[$first][2].'.release');
        $ar = $this->workerResult($a);
        $br = $this->workerResult($b);
        $this->assertSame(1, $this->workerResult($rev));
        $this->assertTrue($ar['delivery']['sent']);
        $this->assertTrue($br['delivery']['sent']);
        $this->assertSame(1, $ar['http_count'] + $br['http_count']);
        $this->assertSame(1, MarketingMessage::count());
        $this->assertSame(1, DB::table(Authority::CLAIMS)->where('state', 'accepted')->count());
        $this->assertSame(12500, (int) DB::table(Authority::AUTH)->sole()->reserved_micros);
        $this->assertSame('revoked', DB::table(Authority::AUTH)->sole()->status);
        echo "\nCampaign PG: 2 prepare + 2 approve = 1 scope; concurrent retries=1 fake HTTP; revoke intent commits before fence ACK; 1 durable claim/12,500 micros.\n";
    }
}
