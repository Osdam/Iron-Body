<?php

namespace Tests\Feature\UltronStudio;

use App\Models\Plan;
use App\Services\Marketing\SalesIntents;
use App\Services\UltronStudio\StudioLabEngineCase;
use App\Services\UltronStudio\StudioLabEngineCheck;
use App\Services\UltronStudio\StudioLabEngineContext;
use App\Services\UltronStudio\StudioLabEngineFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** No model/provider calls: isolate the render step after a valid prediction. */
final class StudioLabCommercialRenderSnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['meta.enabled' => false, 'marketing.ai.driver' => 'fake', 'marketing.ultron.payment_links_enabled' => false]);
        Http::preventStrayRequests();
        Http::fake();
        foreach ([[3, 'Plan Valera', 65000], [4, 'Plan Mensual', 80000], [8, 'Élite', 180000]] as $sort => [$id, $name, $price]) {
            (new Plan)->forceFill(['id' => $id, 'name' => $name, 'price' => $price, 'duration_days' => 30,
                'active' => true, 'sellable' => true, 'is_recommended' => false, 'sort_order' => $sort,
                'benefits' => json_encode(['Acceso al gimnasio'])])->save();
        }
    }

    private function turn(string $inbound): array
    {
        return app(StudioLabEngineContext::class)->build(['turns' => [['role' => 'prospect', 'text' => $inbound]]],
            ['m' => 'studio', 'o' => 1, 'k' => 9, 'n' => 200, 't' => 'profesional'])['turn'];
    }

    private static function strategy(): array
    {
        return ['intent' => SalesIntents::PRICING_QUESTION, 'tools_requested' => [], 'next_state' => 'NEW_LEAD'];
    }

    private static function commit(string $raw, ?int $plan = null): array
    {
        return ['reply_draft' => $raw, 'recommended_plan_id' => $plan, 'attempt' => 1,
            'critic' => ['verdict' => 'pass', 'issues' => [], 'hard_fail' => null]];
    }

    public static function changes(): array
    {
        return ['price' => [['price' => 975000]], 'name' => [['name' => 'Nombre sintético modificado durante el render']],
            'eligibility' => [['sellable' => false]], 'benefit' => [['benefits' => '["Beneficio sintético posterior"]']]];
    }

    #[DataProvider('changes')]
    public function test_list_render_and_draft_metrics_never_mix_a_later_catalogue_into_the_frozen_turn(array $change): void
    {
        $turn = $this->turn('¿Qué planes tienen?');
        $checker = app(StudioLabEngineCheck::class);
        $raw = 'Estos son nuestros planes: {{LISTA_DE_PLANES}}';
        $commit = self::commit($raw);
        $prediction = $checker->predict($turn, $commit, self::strategy());
        $this->assertSame('model', $prediction['origin']);
        $before = $checker->judgeText($turn, $raw, self::strategy(), null);
        $this->assertStringContainsString('Plan Valera ($65.000 COP)', $before);

        // The mutation is after predict(), before metadata/judge rendering.
        Plan::query()->whereKey(3)->update($change);
        $this->assertSame($before, $checker->judgeText($turn, $raw, self::strategy(), null));
        $after = $checker->predict($turn, $commit, self::strategy());
        $this->assertSame('catalog_changed', $after['cause']);
        $this->assertSame($prediction['measured'], $after['measured']);
        $recorrido = ['ran' => [StudioLabEngineFlow::COMPOSER => ['output' => [['content' => [['text' => ['reply_draft' => $raw]]]]]]],
            'order' => [StudioLabEngineFlow::COMPOSER]];
        $block = (new \ReflectionMethod(StudioLabEngineCase::class, 'block'))->invoke(app(StudioLabEngineCase::class),
            $recorrido, [], $turn, self::strategy(), $commit, $after, 0);
        $this->assertSame($prediction['measured'], $block['drafts'][0]['chars']);
        $this->assertSame($raw, $block['drafts'][0]['text']);
        $this->assertSame('catalog_changed', $block['final']['cause']);
        Http::assertNothingSent();
    }

    public function test_single_plan_and_default_price_render_use_the_same_capture_while_historical_turns_keep_live_reads(): void
    {
        $turn = $this->turn('¿Cuánto cuesta el Plan Valera?');
        $this->assertSame([], $turn['po']);
        $checker = app(StudioLabEngineCheck::class);
        $raw = 'El Plan Valera cuesta {{PLAN_PRICE}}.';
        $before = $checker->judgeText($turn, $raw, self::strategy(), 3);
        $prediction = $checker->predict($turn, self::commit($raw, 3), self::strategy());
        $this->assertSame('model', $prediction['origin']);
        Plan::query()->whereKey(3)->update(['price' => 975000]);
        $this->assertSame($before, $checker->judgeText($turn, $raw, self::strategy(), 3));
        $this->assertStringContainsString('$65.000 COP', $before);

        $historical = $turn;
        unset($historical['cc']);
        $this->assertStringContainsString('$975.000 COP', $checker->judgeText($historical, $raw, self::strategy(), 3));
        // No named plan: the default must also come from capture A, not DB B.
        $default = $this->turn('¿Cuánto cuesta entrenar?');
        $defaultBefore = $checker->judgeText($default, 'Cuesta {{PLAN_PRICE}}.', self::strategy(), null);
        Plan::query()->whereKey(3)->update(['price' => 65000, 'sellable' => false]);
        $this->assertSame($defaultBefore, $checker->judgeText($default, 'Cuesta {{PLAN_PRICE}}.', self::strategy(), null));
        unset($default['cc']);
        $this->assertStringContainsString('$80.000 COP', $checker->judgeText($default, 'Cuesta {{PLAN_PRICE}}.', self::strategy(), null));
        Http::assertNothingSent();
    }
}
