<?php

namespace App\Services\UltronStudio;

use App\Services\Marketing\Ultron\Prompts\UltronListTurnPrompts;
use App\Services\Marketing\Ultron\UltronListedPriceDenial;
use App\Services\Marketing\Ultron\UltronListReplySchema;
use App\Services\Marketing\Ultron\UltronListTurnContract;
use App\Services\Marketing\Ultron\UltronReplyEnding;
use InvalidArgumentException;

/**
 * Los dos cuerpos de Responses API, en una única definición declarativa.
 *
 * La forma histórica queda intacta. El perfil nuevo solo entra cuando el
 * prompt de confianza declara el contrato inicial y el contexto trae su
 * contrato validado. El JSON de una persona, por sí solo, no lo activa.
 * `javascript()` materializa las mismas plantillas para el artefacto n8n;
 * no se presupone que ningún nodo OpenAI instalado mapee roles o `strict`.
 */
final class StudioLabEngineTransport
{
    public const VERSION = 'ultron-engine-transport/4';

    public const LEGACY = 'n8n-response-values/1';

    public const LIST_TURN = 'ultron-list-instructions/1';

    /** Explicit caller opt-in; the measured c9 transport remains reproducible. */
    public const BOUNDED_LIST_TURN = 'ultron-list-bounded/3';

    /** Current signed c9 non-list turns; schema/strict remain historical. */
    public const COMMERCIAL_TURN = 'ultron-commercial-instructions/1';

    public const PROMPT_FIRST_LINE = 'ULTRON_LIST_TURN/1';

    /**
     * Sin lookarounds: una ranura literal; APP_LINKS sigue siendo admisible.
     * Perfil histórico c9, conservado para reproducir la medición original.
     * El runtime local actual aplica pattern + maxLength en otro perfil;
     * su aceptación por OpenAI requiere una prueba separadamente autorizada.
     * https://developers.openai.com/api/docs/guides/structured-outputs#supported-schemas
     */
    public const REPLY_PATTERN = '^(?:[^{}]*\{\{LISTA_DE_PLANES\}\}[^{}]*(?:\{\{APP_LINKS\}\}[^{}]*)?|[^{}]*\{\{APP_LINKS\}\}[^{}]*\{\{LISTA_DE_PLANES\}\}[^{}]*)$';

    /**
     * Una referencia ocupa el objeto entero; nunca se sustituye texto dentro
     * de una instrucción, del contexto ni de un esquema.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function templates(): array
    {
        $value = static fn (string $name): array => ['$ultron_request_value' => $name];
        $message = static fn (string $name): array => ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $value($name)]]];
        $tail = [
            'temperature' => $value('temperature'),
            'max_output_tokens' => $value('maxTokens'),
            'store' => $value('store'),
            'text' => ['format' => ['type' => 'json_schema', 'name' => $value('schemaName'), 'schema' => $value('schema')]],
        ];
        $legacy = ['model' => $value('model'), 'input' => [$message('system'), $message('user')]] + $tail;
        $list = ['model' => $value('model'), 'instructions' => $value('system'), 'input' => [$message('user')]] + $tail;
        $commercial = $list;
        $list['text']['format']['strict'] = true;

        return [self::LEGACY => $legacy, self::LIST_TURN => $list, self::BOUNDED_LIST_TURN => $list, self::COMMERCIAL_TURN => $commercial];
    }

    /** @return array<string,mixed> */
    public static function artifactDefinition(): array
    {
        return [
            'version' => self::VERSION,
            'profiles' => ['legacy' => self::LEGACY, 'listTurn' => self::LIST_TURN],
            'promptFirstLine' => self::PROMPT_FIRST_LINE,
            'replyPattern' => self::REPLY_PATTERN,
            'executionListProfile' => self::BOUNDED_LIST_TURN,
            'executionCommercialProfile' => self::COMMERCIAL_TURN,
            'commercialWriting' => UltronListTurnPrompts::generalRuntimeDefinition(),
            'commercialWritingFactory' => hash('sha256', UltronListTurnPrompts::generalRuntimeJavascript()),
            'boundedReply' => UltronListReplySchema::artifactDefinition(),
            'boundedFactory' => hash('sha256', UltronListReplySchema::javascript()),
            'writingGuidance' => UltronListTurnPrompts::executionDefinition(),
            'writingGuidanceFactory' => hash('sha256', UltronListTurnPrompts::executionJavascript()),
            'replyEnding' => UltronReplyEnding::artifactDefinition(),
            'replyEndingFactory' => hash('sha256', UltronReplyEnding::javascript()),
            // Solo PHP lo ejecuta (ai/check, el commit y el laboratorio): va su definición entera, con los patrones, y no una huella de un gemelo JavaScript que no existe.
            'listedPriceDenial' => UltronListedPriceDenial::artifactDefinition(),
            'schemaValidation' => StudioLabPrompts::schemaValidationDefinition(),
            'schemaValidator' => hash('sha256', StudioLabPrompts::schemaValidatorJavascript()),
            'templates' => self::templates(),
        ];
    }

    /**
     * @return array<string,mixed>
     *
     * @throws InvalidArgumentException un prompt especializado sin contrato válido
     */
    public static function body(string $node, string $system, string $user, string $listProfile = self::LIST_TURN): array
    {
        $spec = StudioLabEngineFlow::NODES[$node] ?? throw new InvalidArgumentException('Nodo de OpenAI desconocido.');
        $profile = self::profile($system, $user, $listProfile);
        $schema = StudioLabEngineFlow::schemaOf($node);
        if ($profile === self::LIST_TURN && in_array($spec['role'], ['composer', 'composer_retry'], true)) {
            $schema['properties']['reply_draft']['pattern'] = self::REPLY_PATTERN;
        } elseif ($profile === self::BOUNDED_LIST_TURN && in_array($spec['role'], ['composer', 'composer_retry'], true)) {
            $payload = json_decode($user, true, flags: JSON_THROW_ON_ERROR);
            $tools = $payload['strategy']['tools_requested'] ?? [];
            if (! is_array($tools) || ! array_is_list($tools)) {
                throw new InvalidArgumentException('Las herramientas del turno no tienen la forma esperada.');
            }
            $schema['properties']['reply_draft'] = UltronListReplySchema::schema($payload, in_array('app_links_send', $tools, true));
        }

        if ($profile === self::BOUNDED_LIST_TURN) {
            $payload = json_decode($user, true, flags: JSON_THROW_ON_ERROR);
            $system = UltronListTurnPrompts::forExecution($spec['role'], $system, $payload);
        } elseif ($profile === self::COMMERCIAL_TURN) {
            UltronListTurnPrompts::assertGeneralExecution($spec['role'], $system, json_decode($user, true, flags: JSON_THROW_ON_ERROR));
        }

        return self::materialize(self::templates()[$profile], array_replace($spec, ['system' => $system, 'user' => $user, 'schema' => $schema]));
    }

    /** The current runtime explicitly chooses the new profile, never the inbound prose. */
    public static function forExecution(string $node, string $system, string $user): array
    {
        return self::body($node, $system, $user, self::BOUNDED_LIST_TURN);
    }

    public static function profile(string $system, string $user, string $listProfile = self::LIST_TURN): string
    {
        if (! in_array($listProfile, [self::LIST_TURN, self::BOUNDED_LIST_TURN], true)) {
            throw new InvalidArgumentException('Perfil de generación desconocido.');
        }
        if (explode("\n", $system, 2)[0] === UltronListTurnPrompts::GENERAL_MARK) {
            if ($listProfile !== self::BOUNDED_LIST_TURN) {
                throw new InvalidArgumentException('El transporte histórico no activa la revisión comercial actual.');
            }

            return self::COMMERCIAL_TURN;
        }
        if (explode("\n", $system, 2)[0] !== self::PROMPT_FIRST_LINE) {
            return self::LEGACY;
        }
        $payload = json_decode($user, true);
        if (! is_array($payload) || UltronListTurnContract::fromPayload($payload) === null) {
            throw new InvalidArgumentException('El prompt especializado requiere el contrato inicial de la lista.');
        }

        return $listProfile;
    }

    /**
     * JavaScript del materializador, con las plantillas PHP embebidas. Quien
     * genera el artefacto selecciona el perfil con el mismo contrato; esta
     * función solo materializa y no adivina el perfil por el mensaje entrante.
     */
    public static function javascript(): string
    {
        $templates = json_encode(self::templates(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return '(function materializeUltronEngineRequest(profile, values) {'
            .'const templates = '.$templates.';'
            .'if (!Object.prototype.hasOwnProperty.call(templates, profile)) throw new Error("Perfil de transporte desconocido.");'
            .'const resolve = value => {'
            .'if (value === null || typeof value !== "object") return value;'
            .'if (Array.isArray(value)) return value.map(resolve);'
            .'const keys = Object.keys(value);'
            .'if (keys.length === 1 && keys[0] === "$ultron_request_value") {'
            .'const name = value.$ultron_request_value;'
            .'if (!Object.prototype.hasOwnProperty.call(values, name)) throw new Error("Falta un valor del transporte.");'
            .'return values[name];}'
            .'return Object.fromEntries(keys.map(key => [key, resolve(value[key])]));};'
            .'return resolve(templates[profile]);})';
    }

    private static function materialize(mixed $template, array $values): mixed
    {
        if (! is_array($template)) {
            return $template;
        }
        if (array_keys($template) === ['$ultron_request_value']) {
            $name = $template['$ultron_request_value'];
            if (! array_key_exists($name, $values)) {
                throw new InvalidArgumentException('Falta un valor del transporte.');
            }

            return $values[$name];
        }

        return array_map(static fn (mixed $value): mixed => self::materialize($value, $values), $template);
    }
}
