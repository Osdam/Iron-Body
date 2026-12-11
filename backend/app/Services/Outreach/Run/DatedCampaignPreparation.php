<?php

namespace App\Services\Outreach\Run;

use App\Services\Outreach\Core\RelativeTime;
use App\Services\Outreach\Facts\BatchSnapshotBuilder;
use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Facts\FactSelection;
use App\Services\Outreach\Facts\HistoricalPaidPlanAudience;
use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Facts\SubjectResolver;
use DateTimeImmutable;
use InvalidArgumentException;

/** Preparación RO; su clave NO es un claim de envío ni un nuevo evento del catálogo. */
final class DatedCampaignPreparation
{
    public const CANARIES = [913, 5846, 6431];

    public function __construct(private readonly HistoricalPaidPlanAudience $history = new HistoricalPaidPlanAudience) {}

    public static function enabled(): bool
    {
        return config('outreach.campaign_preparation.enabled', false) === true;
    }

    public function preview(string $campaignKey, string $date, array $plans, DateTimeImmutable $asOf): array
    {
        if (! self::enabled()) {
            return ['enabled' => false, 'read_only' => true, 'operational_strategy' => false, 'reason' => 'campaign_preparation_disabled'];
        }
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('America/Bogota'));
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{2,47}$/D', $campaignKey) || ! $day || $day->format('Y-m-d') !== $date
            || $date < RelativeTime::bogotaDate($asOf) || $date > RelativeTime::local($asOf)->modify('+60 days')->format('Y-m-d')) {
            throw new InvalidArgumentException('campaign_preparation_date_or_key_invalid');
        }
        $history = $this->history->read($plans, $asOf);
        $ids = array_column($history['subjects'], 'canonical_member_id');
        $keys = array_map(static fn (int $id): string => 'm:'.$id, array_values(array_unique([...$ids, ...self::CANARIES])));
        $facts = [];
        $persons = (new SubjectResolver)->forKeys($keys);
        $offerLegal = OutreachConsentConfig::legalText('commercial', OutreachConsentConfig::TOTAL_ACCESS_PROFILE);
        foreach (array_chunk($keys, 100) as $chunk) {
            $snapshot = (new BatchSnapshotBuilder)->build($chunk, $asOf, new FactSelection(
                ['subject.is_minor', 'membership.active', 'membership.frozen', 'subject.has_whatsapp_identity', 'conversation.human_in_control'],
                events: ['human_requested', 'complaint_created', 'complaint_dismissed'], policy: true,
            ));
            foreach ($chunk as $key) {
                $s = $snapshot->subject($key);
                $minor = $s?->fact('subject.is_minor');
                $offerConfirmed = false;
                $person = $persons[$key] ?? null;
                if ($offerLegal !== null && $person?->resolved() && $s?->resolved() && $s->phoneRef !== null && $s->phoneRefs !== null) {
                    $scope = OutreachConsentFacts::read([$key => OutreachConsentFacts::keysOf($person)], [$key => $s->phoneRefs], $offerLegal);
                    $grant = $scope['own'][$key]['commercial'] ?? null;
                    $offerConfirmed = ($grant['kind'] ?? null) === 'granted' && ($grant['phone_ref'] ?? null) === $s->phoneRef
                        && ! isset($scope['byNumber'][$key]['commercial']);
                }
                $exclusions = [];
                foreach (['lead.consent_denied', 'lead.commercial_opt_out', 'lead.do_not_contact', 'lead.do_not_contact_sibling'] as $negative) {
                    if ($s?->policy($negative) === true) {
                        $exclusions[] = $negative;
                        $offerConfirmed = false;
                    }
                }
                if ($minor !== false) {
                    $exclusions[] = $minor === true ? 'minor' : 'age_unknown';
                }
                if ($s?->fact('subject.has_whatsapp_identity') !== true) {
                    $exclusions[] = 'whatsapp_identity_unverified';
                }
                if (! $offerConfirmed) {
                    $exclusions[] = 'offer_consent_missing';
                }
                if ($s?->fact('conversation.human_in_control') === true) {
                    $exclusions[] = 'human_in_control';
                }
                if (LadderInputBuilder::humanRequestedRecently($s?->events, $asOf) === true) {
                    $exclusions[] = 'human_requested_recently';
                }
                if (LadderInputBuilder::complaintRecently($s?->events, $asOf, 'commercial') === true) {
                    $exclusions[] = 'complaint_recently';
                }
                $facts[$key] = [
                    'adult' => is_bool($minor) ? ! $minor : null,
                    'membership_active' => $s?->fact('membership.active'),
                    'whatsapp_identity_prepared' => $s?->fact('subject.has_whatsapp_identity'),
                    'current_c9_policy_granted' => $s?->policy('c9.whatsapp.commercial.granted') === true
                        && $s?->policy('c9.whatsapp.commercial.revoked') === false
                        && CoreProjection::consentFor($s->policy, 'whatsapp', 'commercial') === 'granted',
                    'offer_consent_verified' => $offerConfirmed,
                    'exclusions' => $exclusions,
                    'contact_preparation_complete' => $exclusions === [],
                    'send_authorized' => false,
                ];
            }
        }
        $counts = ['people' => count($ids), 'adults' => 0, 'minors' => 0, 'age_unknown' => 0, 'whatsapp_identity_prepared' => 0, 'current_c9_policy_granted' => 0, 'offer_consent_verified' => 0];
        foreach ($history['subjects'] as &$subject) {
            $subject += $facts[$subject['subject_key']];
            $counts[match ($subject['adult']) {
                true => 'adults', false => 'minors', default => 'age_unknown'
            }]++;
            $counts['whatsapp_identity_prepared'] += (int) ($subject['whatsapp_identity_prepared'] === true);
            $counts['current_c9_policy_granted'] += (int) $subject['current_c9_policy_granted'];
            $counts['offer_consent_verified'] += (int) $subject['offer_consent_verified'];
        }
        unset($subject);
        $audienceHash = hash('sha256', json_encode(['plans' => $history['plan_ids'], 'members' => $ids], JSON_THROW_ON_ERROR));
        $cycle = 'prep:'.hash('sha256', json_encode([$campaignKey, $date, $audienceHash], JSON_THROW_ON_ERROR));
        $canaries = [];
        foreach (self::CANARIES as $id) {
            $canaries[] = ['canonical_member_id' => $id, 'in_historical_cohort' => in_array($id, $ids, true)] + $facts['m:'.$id];
        }

        return [
            'format' => 'dated-campaign-preparation/1', 'enabled' => true, 'read_only' => true, 'operational_strategy' => false,
            'campaign_key' => $campaignKey, 'scheduled_bogota_date' => $date, 'as_of_utc' => RelativeTime::format($asOf),
            'preparation_cycle_key' => $cycle, 'audience_hash' => $audienceHash, 'counts' => $counts,
            'history' => $history, 'canary_intersection' => $canaries,
            'pending' => ['offer_terms', 'offer_legal_text_and_individual_consents', 'strategy_trigger_and_success', 'template_and_meta_approval', 'independent_approval', 'budget_and_live_authorization'],
            'warning' => 'RO preparation only. Current C9 policy is not proof that its legal scope covers this offer. The preparation cycle is not a persistent send claim or runtime idempotency guarantee.',
        ];
    }
}
