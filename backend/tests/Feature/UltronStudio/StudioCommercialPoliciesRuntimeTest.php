<?php

namespace Tests\Feature\UltronStudio;

use App\Models\Plan;
use App\Services\Marketing\Ultron\Prompts\UltronListTurnPrompts as P;
use App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler as C;
use App\Services\UltronStudio\StudioLabEngineContext;
use App\Services\UltronStudio\StudioLabEngineFlow as F;
use App\Services\UltronStudio\StudioLabPrompts;
use App\Services\UltronStudio\StudioListN8nFlow as S3;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Complete request/actual generated Code parity, never paid model results. */
final class StudioCommercialPoliciesRuntimeTest extends TestCase
{
    use RefreshDatabase;

    private array $package;

    private array $sp;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        config(['marketing.ai.driver' => 'fake', 'meta.enabled' => false]);
        foreach ([[3, 'Plan Valera', 65000, 30], [4, 'Plan Mensual', 80000, 30], [8, 'Anual', 180000, 365]] as [$id, $name, $price, $days]) {
            (new Plan)->forceFill(['id' => $id, 'name' => $name, 'price' => $price, 'duration_days' => $days,
                'active' => true, 'sellable' => true, 'benefits' => '["Acceso al gimnasio"]',
                'features' => ['classes' => $id === 4], 'is_recommended' => $id === 8])->save();
        }
        $this->package = C::compile(array_replace(C::BASELINE, ['persona.tone' => 'profesional', 'persona.maxChars' => 200]));
        $this->sp = ['m' => 'studio', 'o' => 1, 'k' => 9, 'h' => $this->package['bundleHash'], 'n' => 200, 't' => 'profesional'];
    }

    private function context(string $text): array
    {
        return app(StudioLabEngineContext::class)->build(['turns' => [['role' => 'prospect', 'text' => $text]]], $this->sp);
    }

    private function code(string $code, array $input, array $nodes = []): array
    {
        $process = new Process(['node', base_path('tests/fixtures/ultron-studio/tools/ejecutar-s3-node.cjs')]);
        $process->setInput(json_encode(compact('code', 'input', 'nodes'), JSON_THROW_ON_ERROR));
        $process->mustRun();
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($result['ok'], $result['error'] ?? 'Generated Code failed.');

        return $result['result'];
    }

    public function test_mixed_request_contract_reaches_all_composers_and_critics_before_inference(): void
    {
        $turn = $this->context('¿Qué planes tienen y alguno incluye clases grupales?');
        $policy = $turn['decide']['context']['commercial_turn_policy']['commercial_policy'];
        $this->assertNotEmpty($turn['turn']['po']);
        $this->assertContains('plans', $policy['requested']['questions']);
        $this->assertContains('classes', $policy['requested']['questions']);
        foreach (F::NODES as $node => $_) {
            $body = F::requestBody($node, $this->package['roles'], $turn['decide'], $turn['inbound']);
            $this->assertStringContainsString(P::COMMERCIAL_POLICIES, $body['instructions']);
            $payload = json_decode($body['input'][0]['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($policy, $payload['commercial_turn_policy']['commercial_policy'], $node);
            $this->assertSame($turn['turn']['cc']['hash'], $payload['commercial_facts']['catalog_hash']);
        }
        Http::assertNothingSent();
    }

    public function test_actual_s3_validator_and_php_remove_business_default_when_customer_needs_are_missing(): void
    {
        $turn = $this->context('¿Cuál me recomienda?');
        $nodes = array_column(S3::build(S3::read(S3::referencePath()))['nodes'], null, 'name');
        $input = ['output' => [['content' => [['text' => ['intent' => 'pricing_question', 'recommended_plan_id' => 8,
            'tools_requested' => [], 'next_state' => 'GOAL_DISCOVERY', 'next_best_action' => 'recommend_plan']]]]]];
        $expected = F::validateStrategy($turn['decide'], $input);
        $actual = $this->code($nodes[F::VALIDATE]['parameters']['jsCode'], $input, ['Pedir Contexto al CRM' => $turn['decide']]);
        $this->assertSame($expected, $actual[0]['json']);
        $this->assertNull($expected['strategy']['recommended_plan_id']);
        $this->assertSame('none', $expected['strategy']['recommendation_goal']);
        $this->assertTrue($expected['strategy']['question_needed']);
        $this->assertCount(1, $expected['strategy']['information_needed']);
        Http::assertNothingSent();
    }

    public function test_current_strategy_instructions_do_not_order_a_revenue_priority_or_an_unverified_quote(): void
    {
        $turn = $this->context('¿Cuál me recomienda?');
        $body = F::requestBody(F::STRATEGIST, $this->package['roles'], $turn['decide'], $turn['inbound']);
        foreach (['el PRIMERO de active_plans es el que el negocio quiere ofrecer primero',
            'recommended_plan_id NO puede ser null mientras active_plans tenga algo',
            'usa EXACTAMENTE el valor de default_plan_id'] as $old) {
            $this->assertStringNotContainsString($old, $body['instructions']);
        }
        $this->assertStringContainsString('nunca elijas por mayores ingresos', $body['instructions']);
        foreach (['verified_benefit', 'frequency_scope', 'needs', 'budget'] as $missing) {
            $context = ['commercial_turn_policy' => ['commercial_policy' => ['contract' => 'ultron-commercial-policy/1',
                'recommendation' => ['requested' => true, 'mode' => 'clarify', 'missing' => [$missing], 'candidate_plan_ids' => []]]]];
            $input = ['recommended_plan_id' => 8, 'question_needed' => false];
            $expected = F::commercialStrategy($input, $context);
            $actual = $this->code('return [{json:'.F::commercialStrategyJavascript().'( $input.first().json.strategy, $input.first().json.context)}];',
                ['strategy' => $input, 'context' => $context]);
            $this->assertSame($expected, $actual[0]['json']);
            $this->assertTrue($expected['strategy']['question_needed']);
            $this->assertCount(1, $expected['strategy']['information_needed']);
        }
        Http::assertNothingSent();
    }

    public function test_judge_receives_the_same_price_basis_and_non_equivalent_durations_without_money_values(): void
    {
        $turn = $this->context('¿Qué diferencia hay entre el Plan Valera y el Anual y cuál es más económico?');
        $policy = $turn['decide']['context']['commercial_turn_policy']['commercial_policy'];
        $comparison = $policy['comparison'];
        $this->assertSame([3, 8], $comparison['scope_plan_ids']);
        $this->assertSame([3], $comparison['cheapest_total_plan_ids']);
        $this->assertSame('official_total_price', $comparison['basis']);
        $this->assertFalse($comparison['unit_value_ranking_available']);
        $durations = array_column($comparison['units'], 'duration_days', 'plan_id');
        $this->assertSame(30, $durations[3]);
        $this->assertSame(365, $durations[8]);
        $facts = StudioLabPrompts::engineJudgeFacts($turn['decide']['context'], $turn['turn']);
        $this->assertSame($policy, $facts['commercial_policy']);
        $this->assertStringNotContainsString('65000', json_encode($policy, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('180000', json_encode($policy, JSON_THROW_ON_ERROR));
        Http::assertNothingSent();
    }
}
