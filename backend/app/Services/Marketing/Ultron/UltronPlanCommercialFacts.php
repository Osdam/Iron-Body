<?php

namespace App\Services\Marketing\Ultron;

use App\Services\Membership\PlanAccessRules;
use InvalidArgumentException;

/**
 * Pure interpretation of ONE already authorised catalogue row.
 *
 * The caller owns eligibility and capture/version checks. Original rows stay
 * unchanged for price rendering and audit. Only benefits_communicable is a
 * model projection: raw/quarantined text is server-side evidence, never an
 * alternative source of model instructions or an automatic text repair.
 */
final class UltronPlanCommercialFacts
{
    public const CONTRACT = 'ultron-plan-commercial-facts/1';

    /**
     * @param  array<string,mixed>  $plan  Native UltronCommercialCatalog plan row.
     * @return array<string,mixed>
     */
    public static function fromPlan(array $plan): array
    {
        $id = $plan['id'] ?? null;
        if (! is_int($id) || $id <= 0) {
            throw new InvalidArgumentException('Canonical commercial facts require a real plan id.');
        }

        $refs = [
            'duration_days' => "plan:{$id}:duration_days",
            'mode' => "plan:{$id}:access:mode",
            'entries' => "plan:{$id}:access:entries",
            'days' => "plan:{$id}:access:days",
            'windows' => "plan:{$id}:access:windows",
        ];
        $duration = is_int($plan['duration_days'] ?? null) && $plan['duration_days'] > 0 ? $plan['duration_days'] : null;
        $access = self::access($plan['access'] ?? null);
        $unresolved = self::sourceAccessProblems($plan['access_source'] ?? null, $id);
        $validity = ['mode' => $access !== null, 'entries' => $access !== null, 'days' => $access !== null,
            'windows' => $access !== null, 'duration_days' => $duration !== null];
        foreach ($unresolved as $problem) {
            $reason = $problem['reason'];
            if ($reason === 'access_source_provenance_missing') {
                foreach (['mode', 'entries', 'days', 'windows'] as $dimension) {
                    $validity[$dimension] = false;
                }
            } elseif ($reason === 'access_source_mode_invalid' || $reason === 'access_source_entries_invalid') {
                $validity['mode'] = $validity['entries'] = false;
            } elseif (str_starts_with($reason, 'access_days')) {
                $validity['days'] = false;
            } elseif (str_starts_with($reason, 'access_windows')) {
                $validity['windows'] = false;
            }
        }
        if ($access === null) {
            $unresolved[] = ['reason' => 'authoritative_access_missing_or_invalid', 'plan_id' => $id];
        }
        if ($duration === null) {
            $unresolved[] = ['reason' => 'authoritative_duration_missing_or_invalid', 'plan_id' => $id];
        }

        $raw = [];
        $communicable = [];
        $quarantined = [];
        $conflicts = [];
        $benefitsAvailable = ($plan['benefits_available'] ?? false) === true;
        $benefits = $plan['benefits'] ?? [];
        if (! is_array($benefits) || ! array_is_list($benefits)) {
            $benefits = [];
            $benefitsAvailable = false;
            $unresolved[] = ['reason' => 'source_benefits_not_canonical', 'plan_id' => $id];
        }
        foreach ($benefits as $text) {
            if (! is_string($text) || ! mb_check_encoding($text, 'UTF-8') || trim($text) === '') {
                throw new InvalidArgumentException('Canonical commercial benefits require nonempty UTF-8 text.');
            }
            // Same immutable text reference as the existing commercial facts.
            $fact = ['ref' => "plan:{$id}:benefit:".hash('sha256', $text), 'text' => $text];
            $raw[] = $fact;
            $checked = UltronCommercialLimitClaims::inspect($text, array_replace($plan, [
                'access' => $access,
                'duration_days' => $duration,
            ]), ['source_refs' => $refs, 'source_fact_ref' => $fact['ref'], 'scope' => 'catalogue_benefit', 'source_validity' => $validity]);
            $defects = $checked['defects'];
            $unknown = $checked['unresolved'];
            if (! $benefitsAvailable) {
                $unknown[] = ['reason' => 'source_benefits_not_available', 'plan_id' => $id];
            }
            foreach ($defects as $defect) {
                $conflicts[] = $defect + ['source_benefit_ref' => $fact['ref']];
            }
            foreach ($unknown as $item) {
                $unresolved[] = $item + ['source_benefit_ref' => $fact['ref']];
            }
            if ($defects !== [] || $unknown !== []) {
                $quarantined[] = $fact + [
                    'status' => $defects !== [] ? 'conflict' : 'unresolved',
                    'reason_codes' => array_values(array_unique(array_map(
                        static fn (array $item): string => (string) ($item['reason'] ?? $item['code'] ?? 'commercial_fact_unresolved'),
                        [...$defects, ...$unknown],
                    ))),
                ];
            } else {
                $communicable[] = $fact;
            }
        }

        $conditions = [];
        $conditionsRaw = [];
        $quarantinedConditions = [];
        $sourceConditions = $plan['conditions'] ?? [];
        if (! is_array($sourceConditions) || ! array_is_list($sourceConditions)) {
            $sourceConditions = [];
            $unresolved[] = ['reason' => 'source_conditions_not_canonical', 'plan_id' => $id];
        }
        foreach ($sourceConditions as $text) {
            if (! is_string($text) || ! mb_check_encoding($text, 'UTF-8') || trim($text) === '') {
                throw new InvalidArgumentException('Canonical commercial conditions require nonempty UTF-8 text.');
            }
            $fact = ['ref' => "plan:{$id}:condition:".hash('sha256', $text), 'text' => $text];
            $conditionsRaw[] = $fact;
            $checked = UltronCommercialLimitClaims::inspect($text, array_replace($plan, [
                'access' => $access, 'duration_days' => $duration,
            ]), ['source_refs' => $refs, 'source_fact_ref' => $fact['ref'], 'scope' => 'catalogue_condition', 'source_validity' => $validity]);
            foreach ($checked['defects'] as $defect) {
                $conflicts[] = $defect + ['source_condition_ref' => $fact['ref']];
            }
            foreach ($checked['unresolved'] as $item) {
                $unresolved[] = $item + ['source_condition_ref' => $fact['ref']];
            }
            if ($checked['defects'] !== [] || $checked['unresolved'] !== []) {
                $quarantinedConditions[] = $fact + [
                    'status' => $checked['defects'] !== [] ? 'conflict' : 'unresolved',
                    'reason_codes' => array_values(array_unique(array_map(
                        static fn (array $item): string => (string) ($item['reason'] ?? $item['code'] ?? 'commercial_fact_unresolved'),
                        [...$checked['defects'], ...$checked['unresolved']],
                    ))),
                ];
            } else {
                $conditions[] = $fact;
            }
        }

        return [
            'contract' => self::CONTRACT,
            'plan_id' => $id,
            'source_hash' => hash('sha256', json_encode(self::canonical($plan), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'limits' => ['available' => ! in_array(false, $validity, true), 'duration_days' => $duration, 'access' => $access, 'source_validity' => $validity],
            'source_refs' => $refs,
            'benefits_available' => $benefitsAvailable,
            'benefits_raw' => $raw,
            'benefits_communicable' => $communicable,
            'quarantined_benefits' => $quarantined,
            'conditions' => $conditions,
            'conditions_raw' => $conditionsRaw,
            'quarantined_conditions' => $quarantinedConditions,
            'conflicts' => $conflicts,
            'unresolved' => $unresolved,
        ];
    }

    /** A convenience projection; excludes raw/conflicting evidence and prices. */
    public static function communicableBenefits(array $plan): array
    {
        return array_column(self::fromPlan($plan)['benefits_communicable'], 'text');
    }

    /** Translate the native snapshot shape through the EXISTING access policy. */
    private static function access(mixed $access): ?array
    {
        if (! is_array($access) || ! in_array($access['mode'] ?? null, PlanAccessRules::MODES, true)
            || ! array_key_exists('entries', $access) || ! is_array($access['days'] ?? null) || ! is_array($access['windows'] ?? null)) {
            return null;
        }

        return PlanAccessRules::fromArray([
            'access_mode' => $access['mode'],
            'entry_credits' => $access['entries'],
            'access_days' => $access['days'],
            'access_windows' => $access['windows'],
        ])->toArray();
    }

    /** Operative fallback to unrestricted access is not marketing permission. */
    private static function sourceAccessProblems(mixed $raw, int $id): array
    {
        if (! is_array($raw)) {
            return [['reason' => 'access_source_provenance_missing', 'plan_id' => $id]];
        }
        $problems = [];
        $mode = $raw['access_mode'] ?? null;
        if ($mode !== null && $mode !== '' && (! is_string($mode) || ! in_array(strtolower(trim($mode)), PlanAccessRules::MODES, true))) {
            $problems[] = ['reason' => 'access_source_mode_invalid', 'plan_id' => $id];
        }
        if (is_string($mode) && strtolower(trim($mode)) === PlanAccessRules::MODE_ENTRIES) {
            $entries = $raw['entry_credits'] ?? null;
            if (! (is_int($entries) || (is_string($entries) && ctype_digit($entries))) || (int) $entries <= 0) {
                $problems[] = ['reason' => 'access_source_entries_invalid', 'plan_id' => $id];
            }
        }
        foreach (['access_days' => 'normalizeDays', 'access_windows' => 'normalizeWindows'] as $key => $normalizer) {
            $value = $raw[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (is_string($value)) {
                $value = json_decode($value, true);
            }
            if (! is_array($value) || ! array_is_list($value)) {
                $problems[] = ['reason' => $key.'_source_invalid', 'plan_id' => $id];

                continue;
            }
            foreach ($value as $entry) {
                if (PlanAccessRules::$normalizer([$entry]) === []) {
                    $problems[] = ['reason' => $key.'_source_contains_discarded_value', 'plan_id' => $id];
                    break;
                }
            }
        }

        return $problems;
    }

    /** Stable across associative-key ordering; lists retain commercial order. */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}
