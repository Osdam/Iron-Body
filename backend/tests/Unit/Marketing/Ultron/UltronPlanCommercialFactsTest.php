<?php

namespace Tests\Unit\Marketing\Ultron;

use App\Services\Marketing\Ultron\UltronPlanCommercialFacts as Facts;
use App\Services\Membership\PlanAccessRules;
use PHPUnit\Framework\TestCase;

final class UltronPlanCommercialFactsTest extends TestCase
{
    private function plan(array $replace = [], array $access = []): array
    {
        $raw = $access + ['access_mode' => 'entries', 'entry_credits' => 15, 'access_days' => [], 'access_windows' => []];

        return array_replace([
            'id' => 3, 'name' => 'Plan Valera', 'price' => 65000.0, 'duration_days' => 30,
            'benefits' => ['Acceso ilimitado al gimnasio', 'Zona de pesas y maquinaria'], 'benefits_available' => true,
            'conditions' => ['15 entradas durante la vigencia del plan'], 'conditions_available' => true,
            'access' => PlanAccessRules::fromArray($raw)->toArray(), 'access_source' => $raw,
        ], $replace);
    }

    public function test_real_valera_contradiction_is_quarantined_without_rewriting_source(): void
    {
        $row = $this->plan();
        $before = serialize($row);
        $facts = Facts::fromPlan($row);
        self::assertSame($before, serialize($row));
        self::assertSame(65000.0, $row['price']);
        self::assertSame(['Zona de pesas y maquinaria'], array_column($facts['benefits_communicable'], 'text'));
        self::assertSame(['Acceso ilimitado al gimnasio'], array_column($facts['quarantined_benefits'], 'text'));
        self::assertSame('conflict', $facts['quarantined_benefits'][0]['status']);
        self::assertNotEmpty($facts['conflicts']);
        self::assertSame($row['conditions'], array_column($facts['conditions'], 'text'));
        self::assertSame(15, $facts['limits']['access']['entries']);
        self::assertSame(30, $facts['limits']['duration_days']);
    }

    public function test_unlimited_monthly_access_is_not_an_indefinite_membership(): void
    {
        foreach ([1, 7, 30, 90, 365] as $duration) {
            $row = $this->plan(['duration_days' => $duration, 'conditions' => []], ['access_mode' => 'unlimited']);
            $facts = Facts::fromPlan($row);
            self::assertSame($row['benefits'], Facts::communicableBenefits($row));
            self::assertSame($duration, $facts['limits']['duration_days']);
            self::assertSame([], $facts['conflicts']);
            self::assertSame([], $facts['quarantined_benefits']);
        }
    }

    public function test_entry_limits_quarantine_general_unlimited_access_for_every_sampled_capacity(): void
    {
        foreach ([1, 2, 15, 31, 100, 400] as $entries) {
            foreach ([1, 30, 365] as $duration) {
                $facts = Facts::fromPlan($this->plan(['duration_days' => $duration], ['entry_credits' => $entries]));
                self::assertSame($entries, $facts['limits']['access']['entries']);
                self::assertCount(1, $facts['quarantined_benefits']);
                self::assertSame(['Zona de pesas y maquinaria'], array_column($facts['benefits_communicable'], 'text'));
            }
        }
    }

    public function test_unlimited_entry_count_is_distinct_from_day_and_hour_restrictions(): void
    {
        foreach ([['access_days' => [1, 3, 5]], ['access_windows' => [['from' => '06:00', 'to' => '10:00']]]] as $restriction) {
            $facts = Facts::fromPlan($this->plan(['conditions' => []], $restriction + ['access_mode' => 'unlimited']));
            self::assertSame([], $facts['quarantined_benefits']);
            self::assertTrue($facts['limits']['access']['restricted']);
            self::assertSame([], $facts['conflicts']);
            self::assertSame(['Acceso ilimitado al gimnasio', 'Zona de pesas y maquinaria'], array_column($facts['benefits_communicable'], 'text'));
        }
        $allDays = $this->plan(['conditions' => []], ['access_mode' => 'unlimited', 'access_days' => [1, 2, 3, 4, 5, 6, 7]]);
        self::assertSame($allDays['benefits'], Facts::communicableBenefits($allDays));
    }

    public function test_no_benefit_is_inferred_from_an_unrestricted_access_mode(): void
    {
        $facts = Facts::fromPlan($this->plan(['benefits' => [], 'conditions' => []], ['access_mode' => 'unlimited']));
        self::assertSame([], $facts['benefits_raw']);
        self::assertSame([], $facts['benefits_communicable']);
        self::assertSame([], $facts['conflicts']);
    }

    public function test_explicit_unrestricted_hours_or_days_are_quarantined_in_their_own_dimension(): void
    {
        foreach ([
            [['access_days' => [1, 3, 5]], 'Acceso al gimnasio todos los días'],
            [['access_windows' => [['from' => '06:00', 'to' => '10:00']]], 'Acceso al gimnasio 24/7'],
        ] as [$restriction, $benefit]) {
            $facts = Facts::fromPlan($this->plan(['benefits' => [$benefit]], $restriction + ['access_mode' => 'unlimited']));
            self::assertCount(1, $facts['quarantined_benefits']);
            self::assertSame('conflict', $facts['quarantined_benefits'][0]['status']);
            self::assertSame([], $facts['benefits_communicable']);
        }
    }

    public function test_missing_or_malformed_provenance_is_not_an_unlimited_marketing_permission(): void
    {
        foreach ([
            null,
            ['access_mode' => 'mistyped'],
            ['access_mode' => 'entries', 'entry_credits' => 0],
        ] as $raw) {
            $row = $this->plan(['access_source' => $raw, 'conditions' => []], ['access_mode' => 'unlimited']);
            $facts = Facts::fromPlan($row);
            self::assertFalse($facts['limits']['available']);
            self::assertSame('unlimited', $facts['limits']['access']['mode']);
            self::assertCount(1, $facts['quarantined_benefits']);
            self::assertSame('unresolved', $facts['quarantined_benefits'][0]['status']);
            self::assertSame([], $facts['conflicts']);
            self::assertSame(['Zona de pesas y maquinaria'], array_column($facts['benefits_communicable'], 'text'));
        }
    }

    public function test_unavailable_benefit_text_is_server_evidence_only(): void
    {
        $facts = Facts::fromPlan($this->plan(['benefits' => ['Zona de pesas'], 'benefits_available' => false]));
        self::assertSame([], $facts['benefits_communicable']);
        self::assertSame('unresolved', $facts['quarantined_benefits'][0]['status']);
        self::assertSame('Zona de pesas', $facts['benefits_raw'][0]['text']);
    }

    public function test_unknown_hour_or_day_source_is_isolated_from_known_entry_count(): void
    {
        foreach ([
            ['access_days', '["not-a-day"]', 'Acceso al gimnasio todos los días', 'days'],
            ['access_windows', 'not-json', 'Acceso al gimnasio 24/7', 'windows'],
        ] as [$field, $raw, $benefit, $dimension]) {
            $row = $this->plan(['benefits' => ['Acceso ilimitado al gimnasio', $benefit], 'conditions' => []], ['access_mode' => 'unlimited']);
            $row['access_source'][$field] = $raw;
            $facts = Facts::fromPlan($row);
            self::assertFalse($facts['limits']['source_validity'][$dimension]);
            self::assertTrue($facts['limits']['source_validity']['mode']);
            self::assertSame(['Acceso ilimitado al gimnasio'], array_column($facts['benefits_communicable'], 'text'));
            self::assertSame([$benefit], array_column($facts['quarantined_benefits'], 'text'));
            self::assertSame('unresolved', $facts['quarantined_benefits'][0]['status']);
            self::assertSame([], $facts['conflicts']);
        }
    }

    public function test_ambiguous_nonasserted_limit_text_cannot_become_a_composer_fact(): void
    {
        foreach (['«Acceso ilimitado al gimnasio»', '¿Incluye acceso ilimitado al gimnasio?', 'Si tuviera acceso ilimitado al gimnasio'] as $benefit) {
            $facts = Facts::fromPlan($this->plan(['benefits' => [$benefit]], ['access_mode' => 'unlimited']));
            self::assertSame([], $facts['benefits_communicable']);
            self::assertSame('unresolved', $facts['quarantined_benefits'][0]['status']);
            self::assertSame([], $facts['conflicts']);
        }
    }

    public function test_a_quarantined_raw_edit_changes_the_fingerprint_without_altering_safe_benefits(): void
    {
        $row = $this->plan();
        $before = Facts::fromPlan($row);
        $row['benefits'][0] = 'ACCESO ILIMITADO AL GIMNASIO';
        $after = Facts::fromPlan($row);
        self::assertSame($before['benefits_communicable'], $after['benefits_communicable']);
        self::assertNotSame($before['source_hash'], $after['source_hash']);
        self::assertSame(65000.0, $row['price']);
    }

    public function test_conflicting_manual_conditions_cannot_reintroduce_a_quarantined_claim(): void
    {
        $row = $this->plan(['conditions' => ['15 entradas durante la vigencia del plan', 'Acceso ilimitado al gimnasio']]);
        $facts = Facts::fromPlan($row);
        self::assertSame($row['conditions'], array_column($facts['conditions_raw'], 'text'));
        self::assertSame(['15 entradas durante la vigencia del plan'], array_column($facts['conditions'], 'text'));
        self::assertSame(['Acceso ilimitado al gimnasio'], array_column($facts['quarantined_conditions'], 'text'));
        self::assertSame('conflict', $facts['quarantined_conditions'][0]['status']);
        $issues = array_values(array_filter($facts['conflicts'], static fn (array $issue): bool => isset($issue['source_condition_ref'])));
        self::assertCount(1, $issues);
        self::assertSame('plan:3:condition:'.hash('sha256', 'Acceso ilimitado al gimnasio'), $issues[0]['source_condition_ref']);
    }

    public function test_unknown_manual_condition_does_not_remove_a_coherent_generated_entry_limit(): void
    {
        $row = $this->plan(['conditions_available' => false]);
        $facts = Facts::fromPlan($row);
        self::assertSame(['15 entradas durante la vigencia del plan'], array_column($facts['conditions'], 'text'));
        self::assertSame([], $facts['quarantined_conditions']);
    }

    public function test_nonasserted_manual_limit_conditions_are_unresolved_without_becoming_model_facts(): void
    {
        foreach (['«Acceso ilimitado al gimnasio»', '¿Acceso ilimitado al gimnasio?', 'Si tuviera acceso ilimitado al gimnasio'] as $condition) {
            $facts = Facts::fromPlan($this->plan(['conditions' => [$condition]], ['access_mode' => 'unlimited']));
            self::assertSame([$condition], array_column($facts['conditions_raw'], 'text'));
            self::assertSame([], $facts['conditions']);
            self::assertSame('unresolved', $facts['quarantined_conditions'][0]['status']);
            self::assertSame([], $facts['conflicts']);
        }
    }

    public function test_unicode_and_stable_refs_are_preserved_without_normalizing_the_original(): void
    {
        $text = 'Valoración inicial 🏋️ y asesoría';
        $row = $this->plan(['benefits' => [$text]]);
        $facts = Facts::fromPlan($row);
        self::assertSame([['ref' => 'plan:3:benefit:'.hash('sha256', $text), 'text' => $text]], $facts['benefits_communicable']);
        self::assertSame($facts['source_hash'], Facts::fromPlan(array_reverse($row, true))['source_hash']);
        self::assertNotSame($facts['source_hash'], Facts::fromPlan(array_replace($row, ['price' => 65001.0]))['source_hash']);
        self::assertArrayNotHasKey('price', $facts);
        self::assertArrayNotHasKey('price', $facts['limits']);
    }

    public function test_operational_fallback_is_not_a_marketing_permission(): void
    {
        $row = $this->plan(['conditions' => []], ['access_mode' => 'entries', 'entry_credits' => 0]);
        $facts = Facts::fromPlan($row);
        self::assertSame(PlanAccessRules::MODE_UNLIMITED, $facts['limits']['access']['mode']);
        self::assertNull($facts['limits']['access']['entries']);
        self::assertFalse($facts['limits']['available']);
        self::assertCount(1, $facts['quarantined_benefits']);
        self::assertSame('unresolved', $facts['quarantined_benefits'][0]['status']);
        self::assertSame([], $facts['conflicts']);
    }
}
