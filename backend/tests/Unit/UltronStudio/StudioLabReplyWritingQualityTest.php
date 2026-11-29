<?php

namespace Tests\Unit\UltronStudio;

use App\Models\Plan;
use App\Services\Marketing\MobileAppCatalog;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\UltronDraftDefects;
use App\Services\Marketing\Ultron\UltronDraftPlaceholders;
use App\Services\Marketing\Ultron\UltronListReplySchema;
use App\Services\Marketing\Ultron\UltronListTurnContract;
use App\Services\Marketing\Ultron\UltronPlansOverview;
use App\Services\Marketing\Ultron\UltronReplyFitter;
use App\Services\UltronStudio\StudioLabPrompts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Handwritten editorial examples, NOT captured model outputs or runtime templates.
 * They show that the formal contract leaves room for useful, natural prose and
 * that existing commercial checks still apply. They do not score an LLM, certify
 * persuasion/naturalness, add an acceptance gate or change the historical FAIL.
 * The benefits below are an illustrative test catalogue, not production facts.
 */
class StudioLabReplyWritingQualityTest extends TestCase
{
    private const SP = ['m' => 'studio', 'o' => 1, 'k' => 9, 'n' => 200, 't' => 'profesional'];

    private const IDS = [3, 4, 8];

    public static function handwrittenExamples(): array
    {
        return [
            'direct answer and useful visit invitation' => [
                '¿Qué planes tienen?',
                'Estos son nuestros planes: {{LISTA_DE_PLANES}}. ¿Le gustaría conocer el gimnasio?',
                false,
            ],
            'brief greeting with the list in the middle' => [
                'Hola, ¿qué planes tienen?',
                'Hola, con gusto: {{LISTA_DE_PLANES}}. ¿Qué día le gustaría visitarnos?',
                false,
            ],
            'grounded benefit after answering' => [
                '¿Qué planes tienen y alguno incluye clases grupales?',
                '{{LISTA_DE_PLANES}}. El segundo incluye clases grupales. ¿Le gustaría visitarnos?',
                false,
            ],
            'benefit and requested recommendation without invented prices' => [
                '¿Qué planes tienen y cuál recomienda si quiero clases grupales?',
                'Puede comparar estas opciones: {{LISTA_DE_PLANES}}. Si busca clases grupales, el segundo las incluye. ¿Le gustaría conocerlo?',
                false,
            ],
            'uncertain side question answered honestly' => [
                '¿Qué planes tienen y abren el domingo?',
                '{{LISTA_DE_PLANES}}. No tengo confirmado el horario del domingo. ¿Qué otro día podría visitarnos?',
                false,
            ],
            'explicit app block remains part of the same draft' => [
                '¿Qué planes tienen y dónde descargo la app?',
                'Estas son las opciones: {{LISTA_DE_PLANES}}. Aquí tiene los enlaces de la app. ¿Le gustaría visitarnos? {{APP_LINKS}}',
                true,
            ],
        ];
    }

    #[DataProvider('handwrittenExamples')]
    public function test_contract_admits_handwritten_useful_prose_and_existing_commercial_checks(string $incoming, string $raw, bool $app): void
    {
        $schema = UltronListReplySchema::schema(self::payload($app));
        $original = $raw;
        $this->assertTrue(StudioLabPrompts::conforms($schema, $raw));
        $expanded = self::render($raw);
        $this->assertSame($original, $raw, 'these examples pass without repairing their text');
        $this->assertGreaterThan(0, mb_strlen(str_replace(['{{LISTA_DE_PLANES}}', '{{APP_LINKS}}'], '', $raw)));
        $this->assertLessThanOrEqual(320, UltronReplyFitter::measure($expanded));
        $this->assertSame([], self::defects($raw, $expanded, $incoming, $app));
        $this->assertSame(1, substr_count($raw, '?'), 'each editorial example has one concrete next step, rather than a discovery questionnaire');
        $this->assertStringContainsString('¿', $raw);
        $this->assertStringNotContainsString('COP', $raw, 'the writer does not generate catalogue prices');
        $this->assertStringNotContainsString('http', $raw, 'the writer uses the explicit app marker');
        foreach (self::items() as $item) {
            $this->assertSame(1, substr_count($expanded, $item), 'complete prices and plan order survive the prose');
        }
        $this->assertSame(['text' => $expanded, 'dropped' => 0], UltronReplyFitter::plansListDraft($expanded, 320));
        if ($app) {
            $this->assertStringEndsWith('{{APP_LINKS}}', $raw);
            $this->assertStringContainsString(MobileAppCatalog::linksInline(), $expanded);
            $worst = self::render($raw, MobileAppCatalog::LINKS_ALREADY_SENT);
            $this->assertLessThanOrEqual(320, UltronReplyFitter::measure($worst));
        }
    }

    public function test_formal_length_is_not_a_substitute_for_the_existing_register_and_factuality_checks(): void
    {
        $cases = [
            ['Te cuento: {{LISTA_DE_PLANES}}. ¿Quieres venir?', 'register_tuteo'],
            ['{{LISTA_DE_PLANES}}. El Plan Mensual incluye plan nutricional personalizado.', 'benefit_misattributed'],
        ];
        foreach ($cases as [$raw, $expectedDefect]) {
            $this->assertTrue(StudioLabPrompts::conforms(UltronListReplySchema::schema(self::payload()), $raw));
            $expanded = self::render($raw);
            $this->assertLessThanOrEqual(320, UltronReplyFitter::measure($expanded));
            $this->assertContains($expectedDefect, array_column(self::defects($raw, $expanded, '¿Qué planes tienen?'), 'code'));
        }
    }

    public function test_the_recorded_real_control_keeps_its_original_useful_prose_and_editorial_evidence(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../../fixtures/ultron-studio/pt17-borradores-reales-c9.json'), true, 512, JSON_THROW_ON_ERROR);
        $case = array_values(array_filter($fixture['cases'], static fn (array $case): bool => $case['id'] === 261))[0];
        [$first, $control] = $case['engine']['drafts'];
        $schema = UltronListReplySchema::schema(self::payload());
        $this->assertFalse(StudioLabPrompts::conforms($schema, $first['text']));
        $this->assertSame(402, $first['chars']);
        $this->assertTrue(StudioLabPrompts::conforms($schema, $control['text']));
        $this->assertSame(316, UltronReplyFitter::measure(self::render($control['text'])));
        $this->assertSame(true, $control['check']['pass']);
        $this->assertSame('pass', $control['critic']['verdict']);
        $this->assertStringContainsString('domingos de 8:00 a.m. a 2:00 p.m.', $control['text']);
        $this->assertStringContainsString('¿Desea que le ayude a comparar', $control['text']);
        $this->assertStringContainsString('tono es cálido y sobrio', $control['critic']['notes']);
        $this->assertSame(['FAIL', 0, 0], [$fixture['historical']['result'], $fixture['historical']['validMainFirstDrafts'], $fixture['historical']['validMainFinals']]);
        // The hours and critic's wording are preserved historical evidence,
        // not a claim about present business hours or a fresh model score.
    }

    public function test_marker_only_control_proves_format_but_does_not_measure_generated_writing_quality(): void
    {
        $raw = '{{LISTA_DE_PLANES}}';
        $this->assertTrue(StudioLabPrompts::conforms(UltronListReplySchema::schema(self::payload()), $raw));
        $this->assertSame(75, UltronReplyFitter::measure(self::render($raw)));
        $this->assertSame('', str_replace('{{LISTA_DE_PLANES}}', '', $raw));
        // c9 permits an optional heading and final question: do not turn an
        // absent CTA into a new universal commercial failure. A constrained
        // marker-only compatibility control simply provides no generated prose
        // with which to measure naturalness, usefulness or conversion rates.
        $this->assertSame([], self::defects($raw, self::render($raw), '¿Qué planes tienen?'));
    }

    private static function payload(bool $app = false): array
    {
        return [
            'commercial_turn_policy' => ['plans_overview' => [
                'plans' => array_map(static fn (int $id): array => ['plan_id' => $id], self::IDS),
                'render_contract' => UltronListTurnContract::build(self::SP, self::IDS, self::catalog(), SalesIntents::PRICING_QUESTION),
            ]],
            'strategy' => ['tools_requested' => $app ? [SalesIntents::TOOL_APP_LINKS_SEND] : []],
        ];
    }

    private static function catalog(): array
    {
        return [
            ['id' => 3, 'name' => 'Plan Valera', 'price' => '65000', 'duration_days' => 30, 'benefits' => ['Acceso ilimitado al gimnasio']],
            ['id' => 4, 'name' => 'Plan Mensual', 'price' => '80000', 'duration_days' => 30, 'benefits' => ['Clases grupales', 'Acceso ilimitado al gimnasio']],
            ['id' => 8, 'name' => 'Élite', 'price' => '180000', 'duration_days' => 30, 'benefits' => ['Plan nutricional personalizado']],
        ];
    }

    private static function items(): array
    {
        $items = [];
        foreach (self::catalog() as $entry) {
            $items[$entry['id']] = UltronPlansOverview::item((new Plan)->forceFill($entry));
        }

        return $items;
    }

    private static function render(string $raw, ?string $appReplacement = null): string
    {
        $rendered = UltronPlansOverview::render($raw, self::IDS, self::items(), self::catalog(), true, true);

        return (new UltronDraftPlaceholders)->resolveAppLinks($rendered['text'], $appReplacement ?? MobileAppCatalog::linksInline());
    }

    private static function defects(string $raw, string $expanded, string $incoming, bool $app = false): array
    {
        return UltronDraftDefects::of(
            ['reply_draft' => $raw, 'intent' => SalesIntents::PRICING_QUESTION, 'tools_requested' => $app ? [SalesIntents::TOOL_APP_LINKS_SEND] : []],
            $expanded,
            self::SP,
            self::IDS,
            self::catalog(),
            $incoming,
            self::items(),
        );
    }
}
