<?php

namespace Tests\Feature\Outreach\Campaigns\Support;

use App\Models\RolePermission;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Run\Campaigns\CampaignSendAuthorization;
use App\Services\Outreach\Run\Channels\AssistedChannel;
use App\Services\Outreach\Run\Channels\SimulatedChannel;
use App\Services\Outreach\Run\Channels\VoiceStrategyChannel;
use App\Services\Outreach\Run\Channels\WhatsappTemplateChannel;
use App\Services\Outreach\Run\DatedCampaignDraft;
use App\Services\Outreach\Run\LadderInputBuilder;
use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use App\Services\Outreach\Run\OutreachDispatcher;
use App\Services\Outreach\Run\OutreachPlanner;
use App\Services\Outreach\Run\OutreachWhatsappDestinationPreparation;
use App\Services\Outreach\Run\WhatsappC9Authorization;
use App\Services\Outreach\Run\WhatsappRetrySafety;
use App\Services\UltronStudio\StudioAccess;
use App\Services\UltronStudio\StudioCanaryNumbers;
use App\Services\UltronStudio\StudioMetaTemplates;
use App\Services\UltronStudio\StudioPersonBindings;
use App\Services\UltronStudio\StudioStrategies;
use App\Services\UltronStudio\StudioStrategyPublishing;
use App\Services\UltronStudio\StudioStrategyVersions;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Facts\Support\FactsWorld;
use Tests\Feature\Outreach\Schema\OutreachConsentFixtures;
use Tests\Feature\UltronStudio\MetaTemplates\MetaTemplateFixtures;

/** Synthetic people, approvals and documents in an isolated QA database only. */
trait CampaignSendWorld
{
    use FactsWorld;
    use MetaTemplateFixtures;
    use OutreachConsentFixtures;

    private function db(): Connection
    {
        return DB::connection();
    }

    private function campaignWorld(int $population = 3): array
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11T15:00:00Z'));
        config(['app.key' => 'base64:'.base64_encode(str_repeat('g', 32)), 'commercial.events_enabled' => true,
            'commercial.autonomy_enabled' => false, 'outreach.enabled' => true, 'outreach.mode' => 'shadow',
            'outreach.dated_campaigns.enabled' => true, 'outreach_offers.enabled' => true, 'outreach_campaign_send.enabled' => true,
            'outreach.whatsapp.verified_destinations_enabled' => true, 'outreach.whatsapp.contact_preparation_enabled' => true,
            'outreach_consents.require_confirmed_whatsapp_commercial' => true, 'outreach_consents.profiles.enabled' => true,
            'outreach_consents.profiles.total_access_offer' => ['version' => 'c9-wa-total-access/2026-12-11.qa', 'text' => 'Synthetic QA permission for a genuine free class offer; not a real consent.', 'strategies' => []],
            'ultron_studio.integrations.writes_enabled' => true, 'outreach.whatsapp.enabled' => false,
            'outreach.voice.enabled' => false, 'outreach.assisted.enabled' => false, 'outreach.own_hours' => null,
            'outreach.whatsapp.daily_cap' => 3, 'outreach.whatsapp.daily_budget_usd' => '0.04', 'outreach.whatsapp.price_marketing_usd' => '0.0125']);
        Http::preventStrayRequests();
        $this->grantStrategyPermissions();
        foreach (['ultron.canary_manage', 'ultron.canary_authorize', 'commercial_automation.consents_record', 'commercial_automation.stop'] as $permission) {
            RolePermission::query()->updateOrCreate(['role' => 'super_admin', 'permission' => $permission], ['granted' => true]);
        }
        Cache::forget('crm.role_permissions.v1');
        [$author,$reviewer] = $this->bootstrapPair();
        $this->usuariosDesde(880001);
        $this->plan(['id' => 15, 'active' => false, 'sellable' => false]);
        $this->plan(['id' => 22, 'active' => false, 'sellable' => false]);
        $members = [];
        foreach (range(1, $population) as $n) {
            $phone = '30055502'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
            $p = $this->socio([], ['phone' => $phone]);
            DB::table('payments')->insert(['member_id' => $p['member'], 'user_id' => $p['user'], 'plan_id' => 15, 'amount' => 1, 'method' => 'cash', 'status' => 'paid',
                'paid_at' => '2026-10-01 12:00:00', 'created_at' => '2026-10-01 12:00:00', 'updated_at' => '2026-10-01 12:00:00']);
            $ref = PhoneRef::fromRaw($phone);
            $grant = $this->resolveConsent($this->requestConsent(['member_id' => $p['member'], 'subject_key' => 'm:'.$p['member'], 'phone_ref' => $ref,
                'legal_version' => config('outreach_consents.profiles.total_access_offer.version'),
                'legal_hash' => hash('sha256', config('outreach_consents.profiles.total_access_offer.text')), 'created_at' => now()]), 'granted', ['created_at' => now()]);
            $request = Request::create('/qa/private-destination', 'POST');
            $request->attributes->set('auth_admin', $author);
            (new OutreachWhatsappDestinationPreparation)->prepare($request, ['mode' => 'create', 'memberId' => $p['member'], 'phoneRef' => $ref,
                'legalProfile' => 'total_access_offer', 'clientRequestId' => (string) Str::uuid(), 'authorizationReference' => 'QA synthetic verified identity',
                'evidence' => 'Synthetic QA verification of identity and phone ownership only.', 'identityAttested' => true, 'numberOwnershipAttested' => true]);
            $canaryUuid = null;
            if ($n <= 3) {
                $registry = app(StudioCanaryNumbers::class);
                $row = $registry->register(new StudioAccess($author), $request, (string) Str::uuid(), 'whatsapp', '+57'.$phone, 'Synthetic QA person', null, $grant['uuid'])['number'];
                $registry->authorize(new StudioAccess($reviewer), $request, $row['uuid']);
                $registry->activate(new StudioAccess($reviewer), $request, $row['uuid']);
                $canaryUuid = $row['uuid'];
            }
            $members[] = $p + ['phone' => '57'.$phone, 'phone_ref' => $ref, 'grant' => $grant, 'canary_uuid' => $canaryUuid];
        }
        $this->strategyFlags(enabled: true, publishing: true, gate: 'waived');
        $this->metaFlags();
        config(['meta.access_token' => 'qa-synthetic-token', 'meta.app_secret' => 'qa-synthetic-secret', 'meta.webhook_secret' => 'qa-webhook-synthetic', 'meta.whatsapp_phone_number_id' => '1098765']);
        $authority = app(ApprovedOfferAuthorization::class);
        $offer = $authority->prepare($author, (string) Str::uuid(), ['source_reference' => 'Synthetic QA business source', 'content_reference' => 'Synthetic QA text reference',
            'not_before_utc' => '2026-12-11T15:00:00Z', 'expires_at_utc' => '2026-12-15T04:59:59Z',
            'terms' => ['offer_type' => ApprovedOfferAuthorization::TYPE, 'duration' => ['quantity' => 2, 'unit' => 'weeks'],
                'classes_included' => 'QA classes only', 'benefit_start_rule' => 'Synthetic QA agreed start rule', 'redemption_instructions' => 'Synthetic QA redemption',
                'additional_conditions' => 'Synthetic QA conditions', 'campaign' => ['scheduled_bogota_date' => '2026-12-14', 'historical_plan_ids' => [15, 22],
                    'audience_membership_status' => 'all', 'snapshot_as_of_utc' => '2026-12-11T15:00:00Z', 'canary_not_before_utc' => '2026-12-12T15:00:00Z']],
            'content' => ['metaName' => 'aprobar_total_access_qa_grant', 'language' => 'es_CO', 'category' => 'marketing',
                'bodyPreview' => 'Hola {{1}}, conoce dos semanas de clases gratis para antiguos TOTAL ACCESS. Responde BAJA para no recibir más mensajes.',
                'variables' => ['first_name'], 'examples' => ['first_name' => 'Persona QA'], 'optOutLine' => true]]);
        $offer = $authority->approve($reviewer, $offer['uuid'], ['owner_reference' => 'Synthetic QA owner approval', 'commercial_text_reference' => 'Synthetic QA text approval',
            'independent_review_reference' => 'Synthetic QA independent review', 'conditions_reference' => 'Synthetic QA terms approval', 'conditions_and_text_approved' => true]);
        $raw = DB::table(ApprovedOfferAuthorization::TABLE)->where('id', $offer['id'])->value('content_json');
        $template = $this->approvedTemplate($author, $reviewer, 'whatsapp', 'commercial', is_string($raw) ? json_decode($raw, true) : $raw, 'qa-send-grant');
        app(StudioMetaTemplates::class)->submit(new StudioAccess($author), Request::create('/qa'), app(StudioPersonBindings::class), $template->uuid, (string) Str::uuid(), now());
        app(StudioMetaTemplates::class)->sync($template->uuid, false, now());
        $draft = app(DatedCampaignDraft::class)->prepare($offer['id'], ['goal' => 'renew', 'success' => ['fact' => 'membership.active', 'op' => 'eq', 'value' => false],
            'schedule' => ['days' => [1, 2, 3, 4, 5, 6], 'windows' => [['from' => 600, 'to' => 1020]]], 'newEnrollmentsPerDay' => 3, 'contactsPerDay' => 3, 'enrollmentDays' => 4,
            'template_uuid' => $template->uuid, 'template_hash' => $template->content_hash]);
        $this->assertTrue($draft['structurally_valid'], json_encode($draft));
        $request = Request::create('/qa');
        $strategy = app(StudioStrategies::class)->create(new StudioAccess($author), $request, (string) Str::uuid(), 'qa-send-grant', 'Synthetic QA send authorization', 'commercial', $draft['content'])['strategy'];
        $version = app(StudioStrategyVersions::class)->freeze(new StudioAccess($author), $request, $strategy->uuid, (string) Str::uuid())['version'];
        $version = app(StudioStrategyVersions::class)->approve(new StudioAccess($reviewer), $request, $version->uuid, $version->validation_json['warningIds'], 'Synthetic QA independent approval');
        $authority->bindStrategy($author, $offer['uuid'], $version->uuid);
        app(StudioStrategyPublishing::class)->publish(new StudioAccess($reviewer), $request, $version->uuid, (string) Str::uuid(), $version->content_hash, 'Synthetic QA shadow only');
        DB::table('marketing_agent_settings')->updateOrInsert(['id' => 1], ['paused' => true, 'scope' => 'general', 'version' => 7, 'changed_at' => '2026-12-10 15:00:00',
            'operations_version' => 1, 'general_activated_at' => '2026-12-09 15:00:00']);
        $send = new CampaignSendAuthorization(static fn (): bool => true);
        $this->app->instance(CampaignSendAuthorization::class, $send);
        $this->app->instance(WhatsappC9Authorization::class, new WhatsappC9Authorization(static fn (): bool => true));
        $this->app->instance(WhatsappRetrySafety::class, new WhatsappRetrySafety(static fn (): bool => true));

        return compact('author', 'reviewer', 'members', 'offer', 'template', 'strategy', 'version', 'send');
    }

    private function campaignPlanner(): OutreachPlanner
    {
        return new OutreachPlanner(inputs: new LadderInputBuilder(sendsEnabledInCode: static fn (): bool => config('outreach.mode') === 'live'));
    }

    private function campaignDispatcher(): OutreachDispatcher
    {
        return new OutreachDispatcher(inputs: new LadderInputBuilder(sendsEnabledInCode: static fn (): bool => config('outreach.mode') === 'live'),
            channels: [new SimulatedChannel, new AssistedChannel, new WhatsappTemplateChannel(static fn (): bool => true), new VoiceStrategyChannel]);
    }

    private function campaignPrepare(array $w, ?string $request = null, int $budget = 40000): array
    {
        return $w['send']->prepare($w['author'], $w['offer']['id'], 'canary', array_column(array_slice($w['members'], 0, 3), 'member'), 3, $budget,
            new \DateTimeImmutable('2026-12-12T20:00:00Z'), $request ?? (string) Str::uuid(), ['reference' => 'Synthetic QA initial grant request']);
    }

    private function campaignApproval(array $w): array
    {
        return ['approval_reference' => 'Synthetic QA business approval', 'independent_review_reference' => 'Synthetic QA independent review',
            'meta_checked_reference' => 'Synthetic QA Meta check', 'funding_reference' => 'Synthetic QA funding', 'budget_reference' => 'Synthetic QA budget',
            'live_authorization_reference' => 'Synthetic QA live permission', 'prerequisites_confirmed' => true,
            'protocol_acceptance' => ['route' => 'ordinary', 'strategy_version_uuid' => $w['version']->uuid, 'strategy_content_hash' => $w['version']->content_hash,
                'document_sha256' => str_repeat('a', 64), 'reference' => 'Synthetic QA protocol document', 'owner_approval_reference' => 'Synthetic QA owner protocol',
                'independent_approval_reference' => 'Synthetic QA independent protocol', 'test_evidence_reference' => 'Synthetic QA test evidence',
                'approved_at_utc' => '2026-12-12T15:00:00Z', 'shadow_completed_at_utc' => '2026-12-12T15:00:00Z']];
    }

    private function campaignApproved(array $w): array
    {
        $this->campaignShadowStart();
        Carbon::setTestNow(Carbon::parse('2026-12-12T15:00:00Z'));
        $this->campaignPlanner()->sweep(now(), true);
        $p = $this->campaignPrepare($w);
        $a = $w['send']->approve($w['reviewer'], $p['uuid'], $this->campaignApproval($w));

        return $w + ['permit' => $a];
    }

    private function campaignShadowStart(): void
    {
        $p = $this->campaignPlanner();
        $p->sweep(now(), true);
        $this->assertSame(3, $p->planDue(now())['planned'], 'The three subjects need their own positive simulated jobs. '.json_encode(DB::table('outreach_decisions')->get(['reasons'])));
        Carbon::setTestNow(now()->addMinutes(15));
        $r = $this->campaignDispatcher()->dispatch(now(), null, true);
        $this->assertSame(['simulated' => 3], $r['results'], json_encode($r));
    }
}
