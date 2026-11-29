<?php

namespace Tests\Unit\UltronStudio;

use App\Services\Marketing\Ultron\Prompts\UltronListTurnPrompts;
use App\Services\Marketing\Ultron\Prompts\UltronPromptBase;
use App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler;
use App\Services\Marketing\Ultron\UltronListCriticGate;
use App\Services\Marketing\Ultron\UltronListTurnContract;
use App\Services\UltronStudio\StudioLabEngineFlow as Flow;
use App\Services\UltronStudio\StudioLabEngineTransport as Transport;
use App\Services\UltronStudio\StudioListN8nFlow as S3;
use InvalidArgumentException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Real generated Code, executed in Node; all inputs and model replies are synthetic. */
final class StudioListN8nFlowTest extends TestCase
{
    private static function nodes(array $flow): array
    {
        return array_column($flow['nodes'], null, 'name');
    }

    private static function execute(string $code, array $input, array $nodes): array
    {
        $process = new Process(['node', base_path('tests/fixtures/ultron-studio/tools/ejecutar-s3-node.cjs')]);
        $process->setInput(json_encode(compact('code', 'input', 'nodes'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function model(array $value): array
    {
        return ['output' => [['content' => [['text' => $value]]]]];
    }

    public function test_s3_es_inactivo_preserva_s2_y_rutea_los_siete_nodos_por_http_explicito(): void
    {
        $before = hash_file('sha256', S3::referencePath());
        $source = S3::read(S3::referencePath());
        $flow = S3::build($source);
        $nodes = self::nodes($flow);
        $originals = self::nodes($source);
        $this->assertFalse($flow['active']);
        $this->assertTrue($source['settings']['availableInMCP']);
        $this->assertSame(array_replace($source['settings'], ['availableInMCP' => false]), $flow['settings']);
        $this->assertSame(S3::read(S3::referencePath()), $source, 'generar S3 no modifica el origen S2');
        $this->assertArrayNotHasKey('id', $flow);
        $this->assertArrayNotHasKey('versionId', $flow);
        $this->assertCount(count($source['nodes']) + 14, $nodes);
        $this->assertStringContainsString('generation_contract: "ultron-list-turn/1"', $nodes['Pedir Contexto al CRM']['parameters']['jsonBody']);
        $this->assertStringContainsString('FLOW_REV = "S3"', $nodes['Elegir Prompts']['parameters']['jsCode']);
        foreach (Flow::NODES as $name => $_) {
            $this->assertSame('n8n-nodes-base.code', $nodes[$name]['type']);
            $this->assertSame($originals[$name]['id'], $nodes[$name]['id']);
            $http = $nodes[S3::httpName($name)];
            $this->assertSame(['n8n-nodes-base.httpRequest', 4.4, false], [$http['type'], $http['typeVersion'], $http['retryOnFail']]);
            $this->assertSame($originals[$name]['credentials'], $http['credentials']);
            $this->assertSame(S3::OPENAI_URL, $http['parameters']['url']);
            $this->assertFalse($http['parameters']['options']['redirect']['redirect']['followRedirects']);
            $this->assertSame($name, $flow['connections'][S3::httpName($name)]['main'][0][0]['node']);
            $this->assertSame(S3::httpName($name), $flow['connections'][S3::prepareName($name)]['main'][0][0]['node']);
        }
        foreach ($flow['connections'] as $from => $ports) {
            foreach ($ports['main'] ?? [] as $edges) {
                foreach ($edges as $edge) {
                    if (isset(Flow::NODES[$edge['node']])) {
                        $this->assertSame(S3::httpName($edge['node']), $from, 'ninguna arista salta la preparación ni el HTTP');
                    }
                }
            }
        }
        $this->assertSame($before, hash_file('sha256', S3::referencePath()));
    }

    public function test_los_cuerpos_completos_de_los_siete_nodos_son_identicos_al_laboratorio(): void
    {
        $nodes = self::nodes(S3::build(S3::read(S3::referencePath())));
        foreach ([false, true] as $listTurn) {
            [$decide, $ran, $roles, $inputs, $lookup] = self::context($listTurn);
            foreach (Flow::NODES as $name => $spec) {
                $actual = self::execute($nodes[S3::prepareName($name)]['parameters']['jsCode'], $inputs[$name], $lookup);
                $this->assertTrue($actual['ok'], ($actual['error'] ?? '').' '.$name);
                $user = Flow::encode(Flow::userPayload($name, $decide, '¿Qué planes tienen?', $ran, $inputs[$name]));
                $instructions = UltronListTurnPrompts::select($spec['role'], $roles[$spec['role']], $listTurn);
                $this->assertSame(Transport::forExecution($name, $instructions, $user), $actual['result'][0]['json']['ultron_request']['body'], $name.' list='.(int) $listTurn);
            }
        }
    }

    public function test_all_seven_s3_payloads_receive_the_same_authorised_commercial_facts_as_php(): void
    {
        $nodes = self::nodes(S3::build(S3::read(S3::referencePath())));
        [$decide, $ran, $roles, $inputs, $lookup] = self::context(true);
        $facts = ['contract' => 'ultron-commercial-facts/1', 'catalog_hash' => str_repeat('a', 64),
            'plans' => [['plan_id' => 7, 'name' => 'Inicial', 'duration_days' => 30,
                'benefits_available' => true, 'conditions_available' => true,
                'benefits' => [['ref' => 'plan:7:benefit:'.hash('sha256', 'Acceso a pesas'), 'text' => 'Acceso a pesas']],
                'conditions' => []]]];
        $decide['context']['commercial_facts'] = $facts;
        $lookup['Pedir Contexto al CRM'] = $decide;
        $lookup[Flow::VALIDATE]['context'] = $decide;
        $ran[Flow::VALIDATE]['context'] = $decide;
        $inputs[Flow::STRATEGIST] = $decide;
        $inputs[Flow::COMPOSER]['context'] = $decide;
        foreach (Flow::NODES as $name => $spec) {
            $actual = self::execute($nodes[S3::prepareName($name)]['parameters']['jsCode'], $inputs[$name], $lookup);
            $this->assertTrue($actual['ok'], $name);
            $user = Flow::encode(Flow::userPayload($name, $decide, '¿Qué planes tienen?', $ran, $inputs[$name]));
            $instructions = UltronListTurnPrompts::select($spec['role'], $roles[$spec['role']], true);
            $expected = Transport::forExecution($name, $instructions, $user);
            $this->assertSame($expected, $actual['result'][0]['json']['ultron_request']['body'], $name);
            $payload = json_decode($expected['input'][0]['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($facts, $payload['commercial_facts']);
            $this->assertArrayNotHasKey('price', $payload['commercial_facts']['plans'][0]);
        }
    }

    public function test_new_facts_are_an_execution_extension_without_mutating_historical_s2_keys_even_when_null(): void
    {
        $nodes = self::nodes(S3::build(S3::read(S3::referencePath())));
        foreach ([false, true] as $listTurn) {
            [$decide, $ran, $roles, $inputs, $lookup] = self::context($listTurn);
            $historical = [];
            foreach (Flow::NODES as $name => $spec) {
                $this->assertNotContains('commercial_facts', $spec['keys'], 'The S2 descriptor remains byte-compatible.');
                $historical[$name] = Flow::userPayload($name, $decide, '¿Qué planes tienen?', $ran, $inputs[$name]);
                $this->assertArrayNotHasKey('commercial_facts', $historical[$name]);
            }
            $decide['context']['commercial_facts'] = null;
            $lookup['Pedir Contexto al CRM'] = $decide;
            $lookup[Flow::VALIDATE]['context'] = $decide;
            $ran[Flow::VALIDATE]['context'] = $decide;
            $inputs[Flow::STRATEGIST] = $decide;
            $inputs[Flow::COMPOSER]['context'] = $decide;
            foreach (Flow::NODES as $name => $spec) {
                $payload = Flow::userPayload($name, $decide, '¿Qué planes tienen?', $ran, $inputs[$name]);
                $this->assertArrayHasKey('commercial_facts', $payload);
                $this->assertNull($payload['commercial_facts']);
                $without = $payload;
                unset($without['commercial_facts']);
                $this->assertSame($historical[$name], $without);
                $actual = self::execute($nodes[S3::prepareName($name)]['parameters']['jsCode'], $inputs[$name], $lookup);
                $this->assertTrue($actual['ok'], $name);
                $instructions = UltronListTurnPrompts::select($spec['role'], $roles[$spec['role']], $listTurn);
                $this->assertSame(Transport::forExecution($name, $instructions, Flow::encode($payload)),
                    $actual['result'][0]['json']['ultron_request']['body'], $name);
            }
        }
    }

    public function test_a_changed_catalogue_stops_both_real_readers_before_another_model_call(): void
    {
        $nodes = self::nodes(S3::build(S3::read(S3::referencePath())));
        foreach ([1 => [Flow::READ_1, Flow::COMPOSER], 2 => [Flow::READ_2, Flow::RETRY]] as $attempt => [$reader, $composer]) {
            $draft = self::model(['reply_draft' => '{{LISTA_DE_PLANES}}']);
            $response = ['statusCode' => 200, 'body' => [
                'ok' => true, 'contract' => Flow::CHECK_CONTRACT, 'mode' => 'studio', 'attempt' => $attempt,
                'pass' => false, 'defects' => [['code' => 'catalog_changed']], 'issues' => ['context_use'],
                'notes' => 'Obtenga un contexto nuevo.', 'may_rewrite' => false, 'rewrite' => false,
            ]];
            $actual = self::execute($nodes[$reader]['parameters']['jsCode'], $response, [$composer => $draft]);
            $this->assertFalse($actual['ok']);
            $this->assertStringContainsString('catalog_changed', $actual['error']);
            try {
                Flow::readCheck($attempt, $draft, $response);
                $this->fail('PHP must stop on the same stale catalogue.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('catalog_changed', $exception->getMessage());
            }
        }
    }

    public function test_el_adaptador_no_repara_el_texto_y_rechaza_incompletas_negativas_y_schema_invalido(): void
    {
        $nodes = self::nodes(S3::build(S3::read(S3::referencePath())));
        [, , , $inputs, $lookup] = self::context(true);
        $prepared = self::execute($nodes[S3::prepareName(Flow::COMPOSER)]['parameters']['jsCode'], $inputs[Flow::COMPOSER], $lookup)['result'][0]['json'];
        $raw = '  Opciones: {{LISTA_DE_PLANES}}. ¿Sobre cuál amplío?  ';
        $output = ['reply_draft' => $raw, 'uses_price_placeholder' => true, 'questions_asked' => 1, 'plans_mentioned' => 2];
        $response = [
            'status' => 'completed', 'error' => null,
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($output, JSON_UNESCAPED_UNICODE)]]]],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 30],
        ];
        $code = $nodes[Flow::COMPOSER]['parameters']['jsCode'];
        $lookup = [S3::prepareName(Flow::COMPOSER) => $prepared];
        $actual = self::execute($code, $response, $lookup);
        $this->assertTrue($actual['ok']);
        $this->assertSame($output, $actual['result'][0]['json']['output'][0]['content'][0]['text']);
        $this->assertSame($response['usage'], $actual['result'][0]['json']['usage']);
        $badResponses = [
            array_replace($response, ['status' => 'incomplete']),
            array_replace($response, ['status' => 'failed']),
            array_replace($response, ['output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'No.']]]]]),
            array_replace($response, ['output' => []]),
        ];
        foreach (['No contiene la ranura.', '{{LISTA_DE_PLANES}} {{LISTA_DE_PLANES}}', '{{PLAN_PRICE}} {{LISTA_DE_PLANES}}'] as $invalid) {
            $bad = $response;
            $bad['output'][0]['content'][0]['text'] = json_encode(array_replace($output, ['reply_draft' => $invalid]));
            $badResponses[] = $bad;
        }
        $replySchema = $prepared['ultron_request']['body']['text']['format']['schema']['properties']['reply_draft'];
        $this->assertArrayHasKey('anyOf', $replySchema);
        $plain = $replySchema['anyOf'][0];
        $app = $replySchema['anyOf'][1];
        foreach ([
            str_repeat('👩', $plain['maxLength'] - mb_strlen('{{LISTA_DE_PLANES}}') + 1).'{{LISTA_DE_PLANES}}',
            str_repeat('ñ', $app['maxLength'] - mb_strlen('{{LISTA_DE_PLANES}}{{APP_LINKS}}') + 1).'{{LISTA_DE_PLANES}}{{APP_LINKS}}',
            '{{LISTA_DE_PLANES}}{{APP_LINKS}} texto posterior',
        ] as $invalid) {
            $bad = $response;
            $bad['output'][0]['content'][0]['text'] = json_encode(array_replace($output, ['reply_draft' => $invalid]), JSON_UNESCAPED_UNICODE);
            $badResponses[] = $bad;
        }
        foreach (['\\ud800', '\\udfff'] as $orphan) {
            $bad = $response;
            $bad['output'][0]['content'][0]['text'] = '{"reply_draft":"'.$orphan.'{{LISTA_DE_PLANES}}","uses_price_placeholder":true,"questions_asked":0,"plans_mentioned":2}';
            $badResponses[] = $bad;
        }
        foreach ($badResponses as $bad) {
            $this->assertFalse(self::execute($code, $bad, $lookup)['ok']);
        }
    }

    public function test_ending_defect_survives_both_real_s3_readers_with_php_parity(): void
    {
        $nodes = self::nodes(S3::build(S3::read(S3::referencePath())));
        $raw = 'Estos son los planes: {{LISTA_DE_PLANES}}. ¿Le gustaría que le ayude a ver,';
        $draft = self::model(['reply_draft' => $raw, 'questions_asked' => 0, 'plans_mentioned' => 3]);
        foreach ([1 => [Flow::READ_1, Flow::COMPOSER], 2 => [Flow::READ_2, Flow::RETRY]] as $attempt => [$reader, $composer]) {
            $response = ['statusCode' => 200, 'body' => [
                'ok' => true, 'contract' => Flow::CHECK_CONTRACT, 'mode' => 'studio', 'attempt' => $attempt,
                'pass' => false, 'defects' => [['code' => 'incomplete_ending', 'detail' => null]],
                'issues' => ['naturalness'], 'notes' => 'Reescriba una respuesta completa; la pregunta es opcional.',
                'may_rewrite' => true, 'rewrite' => true,
            ]];
            $result = self::execute($nodes[$reader]['parameters']['jsCode'], $response, [$composer => $draft]);
            $this->assertTrue($result['ok']);
            $actual = $result['result'][0]['json'];
            $this->assertSame($draft['output'], $actual['output']);
            $this->assertSame(Flow::readCheckBody($attempt, $response), $actual['ultron_check']);
            $this->assertSame(['incomplete_ending'], $actual['ultron_check']['codes']);
            $this->assertTrue($actual['ultron_check']['rewrite']);
            $this->assertFalse($actual['ultron_check']['error']);
        }
    }

    /**
     * PT-17, revisión `.8`: el código nuevo está en el vocabulario cerrado de
     * los dos lectores de S3 (y de Preparar Commit), así que llega a la traza
     * igual que en PHP. Un lector de antes, que no lo conoce, sigue pidiendo
     * la reescritura con la nota del servidor: solo pierde el código en la
     * traza. El commit no depende de eso: veta el original por su cuenta.
     */
    public function test_listed_price_denied_survives_both_real_s3_readers_with_php_parity(): void
    {
        $nodes = self::nodes(S3::build(S3::read(S3::referencePath())));
        $historical = self::nodes(S3::read(S3::referencePath()));
        $raw = 'Estos son los planes: {{LISTA_DE_PLANES}}. Por políticas del gimnasio, no puedo compartir los precios exactos por este medio.';
        $draft = self::model(['reply_draft' => $raw, 'questions_asked' => 0, 'plans_mentioned' => 3]);
        $this->assertContains('listed_price_denied', Flow::CHECK_CODES);
        $this->assertNotContains('listed_price_denied', Flow::HISTORICAL_CHECK_CODES, 'the S2 export is untouched');
        foreach ([1 => [Flow::READ_1, Flow::COMPOSER], 2 => [Flow::READ_2, Flow::RETRY]] as $attempt => [$reader, $composer]) {
            foreach ([['listed_price_denied' => 'relevance'], ['incomplete_ending' => 'naturalness', 'listed_price_denied' => 'relevance']] as $defects) {
                $codes = array_keys($defects);
                $response = ['statusCode' => 200, 'body' => [
                    'ok' => true, 'contract' => Flow::CHECK_CONTRACT, 'mode' => 'studio', 'attempt' => $attempt,
                    'pass' => false, 'defects' => array_map(static fn (string $code): array => ['code' => $code, 'detail' => null], $codes),
                    'issues' => array_values($defects), 'notes' => 'PRECIO NEGADO: la lista ya muestra el precio de cada plan. No digas que no puedes darlo ni remitas a otro canal.',
                    'may_rewrite' => true, 'rewrite' => true,
                ]];
                $result = self::execute($nodes[$reader]['parameters']['jsCode'], $response, [$composer => $draft]);
                $this->assertTrue($result['ok'], $result['error'] ?? '');
                $actual = $result['result'][0]['json'];
                $this->assertSame($draft['output'], $actual['output'], 'the reader never touches the draft');
                $this->assertSame(Flow::readCheckBody($attempt, $response), $actual['ultron_check']);
                $this->assertSame($codes, $actual['ultron_check']['codes']);
                $this->assertSame(array_values($defects), $actual['ultron_check']['issues']);
                $this->assertTrue($actual['ultron_check']['rewrite']);
                $this->assertFalse($actual['ultron_check']['error']);

                // A reader generated before this revision: same rewrite and note, the unknown code is only dropped from the trace.
                $old = self::execute($historical[$reader]['parameters']['jsCode'], $response, [$composer => $draft]);
                $this->assertTrue($old['ok'], $old['error'] ?? '');
                $before = $old['result'][0]['json']['ultron_check'];
                $this->assertSame([true, false, $actual['ultron_check']['notes']], [$before['rewrite'], $before['error'], $before['notes']]);
                $this->assertSame([], $before['codes'], 'neither code is in the historical vocabulary');
            }
        }
    }

    public function test_el_comparador_rechaza_drift_de_nodos_aristas_body_y_credenciales_sin_mostrar_valores(): void
    {
        $source = S3::read(S3::referencePath());
        $flow = S3::build($source);
        $this->assertSame([], S3::differences($flow, $flow));
        $cosmetic = $flow;
        $cosmetic['nodes'][0]['position'] = [999, 999];
        $cosmetic['nodes'][0]['id'] = 'different-local-export-id';
        $this->assertSame([], S3::differences($cosmetic, $flow));
        $active = $flow;
        $active['active'] = true;
        $this->assertSame(['active'], S3::integrationDifferences($active, $flow));
        $pinned = $flow;
        $pinned['pinData'] = ['Composer' => ['private' => 'NEVER-COPY-OR-PRINT']];
        $this->assertSame(['export_metadata'], S3::integrationDifferences($pinned, $flow));
        $bad = $flow;
        $bad['nodes'][0]['parameters']['new_option'] = 'SECRET-NEVER-PRINT';
        $this->assertNotSame([], S3::differences($bad, $flow));
        $this->assertStringNotContainsString('SECRET-NEVER-PRINT', json_encode(S3::differences($bad, $flow)));
        $bad = $flow;
        $bad['connections']['Elegir Prompts']['main'][0][0]['node'] = 'Composer';
        $this->assertContains('connections', S3::differences($bad, $flow));
        $badSource = $source;
        $badSource['nodes'][0]['parameters']['new_option'] = true;
        $this->expectException(InvalidArgumentException::class);
        S3::build($badSource);
    }

    public function test_un_export_con_datos_fijados_o_estado_no_se_copia_al_artefacto(): void
    {
        foreach (['pinData', 'staticData', 'executionData', 'credentialData'] as $metadata) {
            $source = S3::read(S3::referencePath());
            $source[$metadata] = ['private' => 'NEVER-COPY-OR-PRINT'];
            try {
                S3::build($source);
                $this->fail('Se aceptaron datos fuera de la lista blanca.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringNotContainsString('NEVER-COPY-OR-PRINT', $exception->getMessage());
            }
        }
    }

    public function test_el_comparador_exige_false_explicito_en_active_y_disponibilidad_mcp(): void
    {
        $flow = S3::build(S3::read(S3::referencePath()));
        $flow['settings']['availableInMCP'] = false;
        $this->assertSame([], S3::integrationDifferences($flow, $flow));

        foreach (['active', 'settings.availableInMCP'] as $field) {
            foreach (['missing' => null, 'null' => null, 'zero' => 0, 'string_false' => 'false', 'true' => true] as $state => $value) {
                $candidate = $flow;
                if ($field === 'active') {
                    if ($state === 'missing') {
                        unset($candidate['active']);
                    } else {
                        $candidate['active'] = $value;
                    }
                } elseif ($state === 'missing') {
                    unset($candidate['settings']['availableInMCP']);
                } else {
                    $candidate['settings']['availableInMCP'] = $value;
                }
                $this->assertContains($field, S3::integrationDifferences($candidate, $flow), $field.': '.$state);
                $this->assertContains($field, S3::integrationDifferences($candidate, $candidate), 'una referencia insegura tampoco autoriza '.$field.': '.$state);
            }
        }
    }

    public function test_el_artefacto_exportado_permanece_inactivo_y_fuera_de_mcp(): void
    {
        $artifact = S3::read(base_path('../n8n/flujos/ultron-studio-s3/flujo-s3.json'));
        $this->assertFalse($artifact['active']);
        $this->assertFalse($artifact['settings']['availableInMCP']);
        $this->assertSame([], S3::integrationDifferences($artifact, S3::build(S3::read(S3::referencePath()))));
    }

    public function test_recorridos_s3_completos_coinciden_con_el_laboratorio_sin_llamadas_reales(): void
    {
        $flow = S3::build(S3::read(S3::referencePath()));
        $base = ['verdict' => 'pass', 'score' => 0.9, 'issues' => [], 'notes' => '', 'hard_fail' => null];
        $soft = array_replace($base, ['verdict' => 'fail', 'issues' => ['naturalness'], 'notes' => 'Mejora editorial.']);
        $hard = array_replace($soft, ['issues' => ['factuality'], 'hard_fail' => 'invented_class']);
        foreach ([
            'legacy sin comprobaciones' => [false, false, $base, false, false],
            'c9 general con comprobación' => [false, true, $base, false, false],
            'lista válida desde el primer borrador' => [true, true, $base, false, false],
            'lista limpia con rechazo editorial' => [true, true, $soft, false, false],
            'lista con fallo real del revisor' => [true, true, $hard, false, true],
            'lista con reescritura del servidor' => [true, true, $base, true, true],
            'lista con tercer borrador' => [true, true, $base, true, true],
            'lista con tercer borrador por cierre inconcluso' => [true, true, $base, true, true],
            // PT-17, revisión `.8`: el mismo recorrido, con el código nuevo en las dos comprobaciones.
            'lista con tercer borrador por precio negado' => [true, true, $base, true, true],
            'lista con servidor caído' => [true, true, $soft, false, true],
        ] as $label => [$listTurn, $regeneration, $firstCritic, $serverRewrite, $expectsRetry]) {
            [$decide, , $roles] = self::context($listTurn);
            $legacy = str_starts_with($label, 'legacy');
            if ($legacy) {
                $roles = UltronPromptBase::roles();
            }
            $decide['source'] = ['source_type' => 'inbound_message', 'source_event_id' => null, 'idempotency_key' => 'synthetic-s3'];
            $decide['decide_token'] = 'synthetic-decide-token';
            $decide['studio_prompts'] = ['contract' => 'ultron-prompts/1', 'mode' => 'studio', 'reason' => null, 'bundle_hash' => UltronPromptBase::bundleHash($roles), 'roles' => $roles];
            if ($legacy) {
                $decide['studio_prompts'] = ['contract' => 'ultron-prompts/1', 'mode' => 'legacy', 'reason' => 'prompts_off', 'bundle_hash' => null, 'roles' => null];
            }
            if ($regeneration) {
                $decide['regeneration'] = ['contract' => Flow::CHECK_CONTRACT, 'max_drafts' => 3];
            }
            $strategy = [
                'strategy_goal' => 'responder', 'next_state' => 'NEW_LEAD', 'intent' => 'pricing_question',
                'recommended_plan_id' => 7, 'main_barrier' => null, 'next_best_action' => 'answer', 'confidence' => 0.9,
                'tools_requested' => [], 'staff_review_reason' => null, 'reason' => 'Consulta sintética.',
                'human_handoff_requested' => false, 'human_handoff_reason' => null, 'human_handoff_evidence' => null,
                'conversation_goal' => 'recommend', 'information_needed' => [], 'question_needed' => false,
                'response_goal' => 'Dar la lista.', 'buying_signal' => 'none', 'closing_opportunity' => false,
                'payment_opportunity' => false, 'app_support_opportunity' => false, 'recommendation_goal' => 'compare_plans',
            ];
            $decide['context']['active_plans'] = [['id' => 7], ['id' => 11]];
            $draft = ['reply_draft' => $listTurn ? '{{LISTA_DE_PLANES}}' : 'Respuesta general sintética.', 'uses_price_placeholder' => $listTurn, 'questions_asked' => 0, 'plans_mentioned' => $listTurn ? 2 : 0];
            $pins = [Flow::STRATEGIST => self::model($strategy), Flow::COMPOSER => self::model($draft), Flow::CRITIC => self::model($firstCritic), Flow::RETRY => self::model($draft), Flow::CRITIC_2 => self::model($base)];
            $ending = str_contains($label, 'inconcluso');
            $priceDenied = str_contains($label, 'precio negado');
            $defectCode = $ending ? 'incomplete_ending' : ($priceDenied ? 'listed_price_denied' : 'length_over_cap');
            $defectIssue = $ending ? 'naturalness' : ($priceDenied ? 'relevance' : 'progressive_disclosure');
            $check = static fn (int $attempt, bool $rewrite): array => ['statusCode' => 200, 'body' => [
                'ok' => true, 'contract' => Flow::CHECK_CONTRACT, 'mode' => 'studio', 'attempt' => $attempt,
                'pass' => ! $rewrite, 'defects' => $rewrite ? [['code' => $defectCode, 'detail' => null]] : [],
                'issues' => $rewrite ? [$defectIssue] : [], 'notes' => $rewrite ? 'Reescriba completo, conserve la ranura.' : '',
                'may_rewrite' => $rewrite, 'rewrite' => $rewrite,
                'budget' => ['max_drafts' => 3, 'elapsed_s' => 4, 'reason' => $rewrite ? null : 'list_final'],
            ]];
            if ($regeneration) {
                $pins[Flow::CHECK_1] = str_contains($label, 'caído') ? ['statusCode' => 503, 'body' => null] : $check(1, $serverRewrite);
                $pins[Flow::CHECK_2] = $check(2, false);
            }
            if (str_contains($label, 'tercer')) {
                $pins[Flow::CHECK_2] = $check(2, true);
                $pins[Flow::RETRY_2] = self::model($draft);
                $pins[Flow::CRITIC_3] = self::model($base);
            }
            $event = ['conversation_id' => 11, 'message_id' => 22, 'idempotency_key' => 'synthetic-s3', 'text' => '¿Qué planes tienen?'];
            $lab = Flow::walk($decide, $roles, $event['text'],
                static fn (string $name): array => ['ok' => true, 'json' => $pins[$name]],
                static fn (int $attempt): array => $pins[$attempt === 1 ? Flow::CHECK_1 : Flow::CHECK_2]);
            foreach (['lanza', 'undefined'] as $mode) {
                $process = new Process(['node', base_path('tests/fixtures/ultron-studio/tools/recorrer-s3-lab.cjs')]);
                $process->setInput(json_encode(['flowObject' => $flow, 'decide' => $decide, 'event' => $event, 'pins' => $pins, 'mode' => $mode], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $process->mustRun();
                $actual = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame('done', $actual['status'], $label.': '.($actual['error'] ?? ''));
                $this->assertSame($lab['order'], $actual['order'], $label);
                // walk() passes the original signed roles to its model client;
                // the current transport projects writing guidance on the wire.
                $wireMessages = [];
                foreach ($lab['sent'] as $name => $messages) {
                    $request = Transport::forExecution($name, $messages['system'], $messages['user']);
                    $wireMessages[$name] = isset($request['instructions'])
                        ? ['system' => $request['instructions'], 'user' => $request['input'][0]['content'][0]['text']]
                        : ['system' => $request['input'][0]['content'][0]['text'], 'user' => $request['input'][1]['content'][0]['text']];
                }
                $this->assertSame($wireMessages, $actual['sent'], $label);
                foreach ($lab['sent'] as $name => $messages) {
                    $this->assertSame(Transport::forExecution($name, $messages['system'], $messages['user']), $actual['requests'][$name], $label.' '.$name);
                }
                $this->assertSame(array_keys($lab['bodies']), array_keys($actual['bodies']), $label);
                foreach ($actual['bodies'] as $name => $body) {
                    $this->assertSame($lab['bodies'][$name], array_diff_key($body, array_flip(['conversation_id', 'message_id', 'decide_token'])), $label.' '.$name);
                }
                $this->assertSame($lab['commit']['reply_draft'], $actual['commit']['proposal']['reply_draft'], $label);
                $this->assertSame($lab['commit']['attempt'], $actual['commit']['critic']['attempt'], $label);
                $this->assertSame($lab['commit']['critic'], $actual['commit']['critic'], $label);
                // These synthetic replies have no usage. S3 records null;
                // the PHP runner adds tokens after walk(), rather than here.
                $regeneration = $lab['commit']['regeneration'];
                $this->assertSame(is_array($regeneration) ? $regeneration + ['tokens' => null] : null, $actual['commit']['regeneration'] ?? null, $label);
                if ($ending) {
                    $this->assertSame(['incomplete_ending'], $actual['commit']['regeneration']['rewrites'][1]['codes']);
                }
                if ($priceDenied) {
                    $this->assertSame([['listed_price_denied'], ['listed_price_denied']], array_column($actual['commit']['regeneration']['rewrites'], 'codes'), 'both server rewrites keep the new code in the commit trace');
                    $this->assertSame([['relevance'], ['relevance']], array_column($actual['commit']['regeneration']['rewrites'], 'issues'));
                }
                $this->assertSame($expectsRetry, in_array(Flow::RETRY, $actual['order'], true), $label);
                $this->assertSame($firstCritic, $actual['ran'][Flow::CRITIC]['output'][0]['content'][0]['text'] ?? $firstCritic, 'el arbitraje no reescribe el veredicto del revisor');
            }
        }
    }

    /**
     * Regresión del 29-11-2026: la condición llevaba dentro el lector del
     * contrato. Sus ranuras `{{…}}` cerraban la expresión antes de tiempo y n8n
     * no permite `Object.prototype` en una expresión: todo turno real moría en
     * «Critic aprueba?». Un IF es lenguaje de expresiones de n8n, no un Code.
     */
    public function test_ninguna_expresion_del_flujo_rompe_las_reglas_de_n8n(): void
    {
        $flow = S3::build(S3::read(S3::referencePath()));
        $expressions = [];
        $collect = static function (mixed $value, string $node) use (&$collect, &$expressions): void {
            if (is_string($value) && str_starts_with($value, '=')) {
                $expressions[] = [$node, $value];
            }
            foreach (is_array($value) ? $value : [] as $child) {
                $collect($child, $node);
            }
        };
        foreach ($flow['nodes'] as $node) {
            $collect($node['parameters'] ?? [], $node['name']);
        }
        $this->assertGreaterThanOrEqual(24, count($expressions));
        // Hoy todas son un solo bloque `={{ … }}`. Una plantilla con texto alrededor obligaría a revisar esta regla a conciencia.
        foreach ($expressions as [$node, $expression]) {
            $this->assertStringStartsWith('={{', $expression, $node);
            $this->assertSame(strlen($expression) - 2, strpos($expression, '}}', 3), $node.': n8n cierra la expresión en el primer «}}»');
            $this->assertDoesNotMatchRegularExpression('/\b(?:__proto__|prototype|constructor|getPrototypeOf)\b/', $expression, $node.': n8n no permite acceder a prototipos en una expresión');
        }

        $gate = S3::criticGateExpression();
        $this->assertSame($gate, self::nodes($flow)[Flow::IF_CRITIC]['parameters']['conditions']['conditions'][0]['leftValue']);
        $this->assertStringNotContainsString('{{', substr($gate, 3));
        // La puerta es el gemelo firmado, solo con sus llaves contiguas separadas.
        $this->assertStringContainsString(UltronListCriticGate::javascript(), str_replace('} }', '}}', $gate));
        $this->assertStringContainsString('}}', UltronListCriticGate::javascript(), 'el gemelo sigue necesitando la separación');
    }

    public function test_el_javascript_incrustado_en_una_expresion_no_cambia_de_significado(): void
    {
        $this->assertSame('x => { if (y) { z(); } }', S3::expressionCode('x => { if (y) { z(); }}'));
        $this->assertSame('() => { { return 1; } } }', S3::expressionCode('() => {{ return 1; }}}'));
        $this->assertSame('f("}", \'{\', "a\"b", {})', S3::expressionCode('f("}", \'{\', "a\"b", {})'));
        foreach ([
            'una ranura dentro de un literal' => 'c.slot !== \'{{LISTA_DE_PLANES}}\'',
            'un cierre dentro de un literal' => 'f("a}}")',
            'un cierre tras una llave escapada' => 'f("\\}}")',
            'una apertura tras una llave escapada' => 'f(\'a\\{{b\')',
            'una plantilla' => 'f(`${a}`)',
            'una expresión regular o un comentario' => 'a.replace(/}}/, "")',
            'un comentario al estilo HTML' => "(function(){ var a = 1 <!-- it's\n; return '}}' <!-- it's\n; })",
            'el cierre de un comentario al estilo HTML' => "a = 1\n--> it's '}}'",
            'un literal sin cerrar' => 'f("a)',
        ] as $label => $javascript) {
            try {
                S3::expressionCode($javascript);
                $this->fail('Debe detener la generación: '.$label);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_la_puerta_del_revisor_decide_igual_que_php_con_el_perfil_real_del_nodo_preparar(): void
    {
        $nodes = self::nodes(S3::build(S3::read(S3::referencePath())));
        $code = 'return '.substr($nodes[Flow::IF_CRITIC]['parameters']['conditions']['conditions'][0]['leftValue'], 3, -2).';';
        $pass = ['verdict' => 'pass', 'score' => 0.9, 'issues' => [], 'notes' => '', 'hard_fail' => null];
        $soft = array_replace($pass, ['verdict' => 'fail', 'issues' => ['naturalness'], 'notes' => 'Mejora editorial.']);
        $critics = ['pasa' => $pass, 'fallo blando' => $soft,
            'fallo con veto' => array_replace($soft, ['issues' => ['factuality']]),
            'fallo duro' => array_replace($soft, ['hard_fail' => 'invented_class'])];
        $body = ['ok' => true, 'contract' => Flow::CHECK_CONTRACT, 'mode' => 'studio', 'attempt' => 1, 'pass' => true,
            'defects' => [], 'issues' => [], 'notes' => '', 'may_rewrite' => false, 'rewrite' => false,
            'budget' => ['max_drafts' => 3, 'elapsed_s' => 4, 'reason' => 'list_final']];
        $checks = ['sin comprobación' => null,
            'lista final limpia' => ['statusCode' => 200, 'body' => $body],
            'el cuerpo llega como texto' => ['statusCode' => 200, 'body' => json_encode($body, JSON_THROW_ON_ERROR)],
            'el servidor pide reescribir' => ['statusCode' => 200, 'body' => array_replace($body, ['pass' => false, 'defects' => [['code' => 'length_over_cap', 'detail' => null]], 'budget' => ['max_drafts' => 3, 'elapsed_s' => 4, 'reason' => null]])],
            'servidor caído' => ['statusCode' => 503, 'body' => null]];
        $allowed = [];
        foreach ([false, true] as $listTurn) {
            [$decide, , , $inputs, $lookup] = self::context($listTurn);
            // El lector del contrato decide en los Code; el IF solo lee su resultado.
            $this->assertSame($listTurn, UltronListTurnContract::fromPayload($decide['context']) !== null);
            $prepared = self::execute($nodes[S3::prepareName(Flow::CRITIC)]['parameters']['jsCode'], $inputs[Flow::CRITIC], $lookup);
            $this->assertTrue($prepared['ok'], $prepared['error'] ?? '');
            $prepared = $prepared['result'][0]['json'];
            $this->assertSame($listTurn, $prepared['ultron_request']['profile'] === Transport::BOUNDED_LIST_TURN);
            foreach ($critics as $verdict => $critic) {
                foreach ($checks as $state => $check) {
                    $ran = [S3::prepareName(Flow::CRITIC) => $prepared] + ($check === null ? [] : [Flow::CHECK_1 => $check]);
                    $actual = self::execute($code, self::model($critic), $ran);
                    $label = ($listTurn ? 'lista' : 'general').' · '.$verdict.' · '.$state;
                    $this->assertTrue($actual['ok'], $label.': '.($actual['error'] ?? ''));
                    $this->assertSame(UltronListCriticGate::allows($critic, $listTurn, $check) ? 'pass' : 'fail', $actual['result'], $label);
                    $allowed[$label] = $actual['result'];
                }
            }
        }
        // El único rescate es el de la lista: fallo blando con la lista final limpia.
        $this->assertSame(['lista · fallo blando · lista final limpia', 'lista · fallo blando · el cuerpo llega como texto'],
            array_keys(array_filter($allowed, static fn (string $value, string $label): bool => $value === 'pass' && ! str_contains($label, ' · pasa · '), ARRAY_FILTER_USE_BOTH)));
    }

    private static function context(bool $listTurn): array
    {
        $policy = ['active_goal' => null, 'resume_goal_after_answer' => false, 'price_verification' => false, 'reception_mode' => false, 'memory_mode' => false, 'greet_required' => true];
        if ($listTurn) {
            $policy['plans_overview'] = [
                'plans' => [['plan_id' => 7], ['plan_id' => 11]],
                'render_contract' => UltronListTurnContract::build(['m' => 'studio', 'o' => 1, 'k' => 9, 'n' => 200], [7, 11], [
                    ['id' => 7, 'name' => 'Inicial', 'price' => 65000, 'duration_days' => 30],
                    ['id' => 11, 'name' => 'Completo', 'price' => 80000, 'duration_days' => 30],
                ], 'pricing_question'),
            ];
        }
        $ctx = [
            'memory' => [], 'resolved_reference' => [], 'novelty' => [], 'customer' => [], 'strategy_hints' => ['suggested_question' => null],
            'lead' => [], 'recent_messages' => [], 'knowledge_base' => [], 'gym' => [], 'business_time' => [], 'payment' => [], 'app' => [],
            'membership' => [], 'active_plans' => [], 'default_plan_id' => 7, 'flags' => [], 'sales_playbook' => [], 'approved_brand_copy' => [],
            'commercial_turn_policy' => $policy,
        ];
        $decide = ['commercial_phase' => 'NEW_LEAD', 'allowed_transitions' => ['NEW_LEAD'], 'allowed_tools' => [], 'allowed_staff_review_reasons' => [], 'context' => $ctx, 'decision' => []];
        $validated = ['strategy' => ['intent' => 'pricing_question', 'recommended_plan_id' => 7], 'human_handoff_allowed' => false, 'context' => $decide];
        $reply = self::model(['reply_draft' => '{{LISTA_DE_PLANES}}', 'uses_price_placeholder' => true, 'questions_asked' => 0, 'plans_mentioned' => 2]);
        $critic = self::model(['verdict' => 'fail', 'issues' => ['naturalness'], 'notes' => 'Más breve.', 'hard_fail' => null]);
        $check = ['ultron_check' => ['error' => false, 'codes' => [], 'may_rewrite' => false]];
        $ran = [Flow::VALIDATE => $validated, Flow::COMPOSER => $reply, Flow::RETRY => $reply, Flow::READ_1 => $check, Flow::READ_2 => $check];
        $roles = [];
        foreach (['strategist', 'composer', 'critic', 'composer_retry', 'critic_retry'] as $role) {
            $roles[$role] = UltronListTurnPrompts::pack($role, 'Prompt general de '.$role, UltronPromptCompiler::BASELINE);
        }
        $inputs = [];
        foreach (Flow::NODES as $name => $spec) {
            $inputs[$name] = match ($name) {
                Flow::STRATEGIST => $decide,
                Flow::COMPOSER => $validated,
                Flow::RETRY, Flow::RETRY_2 => $critic,
                default => $reply,
            };
        }
        $lookup = [
            'Pedir Contexto al CRM' => $decide, 'Normalizar Evento' => ['text' => '¿Qué planes tienen?'],
            'Elegir Prompts' => ['ultron_prompts' => ['roles' => $roles]],
            Flow::VALIDATE => $validated, Flow::COMPOSER => $reply, Flow::RETRY => $reply,
            Flow::READ_1 => $check, Flow::READ_2 => $check,
        ];

        return [$decide, $ran, $roles, $inputs, $lookup];
    }
}
