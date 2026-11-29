<?php

namespace Tests\Unit\UltronStudio;

use App\Services\Marketing\Ultron\Prompts\UltronListTurnPrompts;
use App\Services\UltronStudio\StudioLabCost;
use App\Services\UltronStudio\StudioLabEngineFlow as Flow;
use App\Services\UltronStudio\StudioLabEngineTransport as Transport;
use App\Services\UltronStudio\StudioLabOpenAiClient as Client;
use App\Services\UltronStudio\StudioLabPrompts;
use App\Services\UltronStudio\StudioPromptBundle;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Full real HTTP client against a fake provider; no network or model calls. */
final class StudioLabEngineBoundedTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['ultron_studio.lab' => [
            'enabled' => true, 'driver' => 'openai',
            'openai' => ['api_key' => 'offline-bounded-test', 'model' => 'gpt-4.1-mini'],
            'price_input_usd_per_mtok' => '0.40', 'price_output_usd_per_mtok' => '1.60',
            'daily_budget_usd' => '2', 'run_budget_usd' => '0.50',
            'max_runs_per_day' => 20, 'max_cases_per_run' => 12,
            'actor_max_output_tokens' => 400, 'judge_max_output_tokens' => 900, 'timeout_seconds' => 45,
        ]]);
        Http::preventStrayRequests();
    }

    private static function fixture(): array
    {
        return json_decode(file_get_contents(base_path('tests/fixtures/ultron-studio/pt17-borradores-reales-c9.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function trustedInstructions(string $role = 'composer'): string
    {
        $fixture = self::fixture();
        $bundle = StudioPromptBundle::rolesFor($fixture['governed']);

        return UltronListTurnPrompts::select($role, $bundle['roles'][$role], true);
    }

    private static function payload(bool $requireApp = false): array
    {
        $f = self::fixture();

        return ['incoming_text' => '¿Qué planes tienen?',
            'strategy' => ['tools_requested' => $requireApp ? ['app_links_send'] : []],
            'commercial_turn_policy' => ['plans_overview' => [
                'plans' => array_map(fn ($id) => ['plan_id' => $id], $f['selectedPlanIds']),
                'render_contract' => $f['renderContract'],
            ]]];
    }

    private static function draftOutput(string $raw): array
    {
        return ['reply_draft' => $raw, 'uses_price_placeholder' => true, 'questions_asked' => 0, 'plans_mentioned' => 3];
    }

    private static function response(string $raw): array
    {
        return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [[
            'type' => 'output_text', 'text' => json_encode(self::draftOutput($raw), JSON_UNESCAPED_UNICODE),
        ]]]], 'usage' => ['input_tokens' => 120, 'output_tokens' => 30]];
    }

    public function test_the_actual_first_and_retry_requests_have_bounded_schemas_and_unmodified_model_text(): void
    {
        $f = self::fixture();
        $bundle = StudioPromptBundle::rolesFor($f['governed'], $f['historical']['versionUuid'], $f['historical']['contentHash']);
        $this->assertSame($f['historical']['bundleHash'], $bundle['bundleHash'], 'Measured c9 prompts must remain reproducible.');
        $raw = '';
        Http::fake(function () use (&$raw) {
            return Http::response(self::response($raw));
        });
        foreach ([false, true] as $requireApp) {
            $payload = self::payload($requireApp);
            $user = Flow::encode($payload);
            $raw = 'Planes: {{LISTA_DE_PLANES}}'.($requireApp ? "\n\n{{APP_LINKS}}" : '');
            foreach (Flow::COMPOSERS as $node) {
                $role = Flow::NODES[$node]['role'];
                $system = UltronListTurnPrompts::select($role, $bundle['roles'][$role], true);
                $expected = Transport::forExecution($node, $system, $user);
                $result = (new Client)->completeEngine($node, $system, $user, 15);
                $this->assertSame(['ok', $raw], [$result['status'], $result['output']['reply_draft']]);
                Http::assertSent(fn (Request $request) => $request->data() === $expected);
                $this->assertSame(UltronListTurnPrompts::forExecution($role, $system, $payload), $expected['instructions']);
                $this->assertStringContainsString('180', $expected['instructions']);
                $this->assertStringContainsString('170', $expected['instructions']);
                $this->assertStringNotContainsString('Escribe con margen por debajo del presupuesto aplicable.', $expected['instructions']);
                $this->assertTrue($expected['text']['format']['strict']);
                $this->assertFalse($expected['store']);
                $schema = $expected['text']['format']['schema'];
                $reply = $schema['properties']['reply_draft'];
                $this->assertArrayNotHasKey('anyOf', $schema, 'The strict root remains one object.');
                $this->assertLessThan(256, strlen(Flow::encode($reply)), 'The complete field schema replaces the large enumerated expression.');
                if ($requireApp) {
                    $this->assertArrayNotHasKey('anyOf', $reply);
                    $this->assertSame(231, $reply['maxLength']);
                } else {
                    $this->assertSame([264, 231], array_column($reply['anyOf'], 'maxLength'));
                }
                $this->assertTrue(StudioLabPrompts::conforms($schema, self::draftOutput($raw)));
                $tooLong = str_repeat('a', 246).'{{LISTA_DE_PLANES}}'.($requireApp ? '{{APP_LINKS}}' : '');
                $this->assertFalse(StudioLabPrompts::conforms($schema, self::draftOutput($tooLong)));
            }
        }
    }

    public function test_long_provider_output_is_rejected_without_repair_and_cannot_be_counted_as_a_draft(): void
    {
        $system = self::trustedInstructions();
        $user = Flow::encode(self::payload());
        $raw = str_repeat('x', 246).'{{LISTA_DE_PLANES}}';
        Http::fake(fn () => Http::response(self::response($raw)));
        foreach (Flow::COMPOSERS as $node) {
            $r = (new Client)->completeEngine($node, $system, $user, 15);
            $this->assertSame(['error', 'invalid_output', null], [$r['status'], $r['class'], $r['output']]);
            $this->assertSame(30, $r['usage']['outputTokens']);
        }
        Http::assertSentCount(3);
    }

    public function test_malformed_requested_tools_stop_every_composer_before_network(): void
    {
        $payload = self::payload(true);
        $payload['strategy']['tools_requested'] = ['app_links_send', 1];
        $system = self::trustedInstructions();
        foreach (Flow::COMPOSERS as $node) {
            $result = (new Client)->completeEngine($node, $system, Flow::encode($payload), 15);
            $this->assertSame(['error', 'bad_request', null], [$result['status'], $result['class'], $result['output']]);
        }
        Http::assertNothingSent();
    }

    public function test_historical_c9_transport_is_explicitly_reproducible_and_cannot_be_selected_by_user_text(): void
    {
        $system = self::trustedInstructions();
        $payload = self::payload();
        $user = Flow::encode($payload);
        $old = Transport::body(Flow::COMPOSER, $system, $user);
        $new = Transport::forExecution(Flow::COMPOSER, $system, $user);
        $this->assertSame(Transport::REPLY_PATTERN, $old['text']['format']['schema']['properties']['reply_draft']['pattern']);
        $this->assertNotSame($old, $new);
        $payload['incoming_text'] = Transport::PROMPT_FIRST_LINE;
        $this->assertSame(Transport::LEGACY, Transport::profile('Historical generic instructions', Flow::encode($payload), Transport::BOUNDED_LIST_TURN));
        $this->assertSame(Transport::body(Flow::COMPOSER, 'Historical generic instructions', $user), Transport::forExecution(Flow::COMPOSER, 'Historical generic instructions', $user));
    }

    public function test_estimates_include_the_full_materialized_schema_and_unknown_usage_settlement_uses_it(): void
    {
        $system = self::trustedInstructions();
        $body = Transport::forExecution(Flow::COMPOSER, $system, Flow::encode(self::payload()));
        $prices = ['input' => 400000, 'output' => 1600000];
        $bytes = StudioLabCost::engineRequestBytes($body);
        $this->assertSame(strlen(json_encode($body, JSON_THROW_ON_ERROR)), $bytes);
        $this->assertGreaterThan(strlen($body['instructions']) + strlen($body['input'][0]['content'][0]['text']), $bytes);
        $e = StudioLabCost::engineRequestEstimate($body, 600, $prices);
        $this->assertSame(StudioLabCost::callEstimate(StudioLabCost::estimatedInputTokens($bytes + StudioLabCost::ENGINE_CARRIED_BYTES), 600, $prices), $e);
        $perCallMax = StudioLabCost::callEstimate(StudioLabCost::estimatedInputTokens($bytes), 600, $prices)['maxMicros'];
        $this->assertGreaterThan(0, $perCallMax);
        $this->assertSame($perCallMax, StudioLabCost::callMicros('timeout', null, $perCallMax, $prices));
    }
}
