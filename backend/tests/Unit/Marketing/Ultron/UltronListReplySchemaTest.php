<?php

namespace Tests\Unit\Marketing\Ultron;

use App\Services\Marketing\Ultron\UltronListReplySchema as Schema;
use App\Services\UltronStudio\StudioLabPrompts;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Pure tests: no Laravel bootstrap, database, network or model client. */
final class UltronListReplySchemaTest extends TestCase
{
    private static function payload(int $budget = 245): array
    {
        $limit = $budget < 320 ? 320 : 480;
        $appBudget = max(0, $budget - 46);

        return ['commercial_turn_policy' => ['plans_overview' => [
            'plans' => [['plan_id' => 3], ['plan_id' => 4]],
            'render_contract' => [
                'contract' => 'ultron-list-turn/1', 'slot' => '{{LISTA_DE_PLANES}}', 'placement' => 'explicit_slot',
                'final_limit' => $limit, 'list_chars' => $limit - $budget, 'prose_budget' => $budget,
                'slot_chars' => 19, 'raw_draft_limit' => $budget + 19, 'separator_chars' => 0,
                'app_links_reserved_chars' => 46, 'app_links_fits' => $budget >= 46,
                'prose_budget_with_app_links' => $appBudget, 'app_links_slot' => '{{APP_LINKS}}',
                'app_links_slot_chars' => 13, 'raw_draft_limit_with_app_links' => $appBudget + 32,
            ],
        ]]];
    }

    private static function conforms(array $schema, string $raw): bool
    {
        return StudioLabPrompts::conforms($schema, $raw);
    }

    public static function budgets(): array
    {
        return array_map(static fn ($budget) => [$budget], [0, 1, 45, 46, 47, 48, 245, 319, 320, 430, 479]);
    }

    #[DataProvider('budgets')]
    public function test_every_budget_extreme_uses_one_combined_raw_length(int $budget): void
    {
        $schema = Schema::schema(self::payload($budget));
        foreach (array_unique([0, min(1, $budget), intdiv($budget, 2), max(0, $budget - 1), $budget]) as $prefix) {
            $raw = str_repeat('a', $prefix).'{{LISTA_DE_PLANES}}'.str_repeat('b', $budget - $prefix);
            $this->assertTrue(self::conforms($schema, $raw));
            $this->assertFalse(self::conforms($schema, $raw.'x'));
        }
        if ($budget < 46) {
            $this->assertArrayNotHasKey('anyOf', $schema);
            $this->assertSame($budget + 19, $schema['maxLength']);
            $this->assertFalse(self::conforms($schema, '{{LISTA_DE_PLANES}}{{APP_LINKS}}'));
        } else {
            $this->assertCount(2, $schema['anyOf']);
            $appRaw = str_repeat('a', $budget - 46).'{{LISTA_DE_PLANES}}{{APP_LINKS}}';
            $this->assertTrue(self::conforms($schema, $appRaw));
            $this->assertFalse(self::conforms($schema, 'x'.$appRaw));
        }
    }

    public function test_optional_schema_is_compact_and_preserves_every_combined_allocation(): void
    {
        $schema = Schema::schema(self::payload());
        $this->assertSame(['anyOf'], array_keys($schema));
        $this->assertSame([264, 231], array_column($schema['anyOf'], 'maxLength'));
        $this->assertLessThan(256, strlen(json_encode($schema, JSON_THROW_ON_ERROR)));
        foreach ($schema['anyOf'] as $branch) {
            $this->assertSame(['type', 'pattern', 'maxLength'], array_keys($branch));
            $this->assertLessThan(64, strlen($branch['pattern']));
            $this->assertSame(1, substr_count($branch['pattern'], 'LISTA_DE_PLANES'));
        }
        foreach ([0, 1, 198, 199, 200, 244, 245, 246] as $prefix) {
            foreach ([0, 1, 45, 46, 47, 198, 199, 200, 244, 245, 246] as $suffix) {
                $raw = str_repeat('a', $prefix).'{{LISTA_DE_PLANES}}'.str_repeat('b', $suffix);
                foreach ([false, true] as $appended) {
                    $candidate = $raw.($appended ? '{{APP_LINKS}}' : '');
                    $this->assertSame($prefix + $suffix <= ($appended ? 199 : 245), self::conforms($schema, $candidate));
                }
            }
        }
    }

    public function test_max_lengths_come_from_the_contract_for_other_supported_profiles(): void
    {
        foreach ([0, 46, 245, 430, 479] as $budget) {
            $payload = self::payload($budget);
            $contract = $payload['commercial_turn_policy']['plans_overview']['render_contract'];
            $schema = Schema::schema($payload);
            $plain = $schema['anyOf'][0] ?? $schema;
            $this->assertSame($contract['raw_draft_limit'], $plain['maxLength']);
            $this->assertSame($budget, $plain['maxLength'] - $contract['slot_chars']);
            if ($budget >= 46) {
                $app = Schema::schema($payload, true);
                $this->assertArrayNotHasKey('anyOf', $app);
                $this->assertSame($contract['raw_draft_limit_with_app_links'], $app['maxLength']);
                $this->assertSame($budget - 46, $app['maxLength'] - $contract['slot_chars'] - $contract['app_links_slot_chars']);
            }
        }
    }

    public function test_simple_patterns_require_exact_unique_markers_without_fixed_list_position(): void
    {
        $schema = Schema::schema(self::payload());
        foreach (['{{LISTA_DE_PLANES}} ¿Quieres visitarnos?', 'Hola. {{LISTA_DE_PLANES}} ¿Qué horario te sirve?', 'Conoce nuestros planes: {{LISTA_DE_PLANES}}'] as $raw) {
            $this->assertTrue(self::conforms($schema, $raw));
        }
        foreach ([
            'sin marcador', '{{LISTA_DE_PLANES}}{{LISTA_DE_PLANES}}', '{{{LISTA_DE_PLANES}}}',
            '{{ LISTA_DE_PLANES }}', '{{lista_de_planes}}', '{{PLAN_PRICE}}{{LISTA_DE_PLANES}}',
            '{{APP_LINKS}}{{LISTA_DE_PLANES}}', '{{LISTA_DE_PLANES}}{{APP_LINKS}}{{APP_LINKS}}',
            '{{LISTA_DE_PLANES}}{{APP_LINKS}} después', '{{LISTA_DE_PLANES}}{otro}',
        ] as $raw) {
            $this->assertFalse(self::conforms($schema, $raw), $raw);
        }
    }

    public function test_unicode_is_not_measured_as_utf8_bytes_or_utf16_units(): void
    {
        $schema = Schema::schema(self::payload());
        $plain = str_repeat('😀', 245).'{{LISTA_DE_PLANES}}';
        $this->assertSame(264, mb_strlen($plain));
        $this->assertGreaterThan(264, strlen($plain));
        $this->assertTrue(self::conforms($schema, $plain));
        $this->assertFalse(self::conforms($schema, '😀'.$plain));
        $app = str_repeat("e\u{0301}", 99).'x{{LISTA_DE_PLANES}}{{APP_LINKS}}';
        $this->assertSame(231, mb_strlen($app));
        $this->assertTrue(self::conforms(Schema::schema(self::payload(), true), $app));
        $this->assertFalse(self::conforms($schema, 'x'.$app));
    }

    public function test_strategy_can_require_app_but_cannot_turn_its_reservation_off(): void
    {
        $payload = self::payload();
        $payload['strategy'] = ['tools_requested' => ['app_links_send']];
        $schema = Schema::schema($payload, false);
        $this->assertFalse(self::conforms($schema, '{{LISTA_DE_PLANES}}'));
        $this->assertTrue(self::conforms($schema, str_repeat('a', 199).'{{LISTA_DE_PLANES}}{{APP_LINKS}}'));
        $this->assertFalse(self::conforms($schema, str_repeat('a', 200).'{{LISTA_DE_PLANES}}{{APP_LINKS}}'));

        $this->expectException(InvalidArgumentException::class);
        Schema::schema(self::payload(45), true);
    }

    public static function invalidPayloads(): array
    {
        $invalid = self::payload();
        $invalid['commercial_turn_policy']['plans_overview']['render_contract']['prose_budget']++;

        $cases = [
            'missing rendering contract' => [[]],
            'inconsistent rendering budget' => [$invalid],
            'null strategy' => [self::payload() + ['strategy' => null]],
            'null tools' => [self::payload() + ['strategy' => ['tools_requested' => null]]],
            'object tools' => [self::payload() + ['strategy' => ['tools_requested' => ['action' => 'app_links_send']]]],
            'non-string tool' => [self::payload() + ['strategy' => ['tools_requested' => [1]]]],
            'non-string tool with requested APP' => [self::payload() + ['strategy' => ['tools_requested' => ['app_links_send', 1]]]],
            'non-empty strategy list' => [self::payload() + ['strategy' => ['app_links_send']]],
            'boolean strategy' => [self::payload() + ['strategy' => false]],
        ];
        foreach ($cases as $name => $arguments) {
            $cases[$name.' (required APP)'] = [$arguments[0], true];
        }

        return $cases;
    }

    #[DataProvider('invalidPayloads')]
    public function test_malformed_contract_or_strategy_never_silently_selects_a_looser_schema(array $payload, bool $requireApp = false): void
    {
        $this->expectException(InvalidArgumentException::class);
        Schema::schema($payload, $requireApp);
    }

    public function test_javascript_and_php_both_reject_malformed_contracts_and_required_app_without_room(): void
    {
        $cases = array_values(array_map(static fn (array $args): array => [$args[0], $args[1] ?? false], self::invalidPayloads()));
        $cases[] = [self::payload(45), true];
        $script = 'const factory = '.Schema::javascript().'; const cases = '.json_encode($cases, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).';'
            .'process.stdout.write(JSON.stringify(cases.map(([p,r]) => {try {factory(p,r);return false;} catch {return true;}})));';
        $process = new Process(['node', '-e', $script]);
        $process->mustRun();
        $this->assertSame(array_fill(0, count($cases), true), json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_javascript_factory_matches_php_for_extreme_budgets_and_app_modes(): void
    {
        $payloads = [];
        foreach ([0, 1, 45, 46, 47, 245, 430, 479] as $budget) {
            $payloads[] = [self::payload($budget), false];
            if ($budget >= 46) {
                $payloads[] = [self::payload($budget), true];
            }
        }
        $strategy = self::payload();
        $strategy['strategy'] = ['tools_requested' => ['app_links_send']];
        $payloads[] = [$strategy, false];
        $script = 'const factory = '.Schema::javascript().'; const cases = '.json_encode($payloads, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).';'
            .'process.stdout.write(JSON.stringify(cases.map(([p,r]) => {const value=factory(p,r);for (const branch of value.anyOf||[value]) new RegExp(branch.pattern,"u");return value;})));';
        $process = new Process(['node', '-e', $script]);
        $process->mustRun();
        $actual = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(array_map(static fn ($entry) => Schema::schema(...$entry), $payloads), $actual);
    }
}
