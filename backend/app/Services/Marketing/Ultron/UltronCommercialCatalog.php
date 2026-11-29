<?php

namespace App\Services\Marketing\Ultron;

use App\Models\Plan;
use App\Services\Marketing\MarketingKnowledgeBaseService;
use App\Services\Marketing\SalesAgentDecisionSchema;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * A value snapshot of the existing WhatsApp sales policy, not a second catalogue.
 * Prices/eligibility remain server-side. Only projections of this same capture
 * may be sent to a model. This does not change app or reception eligibility.
 */
final class UltronCommercialCatalog
{
    public const CONTRACT = 'ultron-commercial-catalog/1';

    public const FACTS_CONTRACT = 'ultron-commercial-facts/1';

    public const POLICY_CONTRACT = 'ultron-commercial-policy/1';

    private const MAX_BENEFITS = 64;

    private const MAX_FACT_CHARS = 2048;

    /** Opt in only with the actual signed Studio c9 offer. */
    public static function enabled(array $sp): bool
    {
        return ($sp['m'] ?? null) === 'studio' && ($sp['o'] ?? null) === 1
            && is_int($sp['k'] ?? null) && $sp['k'] >= 9;
    }

    /**
     * One query. A locking caller must already own its transaction. Existing
     * rows are locked in id order; row locks alone do not prevent new rows.
     */
    public function capture(bool $lockRows = false): array
    {
        if ($lockRows && DB::transactionLevel() < 1) {
            throw new LogicException('A catalogue row lock requires an existing transaction.');
        }
        $query = Plan::query()->sellable()->orderBy('id');
        if ($lockRows) {
            $query->sharedLock();
        }

        return self::fromRows($query->get([
            'id', 'name', 'price', 'duration_days', 'benefits', 'tier', 'original_price',
            'is_recommended', 'badge', 'sort_order', 'features', 'restrictions', 'active',
            'sellable', 'archived_at', 'access_mode', 'entry_credits', 'access_days', 'access_windows',
        ]));
    }

    /** Pure snapshot construction from already obtained rows; no database access. */
    public static function fromRows(iterable $rows): array
    {
        $plans = [];
        foreach ($rows as $row) {
            $p = $row instanceof Plan ? $row : (is_array($row) ? (new Plan)->setDateFormat('Y-m-d H:i:s')->forceFill($row) : null);
            if ($p === null || ! $p->isSellable()) {
                continue;
            }
            $id = (int) $p->id;
            if ($id <= 0 || isset($plans[$id]) || ! is_finite((float) $p->price)) {
                throw new InvalidArgumentException('Invalid commercial catalogue row.');
            }
            $benefits = self::benefitLines($p->getAttribute('benefits'));
            $conditions = [];
            foreach ($p->accessBenefitLines() as $line) {
                if (($value = self::fact($line)) !== null) {
                    $conditions[] = $value;
                }
            }
            if (($restriction = self::fact($p->restrictions)) !== null) {
                $conditions[] = $restriction;
            }
            $plans[$id] = [
                'id' => $id,
                'name' => trim((string) $p->name),
                'price' => (float) $p->price,
                'duration_days' => (int) $p->duration_days,
                'benefits' => $benefits ?? [],
                'benefits_available' => $benefits !== null,
                'conditions' => array_values(array_unique($conditions)),
                'conditions_available' => $p->restrictions === null || $p->restrictions === '' || $restriction !== null,
                'access' => $p->accessRules()->toArray(),
                // Keep the original access values in the SAME capture. Runtime
                // access normalisation may fall back for malformed legacy data;
                // that fallback alone must not authorise a marketing assertion.
                'access_source' => array_replace(array_fill_keys([
                    'access_mode', 'entry_credits', 'access_days', 'access_windows',
                ], null), array_intersect_key($p->getAttributes(), array_flip([
                    'access_mode', 'entry_credits', 'access_days', 'access_windows',
                ]))),
                'tier' => $p->tier,
                'original_price' => $p->original_price !== null && (float) $p->original_price > (float) $p->price
                    ? (float) $p->original_price : null,
                'is_recommended' => (bool) $p->is_recommended,
                'badge' => $p->badge,
                'sort_order' => (int) ($p->sort_order ?? 0),
                'access_classes' => $p->includesClasses(),
                'restrictions' => $restriction,
            ];
        }
        $plans = array_values($plans);
        usort($plans, static fn (array $a, array $b): int => ((int) $b['is_recommended'] <=> (int) $a['is_recommended'])
            ?: ($a['sort_order'] <=> $b['sort_order']) ?: ($a['id'] <=> $b['id']));

        return ['contract' => self::CONTRACT, 'hash' => self::hash($plans), 'plans' => $plans];
    }

    /** Hash values, not update timestamps or unrelated administrative columns. */
    public static function hash(array $plans): string
    {
        return hash('sha256', json_encode(['contract' => self::CONTRACT, 'plans' => $plans],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public static function stamp(array $snapshot): array
    {
        self::assertSnapshot($snapshot);

        return ['contract' => self::CONTRACT, 'hash' => $snapshot['hash']];
    }

    public static function readStamp(mixed $stamp): ?array
    {
        if (! is_array($stamp)) {
            return null;
        }
        $keys = array_keys($stamp);
        sort($keys, SORT_STRING);
        if ($keys !== ['contract', 'hash']
            || $stamp['contract'] !== self::CONTRACT || ! is_string($stamp['hash'])
            || preg_match('/^[a-f0-9]{64}$/D', $stamp['hash']) !== 1) {
            return null;
        }

        return ['contract' => self::CONTRACT, 'hash' => $stamp['hash']];
    }

    /** Pure comparison; callers can capture once and reuse its values. */
    public static function mismatch(mixed $stamp, array $current): ?string
    {
        $stamp = self::readStamp($stamp);
        if ($stamp === null) {
            return 'catalog_stamp_invalid';
        }
        self::assertSnapshot($current);

        return hash_equals($stamp['hash'], $current['hash']) ? null : 'catalog_changed';
    }

    public function assertCurrent(mixed $stamp, bool $lockRows = false): ?string
    {
        return self::mismatch($stamp, $this->capture($lockRows));
    }

    /** Existing price-free plan shape, now derived from a single captured value. */
    public static function plansWithoutPrice(array $snapshot, ?array $policy = null, string $inbound = '', array $relevantIds = []): array
    {
        self::assertSnapshot($snapshot);

        return array_map(static function (array $p) use ($policy, $inbound, $relevantIds): array {
            $details = self::detailsRequested($policy, $inbound)
                && ($policy === null || in_array($p['id'], $relevantIds, true));
            $canonical = $details ? UltronPlanCommercialFacts::fromPlan($p) : null;
            $benefits = $details && self::benefitsRequested($policy, $inbound)
                ? array_column($canonical['benefits_communicable'], 'text') : [];
            $restriction = $details && in_array($p['restrictions'], array_column($canonical['conditions'], 'text'), true)
                ? $p['restrictions'] : null;

            return array_filter([
                'id' => $p['id'], 'name' => $p['name'], 'duration_days' => $p['duration_days'],
                'benefits' => $benefits, 'tier' => $details ? $p['tier'] : null,
                'is_recommended' => $details ? $p['is_recommended'] : null,
                'badge' => $details ? $p['badge'] : null, 'access_classes' => $details ? $p['access_classes'] : null,
                'restrictions' => $restriction,
                'has_discount' => $details ? $p['original_price'] !== null : null,
            ], static fn ($v): bool => $v !== null && $v !== []);
        }, $snapshot['plans']);
    }

    /** No optional benefit menu on a direct list/price/greeting turn. */
    public static function detailsRequested(?array $policy, string $inbound = ''): bool
    {
        if ($policy === null && $inbound === '') {
            return true; // Explicit non-turn projection: still coherent, never raw.
        }
        if (($policy['requested']['benefits'] ?? false) === true
            || ($policy['requested']['recommendation'] ?? false) === true
            || ($policy['requested']['price_comparison'] ?? false) === true
            || in_array('classes', $policy['requested']['questions'] ?? [], true)) {
            return true;
        }

        return preg_match('/\b(incluye\w*|beneficios?|caracteristicas?|diferencias?|recomiend\w*|conviene|acceso|entradas?|vigencia|duracion|restricciones?|condiciones?|entrenador\w*|pesas|maquinaria|nutricion|rutinas?|ilimitad\w*)\b/u',
            SalesAgentDecisionSchema::normalize($inbound)) === 1;
    }

    /** Limits and duration questions do not need a descriptive benefit menu. */
    private static function benefitsRequested(?array $policy, string $inbound): bool
    {
        return ($policy === null && $inbound === '')
            || ($policy['requested']['benefits'] ?? false) === true
            || ($policy['requested']['recommendation'] ?? false) === true
            || preg_match('/\b(incluye\w*|beneficios?|caracteristicas?|diferencias?|recomiend\w*|conviene|clases?|entrenador\w*|pesas|maquinaria|nutricion|rutinas?)\b/u',
                SalesAgentDecisionSchema::normalize($inbound)) === 1;
    }

    /** The resolver can use coherent facts; novelty cannot revive quarantined copy. */
    public static function memoryPlans(array $snapshot, string $inbound, ?array $relevantIds = null): array
    {
        self::assertSnapshot($snapshot);
        $details = self::benefitsRequested([], $inbound);

        $plans = $relevantIds === null ? $snapshot['plans'] : array_values(array_filter($snapshot['plans'],
            static fn (array $p): bool => in_array($p['id'], $relevantIds, true)));

        return array_map(static fn (array $p): array => ['id' => $p['id'], 'name' => $p['name'],
            'benefits' => $details ? UltronPlanCommercialFacts::communicableBenefits($p) : []], $plans);
    }

    /**
     * Explicit facts for relevant eligible ids only. No prices, administrative
     * flags, authors, customer identity or unselected internal plans travel.
     */
    public static function forPrompt(array $snapshot, array $relevantIds, ?array $policy = null, string $inbound = ''): array
    {
        self::assertSnapshot($snapshot);
        $plans = [];
        $byId = array_column($snapshot['plans'], null, 'id');
        $details = self::detailsRequested($policy, $inbound);
        foreach (array_values(array_unique(array_filter($relevantIds, 'is_int'))) as $id) {
            if (isset($byId[$id])) {
                $plans[] = self::planFacts($byId[$id], $details, self::benefitsRequested($policy, $inbound));
            }
        }

        return ['contract' => self::FACTS_CONTRACT, 'catalog_hash' => $snapshot['hash'], 'plans' => $plans];
    }

    /** Shared safe projection for the Composer and independent laboratory judge. */
    public static function planFacts(array $p, bool $details = true, bool $includeBenefits = true): array
    {
        $canonical = UltronPlanCommercialFacts::fromPlan($p);

        return [
            'plan_id' => $p['id'], 'name' => $p['name'], 'duration_days' => $canonical['limits']['duration_days'],
            'benefits_available' => $canonical['benefits_available'],
            'benefits_complete' => $canonical['benefits_available'] && $canonical['quarantined_benefits'] === [],
            'conditions_available' => ($p['conditions_available'] ?? false) && $canonical['limits']['available']
                && $canonical['quarantined_conditions'] === [],
            'benefits' => $details && $includeBenefits ? $canonical['benefits_communicable'] : [],
            'conditions' => $details ? $canonical['conditions'] : [],
            'coherence_contract' => UltronPlanCommercialFacts::CONTRACT,
            'limits' => $details ? array_replace($canonical['limits'],
                ['access' => $canonical['limits']['available'] ? $canonical['limits']['access'] : null]) : null,
            // Codes/refs only. Incompatible originals remain server audit evidence.
            'conflicts' => $details ? array_map(static fn (array $c): array => array_intersect_key($c,
                array_flip(['code', 'dimension', 'plan_id', 'source_refs', 'source_ref', 'source_benefit_ref', 'source_condition_ref', 'constraint_refs', 'reason'])), $canonical['conflicts']) : [],
            'unresolved' => $details ? array_map(static fn (array $u): array => array_intersect_key($u,
                array_flip(['reason', 'dimension', 'source_refs', 'source_ref', 'source_benefit_ref', 'source_condition_ref', 'constraint_refs'])), $canonical['unresolved']) : [],
            'detail_projection' => $details ? 'coherent_requested_facts' : 'list_identity_only',
        ];
    }

    /** Include requested and resolved eligible references, not arbitrary ids. */
    public static function relevantIds(array $snapshot, array $offeredIds, string $inbound, array $resolution = [], array $commercialPolicy = []): array
    {
        self::assertSnapshot($snapshot);
        $eligible = array_column($snapshot['plans'], 'id');
        $ids = [...$offeredIds, ...CommercialTurnPolicy::plansNamedIn($inbound, $snapshot['plans'])];
        if (is_int($resolution['plan_id'] ?? null)) {
            $ids[] = $resolution['plan_id'];
        }
        if (($commercialPolicy['contract'] ?? null) === self::POLICY_CONTRACT) {
            if (($commercialPolicy['recommendation']['requested'] ?? false) === true
                && ($commercialPolicy['recommendation']['mode'] ?? null) === 'supported_candidates') {
                $ids = [...$ids, ...($commercialPolicy['recommendation']['candidate_plan_ids'] ?? [])];
            }
            if (($commercialPolicy['comparison']['requested'] ?? false) === true) {
                $ids = [...$ids, ...($commercialPolicy['comparison']['scope_plan_ids'] ?? [])];
            }
            if (($commercialPolicy['requested']['benefits'] ?? false) === true
                && preg_match('/\b(cada\s+uno|todos|todas|cada\s+plan)\b/u', SalesAgentDecisionSchema::normalize($inbound)) === 1) {
                $ids = [...$ids, ...$eligible];
            }
        }

        return array_values(array_unique(array_filter($ids, static fn ($id): bool => is_int($id) && in_array($id, $eligible, true))));
    }

    /**
     * P1–P4: derived facts over the SAME eligible capture, not a second query.
     * All money stays server-side. A lowest TOTAL never means equivalent
     * access, lowest monthly price or best value. Unknown needs stay unknown.
     */
    public static function decisionFacts(array $plans, string $inbound, array $allowedIds, string $confirmedNeedText = ''): array
    {
        // Recommendation/comparison must use exactly the facts eligible for
        // communication. Preserve originals in the caller's captured catalogue.
        $coherence = [];
        foreach ($plans as $p) {
            $coherence[$p['id']] = UltronPlanCommercialFacts::fromPlan($p);
        }
        $plans = array_map(static fn (array $p): array => array_replace($p, [
            'benefits' => array_column($coherence[$p['id']]['benefits_communicable'], 'text'),
            'conditions' => array_column($coherence[$p['id']]['conditions'], 'text'),
            'conditions_available' => ($p['conditions_available'] ?? false) && $coherence[$p['id']]['quarantined_conditions'] === [],
        ]), $plans);
        $text = SalesAgentDecisionSchema::normalize($inbound);
        $ids = array_map('intval', array_column($plans, 'id'));
        $recommendation = preg_match('/\b(recomiend\w*|recomendacion|aconsej\w*|me\s+conviene|cual\s+me\s+sirve|cual\s+es\s+(el|la)\s+mejor)\b/u', $text) === 1;
        $comparison = preg_match('/\b(compar\w*|diferencia\w*|mas\s+(barat\w*|economic\w*|car[oa])|menor\s+precio|precio\s+mas\s+bajo|cual\s+cuesta\s+menos)\b/u', $text) === 1;
        $questions = [];
        $questionPatterns = [
            'plans' => '/\b(planes|membresias|precios|tarifas)\b/u',
            'benefits' => '/\b(beneficios?|incluye[n]?|caracteristicas?|diferencias?)\b/u',
            'classes' => '/\bclases?\b/u',
            'schedule' => '/\b(horarios?|abren|cierran|a\s+que\s+hora)\b/u',
            'location' => '/\b(direccion|ubicacion|donde\s+(quedan|estan)|como\s+llego)\b/u',
            'payment_methods' => '/\b(medios?\s+de\s+pago|tarjetas?|nequi|daviplata|pse|efectivo|transferencias?)\b/u',
        ];
        foreach ($questionPatterns as $key => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $questions[] = $key;
            }
        }
        $needs = SalesAgentDecisionSchema::normalize($confirmedNeedText !== '' ? $confirmedNeedText : $inbound);
        $budget = self::customerBudget($needs);
        $frequency = null;
        if (preg_match('/\b(uno|una|dos|tres|cuatro|cinco|seis|siete|[1-7])\s+(veces|dias)\s+(a\s+la|por|cada)\s+semana\b/u', $needs, $m) === 1) {
            $frequency = ['uno' => 1, 'una' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7][$m[1]] ?? (int) $m[1];
        }
        $classes = preg_match('/\b(quiero|busco|necesito|prefiero|interesan?)\b[^.!?]{0,35}\bclases\b/u', $needs) === 1
            && preg_match('/\b(no|sin)\b[^.!?]{0,25}\bclases\b/u', $needs) !== 1;
        [$requestedBenefits, $unresolvedNeed] = self::requestedBenefitFacts($plans, $needs, $classes, $frequency, $budget !== null);
        $candidates = [];
        $frequencyChecks = [];
        $budgetFit = [];
        $units = [];
        $groups = [];
        $scope = self::comparisonScope($inbound, $plans);
        foreach ($plans as $plan) {
            $id = (int) $plan['id'];
            $limitsKnown = $coherence[$id]['limits']['available'] && ($plan['conditions_available'] ?? false);
            $access = $limitsKnown ? (array) ($plan['access'] ?? []) : [];
            $duration = (int) ($plan['duration_days'] ?? 0);
            $price = $plan['price'] ?? null;
            $validPrice = is_numeric($price) && is_finite((float) $price) && (float) $price > 0;
            // A monthly budget is only tested against a monthly product's
            // total. Never divide an annual total to invent instalments.
            $budgetMatches = $budget === null || ($validPrice && (float) $price <= $budget['amount']
                && ($budget['period'] !== 'month' || UltronPlansOverview::isMonthly($duration)));
            if ($budget !== null && $budgetMatches) {
                $budgetFit[] = $id;
            }
            $benefits = array_map([SalesAgentDecisionSchema::class, 'normalize'], $plan['benefits'] ?? []);
            $benefitsMatch = array_diff($requestedBenefits, $benefits) === [];
            $frequencyState = 'not_requested';
            if ($frequency !== null) {
                $days = $access['days'] ?? [];
                $windows = $access['windows'] ?? [];
                $entries = $access['entries'] ?? null;
                $minimumVisits = intdiv($duration, 7) * $frequency;
                $maximumVisits = (int) ceil($duration / 7) * $frequency;
                $impossible = ($days !== [] && count($days) < $frequency)
                    || (($access['mode'] ?? null) === 'entries' && is_int($entries) && $entries < $minimumVisits);
                $capacityKnown = ($access['mode'] ?? null) === 'unlimited'
                    || (($access['mode'] ?? null) === 'entries' && is_int($entries) && $entries >= $maximumVisits);
                $frequencyState = $impossible ? 'incompatible' : ($capacityKnown && $days === [] && $windows === [] ? 'capacity_supported' : 'calendar_or_window_unknown');
                $frequencyChecks[] = ['plan_id' => $id, 'state' => $frequencyState,
                    'minimum_visits_over_full_weeks' => $minimumVisits,
                    'maximum_visits_upper_bound' => $maximumVisits];
            }
            if (in_array($id, $allowedIds, true) && $limitsKnown && $budgetMatches && $benefitsMatch
                && $frequencyState !== 'incompatible' && (! $classes || ($plan['access_classes'] ?? false) === true)) {
                $candidates[] = $id;
            }
            if (! in_array($id, $scope, true)) {
                continue;
            }
            $units[] = [
                'plan_id' => $id, 'duration_days' => $duration,
                'access_mode' => $access['mode'] ?? null,
                'entry_credits' => $access['entries'] ?? null,
                'access_days' => $access['days'] ?? [],
                'access_windows' => $access['windows'] ?? [],
                'conditions' => $plan['conditions'] ?? [],
            ];
            if ($limitsKnown && ($plan['benefits_available'] ?? false)
                && $coherence[$id]['conflicts'] === [] && $coherence[$id]['unresolved'] === []) {
                // Exact scope equality is deliberately conservative: same
                // duration/entries/days/windows/classes/benefits/conditions.
                $benefits = $plan['benefits'] ?? [];
                $conditions = $plan['conditions'] ?? [];
                sort($benefits, SORT_STRING);
                sort($conditions, SORT_STRING);
                $scopeHash = hash('sha256', json_encode([$duration, $access, $plan['access_classes'] ?? null,
                    $benefits, $conditions], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                $groups[$scopeHash][] = $id;
            }
        }
        sort($candidates, SORT_NUMERIC);
        sort($budgetFit, SORT_NUMERIC);
        $cheapest = self::cheapestTotalPlanIds($plans, $scope);
        $hasNeed = $budget !== null || $classes || $frequency !== null || $requestedBenefits !== [];
        $missing = [];
        $mode = ! $recommendation ? 'none' : (! $hasNeed ? 'clarify' : ($candidates === [] ? 'no_verified_fit' : 'supported_candidates'));
        if ($recommendation && $unresolvedNeed) {
            $mode = 'clarify';
            $missing[] = 'verified_benefit';
        } elseif ($recommendation && ! $hasNeed) {
            $missing[] = 'needs';
        }
        if ($recommendation && $frequency !== null && $budget === null && ! $classes && $requestedBenefits === [] && ! $unresolvedNeed) {
            $mode = 'clarify';
            $missing[] = 'budget';
        }
        if ($recommendation && $frequency !== null && $candidates !== []) {
            $supported = array_column(array_filter($frequencyChecks,
                static fn (array $check): bool => $check['state'] === 'capacity_supported'), 'plan_id');
            $candidates = array_values(array_intersect($candidates, $supported));
            if ($candidates === []) {
                $mode = 'clarify';
                $missing[] = 'frequency_scope';
            }
        }

        return [
            'contract' => self::POLICY_CONTRACT,
            'requested' => ['plans' => in_array('plans', $questions, true),
                'benefits' => in_array('benefits', $questions, true), 'recommendation' => $recommendation,
                'price_comparison' => $comparison, 'questions' => $questions,
                'additional_questions' => self::additionalQuestions($inbound, $questionPatterns)],
            'coverage' => ['eligible_plan_ids' => $ids, 'offered_plan_ids' => [],
                'full_catalogue_represented' => false, 'rule' => 'acknowledge_uncovered_requests'],
            'recommendation' => [
                'requested' => $recommendation, 'mode' => $mode,
                'candidate_plan_ids' => $candidates,
                'constraints' => ['budget' => ['present' => $budget !== null,
                    'period' => $budget['period'] ?? null, 'verified_fit_plan_ids' => $budgetFit],
                    'visits_per_week' => $frequency, 'requires_classes' => $classes,
                    'frequency_checks' => $frequencyChecks, 'unresolved_explicit_need' => $unresolvedNeed,
                    'requested_benefit_refs' => self::requestedBenefitRefs($plans, $requestedBenefits),
                    'source' => $confirmedNeedText !== '' ? 'last_user_question_verbatim' : 'current_turn'],
                'missing' => $missing,
                'basis' => 'customer_needs_only',
            ],
            'comparison' => [
                'requested' => $comparison, 'basis' => 'official_total_price',
                'scope_plan_ids' => $scope, 'cheapest_total_plan_ids' => $cheapest,
                'units' => $units, 'equivalent_scope_groups' => array_values(array_filter($groups, static fn (array $g): bool => count($g) > 1)),
                'unit_value_ranking_available' => false,
            ],
        ];
    }

    /** Additional explicit questions, not every word merely mentioned. */
    private static function additionalQuestions(string $inbound, array $patterns): array
    {
        $questions = [];
        foreach (preg_split('/(?<=[.!?;])\s*|\n+/u', $inbound) ?: [] as $clause) {
            $normal = SalesAgentDecisionSchema::normalize($clause);
            $asked = str_contains($clause, '?') || str_contains($clause, '¿')
                || preg_match('/^\W*(?:y\s+)?(que|cual|cuales|cuanto|cuando|donde|como|hay|tienen|incluye[n]?|alguno|alguna)\b/u', $normal) === 1;
            if (! $asked) {
                continue;
            }
            foreach ($patterns as $category => $pattern) {
                if ($category === 'plans' || preg_match($pattern, $normal) !== 1) {
                    continue;
                }
                if ($category === 'classes' && preg_match('/\b(?:no\s+(?:(?:me|nos)\s+)?(?:quiero|queremos|busco|buscamos|necesito|necesitamos|prefiero|preferimos|interesan?)|sin)\b[^.!?]{0,30}\bclases?\b/u', $normal) === 1) {
                    continue;
                }
                $questions[] = $category;
            }
        }

        return array_values(array_unique($questions));
    }

    /**
     * Naming a single plan asks whether IT is cheapest, not whether it is
     * cheaper than itself. A subset requires an actual named comparison and
     * explicit global scope takes precedence over even a named pair.
     */
    public static function comparisonScope(string $text, array $plans): array
    {
        $normal = SalesAgentDecisionSchema::normalize($text);
        $ids = array_map('intval', array_column($plans, 'id'));
        $named = CommercialTurnPolicy::plansNamedIn($text, $plans);
        $comparison = preg_match('/\b(compar\w*|diferencia\w*|mas\s+(barat\w*|economic\w*|car[oa])|menor\s+precio|precio\s+mas\s+bajo|cuesta\s+menos|frente\s+a|versus|vs|entre)\b/u', $normal) === 1;

        return count($named) >= 2 && $comparison && ! self::hasGlobalComparisonScope($text) ? $named : $ids;
    }

    public static function hasGlobalComparisonScope(string $text): bool
    {
        return preg_match('/\b(todos?\s+(?:(los|nuestros|sus)\s+)?(planes|membresias|precios)|todas?\s+(?:(las|nuestras|sus)\s+)?(opciones|tarifas)|todo\s+el\s+catalogo|el\s+catalogo\s+(completo|general)|en\s+general)\b/u', SalesAgentDecisionSchema::normalize($text)) === 1;
    }

    /** A complete verified total-price rank, including ties; no unit math. */
    public static function cheapestTotalPlanIds(array $plans, array $scope): array
    {
        $prices = [];
        $scope = array_values(array_unique(array_filter($scope, 'is_int')));
        foreach ($plans as $plan) {
            $id = (int) $plan['id'];
            $price = $plan['price'] ?? null;
            if (in_array($id, $scope, true) && is_numeric($price) && is_finite((float) $price) && (float) $price > 0) {
                $prices[$id] = (float) $price;
            }
        }
        if ($prices === [] || count($prices) !== count($scope)) {
            return [];
        }
        $minimum = min($prices);
        $ids = array_keys(array_filter($prices, static fn (float $price): bool => $price === $minimum));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /** Direction only: -1 cheaper, 0 equal, 1 dearer; no price projection. */
    public static function compareTotalPrices(array $plans, int $left, int $right): ?int
    {
        $byId = array_column($plans, null, 'id');
        $a = $byId[$left]['price'] ?? null;
        $b = $byId[$right]['price'] ?? null;
        if (! is_numeric($a) || ! is_numeric($b) || ! is_finite((float) $a) || ! is_finite((float) $b)
            || (float) $a <= 0 || (float) $b <= 0) {
            return null;
        }

        return (float) $a <=> (float) $b;
    }

    /**
     * Match an explicitly requested OFFICIAL fact, not a synonym invented by
     * us. Unrecognised declared needs require clarification, not a fake fit.
     * This handles arbitrary catalogue facts without product-name lists.
     */
    private static function requestedBenefitFacts(array $plans, string $needs, bool $classes, ?int $frequency, bool $hasBudget): array
    {
        preg_match_all('/\b(?:quiero|busco|necesito|prefiero|me\s+interesa[n]?)\s+([^.!?;]{1,160})/u', $needs, $matches);
        $segments = $matches[1];
        $requested = [];
        $unknown = false;
        foreach ($segments as $segment) {
            foreach ($plans as $plan) {
                foreach ($plan['benefits'] ?? [] as $benefit) {
                    $normal = SalesAgentDecisionSchema::normalize($benefit);
                    if ($normal !== '' && str_contains($segment, $normal)
                        && preg_match('/\b(no|sin|ni)\b[^,;.!?]{0,40}'.preg_quote($normal, '/').'/u', $segment) !== 1) {
                        $requested[] = $normal;
                        $segment = str_replace($normal, ' ', $segment);
                    }
                }
            }
            if ($classes) {
                $segment = preg_replace('/\bclases?\b/u', ' ', $segment) ?? $segment;
            }
            if ($frequency !== null) {
                $segment = preg_replace('/\b(uno|una|dos|tres|cuatro|cinco|seis|siete|[1-7])\s+(veces|dias)\s+(a\s+la|por|cada)\s+semana\b/u', ' ', $segment) ?? $segment;
            }
            if ($hasBudget) {
                $segment = preg_replace('/\b(?:presupuesto|maximo|hasta)\b.*/u', ' ', $segment) ?? $segment;
            }
            $segment = preg_replace('/\b(quiero|plan|planes|membresia|un|una|el|la|los|las|de|a|al|con|en|por|para|y|tambien|que|me|recomiendes?|recomiende[n]?|aconseje[n]?|ayude[n]?|entrenar|ir|asistir|ver|saber|informacion|precios?|por|favor|es|mi|tengo)\b/u', ' ', $segment) ?? $segment;
            $unknown = $unknown || trim((string) preg_replace('/[\s,]+/u', '', $segment)) !== '';
        }

        return [array_values(array_unique($requested)), $unknown];
    }

    private static function requestedBenefitRefs(array $plans, array $requested): array
    {
        $refs = [];
        foreach ($plans as $plan) {
            foreach ($plan['benefits'] ?? [] as $benefit) {
                if (in_array(SalesAgentDecisionSchema::normalize($benefit), $requested, true)) {
                    $refs[] = 'plan:'.$plan['id'].':benefit:'.hash('sha256', $benefit);
                }
            }
        }

        return array_values(array_unique($refs));
    }

    /** Unambiguous stated budget only; no arbitrary number becomes money. */
    private static function customerBudget(string $text): ?array
    {
        $number = '[0-9]{1,3}(?:[.,][0-9]{3})+|[0-9]+(?:[.,][0-9]{1,2})?';
        preg_match_all('/\b(?:presupuesto(?:\s+mensual)?(?:\s+es|\s+de)?|maximo(?:\s+de)?|hasta|no\s+(?:puedo|quiero)\s+(?:pagar|gastar)\s+mas\s+de)\s*\$?\s*('.$number.')\s*(mil|k|cop|pesos)?\b/u', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        if (count($matches) !== 1) {
            return null;
        }
        $m = $matches[0];
        if (! str_contains($m[0][0], '$') && ! isset($m[2][0])
            && preg_match('/\b(presupuesto|pagar|gastar)\b/u', $m[0][0]) !== 1) {
            return null;
        }
        $digits = $m[1][0];
        $amount = preg_match('/^[0-9]{1,3}(?:[.,][0-9]{3})+$/', $digits) === 1
            ? (float) str_replace(['.', ','], '', $digits) : (float) str_replace(',', '.', $digits);
        if (in_array($m[2][0] ?? '', ['mil', 'k'], true)) {
            $amount *= 1000;
        }
        if (! is_finite($amount) || $amount <= 0 || $amount > 1000000000) {
            return null;
        }
        $near = mb_substr($text, max(0, mb_strlen(substr($text, 0, $m[0][1]), 'UTF-8') - 20), mb_strlen($m[0][0], 'UTF-8') + 55, 'UTF-8');
        $month = preg_match('/\b(mensual|(?:al|por|cada)\s+mes)\b/u', $near) === 1;

        return ['amount' => $amount, 'period' => $month ? 'month' : 'total'];
    }

    /** Preserve the existing default-monthly rule using this same captured value. */
    public static function defaultPlanId(array $snapshot): ?int
    {
        self::assertSnapshot($snapshot);
        $plans = $snapshot['plans'];
        usort($plans, static fn (array $a, array $b): int => ($a['sort_order'] <=> $b['sort_order']) ?: ($a['id'] <=> $b['id']));
        foreach ($plans as $p) {
            if (UltronPlansOverview::isMonthly($p['duration_days']) || str_contains($p['name'], 'ensual')) {
                return $p['id'];
            }
        }

        return $plans[0]['id'] ?? null;
    }

    /** Strict, bounded legacy decoder; never turns nested values into facts. */
    private static function benefitLines(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (is_string($raw)) {
            if (strlen($raw) > 262144 || ! mb_check_encoding($raw, 'UTF-8')) {
                return null;
            }
            for ($layer = 0; $layer < 2 && is_string($raw); $layer++) {
                $decoded = json_decode($raw, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    if (preg_match('/^\s*[\[\{"]/', $raw) === 1) {
                        return null;
                    }
                    $raw = preg_split('/\r\n|\r|\n|,/', $raw) ?: [];
                    break;
                }
                $raw = $decoded;
            }
        }
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > self::MAX_BENEFITS) {
            return null;
        }
        $lines = [];
        foreach ($raw as $text) {
            if (! is_string($text)) {
                return null;
            }
            if (trim($text) === '') {
                continue;
            }
            if (($line = self::fact($text)) === null) {
                return null;
            }
            $lines[] = $line;
        }

        return array_values(array_unique($lines));
    }

    private static function fact(mixed $text): ?string
    {
        if (! is_string($text) || ! mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > self::MAX_FACT_CHARS) {
            return null;
        }
        $text = MarketingKnowledgeBaseService::asData($text);

        return $text === '' || UltronDraftPlaceholders::looksLikeMarker($text) ? null : $text;
    }

    private static function assertSnapshot(array $snapshot): void
    {
        if (($snapshot['contract'] ?? null) !== self::CONTRACT || ! is_array($snapshot['plans'] ?? null)
            || ! array_is_list($snapshot['plans']) || ! is_string($snapshot['hash'] ?? null)
            || ! hash_equals(self::hash($snapshot['plans']), $snapshot['hash'])) {
            throw new InvalidArgumentException('Invalid commercial catalogue snapshot.');
        }
    }
}
