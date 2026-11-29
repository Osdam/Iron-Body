<?php

namespace Tests\Unit\Marketing\Ultron;

use App\Models\Plan;
use App\Services\Marketing\Ultron\UltronCommercialCatalog as C;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UltronCommercialCatalogTest extends TestCase
{
    private static function plan(array $changes = []): Plan
    {
        return (new Plan)->setDateFormat('Y-m-d H:i:s')->forceFill(array_replace([
            'id' => 3, 'name' => 'Oferta de prueba', 'price' => 65000, 'duration_days' => 30,
            'active' => true, 'sellable' => true, 'archived_at' => null, 'benefits' => '["Beneficio autorizado"]',
            'is_recommended' => false, 'sort_order' => 0, 'features' => [],
        ], $changes));
    }

    public static function benefits(): array
    {
        return [
            'one JSON layer' => ['["Uno","Dos"]', ['Uno', 'Dos'], true],
            'two JSON layers' => [json_encode('["Uno","Dos"]'), ['Uno', 'Dos'], true],
            'legacy lines' => ["Uno\nDos, Tres", ['Uno', 'Dos', 'Tres'], true],
            'empty' => [null, [], true],
            'unicode whitespace and duplicates' => [['Clases 🏋️', ' Clases 🏋️ ', "Horario\nconfirmado"], ['Clases 🏋️', 'Horario confirmado'], true],
            'nested list is not a fact' => ['[["Uno"]]', [], false],
            'object is not a fact' => ['{"admin":"privado"}', [], false],
            'number is not a fact' => ['[123]', [], false],
            'malformed JSON is not split into fragments' => ['["Uno",', [], false],
            'three JSON layers are refused' => [json_encode(json_encode('["Uno"]')), [], false],
            'marker is not a fact' => ['["Use {{APP_LINKS}}"]', [], false],
            'invalid unicode is not repaired' => [["\xff"], [], false],
            'overlong fact is not truncated' => [[str_repeat('a', 2049)], [], false],
        ];
    }

    #[DataProvider('benefits')]
    public function test_legacy_data_is_normalized_once_without_inventing_facts(mixed $raw, array $expected, bool $available): void
    {
        $plan = self::plan(['benefits' => $raw]);
        $before = $plan->getAttributes();
        $snapshot = C::fromRows([$plan]);
        $this->assertSame($expected, $snapshot['plans'][0]['benefits']);
        $this->assertSame($available, $snapshot['plans'][0]['benefits_available']);
        $this->assertSame($before, $plan->getAttributes(), 'No edit of CRM fields or global Plan decoder.');
    }

    public function test_channels_are_independent_and_restricted_plans_do_not_enter_the_capture(): void
    {
        $snapshot = C::fromRows([
            self::plan(['visible_in_app' => false, 'counter_sellable' => false]),
            self::plan(['id' => 4, 'active' => false]),
            self::plan(['id' => 5, 'sellable' => false, 'counter_sellable' => true]),
            self::plan(['id' => 6, 'archived_at' => '2026-01-01 00:00:00']),
            self::plan(['id' => 7, 'price' => 0]), self::plan(['id' => 8, 'duration_days' => 0]),
        ]);
        $this->assertSame([3], array_column($snapshot['plans'], 'id'));
        $this->assertArrayNotHasKey('visible_in_app', $snapshot['plans'][0]);
        $this->assertArrayNotHasKey('counter_sellable', $snapshot['plans'][0]);
    }

    public function test_value_hash_covers_offered_commercial_data_and_not_administrative_authors(): void
    {
        $base = C::fromRows([self::plan()]);
        foreach ([['price' => 70000], ['benefits' => '["Otro beneficio"]'], ['name' => 'Otro nombre'],
            ['duration_days' => 31], ['restrictions' => 'Solo mañana'], ['active' => false], ['sellable' => false],
            ['features' => ['classes' => true]], ['access_mode' => 'entries', 'entry_credits' => 15]] as $change) {
            $changed = C::fromRows([self::plan($change)]);
            $this->assertSame('catalog_changed', C::mismatch(C::stamp($base), $changed));
        }
        $authors = C::fromRows([self::plan(['commercial_text_by' => 123, 'commercial_sale_by' => 456])]);
        $this->assertSame($base, $authors);
        $this->assertNull(C::mismatch(C::stamp($base), $authors));
        $this->assertSame('catalog_stamp_invalid', C::mismatch(['contract' => C::CONTRACT, 'hash' => str_repeat('x', 64)], $base));
        $this->assertSame('catalog_stamp_invalid', C::mismatch(C::stamp($base) + ['private' => 'never accepted'], $base));
    }

    public function test_prompt_projection_is_minimal_plan_scoped_and_price_free(): void
    {
        $snapshot = C::fromRows([self::plan(['access_mode' => 'entries', 'entry_credits' => 15, 'restrictions' => 'Horario confirmado']),
            self::plan(['id' => 4, 'name' => 'Otra oferta', 'benefits' => '["No pertinente"]'])]);
        $facts = C::forPrompt($snapshot, [3, 999]);
        $this->assertSame([3], array_column($facts['plans'], 'plan_id'));
        $this->assertSame('Beneficio autorizado', $facts['plans'][0]['benefits'][0]['text']);
        $this->assertSame('plan:3:benefit:'.hash('sha256', 'Beneficio autorizado'), $facts['plans'][0]['benefits'][0]['ref']);
        $this->assertSame(['15 entradas durante la vigencia del plan', 'Horario confirmado'], array_column($facts['plans'][0]['conditions'], 'text'));
        foreach (['price', 'original_price', 'commercial_text_by', 'commercial_sale_by', 'active', 'sellable', 'archived_at'] as $key) {
            $this->assertArrayNotHasKey($key, $facts['plans'][0]);
        }
        $this->assertSame($snapshot['hash'], $facts['catalog_hash']);
        $this->assertTrue($facts['plans'][0]['conditions_available']);
        $this->assertSame([], C::forPrompt($snapshot, [])['plans']);
        $other = C::forPrompt($snapshot, [4]);
        $this->assertNotSame($facts['plans'][0]['benefits'][0]['ref'], $other['plans'][0]['benefits'][0]['ref']);
    }

    public function test_an_unreadable_restriction_is_not_shortened_into_an_authorized_condition(): void
    {
        $snapshot = C::fromRows([self::plan(['restrictions' => str_repeat('x', 2049)])]);
        $facts = C::forPrompt($snapshot, [3]);
        $this->assertFalse($facts['plans'][0]['conditions_available']);
        $this->assertSame([], $facts['plans'][0]['conditions']);
        $this->assertNull($snapshot['plans'][0]['restrictions']);
    }

    public function test_only_eligible_offered_named_or_resolved_plan_references_are_relevant(): void
    {
        $snapshot = C::fromRows([self::plan(), self::plan(['id' => 4, 'name' => 'Oferta detallada'])]);
        $this->assertSame([4], C::relevantIds($snapshot, [], '¿Qué incluye ese?', ['plan_id' => 4]));
        $this->assertSame([3, 4], C::relevantIds($snapshot, [3, 99], '¿Qué incluye Oferta detallada?', ['plan_id' => 999]));
        $this->assertSame([], C::relevantIds($snapshot, [], 'Hola', ['plan_id' => 999]));
    }

    public function test_order_is_deterministic_and_default_monthly_keeps_its_own_priority(): void
    {
        $rows = [self::plan(['id' => 4, 'sort_order' => 1]), self::plan(['id' => 3, 'sort_order' => 1]),
            self::plan(['id' => 8, 'sort_order' => 10, 'is_recommended' => true])];
        $a = C::fromRows($rows);
        $this->assertSame($a, C::fromRows(array_reverse($rows)));
        $this->assertSame([8, 3, 4], array_column($a['plans'], 'id'));
        $this->assertSame(3, C::defaultPlanId($a));
        foreach ([[], ['m' => 'legacy', 'o' => 1, 'k' => 9], ['m' => 'studio', 'o' => 1, 'k' => 8],
            ['m' => 'studio', 'o' => 1, 'k' => '9']] as $sp) {
            $this->assertFalse(C::enabled($sp));
        }
        $this->assertTrue(C::enabled(['m' => 'studio', 'o' => 1, 'k' => 9]));
    }
}
