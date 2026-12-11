<?php

namespace Tests\Feature\Outreach\Preparation;

use App\Exceptions\UltronStudioException;
use App\Services\Outreach\Core\DecisionTrace;
use App\Services\Outreach\Core\FactSnapshot;
use App\Services\Outreach\Core\OutreachCatalog;
use App\Services\Outreach\Core\RelativeTime;
use App\Services\Outreach\Facts\BatchSnapshotBuilder;
use App\Services\Outreach\Facts\FactSelection;
use App\Services\Outreach\Facts\SubjectRef;
use App\Services\Outreach\Run\DatedCampaignDraft;
use App\Services\Outreach\Run\DatedCampaignSource;
use App\Services\Outreach\Run\LiveStrategy;
use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use App\Services\Outreach\Run\OutreachPublishedStrategies;
use App\Services\Outreach\Run\OutreachReplay;
use App\Services\Outreach\Run\OutreachStore;
use App\Services\Outreach\Run\TriggerPrefilters;
use App\Services\UltronStudio\StudioAccess;
use App\Services\UltronStudio\StudioStrategies;
use App\Services\UltronStudio\StudioStrategyPublishing;
use App\Services\UltronStudio\StudioStrategySimulations;
use App\Services\UltronStudio\StudioStrategyVersions;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Feature\Outreach\Facts\Support\FactsWorld;
use Tests\Feature\UltronStudio\Strategies\StrategyFixtures;
use Tests\TestCase;

class DatedCampaignRuntimeTest extends TestCase
{
    use FactsWorld;
    use RefreshDatabase;
    use StrategyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('d', 32))]);
        Carbon::setTestNow(Carbon::parse('2026-12-11T21:00:00Z'));
        config(['outreach.dated_campaigns.enabled' => true, 'outreach_offers.enabled' => true, 'outreach.enabled' => true, 'outreach.mode' => 'shadow']);
        Http::preventStrayRequests();
        $this->usuariosDesde(880001);
        $this->plan(['id' => 15, 'name' => 'Legacy QA A', 'active' => false, 'sellable' => false]);
        $this->plan(['id' => 22, 'name' => 'Legacy QA B', 'active' => false, 'sellable' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function paid(array $person): int
    {
        return (int) DB::table('payments')->insertGetId(['member_id' => $person['member'], 'user_id' => $person['user'], 'plan_id' => 15,
            'amount' => 1, 'method' => 'cash', 'status' => 'paid', 'paid_at' => '2026-10-01 12:00:00', 'created_at' => '2026-10-01 12:00:00', 'updated_at' => '2026-10-01 12:00:00']);
    }

    private function definition(): array
    {
        return ['scheduled_bogota_date' => '2026-12-14', 'historical_plan_ids' => [15, 22], 'audience_membership_status' => 'all',
            'snapshot_as_of_utc' => '2026-12-11T21:00:00Z', 'canary_not_before_utc' => '2026-12-12T15:00:00Z'];
    }

    private function source(): array
    {
        $this->grantStrategyPermissions();
        $this->strategyFlags();
        [$a, $b] = $this->bootstrapPair();
        $service = app(ApprovedOfferAuthorization::class);
        $r = $service->prepare($a, (string) Str::uuid(), [
            'not_before_utc' => '2026-12-11T21:00:00Z', 'expires_at_utc' => '2026-12-15T04:59:59Z',
            'source_reference' => 'QA source reference synthetic', 'content_reference' => 'QA text approval synthetic',
            'terms' => ['offer_type' => ApprovedOfferAuthorization::TYPE, 'duration' => ['quantity' => 2, 'unit' => 'weeks'],
                'classes_included' => 'QA class only', 'benefit_start_rule' => 'QA authentic start rule',
                'redemption_instructions' => 'QA synthetic redemption', 'additional_conditions' => 'QA no purchase required', 'campaign' => $this->definition()],
            'content' => ['metaName' => 'qa_total_access_offer', 'language' => 'es_CO', 'category' => 'marketing', 'bodyPreview' => 'Hola {{1}}, conoce dos semanas de clases gratis para antiguos TOTAL ACCESS. Para no recibir mensajes responde BAJA.',
                'variables' => ['first_name'], 'optOutLine' => true],
        ]);
        $r = $service->approve($b, $r['uuid'], ['owner_reference' => 'QA owner approval synthetic', 'commercial_text_reference' => 'QA text approval synthetic',
            'independent_review_reference' => 'QA independent approval synthetic', 'conditions_reference' => 'QA source conditions synthetic', 'conditions_and_text_approved' => true]);

        return [$r, $a, $b];
    }

    private function live(array $offer, string $part = 'canary'): LiveStrategy
    {
        $strategy = (string) Str::uuid();
        $version = (string) Str::uuid();
        $hash = hash('sha256', 'synthetic source strategy');
        DB::table(ApprovedOfferAuthorization::TABLE)->where('id', $offer['id'])->update(['strategy_uuid' => $strategy, 'strategy_version_uuid' => $version, 'strategy_content_hash' => $hash]);

        return new LiveStrategy(1, $strategy, 'qa_dated', 'commercial', 1, $version, 1, $part === 'canary' ? 'CANARY' : 'PUBLISHED', $hash,
            ['trigger' => ['event' => OutreachCatalog::DATED_CAMPAIGN_EVENT, 'params' => ['offer_id' => $offer['id']]]], null, OutreachCatalog::CAMPAIGN_VERSION,
            'qa', 'baseline', null, str_repeat('a', 64), $part, 1, 'active', 'ok', ['referenceValid' => true, 'paymentLinksEnabled' => false, 'canaryOnly' => false]);
    }

    public function test_off_no_consulta_fuentes_ni_habilita_draft_ficticio(): void
    {
        config(['outreach.dated_campaigns.enabled' => false]);
        $queries = [];
        DB::listen(static function (QueryExecuted $q) use (&$queries): void {
            $queries[] = $q->sql;
        });
        $this->assertSame(['candidates' => [], 'next' => null], app(DatedCampaignSource::class)->page(1, now()));
        $this->assertSame([], $queries);
        $draft = app(DatedCampaignDraft::class)->prepare(null);
        $this->assertFalse($draft['structurally_valid']);
        $this->assertNull($draft['content']);
        $this->assertContains('authentic_offer_record', $draft['pending_fields']);
        $this->assertFalse($draft['send_authorized']);
    }

    public function test_definicion_no_acepta_condiciones_inventadas_ni_poblacion_del_cliente(): void
    {
        $a = $this->socio();
        $this->paid($a);
        $d = app(DatedCampaignSource::class)->prepareDefinition($this->definition() + ['cohort_member_ids' => [999999]], now()->toDateTimeImmutable());
        $this->assertSame([$a['member']], $d['cohort_member_ids']);
        $this->assertSame(64, strlen($d['cohort_hash']));
        foreach (['audience_membership_status', 'snapshot_as_of_utc'] as $missing) {
            $raw = $this->definition();
            unset($raw[$missing]);
            try {
                app(DatedCampaignSource::class)->prepareDefinition($raw, now()->toDateTimeImmutable());
                $this->fail('missing source data accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $raw = $this->definition();
        $raw['scheduled_bogota_date'] = '2026-12-15';
        $this->expectException(InvalidArgumentException::class);
        app(DatedCampaignSource::class)->prepareDefinition($raw, now()->toDateTimeImmutable());
    }

    public function test_factory_valida_borrador_con_fuente_y_plantilla_autenticas_sin_guardar_estrategia(): void
    {
        $a = $this->socio();
        $this->paid($a);
        [$offer, $author, $reviewer] = $this->source();
        $raw = DB::table(ApprovedOfferAuthorization::TABLE)->where('id', $offer['id'])->value('content_json');
        $template = $this->approvedTemplate($author, $reviewer, 'whatsapp', 'commercial', is_string($raw) ? json_decode($raw, true) : $raw, 'qa-offer-draft');
        $before = DB::table('ultron_studio_strategies')->count();
        $draft = app(DatedCampaignDraft::class)->prepare($offer['id'], [
            'goal' => 'renew', 'success' => ['fact' => 'membership.active', 'op' => 'eq', 'value' => true],
            'schedule' => ['days' => [1, 2, 3, 4, 5, 6], 'windows' => [['from' => 600, 'to' => 900]]],
            'newEnrollmentsPerDay' => 3, 'contactsPerDay' => 3, 'enrollmentDays' => 4,
            'template_uuid' => $template->uuid, 'template_hash' => $template->content_hash,
        ]);
        $this->assertSame([], $draft['pending_fields'], json_encode($draft));
        $this->assertTrue($draft['structurally_valid']);
        $this->assertSame(OutreachCatalog::DATED_CAMPAIGN_EVENT, $draft['content']['trigger']['event']);
        $this->assertSame($offer['id'], $draft['content']['trigger']['params']['offer_id']);
        $this->assertFalse($draft['published']);
        $this->assertFalse($draft['send_authorized']);
        $this->assertSame($before, DB::table('ultron_studio_strategies')->count());
        $this->assertSame(0, DB::table('outreach_jobs')->count());

        // Real Studio persistence precedes the immutable source binding: no
        // future UUID is fabricated to get past the freeze guard.
        $this->strategyFlags(enabled: true, publishing: true, gate: 'waived');
        $request = Request::create('/qa/local');
        $strategy = app(StudioStrategies::class)->create(new StudioAccess($author), $request, (string) Str::uuid(), 'qa-dated-factory', 'QA dated strategy', 'commercial', $draft['content'])['strategy'];
        $v = app(StudioStrategyVersions::class)->freeze(new StudioAccess($author), $request, $strategy->uuid, (string) Str::uuid())['version'];
        $this->assertSame(OutreachCatalog::CAMPAIGN_VERSION, $v->catalog_version);
        $this->assertNull(app(ApprovedOfferAuthorization::class)->readOffer($offer['id'])['bindings']['versionUuid']);
        $simulation = app(StudioStrategySimulations::class)->simulate(new StudioAccess($author), $request, $strategy, $v, 'synthetic', [
            'at' => '2026-12-11T21:00:00Z', 'people' => [['ref' => 'qa', 'facts' => ['subject.is_minor' => false, 'subject.has_whatsapp_identity' => false]]],
        ]);
        $this->assertSame(OutreachCatalog::CAMPAIGN_VERSION, $simulation['simulation']->catalog_version);
        $this->assertSame(OutreachCatalog::CAMPAIGN_VERSION, $simulation['people'][0]['trace']['catalogVersion']);
        $v = app(StudioStrategyVersions::class)->approve(new StudioAccess($reviewer), $request, $v->uuid, $v->validation_json['warningIds'], 'QA independent review');
        try {
            app(StudioStrategyPublishing::class)->publish(new StudioAccess($reviewer), $request, $v->uuid, (string) Str::uuid(), $v->content_hash, 'QA cannot publish unbound source');
            $this->fail('An unbound source was published');
        } catch (UltronStudioException $e) {
            $this->assertSame('approved_offer_binding_changed', $e->errorCode);
        }
        $bound = app(ApprovedOfferAuthorization::class)->bindStrategy($author, $offer['uuid'], $v->uuid);
        $this->assertSame($v->uuid, $bound['bindings']['versionUuid']);
        app(StudioStrategyPublishing::class)->publish(new StudioAccess($reviewer), $request, $v->uuid, (string) Str::uuid(), $v->content_hash, 'QA shadow only');
        $live = app(OutreachPublishedStrategies::class)->liveVersion($v->id, 'canary');
        $this->assertNotNull($live);
        $this->assertTrue($live->runnable(), $live->contentReason ?? '');
        $this->assertNull(app(DatedCampaignSource::class)->reasonForLive($live, null, now()->toDateTimeImmutable(), 'shadow'));
        $this->assertCount(1, app(DatedCampaignSource::class)->page($offer['id'], now(), live: $live)['candidates']);
        $this->assertSame(0, DB::table('outreach_jobs')->count());
        $facts = FactSnapshot::fromArray(['facts' => []]);
        $at = now()->toDateTimeImmutable();
        $decision = app(OutreachStore::class)->insertDecision($live->seal('shadow'), 'm:'.$a['member'], SubjectRef::of('m:'.$a['member']),
            'exclude', null, ['audience_unknown'], null, $facts, DecisionTrace::build(['kind' => 'exclude', 'reasons' => ['audience_unknown']], $facts, $at), $at);
        config(['outreach.dated_campaigns.enabled' => false, 'outreach_offers.enabled' => false]);
        $this->assertSame([], app(DatedCampaignSource::class)->page($offer['id'], now(), live: $live)['candidates']);
        $replay = app(OutreachReplay::class)->replay($decision['uuid']);
        $this->assertSame(OutreachReplay::SAME, $replay['result'], json_encode($replay));
        $this->assertSame($decision['traceHash'], $replay['replayedHash']);
        Http::assertNothingSent();
    }

    public function test_fuente_aprobada_pagina_cohorte_paga_canonica_sin_crear_eventos(): void
    {
        $a = $this->socio();
        $b = $this->socio();
        $this->paid($a);
        $this->paid($a);
        $this->paid($b);
        [$offer] = $this->source();
        $before = DB::table('commercial_events')->count();
        $p = (new TriggerPrefilters)->pageFrom(['event' => OutreachCatalog::DATED_CAMPAIGN_EVENT, 'params' => ['offer_id' => $offer['id']]], now(), '', 1);
        $this->assertCount(1, $p['candidates']);
        $this->assertSame('m:'.$a['member'], $p['candidates'][0]->subjectKey);
        $next = (new TriggerPrefilters)->pageFrom(['event' => OutreachCatalog::DATED_CAMPAIGN_EVENT, 'params' => ['offer_id' => $offer['id']]], now(), $p['next'], 1);
        $this->assertSame('m:'.$b['member'], $next['candidates'][0]->subjectKey);
        $this->assertSame('', $next['next']);
        $this->assertSame($before, DB::table('commercial_events')->count());
        Http::assertNothingSent();
    }

    public function test_nuevos_pagos_retrofechados_no_amplian_cohorte_aprobada_y_reversion_excluye(): void
    {
        $a = $this->socio();
        $old = $this->paid($a);
        [$offer] = $this->source();
        $b = $this->socio();
        $this->paid($b);
        $p = app(DatedCampaignSource::class)->page($offer['id'], now());
        $this->assertSame(['m:'.$a['member']], array_map(static fn ($c) => $c->subjectKey, $p['candidates']));
        DB::table('payments')->where('id', $old)->update(['status' => 'refunded']);
        $this->assertSame([], app(DatedCampaignSource::class)->page($offer['id'], now())['candidates']);
    }

    public function test_calendario_canario_explicito_general_solo_lunes_y_adulto_estricto(): void
    {
        $a = $this->socio();
        $this->paid($a);
        [$offer] = $this->source();
        $live = $this->live($offer);
        $source = app(DatedCampaignSource::class);
        $this->assertSame('outside_campaign_canary_window', $source->reasonForLive($live, null, RelativeTime::parseInstant('2026-12-12T14:59:59Z'), 'live'));
        $this->assertNull($source->reasonForLive($live, null, RelativeTime::parseInstant('2026-12-12T15:00:00Z'), 'live'));
        $this->assertNull($source->reasonForLive($live, null, RelativeTime::parseInstant('2026-12-11T21:00:00Z'), 'shadow'));
        $rest = new LiveStrategy($live->strategyId, $live->strategyUuid, $live->strategyKey, $live->purpose, $live->versionId, $live->versionUuid, 1, 'PUBLISHED', $live->contentHash,
            $live->content, null, $live->catalogVersion, 'qa', 'baseline', null, str_repeat('a', 64), 'rest', 1, 'active', 'ok', $live->studio);
        $this->assertSame('outside_campaign_send_date', $source->reasonForLive($rest, null, RelativeTime::parseInstant('2026-12-14T04:59:59Z'), 'live'));
        $this->assertNull($source->reasonForLive($rest, null, RelativeTime::parseInstant('2026-12-14T05:00:00Z'), 'live'));
        $this->assertSame('outside_campaign_send_date', $source->reasonForLive($rest, null, RelativeTime::parseInstant('2026-12-15T05:00:00Z'), 'live'));
        $subject = (new BatchSnapshotBuilder)->build(['m:'.$a['member']], now(), new FactSelection(['subject.is_minor']))->subject('m:'.$a['member']);
        $this->assertNull($source->reasonForLive($live, $subject, now()->toDateTimeImmutable(), 'shadow'));
        DB::table('members')->where('id', $a['member'])->update(['birth_date' => null, 'is_minor' => false]);
        $unknown = (new BatchSnapshotBuilder)->build(['m:'.$a['member']], now(), new FactSelection(['subject.is_minor']))->subject('m:'.$a['member']);
        $this->assertSame('campaign_adult_identity_unverified', $source->reasonForLive($live, $unknown, now()->toDateTimeImmutable(), 'shadow'));
    }
}
