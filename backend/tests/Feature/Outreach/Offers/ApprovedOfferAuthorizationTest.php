<?php

namespace Tests\Feature\Outreach\Offers;

use App\Exceptions\UltronStudioException;
use App\Services\Outreach\Core\OutreachCatalog;
use App\Services\Outreach\Facts\SubjectFacts;
use App\Services\Outreach\Run\LiveStrategy;
use App\Services\Outreach\Run\OfferConsentAuthorization;
use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use App\Services\Outreach\Run\Offers\ApprovedOfferDenied;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\UltronStudio\StudioAccess;
use App\Services\UltronStudio\StudioMessageTemplates;
use App\Services\UltronStudio\StudioMetaTemplates;
use App\Services\UltronStudio\StudioPersonBindings;
use App\Services\UltronStudio\StudioStrategyValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Facts\Support\FactsWorld;
use Tests\Feature\Outreach\Offers\Support\ApprovedOfferWorld;
use Tests\Feature\UltronStudio\MetaTemplates\MetaTemplateFixtures;
use Tests\TestCase;

/** Every term, actor, payment and approval in this class is synthetic QA. */
class ApprovedOfferAuthorizationTest extends TestCase
{
    use ApprovedOfferWorld;
    use FactsWorld;
    use MetaTemplateFixtures;
    use RefreshDatabase;

    private array $people;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-11 20:00:00', 'UTC'));
        Http::preventStrayRequests();
        $this->strategyFlags();
        $this->grantStrategyPermissions();
        $this->people = $this->bootstrapPair();
        $this->plan(['id' => 15, 'active' => false, 'sellable' => false]);
        $this->plan(['id' => 22, 'active' => false, 'sellable' => false]);
        config(['outreach_offers.enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_default_guard_and_global_detector_never_admit_free_offers(): void
    {
        config(['outreach_offers.enabled' => false]);
        $this->assertSame(['R-02'], StudioMessageTemplates::restrictionViolations($this->content()['bodyPreview']));
        $this->assertNull(StudioMessageTemplates::content('whatsapp', 'commercial', $this->content())['canonical']);
        $this->assertNotNull(StudioMessageTemplates::offerProposalContent($this->content())['canonical']);
        $this->assertNull(app(ApprovedOfferAuthorization::class)->contextForContent('whatsapp', 'commercial', $this->content()));
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        Http::assertNothingSent();
    }

    public function test_off_status_is_readonly_and_does_no_sql(): void
    {
        config(['outreach_offers.enabled' => false]);
        $queries = [];
        DB::listen(static function ($q) use (&$queries): void {
            $queries[] = $q->sql;
        });
        $this->assertSame(['enabled' => false, 'offers' => []], app(ApprovedOfferAuthorization::class)->status());
        $this->assertSame([], $queries);
    }

    public function test_prepare_is_persistent_idempotent_and_does_not_authorize_content(): void
    {
        $auth = app(ApprovedOfferAuthorization::class);
        $request = (string) Str::uuid();
        $a = $auth->prepare($this->people[0], $request, $this->proposal());
        $this->assertSame($a, $auth->prepare($this->people[0], $request, $this->proposal()));
        $this->assertSame('prepared', $a['status']);
        $this->assertCount(1, DB::table(ApprovedOfferAuthorization::TABLE)->get());
        $this->assertNull($auth->contextForContent('whatsapp', 'commercial', $this->content()));
    }

    public function test_approval_retry_is_idempotent_despite_canonical_json_key_order(): void
    {
        $offer = $this->prepared();
        $authority = app(ApprovedOfferAuthorization::class);
        $approved = $authority->approve($this->people[1], $offer['uuid'], $this->evidence());
        $this->assertSame($approved, $authority->approve($this->people[1], $offer['uuid'], array_reverse($this->evidence(), true)));
        $this->assertSame(2, DB::table(ApprovedOfferAuthorization::EVENTS)->count());
    }

    public function test_same_person_cannot_approve_business_source(): void
    {
        $source = $this->prepared();
        $this->expectException(ApprovedOfferDenied::class);
        $this->expectExceptionMessage('La oferta aprobada no está disponible');
        app(ApprovedOfferAuthorization::class)->approve($this->people[0], $source['uuid'], $this->evidence());
    }

    public function test_only_approved_exact_content_can_be_created_and_bound_by_official_service(): void
    {
        $row = $this->approved();
        $authority = app(ApprovedOfferAuthorization::class);
        $context = $authority->contextForContent('whatsapp', 'commercial', $this->content());
        $this->assertNotNull($context);
        $this->assertNotNull(StudioMessageTemplates::content('whatsapp', 'commercial', $this->content(), $context)['canonical']);
        $this->assertNull(StudioMessageTemplates::content('assisted', 'commercial', ['medium' => 'whatsapp', 'script' => 'Dos semanas gratis.'], $context)['canonical']);
        $changed = $this->content();
        $changed['bodyPreview'] .= ' Otra oferta.';
        $this->assertNull(StudioMessageTemplates::content('whatsapp', 'commercial', $changed, $context)['canonical']);
        $template = $this->draftTemplate($this->people[0], 'whatsapp', 'commercial', $this->content(), 'offer-qa');
        $this->assertSame($template->uuid, $authority->approved($row['uuid'])['bindings']['templateUuid']);
        $this->assertSame([], StudioMessageTemplates::violationsForRecord($template));
        $this->assertSame(['R-02'], StudioMessageTemplates::violationsOf($this->content()));
        Http::assertNothingSent();
    }

    public function test_approved_context_never_excuses_amounts_urls_promises_or_another_discount(): void
    {
        $this->approved();
        $context = app(ApprovedOfferAuthorization::class)->contextForContent('whatsapp', 'commercial', $this->content());
        foreach (['Compra por $1000', 'Visita https://example.com', 'Te prometo resultados asegurados', 'Descuento 2x1', 'otra clase gratis'] as $extra) {
            $bad = $this->content();
            $bad['bodyPreview'] .= ' '.$extra;
            $this->assertNull(StudioMessageTemplates::content('whatsapp', 'commercial', $bad, $context)['canonical']);
            $this->assertNull(StudioMessageTemplates::offerProposalContent($bad)['canonical']);
        }
        $this->assertTrue($context->permitsRendered(str_replace('{{1}}', 'Ana', $this->content()['bodyPreview']), ['Ana']));
        foreach (['gratis', '2x1', '$1000', 'https://example.com', 'te prometo', "Ana\u{200b}gratis"] as $parameter) {
            $this->assertFalse($context->permitsRendered(str_replace('{{1}}', $parameter, $this->content()['bodyPreview']), [$parameter]));
        }
    }

    public function test_revocation_expiration_and_off_remove_context_without_resetting_audit(): void
    {
        $row = $this->approved();
        $template = $this->draftTemplate($this->people[0], 'whatsapp', 'commercial', $this->content(), 'offer-qa');
        $auth = app(ApprovedOfferAuthorization::class);
        config(['outreach_offers.enabled' => false]);
        $this->assertNull($auth->contextForContent('whatsapp', 'commercial', $this->content()));
        $this->assertSame(['R-02'], StudioMessageTemplates::violationsForRecord($template));
        config(['outreach_offers.enabled' => true]);
        $auth->revoke($this->people[1], $row['uuid'], 'Retirada auténtica sólo de pruebas');
        $this->assertNull($auth->approved($row['uuid']));
        $this->assertSame('revoked', $auth->readOffer($row['id'])['status']);
        $this->assertSame(['R-02'], StudioMessageTemplates::violationsForRecord($template));
        $this->assertGreaterThanOrEqual(4, DB::table(ApprovedOfferAuthorization::EVENTS)->count());
    }

    public function test_expired_source_is_not_a_permission_and_cannot_approve_template(): void
    {
        $row = $this->approved();
        $template = $this->draftTemplate($this->people[0], 'whatsapp', 'commercial', $this->content(), 'offer-qa');
        Carbon::setTestNow(Carbon::parse('2026-12-15 05:00:00', 'UTC'));
        $this->assertNull(app(ApprovedOfferAuthorization::class)->approved($row['uuid']));
        $this->expectException(ApprovedOfferDenied::class);
        app(StudioMessageTemplates::class)->approve(new StudioAccess($this->people[1]), Request::create('/qa'), app(StudioPersonBindings::class), $template->uuid, null);
    }

    public function test_incomplete_or_different_benefit_never_creates_a_business_source(): void
    {
        foreach (['classes_included', 'benefit_start_rule', 'redemption_instructions', 'additional_conditions', 'campaign'] as $field) {
            $proposal = $this->proposal();
            unset($proposal['terms'][$field]);
            try {
                app(ApprovedOfferAuthorization::class)->prepare($this->people[0], (string) Str::uuid(), $proposal);
                $this->fail('Incomplete proposal accepted');
            } catch (ApprovedOfferDenied|\InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        $this->assertSame(0, DB::table(ApprovedOfferAuthorization::TABLE)->count());
    }

    public function test_a_new_revision_cannot_reinterpret_a_previously_bound_template(): void
    {
        $old = $this->approved();
        $template = $this->draftTemplate($this->people[0], 'whatsapp', 'commercial', $this->content(), 'offer-qa');
        $auth = app(ApprovedOfferAuthorization::class);
        $proposal = $this->proposal();
        $proposal['terms']['additional_conditions'] = 'Otra condición explícita del escenario QA';
        $new = $auth->prepare($this->people[0], (string) Str::uuid(), $proposal);
        try {
            $auth->approve($this->people[1], $new['uuid'], $this->evidence());
            $this->fail('Two active sources accepted');
        } catch (ApprovedOfferDenied $e) {
            $this->assertSame('approved_offer_revoke_previous_revision_first', $e->reason);
        }
        $auth->revoke($this->people[1], $old['uuid'], 'Revocación de revisión anterior QA');
        $auth->approve($this->people[1], $new['uuid'], $this->evidence());
        $this->assertNull($auth->contextForTemplate($template->uuid, $template->content_hash, 'whatsapp', 'commercial', $this->content()));
        $this->assertSame(2, $new['sourceVersion']);
    }

    public function test_changed_identity_or_tampered_source_fails_closed(): void
    {
        $row = $this->approved();
        $this->people[1]->forceFill(['status' => 'inactive'])->save();
        $this->assertNull(app(ApprovedOfferAuthorization::class)->approved($row['uuid']));
        $this->people[1]->forceFill(['status' => 'active'])->save();
        if (DB::getDriverName() !== 'pgsql') {
            DB::table(ApprovedOfferAuthorization::TABLE)->where('id', $row['id'])->update(['terms_hash' => str_repeat('0', 64)]);
            $this->assertNull(app(ApprovedOfferAuthorization::class)->contextForContent('whatsapp', 'commercial', $this->content()));
        }
    }

    public function test_official_meta_submission_accepts_only_an_active_approved_source_using_fake_provider(): void
    {
        $this->metaFlags();
        $row = $this->approved();
        $template = $this->approvedTemplate($this->people[0], $this->people[1], 'whatsapp', 'commercial', $this->content(), 'offer-qa');
        $r = app(StudioMetaTemplates::class)->submit(new StudioAccess($this->people[0]), Request::create('/qa'), app(StudioPersonBindings::class), $template->uuid, (string) Str::uuid(), now());
        $this->assertFalse($r['replayed']);
        $this->assertSame(1, DB::table('ultron_studio_meta_template_submissions')->count());
        $this->assertSame('approved', app(ApprovedOfferAuthorization::class)->readOffer($row['id'])['status']);
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        Http::assertNothingSent();
    }

    public function test_revoked_offer_cannot_be_submitted_to_meta_even_if_template_remains_approved(): void
    {
        $this->metaFlags();
        $row = $this->approved();
        $template = $this->approvedTemplate($this->people[0], $this->people[1], 'whatsapp', 'commercial', $this->content(), 'offer-qa');
        app(ApprovedOfferAuthorization::class)->revoke($this->people[1], $row['uuid'], 'Source revoked in fake scenario');
        try {
            app(StudioMetaTemplates::class)->submit(new StudioAccess($this->people[0]), Request::create('/qa'), app(StudioPersonBindings::class), $template->uuid, (string) Str::uuid(), now());
            $this->fail('Revoked source submitted');
        } catch (UltronStudioException $e) {
            $this->assertSame('approved_offer_unavailable', $e->errorCode);
        }
        $this->assertSame(0, DB::table('ultron_studio_meta_template_submissions')->count());
        Http::assertNothingSent();
    }

    public function test_same_identity_on_another_account_is_not_independent_approval(): void
    {
        $source = $this->prepared();
        $alias = $this->account();
        $third = $this->account();
        $this->bindAccount($third, $this->identity(), $this->people[0], $this->people[1]);
        $this->bindAccount($alias, $this->people[2], $this->people[1], $third);
        try {
            app(ApprovedOfferAuthorization::class)->approve($alias, $source['uuid'], $this->evidence());
            $this->fail('Same person approved their own source');
        } catch (ApprovedOfferDenied $e) {
            $this->assertSame('approved_offer_four_eyes_required', $e->reason);
        }
        $this->assertSame('prepared', app(ApprovedOfferAuthorization::class)->readOffer($source['id'])['status']);
    }

    public function test_reusing_preparation_request_with_different_approved_terms_is_rejected(): void
    {
        $id = (string) Str::uuid();
        $auth = app(ApprovedOfferAuthorization::class);
        $original = $auth->prepare($this->people[0], $id, $this->proposal());
        $changed = $this->proposal();
        $changed['terms']['additional_conditions'] .= ' Cambio QA';
        try {
            $auth->prepare($this->people[0], $id, $changed);
            $this->fail('Idempotency key accepted changed terms');
        } catch (ApprovedOfferDenied $e) {
            $this->assertSame('approved_offer_request_reused', $e->reason);
        }
        $this->assertSame($original, $auth->readOffer($original['id']));
        $this->assertSame(1, DB::table(ApprovedOfferAuthorization::EVENTS)->count());
    }

    public function test_bound_template_remains_managed_when_off_revoked_or_body_loses_discount_keyword(): void
    {
        $offer = $this->approved();
        $template = $this->draftTemplate($this->people[0], 'whatsapp', 'commercial', $this->content(), 'bound-classification');
        $authority = app(ApprovedOfferAuthorization::class);
        $this->assertTrue($authority->templateIsOffer($template->uuid));
        $body = $this->content();
        $body['bodyPreview'] = 'Hola {{1}}, texto sin descuento. Responde BAJA.';
        $this->assertSame(['R-02'], $authority->violationsForTemplate($template->uuid, hash('sha256', 'modified'), 'whatsapp', 'commercial', $body));
        config(['outreach_offers.enabled' => false]);
        $this->assertTrue($authority->templateIsOffer($template->uuid));
        $this->assertSame(['R-02'], $authority->violationsForTemplate($template->uuid, $template->content_hash, 'whatsapp', 'commercial', $this->content()));
        $authority->revoke($this->people[1], $offer['uuid'], 'Retirada QA conserva vinculación');
        $this->assertTrue($authority->templateIsOffer($template->uuid));
        Http::assertNothingSent();
    }

    public function test_dated_trigger_without_source_is_blocked_even_with_ordinary_approved_template(): void
    {
        config(['outreach.dated_campaigns.enabled' => true]);
        $template = $this->approvedTemplate($this->people[0], $this->people[1], 'whatsapp');
        $content = $this->strategyContent($template, ['trigger' => ['event' => OutreachCatalog::DATED_CAMPAIGN_EVENT, 'params' => ['offer_id' => 123]],
            'limits' => ['maxTouches' => 1, 'enrollmentDays' => 4, 'newEnrollmentsPerDay' => 3, 'contactsPerDay' => 3, 'cooldownDays' => 30]]);
        $validator = StudioStrategyValidator::class;
        $validation = $validator::validate($content, $validator::context(), 'commercial');
        $this->assertSame([], $validation['errors']);
        $this->assertContains('approved_offer_unavailable', array_column($validation['blocking'], 'code'));
        $context = $validator::context();
        unset($context['approvedOffer']);
        $this->assertContains('approved_offer_unavailable', array_column($validator::validate($content, $context, 'commercial')['blocking'], 'code'));
        Http::assertNothingSent();
    }

    public function test_bound_offer_requires_explicit_promotional_profile_even_when_generic_consent_is_unmanaged(): void
    {
        config(['outreach_consents.profiles.enabled' => false, 'outreach_consents.profiles.total_access_offer.strategies' => [], 'outreach_consents.legal.commercial' => null]);
        $offer = $this->approved();
        $template = $this->draftTemplate($this->people[0], 'whatsapp', 'commercial', $this->content(), 'profile-obligation');
        $uuid = (string) Str::uuid();
        $version = (string) Str::uuid();
        $hash = hash('sha256', 'QA-profile-binding');
        DB::table(ApprovedOfferAuthorization::TABLE)->where('id', $offer['id'])->update(['strategy_uuid' => $uuid, 'strategy_version_uuid' => $version, 'strategy_content_hash' => $hash]);
        $content = ['trigger' => ['event' => OutreachCatalog::DATED_CAMPAIGN_EVENT, 'params' => ['offer_id' => $offer['id']]], 'sequence' => [['templates' => ['whatsapp_template' => ['uuid' => $template->uuid, 'hash' => $template->content_hash]]]]];
        $live = new LiveStrategy(1, $uuid, 'qa_profile', 'commercial', 1, $version, 1, 'CANARY', $hash, $content, null, OutreachCatalog::CAMPAIGN_VERSION,
            'qa', 'baseline', null, str_repeat('a', 64), 'canary', 1, 'active', 'ok', []);
        $subject = new SubjectFacts('m:999999', 'm:999999', 'qa', []);
        $decision = app(OfferConsentAuthorization::class)->decision($live, $subject);
        $this->assertSame(['consent' => 'missing', 'reason' => 'consent_profile_disabled'], $decision);
        config(['outreach_consents.profiles.enabled' => true]);
        app(ApprovedOfferAuthorization::class)->revoke($this->people[1], $offer['uuid'], 'QA source revoked for profile test');
        $this->assertSame(['consent' => 'missing', 'reason' => 'consent_scope_unknown'], app(OfferConsentAuthorization::class)->decision($live, $subject));
        Http::assertNothingSent();
    }

    public function test_official_cli_requires_private_existing_evidence_and_never_sends(): void
    {
        $this->artisan('outreach:approved-offer', ['action' => 'prepare', '--by' => (string) $this->people[0]->id, '--request' => (string) Str::uuid(), '--evidence' => '/not/a/genuine/evidence.json'])
            ->expectsOutputToContain('approved_offer_private_evidence_required')->assertExitCode(2);
        $this->assertSame(0, DB::table(ApprovedOfferAuthorization::TABLE)->count());
        config(['outreach_offers.enabled' => false]);
        $this->artisan('outreach:approved-offer', ['action' => 'status'])->expectsOutputToContain('"enabled":false')->assertSuccessful();
        Http::assertNothingSent();
    }
}
