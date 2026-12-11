<?php

namespace Tests\Feature\Outreach\Canary;

use App\Services\Outreach\Run\OutreachSendGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Canary\Support\CanaryWorld;
use Tests\TestCase;

class CanaryAuthorizationCommandTest extends TestCase
{
    use CanaryWorld;
    use RefreshDatabase;

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-12 18:01:00', 'UTC'));
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }
        }
        $this->forgetCanaryFacts();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function evidenceFile(array $evidence): string
    {
        $path = realpath(tempnam(sys_get_temp_dir(), 'canary-qa-'));
        file_put_contents($path, json_encode($evidence, JSON_THROW_ON_ERROR));
        chmod($path, 0600);
        $this->files[] = $path;

        return $path;
    }

    private function prepareArguments(array $world, string $path): array
    {
        return [
            'action' => 'prepare', '--by' => (string) $world['accounts']['ana']->id,
            '--request' => (string) Str::uuid(), '--expires-at' => '2026-12-12T18:50:00Z', '--evidence' => $path,
        ];
    }

    public function test_status_no_prepara_ni_habilita_nada(): void
    {
        $this->fixedCanaryWorld(false);
        $protected = $this->protectedCanaryState();
        $this->artisan('outreach:canary-authorization', ['action' => 'status'])->assertSuccessful();
        $this->assertSame(0, DB::table('outreach_canary_authorizations')->count());
        $this->assertSame($protected, $this->protectedCanaryState());
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        Http::assertNothingSent();
    }

    public function test_procedimiento_cli_conserva_cuatro_ojos_idempotencia_y_gate_cerrado(): void
    {
        $world = $this->fixedCanaryWorld(false);
        $protected = $this->protectedCanaryState();
        $args = $this->prepareArguments($world, $this->evidenceFile(['reference' => 'QA-SYNTHETIC-PRIVATE-PREPARATION']));
        $this->artisan('outreach:canary-authorization', $args)->assertSuccessful();
        $this->artisan('outreach:canary-authorization', $args)->assertSuccessful();
        $uuid = DB::table('outreach_canary_authorizations')->value('uuid');
        $approval = ['action' => 'approve', '--uuid' => $uuid, '--evidence' => $this->evidenceFile($this->canaryApprovalEvidence())];
        $this->artisan('outreach:canary-authorization', $approval + ['--by' => (string) $world['accounts']['ana']->id])->assertExitCode(2);
        $this->artisan('outreach:canary-authorization', $approval + ['--by' => (string) $world['accounts']['beto']->id])->assertSuccessful();
        $this->assertSame(1, DB::table('outreach_canary_authorizations')->count());
        $this->assertSame('approved', DB::table('outreach_canary_authorizations')->value('status'));
        $this->assertSame(0, DB::table('outreach_canary_claims')->count());
        $this->assertSame($protected, $this->protectedCanaryState());
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        Http::assertNothingSent();
    }

    public function test_evidencia_publica_o_enlace_simbolico_no_se_acepta(): void
    {
        $world = $this->fixedCanaryWorld(false);
        $path = $this->evidenceFile(['reference' => 'QA-SYNTHETIC-PRIVATE-PREPARATION']);
        chmod($path, 0644);
        $this->artisan('outreach:canary-authorization', $this->prepareArguments($world, $path))->assertExitCode(2);
        chmod($path, 0600);
        $link = $path.'-link';
        symlink($path, $link);
        $this->files[] = $link;
        $this->artisan('outreach:canary-authorization', $this->prepareArguments($world, $link))->assertExitCode(2);
        $this->assertSame(0, DB::table('outreach_canary_authorizations')->count());
        Http::assertNothingSent();
    }

    public function test_fecha_sin_zona_y_evidencia_que_no_es_objeto_no_preparan(): void
    {
        $world = $this->fixedCanaryWorld(false);
        $args = $this->prepareArguments($world, $this->evidenceFile(['reference' => 'QA-SYNTHETIC-PRIVATE-PREPARATION']));
        $this->artisan('outreach:canary-authorization', array_replace($args, ['--expires-at' => '2026-12-12 18:50:00']))->assertExitCode(2);
        $this->artisan('outreach:canary-authorization', array_replace($args, ['--evidence' => $this->evidenceFile(['array-no-object'])]))->assertExitCode(2);
        $this->assertSame(0, DB::table('outreach_canary_authorizations')->count());
        Http::assertNothingSent();
    }
}
