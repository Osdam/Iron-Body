<?php

namespace Tests\Feature\Outreach\Campaigns;

use App\Models\MarketingMessage;
use App\Services\Marketing\WhatsappOutboxService;
use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Run\Campaigns\CampaignSendAuthorization;
use App\Services\Outreach\Run\Campaigns\CampaignSendDenied;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\UltronStudio\StudioAccess;
use App\Services\UltronStudio\StudioStrategyEvidence;
use App\Services\UltronStudio\StudioStrategyPublishing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Campaigns\Support\CampaignSendWorld;
use Tests\TestCase;

/** Independent acceptance of authority, money and delivery boundaries. */
class CampaignSendAuthorizationTest extends TestCase
{
    use CampaignSendWorld;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        OutreachConsentFacts::forgetLedger();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_prepare_is_inactive_persistent_idempotent_and_budget_is_integer_micros(): void
    {
        $w = $this->campaignWorld();
        $request = (string) Str::uuid();
        $p = $this->campaignPrepare($w, $request);
        $this->assertSame($p, $this->campaignPrepare($w, $request));
        $this->assertSame('prepared', $p['status']);
        $this->assertSame(40000, $p['budget_micros']);
        $this->assertSame(0, $p['reserved_micros']);
        $this->assertSame(0, $p['reserved_units']);
        $this->assertSame(1, DB::table(CampaignSendAuthorization::AUTH)->count());
        $this->assertSame(3, DB::table(CampaignSendAuthorization::TARGETS)->count());
        $this->assertSame(0, DB::table(CampaignSendAuthorization::CLAIMS)->count());
        $this->assertSame(0, MarketingMessage::count());
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        Http::assertNothingSent();
        $this->expectException(CampaignSendDenied::class);
        $this->campaignPrepare($w, (string) Str::uuid(), 37499);
    }

    public function test_a_new_request_cannot_change_scope_of_an_existing_request(): void
    {
        $w = $this->campaignWorld();
        $request = (string) Str::uuid();
        $this->campaignPrepare($w, $request);
        $this->expectException(CampaignSendDenied::class);
        $this->campaignPrepare($w, $request, 37500);
    }

    public function test_approver_must_be_an_independent_real_person_and_flag_must_be_on(): void
    {
        $w = $this->campaignWorld();
        $p = $this->campaignPrepare($w);
        try {
            $w['send']->approve($w['author'], $p['uuid'], $this->campaignApproval($w));
            $this->fail('Same person approved');
        } catch (CampaignSendDenied $e) {
            $this->assertStringContainsString('four_eyes_required', $e->reason);
        }
        config(['outreach_campaign_send.enabled' => false]);
        $this->expectException(CampaignSendDenied::class);
        $w['send']->approve($w['reviewer'], $p['uuid'], $this->campaignApproval($w));
    }

    public function test_ordinary_protocol_requires_own_real_shadow_decisions_and_24_hours(): void
    {
        $w = $this->campaignWorld();
        $this->campaignPlanner()->sweep(now(), true);
        Carbon::setTestNow(Carbon::parse('2026-12-12T14:59:59Z'));
        $p = $this->campaignPrepare($w);
        $e = $this->campaignApproval($w);
        $e['protocol_acceptance']['approved_at_utc'] = '2026-12-12T14:59:59Z';
        $e['protocol_acceptance']['shadow_completed_at_utc'] = '2026-12-12T14:59:59Z';
        $this->expectException(CampaignSendDenied::class);
        $w['send']->approve($w['reviewer'], $p['uuid'], $e);
    }

    public function test_elapsed_time_and_empty_shadow_decisions_do_not_prove_positive_channel_evidence(): void
    {
        $w = $this->campaignWorld();
        $this->campaignPlanner()->sweep(now(), true);
        Carbon::setTestNow(Carbon::parse('2026-12-12T15:00:00Z'));
        $this->campaignPlanner()->sweep(now(), true);
        $p = $this->campaignPrepare($w);
        $this->assertSame(0, DB::table('outreach_jobs')->count());
        $this->expectException(CampaignSendDenied::class);
        $w['send']->approve($w['reviewer'], $p['uuid'], $this->campaignApproval($w));
    }

    public function test_old_simulations_without_a_recent_real_evaluation_do_not_finish_observation(): void
    {
        $w = $this->campaignWorld();
        $this->campaignShadowStart();
        Carbon::setTestNow(Carbon::parse('2026-12-12T15:00:00Z'));
        $p = $this->campaignPrepare($w);
        $this->expectException(CampaignSendDenied::class);
        $w['send']->approve($w['reviewer'], $p['uuid'], $this->campaignApproval($w));
    }

    public function test_approved_grant_does_not_open_gate_or_resume_general_and_revocation_is_durable(): void
    {
        $w = $this->campaignApproved($this->campaignWorld());
        $this->assertSame('approved', $w['permit']['status']);
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        $this->assertTrue((bool) DB::table('marketing_agent_settings')->where('id', 1)->value('paused'));
        $this->assertSame(0, MarketingMessage::count());
        Http::assertNothingSent();
        config(['outreach_campaign_send.enabled' => false]);
        $this->assertSame(1, $w['send']->revoke($w['reviewer'], $w['permit']['uuid'], 'Synthetic QA immediate withdrawal'));
        $this->assertSame(0, $w['send']->revoke($w['reviewer'], $w['permit']['uuid'], 'Synthetic QA immediate withdrawal'));
        $this->assertSame('revoked', DB::table(CampaignSendAuthorization::AUTH)->sole()->status);
        $this->assertGreaterThanOrEqual(3, DB::table(CampaignSendAuthorization::EVENTS)->count());
    }

    public function test_live_pipeline_reserves_once_and_delivers_at_most_one_http_per_person(): void
    {
        $w = $this->campaignApproved($this->campaignWorld());
        config(['outreach.mode' => 'live', 'outreach.whatsapp.enabled' => true]);
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.CAMPAIGN.'.Str::random(12)]]], 200)]);
        $p = $this->campaignPlanner();
        $p->sweep(now(), true);
        $planned = $p->planDue(now());
        $this->assertSame(3, $planned['planned'], json_encode($planned).json_encode(DB::table('outreach_decisions')->get(['reasons'])));
        Carbon::setTestNow(now()->addMinutes(15));
        foreach (DB::table('outreach_jobs')->where('mode', 'live')->get() as $job) {
            $this->assertTrue($w['send']->allowsJob($job->uuid));
        }
        $r = $this->campaignDispatcher()->dispatch(now(), null, true);
        $this->assertSame(['started' => 3], $r['results'], json_encode($r).json_encode(DB::table('outreach_decisions')->get(['reasons'])).json_encode(DB::table('outreach_outcomes')->get(['detail_code'])));
        $this->assertSame(3, MarketingMessage::count());
        Http::assertSentCount(3);
        $this->assertSame(3, DB::table(CampaignSendAuthorization::CLAIMS)->where('state', 'accepted')->count());
        $this->assertSame(37500, (int) DB::table(CampaignSendAuthorization::AUTH)->sole()->reserved_micros);
        foreach (MarketingMessage::all() as $message) {
            $member = collect($w['members'])->first(fn ($m) => $m['member'] === (int) DB::table('marketing_conversations as c')->join('marketing_leads as l', 'l.id', '=', 'c.lead_id')->where('c.id', $message->conversation_id)->value('l.member_id'));
            $this->assertTrue(app(WhatsappOutboxService::class)->deliver($message->fresh(), $member['phone'])['sent']);
        }
        $p->sweep(now(), true);
        $p->planDue(now());
        $this->campaignDispatcher()->dispatch(now(), null, true);
        Http::assertSentCount(3);
        $this->assertSame(3, DB::table(CampaignSendAuthorization::CLAIMS)->count());
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
    }

    private function plannedCampaign(): array
    {
        $w = $this->campaignApproved($this->campaignWorld());
        config(['outreach.mode' => 'live', 'outreach.whatsapp.enabled' => true]);
        $p = $this->campaignPlanner();
        $p->sweep(now(), true);
        $this->assertSame(3, $p->planDue(now())['planned']);
        Carbon::setTestNow(now()->addMinutes(15));

        return $w;
    }

    public function test_baja_and_regrant_cannot_reuse_the_consent_pinned_in_send_authority(): void
    {
        $w = $this->plannedCampaign();
        $m = $w['members'][0];
        $this->revokeConsent(['member_id' => $m['member'], 'phone_ref' => $m['phone_ref'], 'created_at' => now()]);
        $new = $this->resolveConsent($this->requestConsent(['member_id' => $m['member'], 'subject_key' => 'm:'.$m['member'], 'phone_ref' => $m['phone_ref'],
            'legal_version' => config('outreach_consents.profiles.total_access_offer.version'),
            'legal_hash' => hash('sha256', config('outreach_consents.profiles.total_access_offer.text')), 'created_at' => now()]), 'granted', ['created_at' => now()]);
        $this->assertNotSame($new['uuid'], $m['grant']['uuid']);
        OutreachConsentFacts::forgetLedger();
        $w['send']->enforceCohortSafety();
        $this->assertSame('revoked', DB::table(CampaignSendAuthorization::AUTH)->sole()->status);
        $this->campaignDispatcher()->dispatch(now(), null, true);
        Http::assertNothingSent();
        $this->assertSame(0, MarketingMessage::count());
    }

    public function test_changed_general_and_expiry_never_reuse_a_previous_authority(): void
    {
        $w = $this->plannedCampaign();
        $job = DB::table('outreach_jobs')->where('mode', 'live')->first();
        $this->assertTrue($w['send']->allowsJob($job->uuid));
        DB::table('marketing_agent_settings')->where('id', 1)->increment('version');
        $this->assertFalse($w['send']->allowsJob($job->uuid));
        DB::table('marketing_agent_settings')->where('id', 1)->decrement('version');
        Carbon::setTestNow(Carbon::parse('2026-12-12T20:00:00Z'));
        $this->assertFalse($w['send']->allowsJob($job->uuid));
        $this->campaignDispatcher()->dispatch(now(), null, true);
        Http::assertNothingSent();
    }

    public function test_unknown_delivery_revokes_authority_and_never_retries_ambiguous_http(): void
    {
        $w = $this->plannedCampaign();
        $attempts = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$attempts) {
            $attempts++;
            throw new \RuntimeException('Synthetic QA transport ambiguity');
        }]);
        $this->campaignDispatcher()->dispatch(now(), 1, true);
        $this->assertSame(1, DB::table(CampaignSendAuthorization::CLAIMS)->where('state', 'unknown')->count());
        $this->assertSame('revoked', DB::table(CampaignSendAuthorization::AUTH)->sole()->status);
        $message = MarketingMessage::query()->sole();
        $this->assertFalse(app(WhatsappOutboxService::class)->deliver($message->fresh(), data_get($message->metadata, 'recipient'))['sent']);
        $this->assertSame(1, (int) DB::table(CampaignSendAuthorization::AUTH)->sole()->reserved_units);
        $this->assertSame(1, $attempts, 'Unknown delivery must never attempt a second fake transport call.');
    }

    public function test_429_retries_one_durable_slot_without_new_message_or_budget(): void
    {
        $w = $this->plannedCampaign();
        Http::fake(['graph.facebook.com/*' => Http::sequence()->push(['error' => ['message' => 'Synthetic QA rate limit', 'code' => 130429]], 429)
            ->push(['messages' => [['id' => 'wamid.CAMPAIGN.QA.RETRY']]], 200)]);
        $this->campaignDispatcher()->dispatch(now(), 1, true);
        $message = MarketingMessage::query()->sole();
        $to = data_get($message->metadata, 'recipient');
        $this->assertSame(1, DB::table(CampaignSendAuthorization::CLAIMS)->where('state', 'reserved')->count());
        $budget = DB::table('outreach_budget_counters')->orderBy('scope')->get()->toJson();
        Carbon::setTestNow(now()->addMinutes(2));
        $r = app(WhatsappOutboxService::class)->deliver($message->fresh(), $to);
        $this->assertTrue($r['sent'], json_encode($r));
        $this->assertSame(1, DB::table(CampaignSendAuthorization::CLAIMS)->count());
        $this->assertSame(1, MarketingMessage::count());
        $this->assertSame(12500, (int) DB::table(CampaignSendAuthorization::AUTH)->sole()->reserved_micros);
        $this->assertSame($budget, DB::table('outreach_budget_counters')->orderBy('scope')->get()->toJson());
        Http::assertSentCount(2);
    }

    public function test_emergency_intent_remains_effective_with_auxiliary_schema_missing_and_flag_off(): void
    {
        $w = $this->campaignApproved($this->campaignWorld());
        Schema::drop(CampaignSendAuthorization::CLAIMS);
        Schema::drop(CampaignSendAuthorization::TARGETS);
        Schema::drop(CampaignSendAuthorization::EVENTS);
        config(['outreach_campaign_send.enabled' => false]);
        $this->assertSame(1, $w['send']->requestEmergency('Synthetic QA partial schema emergency'));
        $this->assertSame('revoked', DB::table(CampaignSendAuthorization::AUTH)->sole()->status);
        $this->assertSame(0, $w['send']->requestEmergency('Synthetic QA repeated emergency'));
        Http::assertNothingSent();
    }

    public function test_crash_left_in_flight_is_unknown_even_after_off_and_revocation_and_never_posts_again(): void
    {
        $w = $this->plannedCampaign();
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Synthetic QA rate limit', 'code' => 130429]], 429)]);
        $this->campaignDispatcher()->dispatch(now(), 1, true);
        $message = MarketingMessage::query()->sole();
        DB::table(CampaignSendAuthorization::CLAIMS)->where('marketing_message_id', $message->id)->update(['state' => 'in_flight']);
        $budget = DB::table('outreach_budget_counters')->orderBy('scope')->get()->toJson();
        config(['outreach_campaign_send.enabled' => false]);
        $w['send']->revoke($w['reviewer'], $w['permit']['uuid'], 'Synthetic QA revocation after crashed attempt');
        Carbon::setTestNow(now()->addMinutes(2));
        $r = app(WhatsappOutboxService::class)->deliver($message->fresh(), data_get($message->metadata, 'recipient'));
        $this->assertFalse($r['sent']);
        $this->assertSame('delivery_outcome_unknown', $r['reason']);
        $this->assertSame('unknown', DB::table(CampaignSendAuthorization::CLAIMS)->sole()->state);
        $this->assertSame(12500, (int) DB::table(CampaignSendAuthorization::AUTH)->sole()->reserved_micros);
        $this->assertSame($budget, DB::table('outreach_budget_counters')->orderBy('scope')->get()->toJson());
        $this->assertSame('unknown', data_get($message->fresh()->metadata, 'outbox_delivery.state'));
        $r = app(WhatsappOutboxService::class)->deliver($message->fresh(), data_get($message->metadata, 'recipient'));
        $this->assertFalse($r['sent']);
        $this->assertSame('delivery_outcome_unknown', $r['reason']);
        Http::assertSentCount(1);
    }

    public function test_general_waits_for_its_own_real_24h_and_only_sends_the_fourth_person_on_the_14th(): void
    {
        $w = $this->campaignApproved($this->campaignWorld(4));
        config(['outreach.mode' => 'live', 'outreach.whatsapp.enabled' => true]);
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.GENERAL.QA.'.Str::random(12)]]], 200)]);
        $p = $this->campaignPlanner();
        $p->sweep(now(), true);
        $this->assertSame(3, $p->planDue(now())['planned']);
        Carbon::setTestNow(now()->addMinutes(15));
        $this->assertSame(['started' => 3], $this->campaignDispatcher()->dispatch(now(), null, true)['results']);
        foreach (MarketingMessage::all() as $message) {
            $payload = ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
                'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1098765', 'display_phone_number' => '570000000'],
                'statuses' => [['id' => $message->meta_message_id, 'status' => 'delivered', 'timestamp' => (string) now()->timestamp,
                    'recipient_id' => data_get($message->metadata, 'recipient')]],
            ]]]]]];
            $raw = json_encode($payload, JSON_THROW_ON_ERROR);
            $this->call('POST', '/api/webhooks/meta', [], [], [], ['HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $raw, 'qa-webhook-synthetic'), 'CONTENT_TYPE' => 'application/json'], $raw)->assertOk();
        }
        $this->artisan('outreach:whatsapp-outcomes')->assertSuccessful();
        $evidence = StudioStrategyEvidence::measure($w['version']->fresh());
        $this->assertSame(3, $evidence['record']['touches'], json_encode($evidence));
        $this->assertFalse($evidence['record']['hoursOk']);
        $general = $w['send']->prepare($w['author'], $w['offer']['id'], 'general', array_column($w['members'], 'member'), 3, 50000,
            new \DateTimeImmutable('2026-12-15T04:59:59Z'), (string) Str::uuid(), ['reference' => 'Synthetic QA general scope approval']);
        $generalEvidence = $this->campaignApproval($w) + ['campaign_general_scope_approved' => true,
            'canary_only_reference_exception_reference' => 'Synthetic QA narrow campaign scope approval'];
        try {
            $w['send']->approve($w['reviewer'], $general['uuid'], $generalEvidence);
            $this->fail('GENERAL was authorized before its own 24h canary.');
        } catch (CampaignSendDenied $e) {
            $this->assertSame('campaign_canary_24h_required', $e->reason);
        }
        Carbon::setTestNow(now()->addDay());
        $missingGeneralScope = $this->campaignApproval($w);
        $missingGeneralScope['protocol_acceptance']['approved_at_utc'] = now()->format('Y-m-d\TH:i:s\Z');
        try {
            $w['send']->approve($w['reviewer'], $general['uuid'], $missingGeneralScope);
            $this->fail('GENERAL scope exception was silently inherited.');
        } catch (CampaignSendDenied $denied) {
            $this->assertSame('campaign_general_scope_approval_required', $denied->reason);
        }
        $e = $generalEvidence;
        $e['protocol_acceptance']['approved_at_utc'] = now()->format('Y-m-d\TH:i:s\Z');
        $this->assertSame('approved', $w['send']->approve($w['reviewer'], $general['uuid'], $e)['status']);
        $old = DB::table(CampaignSendAuthorization::AUTH)->where('uuid', $w['permit']['uuid'])->first();
        $this->assertSame('revoked', $old->status);
        $this->assertSame('campaign_canary_phase_completed', $old->revocation_reason);
        $this->assertSame(3, DB::table(CampaignSendAuthorization::CLAIMS)->where('authorization_id', $old->id)->where('state', 'accepted')->count());
        $this->assertSame(37500, (int) $old->reserved_micros);
        $evidence = StudioStrategyEvidence::measure($w['version']->fresh());
        $this->assertTrue($evidence['passes'], json_encode($evidence));
        app(StudioStrategyPublishing::class)->promote(new StudioAccess($w['reviewer']), Request::create('/qa'), $w['version']->uuid, (string) Str::uuid(), $evidence['evidenceHash'], 'Synthetic QA actual canary acceptance');
        $p = $this->campaignPlanner();
        $p->sweep(now(), true);
        $this->assertSame(0, $p->planDue(now())['planned'], 'General cannot send on Sunday 13.');
        Carbon::setTestNow(Carbon::parse('2026-12-14T15:00:00Z'));
        $p->sweep(now(), true);
        $planned = $p->planDue(now());
        $this->assertSame(1, $planned['planned'], json_encode($planned).json_encode(DB::table('outreach_decisions')->get(['reasons'])).json_encode(DB::table(CampaignSendAuthorization::AUTH)->get(['part', 'status', 'revocation_reason'])));
        Carbon::setTestNow(now()->addMinutes(15));
        $this->assertSame(['started' => 1], $this->campaignDispatcher()->dispatch(now(), null, true)['results'], json_encode(DB::table('outreach_outcomes')->get(['source', 'outcome', 'detail_code'])).json_encode(DB::table('outreach_decisions')->get(['reasons'])));
        $this->assertSame(4, MarketingMessage::count());
        $this->assertSame(4, DB::table(CampaignSendAuthorization::CLAIMS)->count());
        $this->assertSame(4, DB::table(CampaignSendAuthorization::CLAIMS)->distinct()->count('member_id'));
        $this->assertSame(50000, (int) DB::table(CampaignSendAuthorization::CLAIMS)->sum('cost_micros'));
        $p->sweep(now(), true);
        $p->planDue(now());
        $this->campaignDispatcher()->dispatch(now(), null, true);
        Http::assertSentCount(4);
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        $this->assertTrue((bool) DB::table('marketing_agent_settings')->where('id', 1)->value('paused'));
    }
}
