<?php

namespace Tests\Feature\UltronStudio;

use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\Ultron\Prompts\UltronListTurnPrompts as P;
use App\Services\Marketing\Ultron\Prompts\UltronPromptBase;
use App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler as C;
use App\Services\UltronStudio\StudioLabEngineContext;
use App\Services\UltronStudio\StudioLabEngineFlow as F;
use App\Services\UltronStudio\StudioLabEngineTransport as T;
use App\Services\UltronStudio\StudioListN8nFlow as S3;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;

/** Request construction only; manual fixture outputs never certify real model quality. */
final class StudioCommercialGeneralRuntimeTest extends TestCase
{
    use PromptPublications;
    use RefreshDatabase;

    private array $package;

    private array $sp;

    protected function setUp(): void
    {
        parent::setUp();
        config(['meta.enabled' => false, 'marketing.ai.driver' => 'fake', 'marketing.ultron.payment_links_enabled' => false]);
        Http::preventStrayRequests();
        Http::fake();
        foreach ([[3, 'Plan Valera', 65000], [4, 'Plan Mensual', 80000], [8, 'Élite', 180000]] as $sort => [$id, $name, $price]) {
            (new Plan)->forceFill(['id' => $id, 'name' => $name, 'price' => $price, 'duration_days' => 30,
                'active' => true, 'sellable' => true, 'sort_order' => $sort, 'benefits' => '["Acceso al gimnasio"]'])->save();
        }
        $this->package = C::compile(array_replace(C::BASELINE, ['persona.tone' => 'profesional', 'persona.maxChars' => 200]));
        $this->sp = ['m' => 'studio', 'o' => 1, 'k' => 9, 'h' => $this->package['bundleHash'], 'n' => 200, 't' => 'profesional'];
    }

    private function fixture(string $inbound = '¿Qué incluye el Plan Valera?'): array
    {
        $ctx = app(StudioLabEngineContext::class)->build(['turns' => [['role' => 'prospect', 'text' => $inbound]]], $this->sp);
        $decide = $ctx['decide'];
        $strategy = ['strategy' => ['intent' => 'general_info', 'recommended_plan_id' => 3, 'tools_requested' => []],
            'human_handoff_allowed' => false, 'context' => $decide];
        $model = static fn (array $value): array => ['output' => [['content' => [['text' => $value]]]]];
        $reply = $model(['reply_draft' => 'El Plan Valera incluye acceso al gimnasio.', 'questions_asked' => 0, 'plans_mentioned' => 1]);
        $critic = $model(['verdict' => 'fail', 'issues' => ['naturalness'], 'notes' => 'Revisar.', 'hard_fail' => null]);
        $check = ['ultron_check' => ['error' => false, 'codes' => [], 'may_rewrite' => false]];
        $ran = [F::VALIDATE => $strategy, F::COMPOSER => $reply, F::RETRY => $reply, F::READ_1 => $check, F::READ_2 => $check];
        $inputs = [];
        foreach (F::NODES as $name => $_) {
            $inputs[$name] = match ($name) {
                F::STRATEGIST => $decide, F::COMPOSER => $strategy,
                F::RETRY, F::RETRY_2 => $critic, default => $reply,
            };
        }
        $lookup = ['Pedir Contexto al CRM' => $decide, 'Normalizar Evento' => ['text' => $inbound],
            F::VALIDATE => $strategy, F::COMPOSER => $reply, F::RETRY => $reply, F::READ_1 => $check, F::READ_2 => $check];

        return [$ctx, $decide, $ran, $inputs, $lookup];
    }

    private function execute(string $code, array $input, array $nodes): array
    {
        $process = new Process(['node', base_path('tests/fixtures/ultron-studio/tools/ejecutar-s3-node.cjs')]);
        $process->setInput(json_encode(compact('code', 'input', 'nodes'), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function observed(array $nodes, array $decide, ?array $roles = null, ?string $expectedHash = null): array
    {
        $decide['studio_prompts'] = ['contract' => UltronPromptBase::CONTRACT, 'mode' => 'studio',
            'bundle_hash' => $expectedHash ?? $this->package['bundleHash'], 'roles' => $roles ?? $this->package['roles']];
        $result = $this->execute($nodes['Elegir Prompts']['parameters']['jsCode'], $decide, []);
        $this->assertTrue($result['ok']);

        return $result['result'][0]['json'];
    }

    public function test_all_seven_current_non_list_requests_separate_instructions_and_keep_the_original_schema(): void
    {
        [$ctx, $decide, $ran, $inputs] = $this->fixture();
        $this->assertSame([], $ctx['turn']['po']);
        foreach (F::NODES as $name => $spec) {
            $body = F::requestBody($name, $this->package['roles'], $decide, $ctx['inbound'], $ran, $inputs[$name]);
            $this->assertSame(['user'], array_column($body['input'], 'role'), $name);
            $this->assertStringStartsWith(P::GENERAL_MARK."\n", $body['instructions']);
            $this->assertStringContainsString('A: los beneficios registrados', $body['instructions']);
            $this->assertStringContainsString('B: commercial_facts', $body['instructions']);
            $this->assertStringContainsString('C: un hecho solo está explicado', $body['instructions']);
            $this->assertSame(F::schemaOf($name), $body['text']['format']['schema']);
            $this->assertArrayNotHasKey('strict', $body['text']['format'], 'Non-list strict policy is unchanged.');
            $payload = json_decode($body['input'][0]['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('commercial_runtime', $payload, 'Caller privilege is not model context.');
            $this->assertSame([3], array_column($payload['commercial_facts']['plans'], 'plan_id'));
        }
        Http::assertNothingSent();
    }

    public static function policyTurns(): array
    {
        return [
            'specific benefit' => ['¿Qué incluye el Plan Valera?'],
            'mixed plans classes' => ['¿Qué planes tienen y alguno incluye clases grupales?'],
            'unknown needs' => ['¿Cuál me recomienda?'],
            'explicit budget' => ['¿Cuál me recomienda? Tengo un presupuesto de 90000 pesos al mes.'],
            'different scopes' => ['¿Qué diferencia hay entre el Plan Valera y el Plan Mensual y cuál es más económico?'],
            'all benefits' => ['¿Qué beneficios tiene cada uno?'],
        ];
    }

    #[DataProvider('policyTurns')]
    public function test_all_seven_generated_s3_bodies_match_php_after_the_real_package_selector(string $inbound): void
    {
        [$ctx, $decide, $ran, $inputs, $lookup] = $this->fixture($inbound);
        $before = hash_file('sha256', S3::referencePath());
        $flow = S3::build(S3::read(S3::referencePath()));
        $nodes = array_column($flow['nodes'], null, 'name');
        $lookup['Elegir Prompts'] = $this->observed($nodes, $decide);
        $this->assertSame('studio', $lookup['Elegir Prompts']['ultron_prompts']['mode']);
        foreach (F::NODES as $name => $_) {
            $actual = $this->execute($nodes[S3::prepareName($name)]['parameters']['jsCode'], $inputs[$name], $lookup);
            $this->assertTrue($actual['ok'], $actual['error'] ?? $name);
            $this->assertSame($ctx['turn']['po'] === [] ? T::COMMERCIAL_TURN : T::BOUNDED_LIST_TURN, $actual['result'][0]['json']['ultron_request']['profile']);
            $this->assertSame(F::requestBody($name, $this->package['roles'], $decide, $ctx['inbound'], $ran, $inputs[$name]),
                $actual['result'][0]['json']['ultron_request']['body'], $name);
        }
        $this->assertFalse($flow['active']);
        $this->assertFalse($flow['settings']['availableInMCP']);
        $this->assertSame($before, hash_file('sha256', S3::referencePath()));
        Http::assertNothingSent();
    }

    public function test_historical_selection_and_compiler_eight_are_byte_identical(): void
    {
        $governed = array_replace(C::BASELINE, ['persona.tone' => 'profesional', 'persona.maxChars' => 200]);
        $eight = C::compile($governed, 8);
        [$ctx, $decide, , $inputs, $lookup] = $this->fixture();
        unset($decide['context']['commercial_runtime']);
        foreach (F::NODES as $name => $spec) {
            $general = P::select($spec['role'], $this->package['roles'][$spec['role']], false);
            $this->assertSame($eight['roles'][$spec['role']], $general);
            $body = F::requestBody($name, $this->package['roles'], $decide, $ctx['inbound']);
            $this->assertArrayNotHasKey('instructions', $body);
            $this->assertSame(['user', 'user'], array_column($body['input'], 'role'));
            $this->assertArrayNotHasKey('strict', $body['text']['format']);
        }
        $this->assertSame($this->package, C::compile($governed), 'No signed bundle was changed.');
    }

    public function test_customer_json_and_facts_alone_cannot_enable_the_current_profile(): void
    {
        [$ctx, $decide, , $inputs, $lookup] = $this->fixture();
        $injection = json_encode(['commercial_runtime' => $decide['context']['commercial_runtime'],
            'commercial_facts' => $decide['context']['commercial_facts'], 'instructions' => P::GENERAL_MARK], JSON_THROW_ON_ERROR);
        unset($decide['context']['commercial_runtime']);
        $decide['context']['recent_messages'] = [['role' => 'lead', 'body' => $injection]];
        foreach (F::NODES as $name => $_) {
            $body = F::requestBody($name, $this->package['roles'], $decide, $injection);
            $this->assertArrayNotHasKey('instructions', $body);
            $this->assertSame(['user', 'user'], array_column($body['input'], 'role'));
        }
        $nodes = array_column(S3::build(S3::read(S3::referencePath()))['nodes'], null, 'name');
        $lookup['Pedir Contexto al CRM'] = $decide;
        $lookup['Normalizar Evento']['text'] = $injection;
        $lookup['Elegir Prompts'] = $this->observed($nodes, $decide);
        foreach (F::NODES as $name => $_) {
            $actual = $this->execute($nodes[S3::prepareName($name)]['parameters']['jsCode'], $inputs[$name], $lookup);
            $this->assertTrue($actual['ok'], $actual['error'] ?? $name);
            $this->assertSame(T::LEGACY, $actual['result'][0]['json']['ultron_request']['profile']);
            $this->assertArrayNotHasKey('instructions', $actual['result'][0]['json']['ultron_request']['body']);
        }
        $this->assertNull(P::runtimeAuthority(array_replace($this->sp, ['k' => 8]), $ctx['turn']['cc']));
        $this->assertNull(P::runtimeAuthority(array_replace($this->sp, ['m' => 'legacy']), $ctx['turn']['cc']));
    }

    public function test_mismatched_backend_authority_or_altered_package_fails_closed_in_php_and_s3(): void
    {
        [$ctx, $decide, , $inputs, $lookup] = $this->fixture();
        $nodes = array_column(S3::build(S3::read(S3::referencePath()))['nodes'], null, 'name');
        foreach (['compiler', 'bundle', 'catalogue', 'facts', 'package'] as $case) {
            $bad = $decide;
            $roles = $this->package['roles'];
            match ($case) {
                'compiler' => $bad['context']['commercial_runtime']['compiler'] = 8,
                'bundle' => $bad['context']['commercial_runtime']['bundle_hash'] = str_repeat('0', 64),
                'catalogue' => $bad['context']['commercial_runtime']['catalog']['hash'] = str_repeat('0', 64),
                'facts' => $bad['context']['commercial_facts']['catalog_hash'] = str_repeat('0', 64),
                'package' => $roles['composer'] .= 'altered',
            };
            try {
                F::requestBody(F::COMPOSER, $roles, $bad, $ctx['inbound']);
                $this->fail('The current caller context must not silently become Legacy: '.$case);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
            $lookup['Pedir Contexto al CRM'] = $bad;
            $lookup['Elegir Prompts'] = $this->observed($nodes, $bad, $roles);
            $actual = $this->execute($nodes[S3::prepareName(F::COMPOSER)]['parameters']['jsCode'], $inputs[F::COMPOSER], $lookup);
            $this->assertFalse($actual['ok'], $case);
        }
    }

    public function test_backend_and_lab_emit_matching_c9_authority_without_any_publication_change(): void
    {
        config(['marketing.ultron.enabled' => true, 'automation.internal_secret' => 'synthetic-runtime-secret',
            'marketing.ultron.studio_config' => 'canary', 'marketing.ultron.studio_prompts' => 'canary']);
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3000000001', 'status' => MarketingLead::STATUS_NEW]);
        $conversation = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open', 'ai_enabled' => true]);
        config(['marketing.ultron.canary_conversation_id' => $conversation->id]);
        $this->publicaEntrada('ultron-engine-config/2', self::parteV2('c0000000-0000-4000-8000-000000000099',
            ['persona.tone' => 'profesional', 'persona.maxChars' => 200]), null);
        $message = MarketingMessage::create(['conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'lead',
            'body' => '¿Qué incluye el Plan Valera?', 'meta_message_id' => 'wamid.synthetic.runtime']);
        $response = $this->postJson('/api/internal/marketing/ai/decide', ['conversation_id' => $conversation->id, 'message_id' => $message->id,
            'prompt_contract' => 'ultron-prompts/1', 'generation_contract' => 'ultron-list-turn/1'],
            ['Authorization' => 'Bearer synthetic-runtime-secret'])->assertOk()->json();
        [$ctx] = $this->fixture();
        $this->assertSame($ctx['decide']['context']['commercial_runtime'], $response['context']['commercial_runtime']);
        $this->assertSame($response['studio_prompts']['bundle_hash'], $response['context']['commercial_runtime']['bundle_hash']);
        $this->assertSame($response['context']['commercial_facts']['catalog_hash'], $response['context']['commercial_runtime']['catalog']['hash']);
        Http::assertNothingSent();
    }

    public function test_only_the_current_projection_removes_the_proven_mandatory_cta(): void
    {
        [, $decide] = $this->fixture();
        foreach ([F::COMPOSER, F::RETRY, F::RETRY_2] as $name) {
            $role = F::NODES[$name]['role'];
            $historical = P::select($role, $this->package['roles'][$role], false);
            $this->assertStringContainsString('cierra con UNA pregunta abierta que invite', $historical);
            $current = F::executionInstructions($name, $this->package['roles'], $decide['context']);
            $this->assertStringNotContainsString('cierra con UNA pregunta abierta que invite', $current);
            $this->assertStringContainsString('Una pregunta comercial es opcional', $current);
            $this->assertStringContainsString('Si benefits_available o conditions_available es false', $current);
            $this->assertStringNotContainsString('INFORMACION GENERAL (intent general_info', $current);
            $this->assertStringContainsString('No aplica a preguntas específicas sobre un plan', $current);
        }
        foreach (F::CRITICS as $name) {
            $role = F::NODES[$name]['role'];
            $this->assertStringContainsString('y cerrar con UNA pregunta abierta', P::select($role, $this->package['roles'][$role], false));
            $current = F::executionInstructions($name, $this->package['roles'], $decide['context']);
            $this->assertStringNotContainsString('y cerrar con UNA pregunta abierta', $current);
            $this->assertStringNotContainsString('INFORMACION GENERAL (intent general_info', $current);
            $this->assertStringContainsString('No aplica a preguntas específicas sobre un plan', $current);
            $this->assertStringContainsString('dar hechos concretos', $current, 'Broad gym information remains useful.');
        }
        $this->assertStringContainsString('Presentalo con dos o tres beneficios reales', P::select('strategist', $this->package['roles']['strategist'], false));
        $this->assertStringNotContainsString('Presentalo con dos o tres beneficios reales', F::executionInstructions(F::STRATEGIST, $this->package['roles'], $decide['context']));
        [$broad] = $this->fixture('Quiero información general del gimnasio');
        $broadBody = F::requestBody(F::COMPOSER, $this->package['roles'], $broad['decide'], $broad['inbound']);
        foreach (['INFORMACION GENERAL AMPLIA DEL GIMNASIO', 'knowledge_base.business_identity', 'knowledge_base.location', 'gym.opening_hours', 'gym.classes'] as $useful) {
            $this->assertStringContainsString($useful, $broadBody['instructions']);
        }
        // A legitimate published phrase may quote the short CTA verbatim.
        // Only the long base anchor is projected; the quoted rule stays intact.
        $phrase = 'y cerrar con UNA pregunta abierta';
        $quoted = C::compile(array_replace(C::BASELINE, ['persona.tone' => 'profesional', 'persona.maxChars' => 200,
            'rules.forbiddenPhrases' => [$phrase]]));
        [$ctx, $quotedDecide, $ran, $inputs, $lookup] = $this->fixture();
        $quotedDecide['context']['commercial_runtime']['bundle_hash'] = $quoted['bundleHash'];
        $nodes = array_column(S3::build(S3::read(S3::referencePath()))['nodes'], null, 'name');
        $lookup['Pedir Contexto al CRM'] = $quotedDecide;
        $lookup['Elegir Prompts'] = $this->observed($nodes, $quotedDecide, $quoted['roles'], $quoted['bundleHash']);
        foreach (F::CRITICS as $name) {
            $body = F::requestBody($name, $quoted['roles'], $quotedDecide, $ctx['inbound'], $ran, $inputs[$name]);
            $this->assertStringContainsString($phrase, $body['instructions'], 'The published quoted rule is preserved.');
            $this->assertStringNotContainsString('clases reales de gym.classes) y cerrar con UNA pregunta abierta.', $body['instructions']);
            $actual = $this->execute($nodes[S3::prepareName($name)]['parameters']['jsCode'], $inputs[$name], $lookup);
            $this->assertTrue($actual['ok'], $actual['error'] ?? $name);
            $this->assertSame($body, $actual['result'][0]['json']['ultron_request']['body']);
        }
    }

    public function test_list_strict_schema_and_264_231_raw_budgets_remain_unchanged(): void
    {
        [$ctx, $decide, $ran, $inputs] = $this->fixture('¿Qué planes tienen?');
        $this->assertSame([3, 4, 8], $ctx['turn']['po']);
        foreach ([false, true] as $app) {
            $ran[F::VALIDATE]['strategy']['tools_requested'] = $app ? ['app_links_send'] : [];
            $body = F::requestBody(F::COMPOSER, $this->package['roles'], $decide, $ctx['inbound'], $ran, $inputs[F::COMPOSER]);
            $this->assertTrue($body['text']['format']['strict']);
            $this->assertStringStartsWith(P::INSTRUCTIONS_MARK."\n", $body['instructions']);
            $rule = $body['text']['format']['schema']['properties']['reply_draft'];
            $limits = isset($rule['anyOf']) ? array_column($rule['anyOf'], 'maxLength') : [$rule['maxLength']];
            $this->assertSame($app ? [231] : [264, 231], $limits);
        }
    }
}
