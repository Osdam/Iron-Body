<?php

namespace App\Services\Outreach\Run;

use App\Services\Outreach\Core\CanonicalJson;
use App\Services\Outreach\Core\OutreachCatalog;
use App\Services\Outreach\Core\RelativeTime;
use App\Services\Outreach\Facts\BatchSnapshotBuilder;
use App\Services\Outreach\Facts\Candidate;
use App\Services\Outreach\Facts\FactSelection;
use App\Services\Outreach\Facts\HistoricalPaidPlanAudience;
use App\Services\Outreach\Facts\SubjectFacts;
use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use Throwable;

/** Fuente real y fechada. No crea pagos/eventos, consentimientos, jobs ni autorizaciones. */
final class DatedCampaignSource
{
    public const KEY = OutreachCatalog::DATED_CAMPAIGN_KEY;

    public const SEND_DATE = '2026-12-14';

    public const PLAN_IDS = [15, 22];

    public function __construct(private readonly HistoricalPaidPlanAudience $history = new HistoricalPaidPlanAudience) {}

    public static function enabled(): bool
    {
        return config('outreach.dated_campaigns.enabled', false) === true;
    }

    /** El servidor calcula la cohorte antes de aprobar; nunca confía en una lista suministrada. */
    public function prepareDefinition(array $campaign, DateTimeImmutable $now): array
    {
        $base = $this->definition($campaign, $now);
        $members = $this->currentMembers($base, $now);
        $base['cohort_member_ids'] = $members;
        $base['cohort_hash'] = $this->cohortHash($base, $members);

        return $base;
    }

    /** Sólo fuente aprobada y vigente; OFF no consulta ni siquiera la tabla nueva. */
    public function approved(int $offerId): ?array
    {
        if (! self::enabled() || $offerId < 1) {
            return null;
        }
        try {
            $offer = app(ApprovedOfferAuthorization::class)->readOffer($offerId, true);
            if (! is_array($offer) || ! is_array($offer['terms']['campaign'] ?? null)) {
                return null;
            }
            $raw = $offer['terms']['campaign'];
            $base = $this->definition($raw, RelativeTime::utc(now()));
            $ids = $raw['cohort_member_ids'] ?? null;
            if (! is_array($ids) || ! array_is_list($ids) || $ids === [] || count($ids) > 10000
                || count(array_filter($ids, static fn ($id): bool => is_int($id) && $id > 0)) !== count($ids)) {
                return null;
            }
            $sorted = array_values(array_unique($ids));
            sort($sorted, SORT_NUMERIC);
            if ($sorted !== $ids || ! is_string($raw['cohort_hash'] ?? null) || ! hash_equals($this->cohortHash($base, $ids), $raw['cohort_hash'])) {
                return null;
            }

            return $offer + ['campaign_definition' => $base + ['cohort_member_ids' => $ids, 'cohort_hash' => $raw['cohort_hash']]];
        } catch (Throwable) {
            return null;
        }
    }

    /** El ciclo de campaña es estable aunque se promueva, cambie de día o se reemita la fuente. */
    public function page(int $offerId, DateTimeInterface $now, int $limit = 500, int $after = 0, ?LiveStrategy $live = null): array
    {
        $empty = ['candidates' => [], 'next' => null];
        $offer = $this->approved($offerId);
        if ($offer === null || ($live !== null && $this->reasonForLive($live, null, RelativeTime::utc($now), OutreachConfig::mode()) !== null)) {
            return $empty;
        }
        // Sin contexto vivo sólo se permite la muestra de simulación: no habilita un envío.
        if ($live === null && OutreachConfig::mode() !== 'shadow') {
            return $empty;
        }
        $definition = $offer['campaign_definition'];
        $current = $this->currentMembers($definition, RelativeTime::utc($now));
        $ids = array_values(array_intersect($definition['cohort_member_ids'], $current));
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > $after));
        $limit = max(1, min(500, $limit));
        $more = count($ids) > $limit;
        $ids = array_slice($ids, 0, $limit);

        return [
            'candidates' => array_map(static fn (int $id): Candidate => new Candidate('m:'.$id, OutreachCatalog::DATED_CAMPAIGN_EVENT, ['campaign_key' => self::KEY], $id), $ids),
            'next' => $more && $ids !== [] ? $ids[array_key_last($ids)] : null,
        ];
    }

    /** La publicación/planificación y el último control de envío deben consultar esta misma fuente. */
    public function reasonForLive(LiveStrategy $live, ?SubjectFacts $subject, DateTimeImmutable $now, string $mode): ?string
    {
        if ($live->triggerEvent() !== OutreachCatalog::DATED_CAMPAIGN_EVENT) {
            return null;
        }
        $id = $live->trigger()['params']['offer_id'] ?? null;
        $offer = is_int($id) ? $this->approved($id) : null;
        if ($offer === null) {
            return 'campaign_source_unavailable';
        }
        if (! $this->bound($offer, $live)) {
            return 'campaign_source_binding_changed';
        }
        $d = $offer['campaign_definition'];
        if ($mode !== 'shadow') {
            if ($mode !== 'live') {
                return 'campaign_mode_invalid';
            }
            if (! in_array($live->part, ['canary', 'rest'], true)) {
                return 'campaign_part_invalid';
            }
            if ($live->part === 'rest' && RelativeTime::bogotaDate($now) !== $d['scheduled_bogota_date']) {
                return 'outside_campaign_send_date';
            }
            if ($live->part === 'canary') {
                $canary = $d['canary_not_before_utc'];
                if ($canary === null || $now < RelativeTime::parseInstant($canary) || RelativeTime::bogotaDate($now) > $d['scheduled_bogota_date']) {
                    return 'outside_campaign_canary_window';
                }
            }
        }
        if ($subject !== null) {
            $id = is_string($subject->canonicalKey) && preg_match('/^m:([1-9][0-9]*)$/D', $subject->canonicalKey, $m) === 1 ? (int) $m[1] : null;
            if (! $subject->resolved() || ! is_int($id) || $subject->canonicalKey !== 'm:'.$id
                || ! in_array($id, $d['cohort_member_ids'], true) || ! in_array($id, $this->currentMembers($d, $now), true)) {
                return 'outside_approved_historical_cohort';
            }
            if ($subject->fact('subject.is_minor') !== false) {
                return 'campaign_adult_identity_unverified';
            }
        }

        return null;
    }

    private function bound(array $offer, LiveStrategy $live): bool
    {
        $bindings = $offer['bindings'] ?? $offer;

        return ($bindings['strategyUuid'] ?? null) === $live->strategyUuid
            && ($bindings['versionUuid'] ?? null) === $live->versionUuid
            && ($bindings['contentHash'] ?? null) === $live->contentHash;
    }

    private function definition(array $raw, DateTimeImmutable $now): array
    {
        $plans = $raw['historical_plan_ids'] ?? null;
        $choice = $raw['audience_membership_status'] ?? null;
        $asOf = $this->instant($raw['snapshot_as_of_utc'] ?? null);
        if (($raw['scheduled_bogota_date'] ?? null) !== self::SEND_DATE || $plans !== self::PLAN_IDS
            || ! in_array($choice, ['all', 'active', 'inactive'], true) || $asOf === null || $asOf > $now) {
            throw new InvalidArgumentException('campaign_definition_pending_or_invalid');
        }
        $canary = $raw['canary_not_before_utc'] ?? null;
        $canaryAt = $canary === null ? null : $this->instant($canary);
        if ($canary !== null && ($canaryAt === null || $canaryAt < $asOf || RelativeTime::bogotaDate($canaryAt) > self::SEND_DATE)) {
            throw new InvalidArgumentException('campaign_canary_window_invalid');
        }

        return [
            'campaign_key' => self::KEY, 'scheduled_bogota_date' => self::SEND_DATE,
            'historical_plan_ids' => self::PLAN_IDS, 'audience_membership_status' => $choice,
            'snapshot_as_of_utc' => RelativeTime::format($asOf),
            'canary_not_before_utc' => $canaryAt === null ? null : RelativeTime::format($canaryAt),
        ];
    }

    private function currentMembers(array $d, DateTimeImmutable $now): array
    {
        $history = $this->history->read($d['historical_plan_ids'], RelativeTime::parseInstant($d['snapshot_as_of_utc']));
        $ids = array_column($history['subjects'], 'canonical_member_id');
        if ($d['audience_membership_status'] === 'all' || $ids === []) {
            return $ids;
        }
        $members = [];
        foreach (array_chunk($ids, 100) as $chunk) {
            $keys = array_map(static fn (int $id): string => 'm:'.$id, $chunk);
            $snapshot = (new BatchSnapshotBuilder)->build($keys, $now, new FactSelection(['membership.active'], policy: false));
            foreach ($chunk as $id) {
                $active = $snapshot->subject('m:'.$id)?->fact('membership.active');
                if (is_bool($active) && $active === ($d['audience_membership_status'] === 'active')) {
                    $members[] = $id;
                }
            }
        }

        return $members;
    }

    private function cohortHash(array $definition, array $ids): string
    {
        return CanonicalJson::hash($definition + ['cohort_member_ids' => $ids]);
    }

    private function instant(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|\+00:00)$/D', $value) !== 1) {
            return null;
        }
        try {
            $at = RelativeTime::parseInstant($value);

            return $at->format('Y-m-d\TH:i:s') === substr($value, 0, 19) ? $at : null;
        } catch (Throwable) {
            return null;
        }
    }
}
