<?php

namespace Tests\Unit\UltronStudio;

use App\Models\Plan;
use App\Services\Marketing\MobileAppCatalog;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\Prompts\UltronListTurnPrompts;
use App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler;
use App\Services\Marketing\Ultron\UltronDraftDefects;
use App\Services\Marketing\Ultron\UltronDraftPlaceholders;
use App\Services\Marketing\Ultron\UltronListReplySchema;
use App\Services\Marketing\Ultron\UltronListTurnContract;
use App\Services\Marketing\Ultron\UltronPlansOverview;
use App\Services\Marketing\Ultron\UltronReplyEnding;
use App\Services\Marketing\Ultron\UltronReplyFitter;
use App\Services\UltronStudio\StudioCatalog;
use App\Services\UltronStudio\StudioLabCatalog;
use App\Services\UltronStudio\StudioLabEngineFlow as Flow;
use App\Services\UltronStudio\StudioLabEngineTransport as Transport;
use App\Services\UltronStudio\StudioLabOpenAiClient as Client;
use App\Services\UltronStudio\StudioLabPrompts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Human-labelled editorial examples, not an offline semantic judge.
 * Executable checks exercise the actual technical contract and preserve the
 * original for subsequent model review. Labels do not certify model quality.
 */
final class StudioLabEditorialRefinementTest extends TestCase
{
    private const SP = ['m' => 'studio', 'o' => 1, 'k' => 9, 'n' => 200, 't' => 'profesional'];

    private static function fixture(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../fixtures/ultron-studio/pt17-editorial-cases.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function examples(): array
    {
        $out = [];
        foreach (self::fixture()['cases'] as $example) {
            $out[$example['id']] = [$example];
        }

        return $out;
    }

    private static function payload(array $example): array
    {
        $fixture = self::fixture();

        return ['incoming_text' => $example['incoming'], 'active_plans' => $fixture['catalog'],
            'strategy' => ['tools_requested' => $example['app'] ? [SalesIntents::TOOL_APP_LINKS_SEND] : []],
            'commercial_turn_policy' => ['plans_overview' => [
                'plans' => array_map(static fn (int $id): array => ['plan_id' => $id], $fixture['selectedPlanIds']),
                'render_contract' => UltronListTurnContract::build(self::SP, $fixture['selectedPlanIds'], $fixture['catalog'], SalesIntents::PRICING_QUESTION),
            ]]];
    }

    private static function instructions(string $role): string
    {
        $historical = json_decode(file_get_contents(__DIR__.'/../../fixtures/ultron-studio/pt17-borradores-reales-c9.json'), true, flags: JSON_THROW_ON_ERROR);
        $bundle = UltronPromptCompiler::compile($historical['governed']);

        return UltronListTurnPrompts::select($role, $bundle['roles'][$role], true);
    }

    private static function items(): array
    {
        $out = [];
        foreach (self::fixture()['catalog'] as $entry) {
            $out[$entry['id']] = UltronPlansOverview::item((new Plan)->forceFill($entry));
        }

        return $out;
    }

    private static function render(string $raw): string
    {
        $fixture = self::fixture();
        $render = UltronPlansOverview::render($raw, $fixture['selectedPlanIds'], self::items(), $fixture['catalog'], true, true);

        return (new UltronDraftPlaceholders)->resolveAppLinks($render['text'], MobileAppCatalog::linksInline());
    }

    #[DataProvider('examples')]
    public function test_manual_editorial_examples_keep_the_same_technical_bound_and_original(array $example): void
    {
        $fixture = self::fixture();
        $raw = $example['raw'];
        $payload = self::payload($example);
        $expanded = self::render($raw);
        $this->assertTrue(StudioLabPrompts::conforms(UltronListReplySchema::schema($payload), $raw));
        $this->assertLessThanOrEqual(320, UltronReplyFitter::measure($expanded));
        $this->assertSame(1, substr_count($raw, '{{LISTA_DE_PLANES}}'));
        $this->assertNull(UltronReplyEnding::defect($raw));
        $this->assertSame((int) $example['app'], substr_count($raw, '{{APP_LINKS}}'));
        $this->assertLessThanOrEqual(1, substr_count($raw, '?'));
        $position = -1;
        foreach (self::items() as $item) {
            $this->assertSame(1, substr_count($expanded, $item));
            $next = mb_strpos($expanded, $item);
            $this->assertGreaterThan($position, $next);
            $position = $next;
        }
        $this->assertSame([], UltronDraftDefects::of(
            ['reply_draft' => $raw, 'intent' => SalesIntents::PRICING_QUESTION, 'tools_requested' => $payload['strategy']['tools_requested']],
            $expanded, self::SP, $fixture['selectedPlanIds'], $fixture['catalog'], $example['incoming'], self::items(),
        ), 'A manual editorial FAIL does not invent a new deterministic gate.');
        $this->assertSame(['text' => $expanded, 'dropped' => 0], UltronReplyFitter::plansListDraft($expanded, 320));
        if ($example['app']) {
            $this->assertStringContainsString(MobileAppCatalog::linksInline(), $expanded);
            $this->assertStringNotContainsString('https://', $raw, 'URLs remain supplied by the explicit app slot.');
            $this->assertGreaterThan(UltronReplyFitter::measure($expanded), mb_strlen($expanded), 'The unchanged commercial counter excludes URLs.');
        }
        $this->assertSame($example['raw'], $raw);
    }

    #[DataProvider('examples')]
    public function test_first_and_retries_and_judge_receive_original_examples_without_editorial_repair(array $example): void
    {
        $raw = $example['raw'];
        $output = ['reply_draft' => $raw, 'uses_price_placeholder' => true,
            'questions_asked' => substr_count($raw, '?'), 'plans_mentioned' => 3];
        foreach (Flow::COMPOSERS as $node) {
            $role = Flow::NODES[$node]['role'];
            $request = Transport::forExecution($node, self::instructions($role), Flow::encode(self::payload($example)));
            $reply = ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [[
                'type' => 'output_text', 'text' => json_encode($output, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]]]], 'usage' => ['input_tokens' => 100, 'output_tokens' => 20]];
            $classified = Client::classify(200, $reply, $request['text']['format']['schema']);
            $this->assertNull($classified['class']);
            $this->assertSame($raw, $classified['output']['reply_draft']);
            $this->assertStringContainsString('No anuncies secciones', $request['instructions']);
            $this->assertTrue($request['text']['format']['strict']);
        }
        $target = ['engine' => ['compiler' => 9, 'generationProfile' => Transport::BOUNDED_LIST_TURN], 'configs' => StudioCatalog::baseline()['configs']];
        $expanded = self::render($raw);
        $scenario = StudioLabCatalog::byCode('C-02');
        $judgeInput = json_decode(StudioLabPrompts::engineJudgeInput($target, $scenario, $raw, [
            'candidate_rendered' => $expanded,
            'prediction' => ['origin' => 'model', 'codes' => [], 'chars' => UltronReplyFitter::measure($expanded), 'cap' => 320, 'withinCap' => true, 'trimmed' => false],
        ]), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($raw, $judgeInput['borrador_modelo']);
        $this->assertSame($expanded, $judgeInput['respuesta']);
        $this->assertFalse($judgeInput['observacion_servidor']['trimmed']);
        $this->assertArrayNotHasKey('expectedEditorialReview', $judgeInput, 'Human labels never become an instruction to the model judge.');
        $this->assertSame(['criteria' => ['c1', 'c2', 'c3'], 'rules' => []], StudioLabPrompts::judgeTargets(json_encode($judgeInput, JSON_THROW_ON_ERROR)), 'Do not add or relax scenario acceptance criteria.');
    }

    public function test_the_matrix_explicitly_distinguishes_human_labels_from_executed_checks(): void
    {
        $fixture = self::fixture();
        $this->assertFalse($fixture['annotationsAreModelResults']);
        $this->assertFalse($fixture['commercialAcceptanceCertified']);
        $this->assertCount(9, array_filter($fixture['cases'], fn ($c) => $c['expectedEditorialReview'] === 'PASS'));
        $this->assertCount(5, array_filter($fixture['cases'], fn ($c) => $c['expectedEditorialReview'] === 'FAIL'));
        $byId = array_column($fixture['cases'], null, 'id');
        $real = $byId['recorded_failed_probe'];
        $this->assertSame('recorded_model_response', $real['source']);
        $this->assertSame($real['rawSha256'], hash('sha256', $real['raw']));
        $this->assertSame(254, mb_strlen($real['raw']));
        $this->assertSame(310, UltronReplyFitter::measure(self::render($real['raw'])));
        $this->assertSame(235, mb_strlen(str_replace('{{LISTA_DE_PLANES}}', '', $real['raw'])));
        $this->assertSame('req_74a11ef6751c4982aaccd0654cf38b4b', $real['sourceRequestId']);
        $this->assertSame('14bdecb99711b2d175d1f2ca0a5fdf793b4d6f90f182cee6bb674b02c29595cf', $real['sourcePayloadSha256']);
        $this->assertSame(0, substr_count($byId['direct']['raw'], '?'));
        $this->assertFalse(str_ends_with($byId['direct']['raw'], '.'));
        $this->assertStringContainsString('Beneficios', $byId['developed_benefits_heading']['raw'], 'A developed benefit heading is not prohibited by its wording.');
        $facts = array_merge(...array_column($fixture['catalog'], 'benefits'));
        foreach ($fixture['cases'] as $example) {
            $this->assertNotSame('', $example['editorialRationale']);
            foreach ($example['groundedFacts'] ?? [] as $fact) {
                $this->assertContains($fact, $facts);
                $this->assertStringContainsString(mb_strtolower($fact), mb_strtolower($example['raw']));
            }
        }
    }

    public function test_a_header_may_describe_the_duration_actually_developed_by_the_official_list(): void
    {
        $fixture = self::fixture();
        $catalog = $fixture['catalog'];
        $catalog[1] = array_replace($catalog[1], ['name' => 'Plan Semana', 'price' => '45000', 'duration_days' => 7]);
        $items = [];
        foreach ($catalog as $entry) {
            $items[$entry['id']] = UltronPlansOverview::item((new Plan)->forceFill($entry));
        }
        // A manually reviewed positive example, not an automated semantic score.
        $raw = 'Opciones, precios y duración: {{LISTA_DE_PLANES}}';
        $payload = self::payload(['incoming' => '¿Qué planes tienen y cuánto dura el semanal?', 'app' => false]);
        $payload['active_plans'] = $catalog;
        $payload['commercial_turn_policy']['plans_overview']['render_contract'] = UltronListTurnContract::build(self::SP, $fixture['selectedPlanIds'], $catalog, SalesIntents::PRICING_QUESTION);
        $render = UltronPlansOverview::render($raw, $fixture['selectedPlanIds'], $items, $catalog, true, true);
        $this->assertTrue(StudioLabPrompts::conforms(UltronListReplySchema::schema($payload), $raw));
        $this->assertStringContainsString('7 días', $render['text']);
        $this->assertStringContainsString($items[4], $render['text']);
        $this->assertLessThanOrEqual(320, UltronReplyFitter::measure($render['text']));
        $this->assertSame([], UltronDraftDefects::of(
            ['reply_draft' => $raw, 'intent' => SalesIntents::PRICING_QUESTION, 'tools_requested' => []],
            $render['text'], self::SP, $fixture['selectedPlanIds'], $catalog, $payload['incoming_text'], $items,
        ));
    }

    public function test_critic_and_judge_review_missing_content_without_banning_requested_detail(): void
    {
        $payload = self::payload(self::fixture()['cases'][0]);
        foreach (['critic', 'critic_retry'] as $role) {
            $instructions = UltronListTurnPrompts::forExecution($role, self::instructions($role), $payload);
            $this->assertStringContainsString('Anunciar secciones', $instructions);
            $this->assertStringContainsString('fail por relevance', $instructions);
            $this->assertStringContainsString('sin inventar un hard_fail', $instructions);
            $this->assertStringContainsString('si el contenido sí está desarrollado', $instructions);
            $this->assertStringContainsString('detalles pedidos y sustentados no son relleno', $instructions);
        }
        $target = ['engine' => ['compiler' => 9, 'generationProfile' => Transport::BOUNDED_LIST_TURN]];
        $judge = StudioLabPrompts::engineJudgeInstructions($target);
        foreach (['criterios aplicables recibidos', 'sin atribuir beneficios especificos inventados si no los hay', 'no los penalices ni exijas omitirlos', 'No uses una lista de palabras prohibidas'] as $principle) {
            $this->assertStringContainsString($principle, $judge);
        }
    }
}
