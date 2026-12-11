<?php

namespace Tests\Feature\Outreach\Run;

use App\Services\Outreach\Core\ChannelSelector;
use App\Services\Outreach\Core\DecisionTrace;
use App\Services\Outreach\Core\EnrollmentGate;
use App\Services\Outreach\Core\FactSnapshot;
use App\Services\Outreach\Core\PolicyLadder;
use App\Services\Outreach\Core\RelativeTime;
use App\Services\Outreach\Facts\BatchSnapshotBuilder;
use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Run\LadderInputBuilder;
use App\Services\Outreach\Run\OutreachDispatcher;
use App\Services\Outreach\Run\OutreachPlanner;
use App\Services\Outreach\Run\OutreachPublishedStrategies;
use App\Services\Outreach\Run\OutreachReplay;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\OutreachStop;
use App\Services\Outreach\Run\OutreachStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Outreach\Schema\OutreachConsentFixtures;
use Tests\Feature\Outreach\W9\Support\W9World;
use Tests\TestCase;

/**
 * Datos/consentimientos sintéticos y proveedores prohibidos. La pausa real
 * permanece activada: sólo se observa el recorrido simulado de las plantillas
 * WhatsApp. Ni la constante compartida ni ningún canal de salida se abren.
 */
class H9ShadowAgentPauseObservationTest extends TestCase
{
    use OutreachConsentFixtures;
    use RefreshDatabase;
    use W9World;

    private const NOW = '2026-12-11 17:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        Http::preventStrayRequests();
        config(['commercial.events_enabled' => true, 'outreach_consents.require_confirmed_whatsapp_commercial' => true]);
        $this->threePeople();
    }

    protected function tearDown(): void
    {
        OutreachConsentFacts::forgetLedger();
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Escena sintética de tres canarios y C9 confirmado; nunca datos de producción. */
    private function pausedWorld(int $count = 3): array
    {
        $this->runFlags('shadow', [
            'outreach.assisted.enabled' => false,
            'outreach.whatsapp.enabled' => false,
            'outreach.voice.enabled' => false,
            'outreach.whatsapp.daily_cap' => 3,
            'outreach.whatsapp.daily_budget_usd' => '0.04',
            'outreach.whatsapp.price_marketing_usd' => '0.0125',
        ]);
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        $template = $this->whatsappTemplate();
        $this->metaCheck($template);
        $live = $this->whatsappStrategy($template, [
            'limits' => ['maxTouches' => 1, 'enrollmentDays' => 3, 'newEnrollmentsPerDay' => 3, 'contactsPerDay' => 3, 'cooldownDays' => 30],
        ]);
        $members = [];
        for ($i = 0; $i < $count; $i++) {
            $phone = '300123456'.($i + 1);
            $member = $this->qualifyingMember(self::utcAt(self::NOW), 2, $phone);
            $this->resolveConsent($this->requestConsent([
                'subject_key' => $member['key'], 'member_id' => $member['member'],
                'phone_ref' => PhoneRef::fromRaw($phone),
                'legal_version' => 'c9-shadow-synthetic/1', 'created_at' => now(),
            ]), 'granted', ['created_at' => now()]);
            $members[] = $member;
        }
        DB::table('marketing_agent_settings')->where('id', 1)->update([
            'paused' => true, 'paused_at' => now()->subDay(), 'scope' => 'general',
            'general_activated_at' => now()->subDays(2), 'version' => 7, 'updated_at' => now()->subDay(),
        ]);

        return ['live' => $live, 'members' => $members, 'template' => $template];
    }

    private function protectedState(): array
    {
        return [
            'settings' => DB::table('marketing_agent_settings')->orderBy('id')->get()->toJson(),
            'versions' => DB::table('ultron_studio_strategy_versions')->orderBy('id')->get()->toJson(),
            'publications' => DB::table('ultron_studio_strategy_publications')->orderBy('id')->get()->toJson(),
            'consents' => DB::table('outreach_consents')->orderBy('id')->get()->toJson(),
        ];
    }

    private function inputFor(array $world, ?array $global = null, string $mode = 'shadow', ?\Closure $gate = null): array
    {
        $live = (new OutreachPublishedStrategies)->liveVersion($world['live']['version'], 'canary');
        $this->assertNotNull($live);
        $member = $world['members'][0];
        $at = now()->toDateTimeImmutable();
        $snapshot = (new BatchSnapshotBuilder)->build([$member['key']], $at, CoreProjection::selectionFor($live->uses(), true));
        $subject = $snapshot->subject($member['key']);
        $this->assertNotNull($subject);
        $facts = CoreProjection::snapshot($subject, $live->strategyUuid);
        $enrollment = EnrollmentGate::evaluate($live->audience(), $live->exclusions(), $live->success(), $facts, $at);

        return (new LadderInputBuilder(sendsEnabledInCode: $gate))->build($live, $subject, $global ?? $snapshot->global, 'whatsapp_template', $at, $mode, [
            'stepIndex' => 0, 'gate' => EnrollmentGate::context($enrollment), 'stepGuard' => null,
            'humanRequestedRecently' => false, 'complaintRecently' => false, 'otherPurposeToday' => false, 'lowerPriority' => false,
            'touches' => 0, 'enrollmentWindowEndsAt' => RelativeTime::format($at->modify('+3 days')),
            'brakes' => ['global' => false, 'channels' => [], 'strategies' => []],
        ]);
    }

    public function test_tres_canarios_se_simulan_con_general_pausado_sin_reservas_envios_ni_duplicados(): void
    {
        $world = $this->pausedWorld();
        $before = $this->protectedState();
        $planner = new OutreachPlanner;
        $planner->sweep(now(), true);
        $enrolledAt = DB::table('outreach_enrollments')->orderBy('id')->pluck('enrolled_at')->all();

        $planned = $planner->planDue(now());
        $this->assertSame([3, 3, 0], [$planned['due'], $planned['planned'], $planned['denied']], json_encode($planned));
        $jobs = DB::table('outreach_jobs')->orderBy('id')->get();
        $this->assertCount(3, $jobs);
        $this->assertSame(array_column($world['members'], 'key'), $jobs->pluck('subject_key')->all());
        foreach ($jobs as $job) {
            $this->assertSame(['shadow', 'simulated', 'planned', 0, 0, null], [
                $job->mode, $job->channel, $job->status, (int) $job->reserved_units, (int) $job->reserved_micros, $job->marketing_message_id,
            ]);
        }
        foreach (DB::table('outreach_decisions')->where('kind', 'plan')->get() as $plan) {
            $policy = json_decode($plan->trace_json, true)[0]['policy']['whatsapp_template'];
            $this->assertTrue($policy['input'][PolicyLadder::SHADOW_MARKETING_PAUSE_OBSERVATION]);
            $this->assertTrue($policy['input']['brakes']['marketingAgentPaused'], 'la pausa no se oculta ni se cambia');
            $this->assertContains(['level' => 'N2', 'reason' => 'marketing_agent_paused'], $policy['output']['warnings']);
            $this->assertTrue($policy['output']['allowed']);
            $this->assertSame(OutreachReplay::SAME, (new OutreachReplay)->replay($plan->uuid)['result']);
        }
        $planner->planDue(now());
        $this->assertSame(3, DB::table('outreach_jobs')->count());

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addMinutes(OutreachPlanner::OFFSET_MINUTES));
        $dispatched = (new OutreachDispatcher)->dispatch(now(), null, true);
        $this->assertSame([3, ['simulated' => 3]], [$dispatched['claimed'], $dispatched['results']], json_encode($dispatched));
        $this->assertSame(['simulated', 'simulated', 'simulated'], DB::table('outreach_jobs')->orderBy('id')->pluck('status')->all());
        $this->assertSame([1, 1, 1], DB::table('outreach_enrollments')->orderBy('id')->pluck('touches')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(3, DB::table('outreach_outcomes')->where('source', 'simulated')->where('outcome', 'not_attempted')->count());
        $this->assertSame($enrolledAt, DB::table('outreach_enrollments')->orderBy('id')->pluck('enrolled_at')->all());
        $this->assertSame(0, (new OutreachDispatcher)->dispatch(now(), null, true)['claimed']);
        $planner->sweep(now(), true);
        $planner->planDue(now());
        $this->assertSame(3, DB::table('outreach_jobs')->count(), 'repetir planificación/despacho no crea otro intento');
        $this->assertSame(3, DB::table('outreach_enrollments')->count());
        $this->assertSame(0, DB::table('outreach_budget_counters')->count());
        $this->assertSame(0, DB::table('marketing_messages')->count());
        $this->assertSame($before, $this->protectedState());
        Http::assertNothingSent();
    }

    public function test_replay_de_negativa_legacy_sin_marca_y_plan_nuevo_con_marca_conservan_sus_huellas(): void
    {
        $this->pausedWorld(1);
        $planner = new OutreachPlanner;
        $planner->sweep(now(), true);
        $this->assertSame(1, $planner->planDue(now())['planned']);
        $plan = DB::table('outreach_decisions')->where('kind', 'plan')->sole();
        $trace = json_decode($plan->trace_json, true)[0];
        unset($trace['policy']['whatsapp_template']['input'][PolicyLadder::SHADOW_MARKETING_PAUSE_OBSERVATION]);
        $legacy = PolicyLadder::decide($trace['policy']['whatsapp_template']['input']);
        $this->assertSame(['deny', 'N2', ['marketing_agent_paused']], [$legacy['verdict'], $legacy['level'], $legacy['reasons']]);
        $trace['policy']['whatsapp_template']['output'] = $legacy;
        $trace['channel'] = ChannelSelector::choose(['whatsapp_template'], ['whatsapp_template' => $legacy], null);
        $trace['decision'] = ['kind' => 'deny', 'level' => 'N2', 'reasons' => ['marketing_agent_paused'], 'retryAt' => null];
        unset($trace['followUp']);
        $facts = FactSnapshot::fromArray(json_decode($plan->facts_json, true));
        $enrollment = DB::table('outreach_enrollments')->where('id', $plan->enrollment_id)->sole();
        $stored = (new OutreachStore)->insertDecision(OutreachStore::sealOf($enrollment), $plan->subject_key, $plan->subject_ref,
            'deny', 'N2', ['marketing_agent_paused'], null, $facts, $trace, now()->toDateTimeImmutable(), null, $enrollment->id);
        $legacyRow = DB::table('outreach_decisions')->where('uuid', $stored['uuid'])->sole();
        $this->assertSame(hash('sha256', DecisionTrace::json([$trace])), $legacyRow->trace_hash);
        $before = DB::table('outreach_decisions')->orderBy('id')->get()->toJson();
        foreach ([$legacyRow, $plan, $legacyRow, $plan] as $decision) {
            $replayed = (new OutreachReplay)->replay($decision->uuid);
            $this->assertSame([OutreachReplay::SAME, $decision->trace_hash], [$replayed['result'], $replayed['replayedHash']], json_encode($replayed));
        }
        $this->assertSame($before, DB::table('outreach_decisions')->orderBy('id')->get()->toJson());
        $this->assertSame(0, DB::table('outreach_runs')->where('kind', 'replay')->count(), 'el servicio puro no inserta pasadas');
        Http::assertNothingSent();
    }

    public function test_lectura_ilegible_del_interruptor_no_se_convierte_en_aviso(): void
    {
        $world = $this->pausedWorld(1);
        $valid = $this->inputFor($world);
        $this->assertTrue($valid[PolicyLadder::SHADOW_MARKETING_PAUSE_OBSERVATION]);
        $global = ['brakes' => [
            'marketing_agent_paused' => true, 'ultron_abort_latch' => false, 'voice_braked' => false,
            'legacy_autonomy_on' => false, 'legacy_followups_active' => false,
        ], 'unreadable' => ['marketing_agent_paused']];
        $input = $this->inputFor($world, $global);
        $this->assertNotSame(true, $input[PolicyLadder::SHADOW_MARKETING_PAUSE_OBSERVATION] ?? null);
        $decision = PolicyLadder::decide($input);
        $this->assertSame(['deny', 'N2', ['marketing_agent_paused'], true], [$decision['verdict'], $decision['level'], $decision['reasons'], $decision['waitsForRelease']]);
        $this->assertNotContains(['level' => 'N2', 'reason' => 'marketing_agent_paused'], $decision['warnings']);
        Http::assertNothingSent();
    }

    public function test_en_live_la_pausa_sigue_negando_incluso_con_la_marca_de_sombra_y_doble_de_gate_abierto(): void
    {
        $world = $this->pausedWorld(1);
        $input = $this->inputFor($world, mode: 'live', gate: static fn (): bool => true);
        $this->assertNotSame(true, $input[PolicyLadder::SHADOW_MARKETING_PAUSE_OBSERVATION] ?? null);
        $input[PolicyLadder::SHADOW_MARKETING_PAUSE_OBSERVATION] = true;
        $decision = PolicyLadder::decide($input);
        $this->assertSame(['deny', 'N2', ['marketing_agent_paused'], true], [$decision['verdict'], $decision['level'], $decision['reasons'], $decision['waitsForRelease']]);
        $this->assertSame(0, DB::table('outreach_jobs')->count());
        $this->assertSame(0, DB::table('marketing_messages')->count());
        Http::assertNothingSent();
    }

    public function test_parada_global_sigue_impidiendo_la_planificacion_aunque_la_pausa_tenga_observacion_en_sombra(): void
    {
        $this->pausedWorld();
        $before = $this->protectedState();
        $planner = new OutreachPlanner;
        $planner->sweep(now(), true);
        (new OutreachStop)->stopAll('Parada global sintética', null);
        $planned = $planner->planDue(now());
        $this->assertSame(['skipped' => true, 'reason' => 'outreach_brake_global'], $planned);
        $this->assertSame(0, DB::table('outreach_jobs')->count());
        $this->assertSame(0, DB::table('marketing_messages')->count());
        $this->assertSame($before, $this->protectedState());
        Http::assertNothingSent();
    }
}
