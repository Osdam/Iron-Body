<?php

namespace Tests\Feature\Outreach\Canary\Support;

use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use App\Services\Outreach\Run\OutreachWhatsappDestinationPreparation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Schema\OutreachConsentFixtures;
use Tests\Feature\Outreach\W9\Support\W9World;
use Tests\Support\FixedCanaryScope;

/** Tres fichas, números y autorizaciones únicamente sintéticos en una base QA. */
trait CanaryWorld
{
    use OutreachConsentFixtures;
    use W9World {
        insertVersion as private unpinnedVersion;
        insertTemplate as private unpinnedTemplate;
    }

    private const VERSION_UUID = '84b66c79-7111-488e-bb4f-b332b041dd4c';

    private const TEMPLATE_UUID = '105ba413-5cb8-4a20-8239-73ee4dd53631';

    private function insertVersion(int $strategyId, array $o = []): int
    {
        return $this->unpinnedVersion($strategyId, ['uuid' => self::VERSION_UUID] + $o);
    }

    private function insertTemplate(array $o = []): int
    {
        return $this->unpinnedTemplate(['uuid' => self::TEMPLATE_UUID] + $o);
    }

    protected function fixedCanaryWorld(bool $openTestGate = true): array
    {
        config([
            'commercial.events_enabled' => true,
            'outreach.canary_authorization.enabled' => true,
            'outreach.whatsapp.verified_destinations_enabled' => true,
            'outreach.whatsapp.contact_preparation_enabled' => true,
            'outreach_consents.require_confirmed_whatsapp_commercial' => true,
            // Texto y versión QA: no se atribuye otro alcance al aviso real .2.
            'outreach_consents.legal.commercial' => [
                'version' => 'c9-qa-commercial/2026-12-11.1',
                'text' => 'Autorización sintética QA para comunicaciones comerciales. No representa consentimiento real.',
            ],
            'outreach.own_hours' => '10:00-14:00',
            'meta.whatsapp_business_account_id' => '9000000000001',
        ]);
        $this->whatsappLive([
            'outreach.assisted.enabled' => false,
            'outreach.whatsapp.daily_cap' => 3,
            'outreach.whatsapp.daily_budget_usd' => '0.04',
            'outreach.whatsapp.price_marketing_usd' => '0.0125',
            'outreach.voice.enabled' => false,
        ]);
        $this->metaOn();
        $accounts = $this->threePeople();
        $this->usuariosDesde(880001);
        $template = $this->whatsappTemplate(['metaName' => 'canario_qa_3_v2', 'language' => 'es_CO']);
        $this->metaCheck($template);
        $live = $this->whatsappStrategy($template, [
            'trigger' => ['event' => 'membership.expiring_window', 'params' => ['daysBefore' => 3]],
            'limits' => ['maxTouches' => 1, 'enrollmentDays' => 3, 'newEnrollmentsPerDay' => 3, 'contactsPerDay' => 3, 'cooldownDays' => 30],
        ]);
        // PostgreSQL no revierte secuencias con RefreshDatabase. El perfil
        // canónico de este banco vacío necesita siempre los ids 2/3/4.
        $this->assertSame(0, DB::table('ultron_studio_canary_numbers')->count());
        if (DB::getDriverName() === 'pgsql') {
            DB::selectOne("SELECT setval(pg_get_serial_sequence('ultron_studio_canary_numbers','id'),1,false)");
        }
        // Reserva del id1 de otra modalidad, como en el entorno real; no hay llamadas.
        $this->canary('+573109990001', 'voice');
        $members = [];
        foreach ([913, 5846, 6431] as $i => $id) {
            $phone = '30055501'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);
            $r = $this->expiringMember(now()->toDateTimeImmutable(), 1, [], [
                'id' => $id, 'phone' => $phone, 'full_name' => 'Canario QA '.$id,
            ]);
            $lead = $this->lead(['member_id' => $id, 'phone' => $phone, 'meta_user_id' => '57'.$phone, 'consent_status' => 'unknown']);
            $ref = PhoneRef::fromRaw($phone);
            $grant = $this->resolveConsent($this->requestConsent([
                'subject_key' => 'm:'.$id, 'member_id' => $id, 'phone_ref' => $ref,
                'legal_version' => 'c9-qa-commercial/2026-12-11.1', 'created_at' => now(),
                'legal_hash' => hash('sha256', config('outreach_consents.legal.commercial.text')),
            ]), 'granted', ['created_at' => now()]);
            $request = Request::create('/ops/qa/verified-destination', 'POST');
            $request->attributes->set('auth_admin', $accounts['ana']);
            (new OutreachWhatsappDestinationPreparation)->prepare($request, [
                'mode' => 'reuse',
                'memberId' => $id, 'leadId' => $lead, 'phoneRef' => $ref,
                'clientRequestId' => (string) Str::uuid(), 'authorizationReference' => 'QA-SINTETICO-IDENTIDAD-'.$id,
                'evidence' => 'Formulario sintético de QA; no contiene identidad ni consentimiento de una persona real.',
                'identityAttested' => true, 'numberOwnershipAttested' => true,
            ]);
            $this->canary('+57'.$phone, 'whatsapp');
            $members[] = $r + ['key' => 'm:'.$id, 'lead' => $lead, 'phone' => '57'.$phone, 'phone_ref' => $ref, 'grant' => $grant];
        }
        DB::table('marketing_agent_settings')->where('id', 1)->update([
            'paused' => true, 'scope' => 'general', 'paused_at' => now()->subDay(),
            'general_activated_at' => now()->subDays(2), 'version' => 7, 'changed_at' => now()->subDay(),
        ]);
        $row = DB::table('ultron_studio_message_templates')->where('id', $template)->first();
        $profile = [
            'exercise_key' => 'wa-expiry-v1-qa-synthetic-20261212',
            'version_uuid' => $live['versionUuid'], 'content_hash' => $live['contentHash'],
            'template_uuid' => $row->uuid, 'template_hash' => $row->content_hash,
            'member_ids' => [913, 5846, 6431], 'canary_ids' => [2, 3, 4],
            'waba_id' => '9000000000001', 'phone_number_id' => '1098765',
            'legal_version' => config('outreach_consents.legal.commercial.version'),
            'legal_hash' => hash('sha256', config('outreach_consents.legal.commercial.text')),
        ];
        $scope = new FixedCanaryScope($profile);
        $authority = new CanaryAuthorization($scope, $openTestGate ? static fn (): bool => true : null);
        $this->app->instance(CanaryAuthorization::class, $authority);

        return compact('accounts', 'template', 'live', 'members', 'profile', 'scope', 'authority');
    }

    protected function protectedCanaryState(): array
    {
        $out = [];
        foreach (['marketing_agent_settings', 'ultron_studio_strategy_versions', 'ultron_studio_strategy_publications', 'outreach_consents'] as $t) {
            $out[$t] = DB::table($t)->orderBy('id')->get()->toJson();
        }

        return $out;
    }

    protected function forgetCanaryFacts(): void
    {
        OutreachConsentFacts::forgetLedger();
    }

    protected function canaryApprovalEvidence(array $override = []): array
    {
        return array_replace([
            'approval_reference' => 'QA-SYNTHETIC-OWNER-APPROVAL',
            'independent_review_reference' => 'QA-SYNTHETIC-INDEPENDENT-REVIEW',
            'shadow_acceptance_reference' => 'QA-SYNTHETIC-SHADOW-ACCEPTANCE',
            'meta_checked_reference' => 'QA-SYNTHETIC-META-GET',
            'funding_reference' => 'QA-SYNTHETIC-FUNDING',
            'restrictions_reference' => 'QA-SYNTHETIC-RESTRICTIONS',
            'protocol_acceptance_reference' => 'QA-SYNTHETIC-PROTOCOL',
            'prerequisites_confirmed' => true,
            'shadow_completed_at_utc' => '2026-12-12T18:00:15Z',
            'approved_at_utc' => now()->toIso8601String(),
        ], $override);
    }

    protected function prepareCanary(array $world, ?string $requestUuid = null, ?\DateTimeImmutable $expiry = null): array
    {
        return $world['authority']->prepare($world['accounts']['ana'], $expiry ?? self::utcAt('2026-12-12 18:50:00'),
            ['reference' => 'QA-SYNTHETIC-PREPARE-EXERCISE'], $requestUuid ?? (string) Str::uuid());
    }

    protected function approveCanary(array $world): array
    {
        $prepared = $this->prepareCanary($world);
        $approved = $world['authority']->approve($prepared['uuid'], $world['accounts']['beto'], $this->canaryApprovalEvidence());

        return $world + ['permit' => $approved, 'prepared' => $prepared];
    }
}
