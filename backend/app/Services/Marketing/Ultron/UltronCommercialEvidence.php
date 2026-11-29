<?php

namespace App\Services\Marketing\Ultron;

use App\Services\Marketing\SalesAgentDecisionSchema;

/**
 * Conservative evidence on the ORIGINAL model prose. This is not a general
 * Spanish semantic judge and never returns repaired/replacement prose.
 *
 * A: the complete CRM catalogue is outside this class. B: $catalog is the
 * caller's authorised, channel-eligible projection, keyed by real plan id.
 * C: `developed` contains only literal authorised facts actually asserted in
 * the original. Attributed quotes, questions and URLs are not assertions;
 * quoted complements of the agent's own commercial predicate still are.
 *
 * A heading is NOT prohibited by a word blacklist. A confirmed empty benefit
 * announcement requires a presentation/heading construction and no developed
 * benefit or substantive body after it (slots and questions do not explain
 * benefits). A plausible unrecognised paraphrase is `unresolved`, not a fake
 * commercial failure. Specific misattribution requires literal catalogue
 * evidence and an unambiguous plan, coordinated explicit subjects, or a
 * universal assertion.
 */
final class UltronCommercialEvidence
{
    public const VERSION = 'ultron-commercial-evidence/2';

    public const ANNOUNCED_CONTENT_ABSENT = 'announced_content_absent';

    public const BENEFIT_MISATTRIBUTED = 'benefit_misattributed';

    public const UNSUPPORTED_COMMERCIAL_CLAIM = 'unsupported_commercial_claim';

    public const COMMERCIAL_LIMIT_CONFLICT = UltronCommercialLimitClaims::CONFLICT;

    private const LIST_SLOT = '{{LISTA_DE_PLANES}}';

    private const APP_SLOT = '{{APP_LINKS}}';

    /** Semantic categories, not forbidden words. Features may be prices/duration. */
    private const BENEFIT_NOUNS = ['beneficio', 'beneficios', 'ventaja', 'ventajas'];

    private const NEGATIONS = ['no', 'sin', 'ni', 'excepto', 'salvo', 'ninguno', 'ninguna'];

    /**
     * `evidence` is an excerpt of original model prose for an authorised audit,
     * not a safe-to-log string. Callers should log codes/ids, never raw prose.
     *
     * @param  array<int,array<string,mixed>>  $catalog  Authorised rows only; id/name/benefits.
     * @param  list<int>  $po  Official list order for ordinal/universal references.
     * @return array{version:string,defects:list<array<string,mixed>>,developed:list<array<string,mixed>>,unresolved:list<array<string,mixed>>}
     */
    public static function inspect(string $raw, array $catalog, array $po = [], array $context = []): array
    {
        $result = ['version' => self::VERSION, 'defects' => [], 'developed' => [], 'unresolved' => []];
        if (! mb_check_encoding($raw, 'UTF-8')) {
            $result['unresolved'][] = ['reason' => 'invalid_utf8_owned_by_existing_decoder'];

            return $result;
        }
        [$plans, $facts, $catalogIssues, $withheld, $canonical] = self::catalogue($catalog);
        $operativeSupport = [];
        $result['unresolved'] = $catalogIssues;
        $unknownSupport = array_column($catalogIssues, 'plan_id');
        // A missing eligible row must not change the meaning of "second" in
        // the signed order. The caller owns rejecting a stale/invalid stamp.
        $po = array_values(array_unique(array_filter($po, static fn ($id): bool => is_int($id) && $id > 0)));
        $scope = $po !== [] ? $po : array_keys($plans);
        $limits = self::limitEvidence($raw, $plans, $po, $context, $withheld, $canonical);
        $result['defects'] = $limits['defects'];
        $result['unresolved'] = [...$result['unresolved'], ...$limits['unresolved']];
        [$visible, $opaque] = self::visibleProse($raw);
        $clauses = self::clauses($visible);
        foreach ($clauses as $clause) {
            $factText = $clause['text'];
            $normal = self::words($factText);
            if ($normal === '' || self::negative($normal)) {
                continue;
            }
            // An "if" antecedent is not a fact asserted now. An independent
            // present statement after its comma can still develop a benefit.
            $conditional = str_starts_with($normal, 'si ');
            if ($conditional) {
                $comma = strpos($factText, ',');
                if ($comma === false) {
                    $result['unresolved'][] = ['reason' => 'conditional_reference_not_current_fact'];

                    continue;
                }
                $factText = substr($factText, $comma + 1);
                $normal = self::words($factText);
            }
            $targets = self::targets($factText, $normal, $plans, $po);
            $universal = preg_match('/\b(?:todos(?: los planes)?|todas las opciones|cada plan) (?:incluyen?|ofrecen?|tienen?|traen?|cuentan? con)\b/', $normal) === 1;
            $ambiguousScope = false;
            $both = preg_match('/\bambos(?: planes)? (?:incluyen?|ofrecen?|tienen?|traen?|cuentan? con)\b/', $normal) === 1;
            $excluded = self::excludedUniversal($factText, $normal, $plans, $po, $scope);
            if ($excluded !== null) {
                $targets = $excluded['ids'];
                $universal = ! $excluded['ambiguous'];
                $ambiguousScope = $excluded['ambiguous'];
                if ($ambiguousScope) {
                    $result['unresolved'][] = ['reason' => 'ambiguous_universal_exclusion_scope'];
                }
            } elseif ($both) {
                $resolved = self::bothScope($targets, $scope);
                if ($resolved === null) {
                    $ambiguousScope = true;
                    $result['unresolved'][] = ['reason' => 'ambiguous_universal_scope'];
                } else {
                    $targets = $resolved;
                    $universal = true;
                }
            } elseif (self::sharedPredicate($factText, $normal, $plans, $po)) {
                $universal = true; // Only the explicitly coordinated subjects.
            } elseif ($universal) {
                $targets = $scope;
            }
            $asserts = preg_match('/\b(?:incluyen?|ofrecen?|tienen?|traen?|cuentan? con)\b/', $normal) === 1
                || ($targets !== [] && str_contains($factText, ':'));
            $currentHeading = str_contains($factText, ':') && self::announcesBenefits($factText, $normal);
            $current = ! $ambiguousScope && ($asserts || $currentHeading || self::literalEnumeration($normal, $facts));
            if ($asserts && ! $ambiguousScope && ! UltronCommercialLimitClaims::hasLimitClaim($factText)) {
                $bound = $targets;
                if ($bound === [] && is_int($context['resolved_plan_id'] ?? null) && isset($plans[$context['resolved_plan_id']])) {
                    $bound = [$context['resolved_plan_id']];
                }
                if ($universal || count($bound) === 1) {
                    foreach (self::withheldDefects($normal, $bound, $withheld, trim(substr($raw, $clause['offset'], $clause['length']))) as $defect) {
                        self::appendUnique($result['defects'], $defect);
                    }
                }
            }
            $found = [];
            foreach ($facts as $fact) {
                if (! self::contains($normal, $fact['words'])) {
                    continue;
                }
                $found[] = $fact;
                if (! $current) {
                    continue;
                }
                if ($targets === []) {
                    $result['developed'][] = ['plan_id' => $fact['plan_id'], 'benefit_index' => $fact['benefit_index'],
                        'statement_plan_ids' => [], 'binding' => 'catalogue_support_only', 'support' => 'literal_authorised_catalogue_fact'];
                } else {
                    foreach ($targets as $target) {
                        foreach ($facts as $own) {
                            if ($own['plan_id'] === $target && self::contains($own['words'], $fact['words'])) {
                                $result['developed'][] = ['plan_id' => $target, 'benefit_index' => $own['benefit_index'],
                                    'statement_plan_ids' => $targets, 'binding' => 'explicit_plan', 'support' => 'literal_authorised_catalogue_fact'];
                            }
                        }
                    }
                }
            }
            if (! $current && $found !== []) {
                $result['unresolved'][] = ['reason' => 'benefit_mentioned_without_current_assertion', 'plan_ids' => $targets];
            }
            if ($conditional && $found === []) {
                $result['unresolved'][] = ['reason' => 'conditional_reference_not_current_fact'];
            }
            if ($asserts && ! $ambiguousScope && ($universal || count($targets) === 1)) {
                foreach ($targets as $target) {
                    if (! isset($plans[$target]) || in_array($target, $unknownSupport, true)) {
                        $result['unresolved'][] = ['reason' => 'catalogue_support_incomplete', 'plan_ids' => [$target]];

                        continue;
                    }
                    foreach ($found as $fact) {
                        $ownWithheld = array_filter($withheld, static fn (array $own): bool => $own['plan_id'] === $target && self::contains($normal, $own['words']));
                        if (self::supportedBy($target, $fact['words'], $facts) || $ownWithheld !== [] || self::supportedByOperative($target, $fact, $plans, $canonical, $operativeSupport)) {
                            continue;
                        }
                        $code = $universal ? self::UNSUPPORTED_COMMERCIAL_CLAIM : self::BENEFIT_MISATTRIBUTED;
                        self::appendUnique($result['defects'], ['code' => $code, 'kind' => 'unsupported_information',
                            'issue' => 'factuality', 'evidence' => trim(substr($raw, $clause['offset'], $clause['length'])),
                            'plan_id' => $target, 'benefit_plan_id' => $fact['plan_id'], 'benefit_index' => $fact['benefit_index'],
                            'reason' => 'literal_claim_not_authorised_for_named_plan']);
                    }
                }
            } elseif ($asserts && count($targets) > 1) {
                $result['unresolved'][] = ['reason' => 'multiple_plan_bindings_in_one_clause', 'plan_ids' => $targets];
            }
            if ($asserts && $found === []) {
                $result['unresolved'][] = ['reason' => 'claim_without_literal_catalogue_support', 'plan_ids' => $targets];
            }
        }

        foreach ($clauses as $clause) {
            $normal = self::words($clause['text']);
            if (! self::announcesBenefits($clause['text'], $normal)) {
                continue;
            }
            // C must satisfy the announcement's plan scope: a fact developed
            // for the first plan cannot fill an empty third-plan section.
            // An unscoped announcement can refer to any actual development.
            $announcedIds = self::targets($clause['text'], $normal, $plans, $po);
            if (preg_match('/\bambos(?: planes)?\b/', $normal) === 1) {
                $resolved = self::bothScope($announcedIds, $scope);
                if ($resolved === null) {
                    $result['unresolved'][] = ['reason' => 'ambiguous_announcement_scope'];
                    $announcedIds = [];
                } else {
                    $announcedIds = $resolved;
                }
            } elseif (preg_match('/\b(?:cada (?:plan|uno)|todos los planes|los tres)\b/', $normal) === 1) {
                $announcedIds = $scope;
            }
            $missingIds = array_values(array_diff($announcedIds, array_column($result['developed'], 'plan_id')));
            if (($announcedIds === [] && $result['developed'] !== []) || ($announcedIds !== [] && $missingIds === [])) {
                continue;
            }
            $colon = strpos($clause['text'], ':');
            $slot = strpos($clause['text'], self::LIST_SLOT);
            if ($colon !== false) {
                $bodyStart = $clause['offset'] + $colon + 1;
            } elseif ($slot !== false) {
                $bodyStart = $clause['offset'] + $slot;
            } else {
                $result['unresolved'][] = ['reason' => 'announcement_without_explicit_body_boundary'];

                continue;
            }
            $body = substr($visible, $bodyStart);
            $bodyWords = self::words(str_replace([self::LIST_SLOT, self::APP_SLOT], '', $body));
            $opaqueBody = array_filter($opaque, static fn (array $span): bool => $span['start'] >= $bodyStart && $span['kind'] !== 'question');
            if ($bodyWords !== '' || $opaqueBody !== []) {
                $result['unresolved'][] = ['reason' => 'benefit_development_not_resolved_literally', 'category' => 'benefits'];

                continue;
            }
            self::appendUnique($result['defects'], ['code' => self::ANNOUNCED_CONTENT_ABSENT,
                'kind' => 'editorial_incoherence', 'issue' => 'relevance',
                'evidence' => trim(substr($raw, $clause['offset'], ($colon !== false ? $colon + 1 : $slot))),
                'category' => 'benefits', 'reason' => 'presentation_promises_benefits_but_body_has_only_slots_or_questions']
                + ($missingIds !== [] ? ['plan_ids' => $missingIds] : []));
        }

        $result['developed'] = array_values(array_unique($result['developed'], SORT_REGULAR));
        $result['unresolved'] = array_values(array_unique($result['unresolved'], SORT_REGULAR));

        return $result;
    }

    /**
     * Current signed C9 callers may retain the historical detector and remove
     * only a finding disproved by verified atomic operative access facts.
     * Historical callers keep using UltronBenefitAttribution directly.
     *
     * @return list<array{plan_id:int,benefit_plan_id:int,benefit_index:int,benefit:string}>
     */
    public static function misattributedWithOperativeSupport(string $text, array $catalog): array
    {
        $findings = UltronBenefitAttribution::misattributed($text, $catalog);
        if ($findings === []) {
            return [];
        }
        [$plans, , , , $canonical] = self::catalogue($catalog);
        $cache = [];

        return array_values(array_filter($findings, static function (array $finding) use ($plans, $canonical, &$cache): bool {
            $fact = ['plan_id' => $finding['benefit_plan_id'], 'benefit_index' => $finding['benefit_index'], 'text' => $finding['benefit']];

            return ! self::supportedByOperative($finding['plan_id'], $fact, $plans, $canonical, $cache);
        }));
    }

    /** Shared pure analyser, also consumed by canonical catalogue projection. */
    public static function inspectLimits(string $raw, array $plan, array $context = []): array
    {
        return UltronCommercialLimitClaims::inspect($raw, $plan, $context);
    }

    /** Limits remain operative even when contradictory CRM copy is quarantined. */
    private static function limitEvidence(string $raw, array $plans, array $po, array $context, array $withheld, array $canonical): array
    {
        $out = ['defects' => [], 'unresolved' => []];
        [$visible] = UltronCommercialLimitClaims::visibleProse($raw);
        $scope = $po !== [] ? $po : array_keys($plans);
        $verified = is_int($context['resolved_plan_id'] ?? null) ? [$context['resolved_plan_id']]
            : (is_array($context['resolved_plan_ids'] ?? null) ? $context['resolved_plan_ids'] : []);
        $verified = array_values(array_unique(array_filter($verified, static fn ($id): bool => is_int($id) && isset($plans[$id]))));
        $antecedent = [];
        foreach (UltronCommercialLimitClaims::segments($visible, array_column($plans, 'name')) as $segment) {
            $text = $segment['text'];
            $normal = self::words($text);
            $targets = self::targets($text, $normal, $plans, $po);
            if ($targets !== []) {
                $antecedent = count($targets) === 1 ? $targets : [];
            }
            if (! UltronCommercialLimitClaims::hasLimitClaim($text)) {
                continue;
            }
            $universal = preg_match('/\b(?:todos(?: los planes)?|todas las opciones|cada plan) (?:incluyen?|ofrecen?|tienen?|traen?|cuentan? con)\b/', $normal) === 1;
            $both = preg_match('/\bambos(?: planes)? (?:incluyen?|ofrecen?|tienen?|traen?|cuentan? con)\b/', $normal) === 1;
            $sentence = preg_split('/[.;!?¡¿\r\n]/u', substr($visible, $segment['offset']), 2)[0];
            $excluded = self::excludedUniversal($text, $normal, $plans, $po, $scope);
            if ($excluded !== null) {
                $targets = $excluded['ids'];
                $universal = ! $excluded['ambiguous'];
            } elseif ($both) {
                $targets = self::bothScope($targets, $scope) ?? [];
                $universal = $targets !== [];
            } elseif (self::sharedPredicate($text, $normal, $plans, $po, $sentence)) {
                $universal = true;
            } elseif ($universal) {
                $targets = $scope;
            } elseif ($targets === []) {
                if (preg_match('/\b(?:este|ese|dicho|aquel) plan\b/', $normal) === 1 && count($antecedent) === 1) {
                    $targets = $antecedent;
                } elseif ($verified !== []) {
                    $targets = count($verified) === 1 ? $verified : [];
                } elseif (count($scope) === 1) {
                    $targets = $scope;
                }
            }
            if ($targets === [] || (! $universal && count($targets) !== 1)) {
                $out['unresolved'][] = ['reason' => 'commercial_limit_scope_unresolved', 'plan_ids' => $targets];

                continue;
            }
            foreach ($targets as $id) {
                if (! isset($plans[$id])) {
                    $out['unresolved'][] = ['reason' => 'authoritative_limit_plan_missing', 'plan_id' => $id];

                    continue;
                }
                $claimContext = [];
                if (isset($canonical[$id])) {
                    $claimContext = ['source_validity' => $canonical[$id]['limits']['source_validity'], 'source_refs' => $canonical[$id]['source_refs']];
                }
                if (isset($context['source_validity_by_plan'][$id])) {
                    $claimContext['source_validity'] = $context['source_validity_by_plan'][$id];
                }
                $original = substr($raw, $segment['offset'], $segment['length']);
                $checked = self::inspectLimits($original, $plans[$id], $claimContext);
                foreach ($checked['defects'] as $defect) {
                    self::appendUnique($out['defects'], $defect + ['statement_plan_ids' => $targets]);
                }
                $literalWithheld = $checked['claims'] !== [] ? self::withheldDefects($normal, [$id], $withheld, trim($original)) : [];
                foreach ($checked['unresolved'] as $unknown) {
                    self::appendUnique($out['unresolved'], $unknown);
                    $unverified = $unknown['reason'] === 'limit_claim_scope_or_number_unresolved'
                        || $unknown['reason'] === 'finite_quantity_not_a_verified_quota_for_unlimited_plan'
                        || str_starts_with($unknown['reason'], 'authoritative_');
                    if ($checked['claims'] !== [] && $literalWithheld === [] && array_key_exists('access', $plans[$id]) && $unverified) {
                        self::appendUnique($out['defects'], ['code' => self::UNSUPPORTED_COMMERCIAL_CLAIM, 'kind' => 'unsupported_information',
                            'issue' => 'factuality', 'plan_id' => $id, 'dimension' => $unknown['dimension'] ?? null,
                            'evidence' => trim($original), 'reason' => 'positive_limit_claim_not_verified_by_authoritative_scope',
                            'unresolved_reason' => $unknown['reason']]);
                    }
                }
                if ($checked['claims'] !== []) {
                    foreach ($literalWithheld as $defect) {
                        self::appendUnique($out['defects'], $defect);
                    }
                }
            }
        }

        return $out;
    }

    public static function artifactDefinition(): array
    {
        return ['version' => self::VERSION, 'benefitNouns' => self::BENEFIT_NOUNS,
            'negations' => self::NEGATIONS, 'originalOnly' => true, 'repairs' => false,
            'inclusionAnnouncement' => 'what_each_plan_includes_under_presentation_or_heading_grammar',
            'announcementScope' => 'explicit_plan_or_universal_cannot_be_filled_by_another_plan',
            'bothScope' => 'two_explicit_plans_else_only_two_in_official_order_otherwise_unresolved',
            'currentDevelopment' => 'current_assertion_actual_heading_or_literal_list_not_future_topic',
            'unknownParaphrases' => 'unresolved_not_automatic_failure',
            'catalogueAuthority' => 'caller_supplied_channel_authorised_projection',
            'absentAnnouncement' => 'presentation_plus_explicit_boundary_plus_no_substantive_body',
            'quotesUrlsQuestions' => 'attributed_quotes_questions_urls_opaque_own_commercial_complements_asserted',
            'featuresInOfficialList' => ['names', 'prices', 'conditional_duration'],
            'limitClaims' => UltronCommercialLimitClaims::VERSION,
            'limitScope' => 'explicit_plan_ordinal_verified_backend_reference_single_authorised_plan_or_shared_explicit_coordinated_subjects',
            'ambiguousLimitScope' => 'unresolved_not_a_semantic_pass',
            'unlimitedDimension' => 'entry_count_during_validity_not_indefinite_membership_or_24_hour_opening',
            'operativeSupport' => 'verified_atomic_access_assertion_only_never_inferred_benefit_rows_or_compound_claims',
            'historicalAttributionBridge' => 'filter_atomic_verified_operational_findings_only_current_signed_callers_opt_in'];
    }

    /** @return array{array<int,array<string,mixed>>,list<array<string,mixed>>,list<array<string,mixed>>} */
    private static function catalogue(array $catalog): array
    {
        $plans = $facts = $issues = $withheld = $canonical = [];
        foreach ($catalog as $row) {
            if (! is_array($row) || ! is_int($row['id'] ?? null) || $row['id'] < 1
                || ! is_string($row['name'] ?? null) || ! mb_check_encoding($row['name'], 'UTF-8') || isset($plans[$row['id']])) {
                $issues[] = ['reason' => 'catalogue_shape_or_duplicate_id']
                    + (is_array($row) && is_int($row['id'] ?? null) ? ['plan_id' => $row['id']] : []);

                continue;
            }
            $plans[$row['id']] = $row;
            if (array_key_exists('access', $row)) {
                try {
                    $canonical[$row['id']] = UltronPlanCommercialFacts::fromPlan($row);
                } catch (\InvalidArgumentException) {
                    $issues[] = ['reason' => 'catalogue_canonical_projection_invalid', 'plan_id' => $row['id']];
                    // A failed projection cannot fall back to authorising raw
                    // strings. Preserve them only as withheld source evidence.
                    $canonical[$row['id']] = ['benefits_communicable' => [], 'source_refs' => [],
                        'limits' => ['source_validity' => array_fill_keys(['mode', 'entries', 'days', 'windows', 'duration_days'], false)]];
                }
            }
            if (array_key_exists('benefits_available', $row) && $row['benefits_available'] !== true) {
                $issues[] = ['reason' => 'catalogue_support_incomplete', 'plan_id' => $row['id']];
                if (! isset($canonical[$row['id']])) {
                    continue;
                }
            }
            if (! is_array($row['benefits'] ?? null) || ! array_is_list($row['benefits'])) {
                $issues[] = ['reason' => 'catalogue_benefits_not_canonical', 'plan_id' => $row['id']];

                continue;
            }
            foreach ($row['benefits'] as $index => $benefit) {
                if (is_string($benefit) && mb_check_encoding($benefit, 'UTF-8') && ($words = self::words($benefit)) !== '') {
                    $fact = ['plan_id' => $row['id'], 'benefit_index' => $index, 'words' => $words, 'text' => $benefit];
                    $ref = 'plan:'.$row['id'].':benefit:'.hash('sha256', $benefit);
                    if (isset($canonical[$row['id']]) && ! in_array($ref, array_column($canonical[$row['id']]['benefits_communicable'], 'ref'), true)) {
                        $withheld[] = $fact + ['source_ref' => $ref];
                    } else {
                        $facts[] = $fact;
                    }
                } elseif (! is_string($benefit) || ! mb_check_encoding($benefit, 'UTF-8')) {
                    $issues[] = ['reason' => 'catalogue_benefit_not_text', 'plan_id' => $row['id']];
                }
            }
        }

        return [$plans, $facts, $issues, $withheld, $canonical];
    }

    /** @return list<int> */
    private static function targets(string $clause, string $normal, array $plans, array $po): array
    {
        $ids = CommercialTurnPolicy::plansNamedIn($clause, array_values($plans));
        foreach ([0 => 'primer(?:o)?', 1 => 'segundo', 2 => 'tercer(?:o)?'] as $position => $ordinal) {
            if (isset($po[$position]) && preg_match('/\b(?:el|del) '.$ordinal.'\b|\b'.$ordinal.' plan\b/', $normal) === 1) {
                $ids[] = $po[$position];
            }
        }

        return array_values(array_unique($ids));
    }

    /** One plural predicate applies to its explicit coordinated subjects. */
    private static function sharedPredicate(string $text, string $normal, array $plans, array $po, ?string $sentence = null): bool
    {
        if (str_contains(self::words($sentence ?? $text), 'respectivamente')
            || preg_match('/\b(?:ofrecen|incluyen|tienen|permiten|traen|cuentan con)\b/', $normal, $predicate, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }
        $subject = substr($normal, 0, $predicate[0][1]);
        $ids = self::targets($subject, $subject, $plans, $po);

        return count($ids) > 1 && preg_match('/\by\b/', $subject) === 1;
    }

    private static function excludedUniversal(string $text, string $normal, array $plans, array $po, array $scope): ?array
    {
        if (preg_match('/\b(?:todos(?: los planes)?|todas las opciones) (?:menos|excepto|salvo)\b/', $normal) !== 1) {
            return null;
        }
        $subject = preg_split('/\b(?:incluyen?|ofrecen?|tienen?|permiten?|traen?|cuentan? con)\b/', $normal, 2)[0];
        $excluded = self::targets($subject, $subject, $plans, $po);

        return ['ids' => $excluded === [] ? [] : array_values(array_diff($scope, $excluded)), 'ambiguous' => $excluded === []];
    }

    private static function withheldDefects(string $normal, array $targets, array $withheld, string $evidence): array
    {
        $out = [];
        foreach ($withheld as $fact) {
            if (in_array($fact['plan_id'], $targets, true) && self::contains($normal, $fact['words'])) {
                $out[] = ['code' => self::UNSUPPORTED_COMMERCIAL_CLAIM, 'kind' => 'unsupported_information', 'issue' => 'factuality',
                    'plan_id' => $fact['plan_id'], 'benefit_index' => $fact['benefit_index'], 'source_ref' => $fact['source_ref'],
                    'evidence' => $evidence, 'reason' => 'catalogue_fact_not_communicable_due_to_conflict_or_unresolved'];
            }
        }

        return $out;
    }

    /** Operative truth can support an atomic access assertion without inventing a benefit row. */
    private static function supportedByOperative(int $id, array $fact, array $plans, array $canonical, array &$cache): bool
    {
        $key = $id.':'.$fact['plan_id'].':'.$fact['benefit_index'];
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        if (! isset($plans[$id]) || ! array_key_exists('access', $plans[$id])) {
            return $cache[$key] = false;
        }
        $context = isset($canonical[$id]) ? ['source_validity' => $canonical[$id]['limits']['source_validity']] : [];
        $checked = self::inspectLimits($fact['text'], $plans[$id], $context);

        return $cache[$key] = $checked['defects'] === [] && $checked['unresolved'] === []
            && count($checked['claims']) === 1 && ($checked['claims'][0]['atomic'] ?? false) === true;
    }

    private static function supportedBy(int $id, string $words, array $facts): bool
    {
        foreach ($facts as $fact) {
            if ($fact['plan_id'] === $id && self::contains($fact['words'], $words)) {
                return true;
            }
        }

        return false;
    }

    /** "Both" never means every member of a three-plan official list. */
    private static function bothScope(array $explicit, array $official): ?array
    {
        if (count($explicit) === 2) {
            return $explicit;
        }

        return $explicit === [] && count($official) === 2 ? $official : null;
    }

    /** A bare literal benefit list is actual content without requiring a verb. */
    private static function literalEnumeration(string $normal, array $facts): bool
    {
        $words = array_values(array_unique(array_column($facts, 'words')));
        usort($words, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $remaining = ' '.$normal.' ';
        $removed = false;
        foreach ($words as $fact) {
            $before = $remaining;
            $remaining = str_replace(' '.$fact.' ', ' ', $remaining);
            $removed = $removed || $remaining !== $before;
        }
        $tokens = preg_split('/\s+/', trim($remaining), -1, PREG_SPLIT_NO_EMPTY);

        return $removed && array_diff($tokens, ['y', 'e', 'o']) === [];
    }

    private static function announcesBenefits(string $clause, string $normal): bool
    {
        if (self::negative($normal) || preg_match('/\b(?:si|puedo|puede|puedes|pueden|podemos|podria|podriamos|quiere|desea|gustaria|podra)\b/', $normal) === 1) {
            return false;
        }
        $inclusions = preg_match('/\bque incluyen? (?:cada (?:plan|uno)|el plan|estos planes|los planes)\b|\blo que incluyen?\b/', $normal) === 1;
        if (array_intersect(explode(' ', $normal), self::BENEFIT_NOUNS) === [] && ! $inclusions) {
            return false;
        }
        $heading = preg_match('/^(?:(?:caracteristicas|precios|planes|opciones|y) )*(?:los |las |sus )?(?:beneficios?|ventajas?)\b/', $normal) === 1 && str_contains($clause, ':');
        $heading = $heading || ($inclusions && preg_match('/^(?:lo )?que incluyen?\b/', $normal) === 1 && str_contains($clause, ':'));
        $presentation = preg_match('/\b(?:presento|comparto|muestro|detallo|explico|aqui|esto|estos|estas)\b/', $normal) === 1;
        $withBenefits = preg_match('/\b(?:planes|opciones)\b.*\b(?:con|y) (?:sus |los |las )?(?:beneficios?|ventajas?)\b/', $normal) === 1;

        return $heading || $presentation || $withBenefits;
    }

    private static function negative(string $normal): bool
    {
        return array_intersect(explode(' ', $normal), self::NEGATIONS) !== [];
    }

    private static function contains(string $haystack, string $needle): bool
    {
        return $needle !== '' && str_contains(' '.$haystack.' ', ' '.$needle.' ');
    }

    private static function words(string $text): string
    {
        $text = strtr(SalesAgentDecisionSchema::normalize($text), ['ü' => 'u']);
        $text = (string) preg_replace('/\p{Mn}/u', '', $text);
        preg_match_all('/[a-z0-9]+/u', $text, $matches);

        return implode(' ', $matches[0]);
    }

    /** @return list<array{text:string,offset:int,length:int}> */
    private static function clauses(string $text): array
    {
        preg_match_all('/[^.;!?¡¿\r\n]+/u', $text, $matches, PREG_OFFSET_CAPTURE);

        return array_values(array_map(static fn (array $match): array => ['text' => $match[0], 'offset' => $match[1], 'length' => strlen($match[0])], $matches[0]));
    }

    /** Byte-length-preserving masking, so every evidence span is original. */
    private static function visibleProse(string $raw): array
    {
        return UltronCommercialLimitClaims::visibleProse($raw);
    }

    private static function appendUnique(array &$rows, array $row): void
    {
        if (! in_array($row, $rows, true)) {
            $rows[] = $row;
        }
    }
}
