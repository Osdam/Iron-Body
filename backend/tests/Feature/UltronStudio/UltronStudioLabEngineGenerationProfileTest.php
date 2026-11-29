<?php

namespace Tests\Feature\UltronStudio;

use App\Models\Admin;
use App\Models\Plan;
use App\Models\UltronStudio\StudioLabRun;
use App\Models\UltronStudio\StudioLabRunCase;
use App\Models\UltronStudio\StudioLabScenario;
use App\Services\UltronStudio\StudioAccess;
use App\Services\UltronStudio\StudioLabCost;
use App\Services\UltronStudio\StudioLabEngineFlow;
use App\Services\UltronStudio\StudioLabEngineTransport;
use App\Services\UltronStudio\StudioLabRunner;
use App\Services\UltronStudio\StudioLabRuns;
use App\Services\UltronStudio\StudioLabScenarios;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A queued snapshot may never be interpreted under another generation profile. */
final class UltronStudioLabEngineGenerationProfileTest extends TestCase
{
    use LabFixtures;
    use RefreshDatabase;
    use StudioFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake();
        $this->labOpenAi([
            'ultron_studio.lab.openai.model' => 'gpt-4.1-mini',
            'ultron_studio.lab.run_budget_usd' => '2',
        ]);
        config(['marketing.ai.driver' => 'fake', 'marketing.ultron.payment_links_enabled' => false]);
        $this->importBaseline();
        $this->importLabScenarios();
    }

    public static function incompatibleGenerationSnapshots(): array
    {
        return [
            'missing frozen generation profile' => ['generationProfile', null],
            'historical unbounded c9 profile' => ['generationProfile', StudioLabEngineTransport::LIST_TURN],
            'superseded large pattern profile' => ['generationProfile', 'ultron-list-bounded/1'],
            'superseded simplified schema profile' => ['generationProfile', 'ultron-list-bounded/2'],
            'unknown generation profile' => ['generationProfile', 'unrecognized-generation-profile'],
            'changed materialized nodes' => ['nodesHash', str_repeat('0', 64)],
            'missing frozen commercial catalogue' => ['commercialCatalog', null],
            'invalid frozen commercial catalogue' => ['commercialCatalog', ['contract' => 'invalid', 'hash' => str_repeat('0', 64)]],
            'historical flow revision' => ['flowVersion', '2026-11-24.1'],
            'superseded large pattern revision' => ['flowVersion', '2026-11-25.1'],
            'superseded simplified schema revision' => ['flowVersion', '2026-11-25.2'],
            'superseded editorial refinement revision' => ['flowVersion', '2026-11-25.4'],
            'superseded incomplete ending writing revision' => ['flowVersion', '2026-11-25.3'],
            'historical run prompt version' => ['@promptVersion', 'motor-S3-c9-2026-11-24.1'],
            'superseded writing run prompt version' => ['@promptVersion', 'motor-S3-c9-2026-11-25.3'],
        ];
    }

    #[DataProvider('incompatibleGenerationSnapshots')]
    public function test_snapshot_incompatible_stops_before_engine_or_judge_without_changing_the_frozen_record(string $key, mixed $value): void
    {
        $client = $this->script([]);
        $run = $this->queuedEngineRun();
        $original = $run->target_snapshot;
        $originalPromptVersion = $run->prompt_version;
        $this->assertIsString($original['engine']['generationProfile'] ?? null, 'New runs must freeze their generation profile.');
        $this->assertNotSame(StudioLabEngineTransport::LIST_TURN, $original['engine']['generationProfile']);

        // The real database snapshot is immutable. Corrupt only the worker's
        // in-memory copy, exactly as a stale pre-deployment queued run would be.
        $incompatible = $original;
        if ($key === '@promptVersion') {
            $run->setAttribute('prompt_version', $value);
        } elseif ($value === null) {
            unset($incompatible['engine'][$key]);
        } else {
            $incompatible['engine'][$key] = $value;
        }
        $case = StudioLabRunCase::query()->where('run_id', $run->id)->sole();
        StudioLabRun::advance($run->id, [StudioLabRun::STATUS_QUEUED], [
            'status' => StudioLabRun::STATUS_RUNNING,
            'started_at' => now(),
        ]);
        StudioLabRunCase::advance($case->id, [StudioLabRunCase::STATUS_PENDING], [
            'status' => StudioLabRunCase::STATUS_RUNNING,
            'started_at' => now(),
        ]);
        $run->setAttribute('target_snapshot', $incompatible);
        (new \ReflectionMethod(StudioLabRunner::class, 'processEngine'))->invoke(app(StudioLabRunner::class), $run, $case);

        $case->refresh();
        $this->assertSame(['error', 'internal_error', [], 0], [
            $case->status, $case->error_code, $case->calls, (int) $case->cost_micros,
        ]);
        $this->assertNull($case->reply);
        $this->assertNull($case->engine);
        $this->assertSame([], $client->engineCalls, 'No Composer or strategist is called under a different contract.');
        $this->assertSame([], $client->calls, 'A rejected frozen contract never reaches the paid judge.');
        $this->assertSame($original, $run->fresh()->target_snapshot, 'Historical snapshot remains byte-for-byte equivalent as data.');
        $this->assertSame($originalPromptVersion, $run->fresh()->prompt_version, 'The historical prompt version is never rewritten to pass the guard.');
        Http::assertNothingSent();
    }

    public function test_impossible_required_app_after_a_paid_strategy_keeps_the_completed_call_and_its_cost(): void
    {
        foreach ([[3, 70, 65000], [4, 75, 80000], [8, 90, 180000]] as [$id, $nameLength, $price]) {
            (new Plan)->forceFill([
                'id' => $id, 'name' => str_repeat(chr(65 + $id), $nameLength),
                'price' => $price, 'duration_days' => 30, 'active' => true,
                'sellable' => true, 'sort_order' => $id, 'is_recommended' => false,
            ])->save();
        }
        $scenarioAuthor = $this->person(Admin::ROLE_SUPER_ADMIN, 'Synthetic scenario author');
        $scenario = app(StudioLabScenarios::class)->create(new StudioAccess($scenarioAuthor), $this->scenarioBody([
            'category' => 'precio',
            'title' => 'Long catalogue list with a requested app block',
            'turns' => [['role' => 'prospect', 'text' => '¿Qué planes tienen y cómo descargo la app?']],
            'criteria' => [['kind' => 'must', 'text' => 'Responder con los planes disponibles.', 'rules' => []]],
        ]), (string) Str::uuid())['scenario'];
        $client = $this->script([]);
        $client->engineScript = [[
            'node' => StudioLabEngineFlow::STRATEGIST,
            'usage' => [3000, 200],
            'output' => [
                'strategy_goal' => 'informar', 'next_state' => 'NEW_LEAD',
                'intent' => 'pricing_question', 'recommended_plan_id' => 3,
                'main_barrier' => null, 'next_best_action' => 'answer', 'confidence' => 0.9,
                'tools_requested' => ['app_links_send'], 'staff_review_reason' => null,
                'reason' => 'Requested plans and app', 'human_handoff_requested' => false,
                'human_handoff_reason' => null, 'human_handoff_evidence' => null,
                'conversation_goal' => 'recommend', 'information_needed' => [],
                'question_needed' => false, 'response_goal' => 'Present the list and app links',
                'buying_signal' => 'none', 'closing_opportunity' => false,
                'payment_opportunity' => false, 'app_support_opportunity' => true,
                'recommendation_goal' => 'compare_plans',
            ],
        ]];
        $run = $this->drain($this->queuedEngineRun($scenario['uuid'])->uuid);
        $case = StudioLabRunCase::query()->where('run_id', $run->id)->sole();
        $strategyPayload = json_decode($client->engineCalls[0]['user'], true, flags: JSON_THROW_ON_ERROR);
        $contract = $strategyPayload['commercial_turn_policy']['plans_overview']['render_contract'];
        $this->assertFalse($contract['app_links_fits'], 'This list fits alone but cannot contain the required APP reservation.');
        $this->assertSame(['error', 'bad_request'], [$case->status, $case->error_code]);
        $this->assertSame(['strategist'], array_column($case->calls, 'role'), 'The already completed strategy must not disappear on local schema failure.');
        $this->assertCount(1, $client->engineCalls, 'No Composer is called when its required APP block cannot fit.');
        $this->assertSame([], $client->calls, 'The judge is not called.');
        $expected = StudioLabCost::actualMicros(['inputTokens' => 3000, 'outputTokens' => 200], $run->prices);
        $this->assertGreaterThan(0, $expected);
        $this->assertSame($expected, (int) $case->cost_micros);
        $this->assertSame($expected, (int) $run->cost_micros);
        Http::assertNothingSent();
    }

    private function queuedEngineRun(?string $scenarioUuid = null): StudioLabRun
    {
        $author = $this->person(Admin::ROLE_SUPER_ADMIN, 'Profile test author');
        $version = $this->seedVersion($author, $this->contentWith([
            'persona' => ['tone' => 'profesional', 'maxChars' => 200],
        ]));
        $scenario = $scenarioUuid === null
            ? StudioLabScenario::query()->where('code', 'C-01')->sole()
            : StudioLabScenario::query()->where('uuid', $scenarioUuid)->sole();
        $service = app(StudioLabRuns::class);
        $access = new StudioAccess($author);
        $target = ['kind' => 'version', 'uuid' => $version->uuid];
        $estimate = $service->estimate($access, $target, [$scenario->uuid], 'engine');
        $this->assertTrue($estimate['allowed'], json_encode($estimate['refusal']));

        return $service->create($access, $target, [$scenario->uuid], $estimate['estimate']['maxMicros'], (string) Str::uuid(), 'engine')['run'];
    }
}
