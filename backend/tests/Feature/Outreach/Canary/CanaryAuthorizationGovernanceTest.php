<?php

namespace Tests\Feature\Outreach\Canary;

use App\Models\Admin;
use App\Models\UltronOperationEvent;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\Ultron\Operations\OperationsActor;
use App\Services\Marketing\Ultron\Operations\OperationsException;
use App\Services\Marketing\Ultron\Operations\OperationsState;
use App\Services\Marketing\Ultron\UltronAbortLatch;
use App\Services\Outreach\Facts\BatchSnapshotBuilder;
use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use App\Services\Outreach\Run\OutreachPublishedStrategies;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\OutreachStop;
use App\Services\UltronStudio\StudioAccess;
use App\Services\UltronStudio\StudioCanaryNumbers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Outreach\Canary\Support\CanaryWorld;
use Tests\TestCase;

class CanaryAuthorizationGovernanceTest extends TestCase
{
    use CanaryWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-12 18:01:00', 'UTC'));
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->forgetCanaryFacts();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function planning(array $world, int $index = 0): bool
    {
        $live = (new OutreachPublishedStrategies)->liveVersion($world['live']['version'], 'canary');
        $key = $world['members'][$index]['key'];
        $at = now()->toDateTimeImmutable();
        $subject = (new BatchSnapshotBuilder)->build([$key], $at, CoreProjection::selectionFor($live->uses(), true))->subject($key);

        return $world['authority']->allowsPlanning($live, $subject, 'whatsapp_template', $at);
    }

    private function rejected(callable $action): void
    {
        try {
            $action();
            $this->fail('La operación de gobierno no debía ser aceptada.');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\Error::class, $e, $e->getMessage());
            $this->assertNotInstanceOf(AssertionFailedError::class, $e, $e->getMessage());
        }
    }

    public function test_preparar_no_activa_ni_envia_y_es_idempotente(): void
    {
        $world = $this->fixedCanaryWorld();
        $protected = $this->protectedCanaryState();
        $request = (string) Str::uuid();
        $a = $this->prepareCanary($world, $request);
        $b = $this->prepareCanary($world, $request);
        $this->assertSame($a['uuid'], $b['uuid']);
        $this->assertFalse($this->planning($world));
        $this->assertSame(1, DB::table('outreach_canary_authorizations')->count());
        $this->assertSame(3, DB::table('outreach_canary_targets')->count());
        $this->assertSame(0, DB::table('outreach_canary_claims')->count());
        $this->assertSame($protected, $this->protectedCanaryState());
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        $this->assertSame(0, DB::table('marketing_messages')->count());
        Http::assertNothingSent();
    }

    public function test_confirmacion_independiente_habilita_solo_los_tres_y_no_toca_general_o_c9(): void
    {
        $world = $this->fixedCanaryWorld();
        $protected = $this->protectedCanaryState();
        $world = $this->approveCanary($world);
        foreach ([0, 1, 2] as $i) {
            $this->assertTrue($this->planning($world, $i));
        }
        $this->assertSame($protected, $this->protectedCanaryState());
        $this->assertSame([913, 5846, 6431], DB::table('outreach_canary_targets')->orderBy('id')->pluck('member_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(0, DB::table('marketing_messages')->count());
        Http::assertNothingSent();
    }

    public function test_quien_prepara_no_puede_aprobar_con_su_misma_persona_o_segunda_cuenta(): void
    {
        $world = $this->fixedCanaryWorld();
        $prepared = $this->prepareCanary($world);
        $this->rejected(fn () => $world['authority']->approve($prepared['uuid'], $world['accounts']['ana'], $this->canaryApprovalEvidence()));
        $this->rejected(fn () => $world['authority']->approve($prepared['uuid'], $this->secondAccountOfAna(), $this->canaryApprovalEvidence()));
        $this->assertFalse($this->planning($world));
    }

    public static function badApprovals(): array
    {
        return [
            'sin comprobaciones' => [['prerequisites_confirmed' => false]],
            'sin financiación' => [['funding_reference' => '']],
            'sin revisión' => [['independent_review_reference' => '']],
            'sin alcance de restricción' => [['restrictions_reference' => '']],
            'sin aceptación protocolo' => [['protocol_acceptance_reference' => '']],
            'sombra prematura' => [['shadow_completed_at_utc' => '2026-12-12T18:00:14Z']],
            'aprobación futura' => [['approved_at_utc' => '2026-12-12T18:30:00Z']],
            'fecha sin zona' => [['approved_at_utc' => '2026-12-12 18:01:00']],
        ];
    }

    #[DataProvider('badApprovals')]
    public function test_ninguna_aprobacion_incompleta_o_fecha_inventada_habilita(array $patch): void
    {
        $world = $this->fixedCanaryWorld();
        $prepared = $this->prepareCanary($world);
        $this->rejected(fn () => $world['authority']->approve($prepared['uuid'], $world['accounts']['beto'], $this->canaryApprovalEvidence($patch)));
        $this->assertFalse($this->planning($world));
    }

    public function test_flag_off_y_gate_real_cerrado_siguen_denegando(): void
    {
        $world = $this->approveCanary($this->fixedCanaryWorld());
        config(['outreach.canary_authorization.enabled' => false]);
        $this->assertFalse($this->planning($world));
        config(['outreach.canary_authorization.enabled' => true]);
        $world['authority'] = new CanaryAuthorization($world['scope']);
        $this->assertFalse($this->planning($world));
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
    }

    public function test_caducidad_y_otro_dia_no_reactivan_el_permiso(): void
    {
        $world = $this->approveCanary($this->fixedCanaryWorld());
        Carbon::setTestNow(Carbon::parse('2026-12-12 18:50:00', 'UTC'));
        $this->assertFalse($this->planning($world));
        Carbon::setTestNow(Carbon::parse('2026-12-13 18:01:00', 'UTC'));
        $this->assertFalse($this->planning($world));
    }

    public function test_revocar_es_terminal_y_reaprobar_no_lo_resucita(): void
    {
        $world = $this->approveCanary($this->fixedCanaryWorld());
        $this->assertSame(1, $world['authority']->revokeAll('QA synthetic emergency', $world['accounts']['caro']->id));
        $this->assertFalse($this->planning($world));
        $this->rejected(fn () => $world['authority']->approve($world['permit']['uuid'], $world['accounts']['beto'], $this->canaryApprovalEvidence()));
        $this->assertFalse($this->planning($world));
        $this->assertSame(0, $world['authority']->revokeAll('QA synthetic repeated emergency', $world['accounts']['caro']->id));
    }

    public static function partialSchemas(): array
    {
        return [[CanaryAuthorization::AUTHORIZATIONS, true], [CanaryAuthorization::EVENTS, true],
            [CanaryAuthorization::CLAIMS, true], [CanaryAuthorization::AUTHORIZATIONS, false]];
    }

    #[DataProvider('partialSchemas')]
    public function test_una_migracion_incompleta_no_impide_ningun_freno(string $table, bool $enabled): void
    {
        $world = $this->approveCanary($this->fixedCanaryWorld());
        config(['outreach.canary_authorization.enabled' => $enabled]);
        Schema::rename($table, $table.'_qa_missing');
        try {
            $this->assertFalse($this->planning($world));
            $this->assertFalse($world['authority']->allowsJob((string) Str::uuid(), null, null, null, now()->toDateTimeImmutable()));
            DB::table('marketing_agent_settings')->where('id', 1)->update(['paused' => false]);
            $request = Request::create('/ops/qa/emergency', 'POST');
            $request->attributes->set('auth_admin', $world['accounts']['caro']);
            app(MarketingAgentSwitch::class)->set(true, $request);
            $this->assertTrue((bool) DB::table('marketing_agent_settings')->where('id', 1)->value('paused'));
            app(OutreachStop::class)->stopAll('QA synthetic partial schema stop', null);
            $this->assertTrue(app(OutreachStop::class)->isGlobalOpen());
            app(UltronAbortLatch::class)->engage('QA synthetic partial schema stop', 'QA');
            $this->assertTrue(app(UltronAbortLatch::class)->engaged());
            Http::assertNothingSent();
        } finally {
            Schema::rename($table.'_qa_missing', $table);
        }
    }

    public function test_no_se_puede_extender_el_ejercicio_ni_reiniciar_cupos_con_otra_solicitud(): void
    {
        $world = $this->approveCanary($this->fixedCanaryWorld());
        $before = DB::table(CanaryAuthorization::AUTHORIZATIONS)->get()->toJson();
        $this->rejected(fn () => $this->prepareCanary($world));
        $this->rejected(fn () => $this->prepareCanary($world, (string) Str::uuid(), self::utcAt('2026-12-12 18:59:00')));
        $this->assertSame($before, DB::table(CanaryAuthorization::AUTHORIZATIONS)->get()->toJson());
        $this->assertSame(3, DB::table(CanaryAuthorization::TARGETS)->count());
    }

    public function test_cambiar_el_texto_c9_con_la_misma_version_deniega(): void
    {
        $world = $this->approveCanary($this->fixedCanaryWorld());
        config(['outreach_consents.legal.commercial.text' => 'Texto QA posterior no aprobado.']);
        $this->assertFalse($this->planning($world));
        Http::assertNothingSent();
    }

    private function operationsActor(Admin $admin): OperationsActor
    {
        $request = Request::create('/ops/qa/operations', 'POST');
        $request->attributes->set('auth_admin', $admin);

        return OperationsActor::person($request);
    }

    public function test_una_cuenta_sin_permiso_no_puede_revocar_por_las_puertas_ui(): void
    {
        $world = $this->approveCanary($this->fixedCanaryWorld());
        $actor = $this->operationsActor($this->unboundAccount(Admin::ROLE_RECEPCION));
        foreach (['brake', 'off'] as $path) {
            try {
                $ops = app(OperationsState::class);
                if ($path === 'brake') {
                    $ops->engageBrake($actor, 'Parada sintética QA', (string) Str::uuid());
                } else {
                    $ops->changeMode($actor, OperationsState::MODE_OFF, 'Parada sintética QA', (string) Str::uuid());
                }
                $this->fail('Una cuenta sin permiso no debe alcanzar la revocación.');
            } catch (OperationsException $e) {
                $this->assertSame(403, $e->status);
            }
            $this->assertSame('approved', DB::table(CanaryAuthorization::AUTHORIZATIONS)->value('status'));
            $this->assertTrue($this->planning($world));
        }
    }

    public static function offRequests(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('offRequests')]
    public function test_apagar_general_ya_pausado_revoca_incluso_si_es_replay(bool $replay): void
    {
        $world = $this->fixedCanaryWorld();
        $request = (string) Str::uuid();
        $admin = $world['accounts']['caro'];
        if ($replay) {
            // Constancia sintética previa a la autorización del ejercicio.
            UltronOperationEvent::record('mode.changed', 'off', actorType: 'admin', actorAdminId: $admin->id,
                actorName: $admin->name, reason: 'Parada anterior sintética QA', data: ['client_request_id' => $request]);
        }
        $world = $this->approveCanary($world);
        $before = $this->protectedCanaryState();
        $r = app(OperationsState::class)->changeMode($this->operationsActor($admin), OperationsState::MODE_OFF, 'Parada sintética QA', $request);
        $this->assertFalse($r['changed']);
        $this->assertSame('revoked', DB::table(CanaryAuthorization::AUTHORIZATIONS)->value('status'));
        $this->assertSame($before, $this->protectedCanaryState());
        $this->assertFalse($this->planning($world));
        Http::assertNothingSent();
    }

    public static function runtimePins(): array
    {
        return array_map(static fn ($case) => [$case], ['price', 'budget', 'cap', 'canary_inactive', 'meta_paused', 'general_version', 'operations_version', 'waba', 'phone_number_id']);
    }

    private function deactivateCanary(array $world): void
    {
        config(['ultron_studio.integrations.writes_enabled' => true]);
        $request = Request::create('/ops/qa/canary/deactivate', 'POST');
        $request->attributes->set('auth_admin', $world['accounts']['caro']);
        app(StudioCanaryNumbers::class)->deactivate(new StudioAccess($world['accounts']['caro']), $request,
            DB::table('ultron_studio_canary_numbers')->where('id', 2)->value('uuid'), 'Desactivación sintética QA');
    }

    #[DataProvider('runtimePins')]
    public function test_alterar_un_pin_del_ejercicio_invalida_la_autorizacion(string $case): void
    {
        $world = $this->approveCanary($this->fixedCanaryWorld());
        match ($case) {
            'price' => config(['outreach.whatsapp.price_marketing_usd' => '0.015']),
            'budget' => config(['outreach.whatsapp.daily_budget_usd' => '0.041']),
            'cap' => config(['outreach.whatsapp.daily_cap' => 4]),
            'canary_inactive' => $this->deactivateCanary($world),
            'meta_paused' => $this->metaCheck($world['template'], ['status' => 'PAUSED', 'checked_at' => now()]),
            'general_version' => DB::table('marketing_agent_settings')->where('id', 1)->increment('version'),
            'operations_version' => DB::table('marketing_agent_settings')->where('id', 1)->increment('operations_version'),
            'waba' => config(['meta.whatsapp_business_account_id' => '9000000000002']),
            'phone_number_id' => config(['meta.whatsapp_phone_number_id' => '1098766']),
        };
        $this->assertFalse($this->planning($world));
        Http::assertNothingSent();
    }
}
