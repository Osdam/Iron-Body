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
use App\Services\UltronStudio\StudioLabEngineTransport;
use App\Services\UltronStudio\StudioLabPrompts;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Pure offline replay: no Laravel bootstrap, database, queue or model client.
 * Rejecting a recorded draft never changes its original commercial result.
 */
class StudioLabEngineBoundedC9CorpusTest extends TestCase
{
    private const FIXTURE = __DIR__.'/../../fixtures/ultron-studio/pt17-borradores-reales-c9.json';

    public function test_original_texts_and_the_terminated_measurement_remain_a_failure(): void
    {
        $fixture = self::fixture();
        $this->assertSame('7dd6d8506ecbdcf03d22b9431dd6f83736f28ca8075b3a386e820ea287fb420d', $fixture['sourceSha256']);
        $this->assertSame('0704ac346618abd6610b3dea1be621f04dda57ddb079effe0d7e41c854dfc3a2', $fixture['measurementSealSha256']);
        $texts = array_map(static fn (array $case): array => array_column($case['engine']['drafts'], 'text'), $fixture['cases']);
        $this->assertSame('3a82749da268a52fae10451c488cdcd53407ccd7fcf20ede2e108f6a6e46ec12', $fixture['textsSha256']);
        $this->assertSame($fixture['textsSha256'], hash('sha256', json_encode($texts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
        $this->assertSame('e4d93609439158b2be22aab7d6d88b2e4865818e52448ad2c3293702c5855aaf', $fixture['casesSha256']);
        $this->assertSame($fixture['casesSha256'], hash('sha256', json_encode($fixture['cases'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), 'checks, critics and final predictions are also historical evidence');
        $this->assertSame(range(244, 261), array_column($fixture['cases'], 'id'));
        $this->assertSame(['FAIL', 'TERMINATED_BY_USER', 25, 18, 53, 20, 15, 0, 0, 3, 1, [7, 8, 9]], array_values(array_intersect_key($fixture['historical'], array_flip([
            'result', 'measurementState', 'plannedCases', 'executedCases', 'rawDrafts', 'plannedMainDenominator',
            'executedMainCases', 'validMainFirstDrafts', 'validMainFinals', 'executedControls', 'validControlFinals', 'cancelledBatchPositions',
        ]))));

        $mainFirst = $mainFinal = $controlFinal = $fallbacks = $drafts = 0;
        foreach ($fixture['cases'] as $case) {
            $engine = $case['engine'];
            $main = $case['scenarioCode'] !== 'E-006';
            $mainFirst += $main && $engine['drafts'][0]['check']['pass'] === true ? 1 : 0;
            $mainFinal += $main && $engine['final']['origin'] === 'model' ? 1 : 0;
            $controlFinal += ! $main && $engine['final']['origin'] === 'model' ? 1 : 0;
            $fallbacks += $engine['final']['origin'] === 'fallback' ? 1 : 0;
            $this->assertFalse($engine['final']['trimmed'], 'no recorded truncation is relabelled as a success');
            foreach ($engine['drafts'] as $draft) {
                $drafts++;
                $this->assertSame(1, substr_count($draft['text'], '{{LISTA_DE_PLANES}}'));
            }
        }
        $this->assertSame([0, 0, 1, 17, 53], [$mainFirst, $mainFinal, $controlFinal, $fallbacks, $drafts]);
    }

    public function test_all_53_original_rendered_lengths_and_prices_are_reproduced_without_repairs(): void
    {
        $fixture = self::fixture();
        $this->assertSame($fixture['renderContract'], self::contract($fixture['catalog']));
        $this->assertSame('Plan Valera ($65.000 COP); Plan Mensual ($80.000 COP); Élite ($180.000 COP)', self::officialList($fixture['catalog']));
        $this->assertSame([75, 245, 19, 264, 46, 199], [
            $fixture['renderContract']['list_chars'], $fixture['renderContract']['prose_budget'], $fixture['renderContract']['slot_chars'],
            $fixture['renderContract']['raw_draft_limit'], $fixture['renderContract']['app_links_reserved_chars'], $fixture['renderContract']['prose_budget_with_app_links'],
        ]);
        $links = 'Android: '.$fixture['appLinks']['android'].' · iPhone: '.$fixture['appLinks']['ios'].' · Web: '.$fixture['appLinks']['web'];
        $this->assertSame(MobileAppCatalog::linksInline(), $links);
        $this->assertSame([190, 28, 46], [mb_strlen($links), UltronReplyFitter::measure($links), UltronReplyFitter::measure(MobileAppCatalog::LINKS_ALREADY_SENT)]);

        $within = $appCount = 0;
        foreach (self::drafts() as $row) {
            $raw = $row['draft']['text'];
            $before = $raw;
            $rendered = self::render($raw);
            $this->assertSame($row['draft']['chars'], UltronReplyFitter::measure($rendered), $row['label']);
            $this->assertSame($before, $raw, 'the captured original is never rewritten');
            $prose = str_replace(['{{LISTA_DE_PLANES}}', '{{APP_LINKS}}'], '', $raw);
            $app = str_contains($raw, '{{APP_LINKS}}');
            $appCount += $app ? 1 : 0;
            $this->assertSame(mb_strlen($prose) + 75 + ($app ? 28 : 0), UltronReplyFitter::measure($rendered), $row['label']);
            $this->assertSame(UltronReplyFitter::measure($rendered) + ($app ? 162 : 0), mb_strlen($rendered), $row['label']);
            $within += UltronReplyFitter::measure($rendered) <= 320 ? 1 : 0;
        }
        $this->assertSame([1, 3], [$within, $appCount]);
    }

    public function test_bounded_schema_rejects_52_long_originals_and_preserves_the_genuine_316_control(): void
    {
        $schema = UltronListReplySchema::schema(self::payload());
        $accepted = [];
        foreach (self::drafts() as $row) {
            $raw = $row['draft']['text'];
            $this->assertTrue(StudioLabPrompts::conforms(['type' => 'string', 'pattern' => StudioLabEngineTransport::REPLY_PATTERN], $raw), 'the historical c9 grammar remains unchanged: '.$row['label']);
            $match = self::conformsRaw($schema, $raw);
            $this->assertSame($row['draft']['chars'] <= 320, $match, $row['label']);
            if ($match) {
                $accepted[] = $row['label'];
                $this->assertSame(316, UltronReplyFitter::measure(self::render($raw)));
                $this->assertSame(260, mb_strlen($raw));
            }
        }
        $this->assertSame(['261/2'], $accepted, 'this is preserved output, not a new generated response or a changed acceptance result');
    }

    public function test_every_split_shares_one_prose_budget_including_optional_app(): void
    {
        $payload = self::payload();
        $contract = $payload['commercial_turn_policy']['plans_overview']['render_contract'];
        foreach ([false, true] as $app) {
            $budget = $contract[$app ? 'prose_budget_with_app_links' : 'prose_budget'];
            $schema = UltronListReplySchema::schema($payload, $app);
            for ($prefix = 0; $prefix <= $budget; $prefix++) {
                $raw = str_repeat('ñ', $prefix).'{{LISTA_DE_PLANES}}'.str_repeat('a', $budget - $prefix).($app ? '{{APP_LINKS}}' : '');
                $this->assertTrue(self::conformsRaw($schema, $raw), 'combined boundary split '.$prefix.' app='.(int) $app);
                $this->assertSame(320, UltronReplyFitter::measure(self::render($raw, $app ? MobileAppCatalog::LINKS_ALREADY_SENT : null)));
                $this->assertLessThanOrEqual(320, UltronReplyFitter::measure(self::render($raw)));
                $over = 'a'.$raw;
                $this->assertFalse(self::conformsRaw($schema, $over), 'one excess prose character must fail even when each side is short');
            }
        }
        $raw = str_repeat('a', 180).'{{LISTA_DE_PLANES}}'.str_repeat('b', 100);
        $this->assertFalse(self::conformsRaw(UltronListReplySchema::schema($payload), $raw), 'independent quotas of 245 on both sides are not sufficient');
        $this->assertSame(355, UltronReplyFitter::measure(self::render($raw)));
        $this->assertFalse(self::conformsRaw(UltronListReplySchema::schema($payload, true), '{{LISTA_DE_PLANES}}'), 'required app output cannot omit its explicit marker');
    }

    public function test_compact_factory_and_codepoint_measure_match_javascript_for_real_and_boundary_inputs(): void
    {
        $payload = self::payload();
        $samples = self::samples();
        $php = [];
        foreach ([false, true] as $required) {
            $schema = UltronListReplySchema::schema($payload, $required);
            $php[] = ['schema' => $schema, 'matches' => array_map(static fn (array $sample): bool => self::conformsRaw($schema, $sample['raw']), $samples)];
        }
        $script = 'const fs=require("fs");const input=JSON.parse(fs.readFileSync(0,"utf8"));const build='.UltronListReplySchema::javascript().';'
            .'const conforms=(schema,raw)=>schema.anyOf?schema.anyOf.some(branch=>conforms(branch,raw)):Array.from(raw).length<=schema.maxLength&&new RegExp(schema.pattern,"u").test(raw);'
            .'const results=[false,true].map(required=>{const schema=build(input.payload,required);return{schema,matches:input.samples.map(s=>conforms(schema,s.raw))};});'
            .'const measures=input.samples.map(s=>Array.from(s.rendered.replace(/https?:\/\/\\S+/gu,"")).length);'
            .'process.stdout.write(JSON.stringify({results,measures}));';
        $process = new Process(['node', '-e', $script]);
        $process->setInput(json_encode(['payload' => $payload, 'samples' => $samples], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process->setTimeout(30);
        $process->mustRun();
        $js = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($php, $js['results'], 'factory bytes and complete matching semantics, not only two separately written counters');
        $this->assertSame(array_column($samples, 'measured'), $js['measures']);
        foreach ($samples as $i => $sample) {
            $this->assertSame($sample['expected'], $php[0]['matches'][$i], $sample['label']);
            if ($php[0]['matches'][$i]) {
                $this->assertLessThanOrEqual(320, $sample['measured'], $sample['label']);
            }
        }
    }

    public function test_an_app_tool_reserves_its_block_even_when_the_caller_does_not_force_it(): void
    {
        $payload = self::payload();
        $payload['strategy'] = ['tools_requested' => [SalesIntents::TOOL_APP_LINKS_SEND]];
        $schema = UltronListReplySchema::schema($payload);
        $this->assertFalse(self::conformsRaw($schema, str_repeat('a', 245).'{{LISTA_DE_PLANES}}'), 'a draft that already consumes 320 cannot acquire an unbudgeted app block afterward');
        $this->assertFalse(self::conformsRaw($schema, '{{LISTA_DE_PLANES}}'), 'the model must emit the app marker explicitly when the tool requires it');
        $raw = str_repeat('a', 199).'{{LISTA_DE_PLANES}}{{APP_LINKS}}';
        $this->assertTrue(self::conformsRaw($schema, $raw));
        $this->assertSame(320, UltronReplyFitter::measure(self::render($raw, MobileAppCatalog::LINKS_ALREADY_SENT)));
        $this->assertFalse(self::conformsRaw($schema, 'a'.$raw));
        $this->assertSame($schema, UltronListReplySchema::schema($payload, true));
    }

    public function test_max_length_counts_decoded_raw_characters_not_json_bytes_or_url_stripped_length(): void
    {
        $payload = self::payload();
        $schema = UltronListReplySchema::schema($payload);
        $prose = "Información \"clara\" \\ 👩🏽‍💻\r\nhttps://example.invalid/consulta?x=uno&y=dos ";
        $prose .= str_repeat('ñ', 245 - mb_strlen($prose));
        $raw = $prose.'{{LISTA_DE_PLANES}}';
        $this->assertSame(264, mb_strlen($raw));
        $this->assertGreaterThan(264, strlen(json_encode($raw, JSON_THROW_ON_ERROR)));
        $this->assertTrue(self::conformsRaw($schema, $raw));
        $this->assertLessThan(320, UltronReplyFitter::measure(self::render($raw)), 'the unchanged commercial counter excludes URL text');
        $this->assertFalse(self::conformsRaw($schema, $raw.'a'), 'URL exclusion does not allow generation to bypass the decoded raw maximum');
        $this->assertLessThan(320, UltronReplyFitter::measure(self::render($raw.'a')));
        // This is a counter test, not permission for model-written URLs:
        // the unchanged business validators still decide URL authorization.
    }

    public function test_a_larger_official_list_never_enables_an_app_block_that_does_not_fit(): void
    {
        $catalog = self::fixture()['catalog'];
        $catalog[0]['name'] .= str_repeat('ñ', 225);
        $payload = self::payload($catalog);
        $contract = $payload['commercial_turn_policy']['plans_overview']['render_contract'];
        $this->assertSame([300, 20, false], [$contract['list_chars'], $contract['prose_budget'], $contract['app_links_fits']]);
        $schema = UltronListReplySchema::schema($payload);
        $raw = '{{LISTA_DE_PLANES}}'.str_repeat('a', 20);
        $this->assertTrue(self::conformsRaw($schema, $raw));
        $this->assertSame(320, UltronReplyFitter::measure(self::render($raw, null, $catalog)));
        $this->assertFalse(self::conformsRaw($schema, $raw.'a'));
        $this->assertFalse(self::conformsRaw($schema, '{{LISTA_DE_PLANES}}{{APP_LINKS}}'));
        $this->expectException(InvalidArgumentException::class);
        UltronListReplySchema::schema($payload, true);
    }

    public function test_render_bound_tracks_changed_catalog_names_without_a_hardcoded_75(): void
    {
        $catalog = self::fixture()['catalog'];
        $catalog[0]['name'] = 'Plan Ágil 🏋️';
        $catalog[1]['name'] = 'Plan {mañana}';
        $catalog[1]['duration_days'] = 7;
        $payload = self::payload($catalog);
        $contract = $payload['commercial_turn_policy']['plans_overview']['render_contract'];
        $this->assertNotSame(75, $contract['list_chars']);
        $this->assertSame(UltronReplyFitter::measure(self::officialList($catalog)), $contract['list_chars']);
        $schema = UltronListReplySchema::schema($payload);
        $raw = '{{LISTA_DE_PLANES}}'.str_repeat('a', $contract['prose_budget']);
        $this->assertTrue(self::conformsRaw($schema, $raw));
        $this->assertSame(320, UltronReplyFitter::measure(self::render($raw, null, $catalog)));
        $this->assertFalse(self::conformsRaw($schema, $raw.'a'));
    }

    public function test_a_catalog_change_after_generation_is_rejected_by_the_existing_backend_without_trimming(): void
    {
        $catalogAtGeneration = self::fixture()['catalog'];
        $payloadAtGeneration = self::payload($catalogAtGeneration);
        $raw = str_repeat('a', 245).'{{LISTA_DE_PLANES}}';
        $this->assertTrue(self::conformsRaw(UltronListReplySchema::schema($payloadAtGeneration), $raw));
        $atGeneration = self::render($raw, null, $catalogAtGeneration);
        $this->assertSame(320, UltronReplyFitter::measure($atGeneration));
        $this->assertSame(['text' => $atGeneration, 'dropped' => 0], UltronReplyFitter::plansListDraft($atGeneration, 320));

        // This models an independent business edit after inference. The
        // output-language guarantee is conditional on its rendering contract;
        // the current catalogue must still be checked by the original Gate.
        $catalogAtCommit = $catalogAtGeneration;
        $catalogAtCommit[0]['name'] .= ' extendido';
        $catalogAtCommit[0]['price'] = 650000;
        $atCommit = self::render($raw, null, $catalogAtCommit);
        $this->assertSame(331, UltronReplyFitter::measure($atCommit));
        $items = [];
        foreach ($catalogAtCommit as $entry) {
            $items[$entry['id']] = UltronPlansOverview::item((new Plan)->forceFill($entry));
        }
        $defects = UltronDraftDefects::of(
            ['reply_draft' => $raw, 'intent' => SalesIntents::PRICING_QUESTION, 'tools_requested' => []],
            $atCommit,
            ['m' => 'studio', 'o' => 1, 'k' => 9, 'n' => 200],
            self::fixture()['selectedPlanIds'],
            $catalogAtCommit,
            '¿Qué planes tienen y cuánto cuesta la mensualidad?',
            $items,
        );
        $this->assertSame(['length_over_cap'], array_column($defects, 'code'));
        $this->assertNull(UltronReplyFitter::plansListDraft($atCommit, 320), 'the existing backend discards the whole oversize candidate, rather than trimming it or treating it as a model success');
        $this->assertSame(str_repeat('a', 245).'{{LISTA_DE_PLANES}}', $raw, 'the model-written draft is never repaired');
        $this->assertFalse(self::conformsRaw(UltronListReplySchema::schema(self::payload($catalogAtCommit)), $raw), 'a later generation must use the newly computed smaller budget');
    }

    public function test_the_formal_bound_preserves_the_configured_480_list_cap_in_other_profiles(): void
    {
        foreach ([200 => 320, 480 => 480] as $publishedCap => $expectedCap) {
            $catalog = self::fixture()['catalog'];
            $payload = self::payload($catalog, $publishedCap);
            $contract = $payload['commercial_turn_policy']['plans_overview']['render_contract'];
            $this->assertSame($expectedCap, $contract['final_limit']);
            $raw = '{{LISTA_DE_PLANES}}'.str_repeat('ñ', $contract['prose_budget']);
            $schema = UltronListReplySchema::schema($payload);
            $this->assertTrue(self::conformsRaw($schema, $raw));
            $rendered = self::render($raw);
            $this->assertSame($expectedCap, UltronReplyFitter::measure($rendered));
            $this->assertSame(['text' => $rendered, 'dropped' => 0], UltronReplyFitter::plansListDraft($rendered, $expectedCap));
            $this->assertFalse(self::conformsRaw($schema, $raw.'a'));
        }
    }

    /** @return list<array{label:string,raw:string,expected:bool,rendered:string,measured:int}> */
    private static function samples(): array
    {
        $samples = [];
        foreach (self::drafts() as $row) {
            $samples[] = ['label' => 'recorded '.$row['label'], 'raw' => $row['draft']['text'], 'expected' => $row['draft']['chars'] <= 320];
        }
        foreach (['a', 'ñ', "e\u{0301}", '👩🏽‍💻', "\r\n", "\u{2028}", "\u{2029}"] as $unit) {
            foreach ([244, 245, 246] as $count) {
                $prose = mb_substr(str_repeat($unit, $count), 0, $count);
                foreach ([0, intdiv($count, 2), $count] as $split) {
                    $raw = mb_substr($prose, 0, $split).'{{LISTA_DE_PLANES}}'.mb_substr($prose, $split);
                    $samples[] = ['label' => 'codepoint boundary '.bin2hex($unit).'/'.$count.'/'.$split, 'raw' => $raw, 'expected' => $count <= 245];
                }
            }
        }
        foreach ([198, 199, 200] as $count) {
            $samples[] = ['label' => 'app prose boundary '.$count, 'raw' => str_repeat('a', $count).'{{LISTA_DE_PLANES}}{{APP_LINKS}}', 'expected' => $count <= 199];
        }
        foreach (["\n", "\r\n", "\n\n", "\u{2028}", "\u{2029}"] as $ending) {
            $samples[] = ['label' => 'terminal boundary '.bin2hex($ending), 'raw' => str_repeat('a', 245).'{{LISTA_DE_PLANES}}'.$ending, 'expected' => false];
        }
        foreach (['sin marcador', '{{LISTA_DE_PLANES}}{{LISTA_DE_PLANES}}', '{{{LISTA_DE_PLANES}}}', '{{ LISTA_DE_PLANES }}', '{{lista_de_planes}}', '{{PLAN_PRICE}}{{LISTA_DE_PLANES}}', '{{LISTA_DE_PLANES}}{{APP_LINKS}}{{APP_LINKS}}'] as $bad) {
            $samples[] = ['label' => 'malformed literal '.$bad, 'raw' => $bad, 'expected' => false];
        }
        foreach ($samples as &$sample) {
            $sample['rendered'] = self::render($sample['raw']);
            $sample['measured'] = UltronReplyFitter::measure($sample['rendered']);
        }
        unset($sample);

        return $samples;
    }

    private static function conformsRaw(array $schema, string $raw): bool
    {
        return StudioLabPrompts::conforms($schema, $raw);
    }

    private static function payload(?array $catalog = null, int $publishedCap = 200): array
    {
        $fixture = self::fixture();

        return ['commercial_turn_policy' => ['plans_overview' => [
            'plans' => array_map(static fn (int $id): array => ['plan_id' => $id], $fixture['selectedPlanIds']),
            'render_contract' => self::contract($catalog ?? $fixture['catalog'], $publishedCap),
        ]]];
    }

    private static function contract(array $catalog, int $publishedCap = 200): array
    {
        return UltronListTurnContract::build(['m' => 'studio', 'o' => 1, 'k' => 9, 'n' => $publishedCap], self::fixture()['selectedPlanIds'], $catalog, SalesIntents::PRICING_QUESTION);
    }

    private static function officialList(array $catalog): string
    {
        $items = [];
        foreach ($catalog as $entry) {
            $items[$entry['id']] = UltronPlansOverview::item((new Plan)->forceFill($entry));
        }

        return UltronPlansOverview::compose(self::fixture()['selectedPlanIds'], $items);
    }

    private static function render(string $raw, ?string $appReplacement = null, ?array $catalog = null): string
    {
        $fixture = self::fixture();
        $catalog ??= $fixture['catalog'];
        $items = [];
        foreach ($catalog as $entry) {
            $items[$entry['id']] = UltronPlansOverview::item((new Plan)->forceFill($entry));
        }
        $rendered = UltronPlansOverview::render($raw, $fixture['selectedPlanIds'], $items, $catalog, true, true)['text'];

        return (new UltronDraftPlaceholders)->resolveAppLinks($rendered, $appReplacement ?? MobileAppCatalog::linksInline());
    }

    /** @return list<array{label:string,draft:array<string,mixed>}> */
    private static function drafts(): array
    {
        $rows = [];
        foreach (self::fixture()['cases'] as $case) {
            foreach ($case['engine']['drafts'] as $draft) {
                $rows[] = ['label' => $case['id'].'/'.$draft['n'], 'draft' => $draft];
            }
        }

        return $rows;
    }

    private static function fixture(): array
    {
        static $fixture;

        return $fixture ??= json_decode(file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
    }
}
