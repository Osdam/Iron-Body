<?php

namespace App\Services\Marketing\Ultron;

use InvalidArgumentException;

/**
 * A bounded language for the original model-written reply_draft string.
 *
 * No content is generated, inserted, normalized or shortened here. Every
 * character outside the literal slots consumes the existing rendering budget.
 * APP_LINKS, when used, is explicit and terminal. Its worst-case replacement
 * is already reserved by UltronListTurnContract.
 */
final class UltronListReplySchema
{
    public const VERSION = 'ultron-list-reply-schema/2';

    /**
     * Pattern matching and maxLength use decoded Unicode characters.
     * The caller must reject malformed Unicode before accepting a model
     * response: json_decode does this in PHP; the S3 adapter has the same
     * explicit check for unpaired UTF-16 surrogates. This deliberately uses
     * the same basic class already supported by the historical API profile.
     */
    private const CHARACTER = '[^{}]';

    private const LIST_SLOT = '\\{\\{LISTA_DE_PLANES\\}\\}';

    private const APP_SLOT = '\\{\\{APP_LINKS\\}\\}';

    private const PLAIN_PATTERN = '^'.self::CHARACTER.'*'.self::LIST_SLOT.self::CHARACTER.'*$';

    private const APP_PATTERN = '^'.self::CHARACTER.'*'.self::LIST_SLOT.self::CHARACTER.'*'.self::APP_SLOT.'$';

    /**
     * The complete payload is validated by the existing contract reader.
     * A caller cannot disable an APP reservation required by the strategy.
     *
     * Length applies to the complete model string. Subtracting the literal
     * slots leaves one combined budget for prose before and after the list.
     * The optional union belongs to this property, never the root object.
     *
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public static function schema(array $payload, bool $requireApp = false): array
    {
        $contract = UltronListTurnContract::fromPayload($payload);
        if ($contract === null) {
            throw new InvalidArgumentException('A bounded list reply requires its rendering contract.');
        }
        // Validate strategy/tools even when the caller already requires APP.
        // A true flag must not short-circuit the shared PHP/JavaScript reader.
        $strategyRequiresApp = self::strategyRequiresApp($payload);
        $requireApp = $requireApp || $strategyRequiresApp;
        if ($requireApp && ! $contract['app_links_fits']) {
            throw new InvalidArgumentException('The required APP block does not fit the list reply.');
        }

        $plain = ['type' => 'string', 'pattern' => self::PLAIN_PATTERN, 'maxLength' => $contract['raw_draft_limit']];
        if (! $contract['app_links_fits']) {
            return $plain;
        }
        $app = ['type' => 'string', 'pattern' => self::APP_PATTERN, 'maxLength' => $contract['raw_draft_limit_with_app_links']];

        return $requireApp ? $app : ['anyOf' => [$plain, $app]];
    }

    /** Fingerprinted together with the transport, not a commercial prompt. */
    public static function artifactDefinition(): array
    {
        return [
            'version' => self::VERSION,
            'algorithm' => 'pattern-and-unicode-max-length/1',
            'character' => self::CHARACTER,
            'listSlot' => self::LIST_SLOT,
            'appSlot' => self::APP_SLOT,
            'plainPattern' => self::PLAIN_PATTERN,
            'appPattern' => self::APP_PATTERN,
            'plainLengthField' => 'raw_draft_limit',
            'appLengthField' => 'raw_draft_limit_with_app_links',
            'optionalAppUnion' => 'property_anyOf',
            'appPlacement' => 'explicit_terminal',
            'requiredAppTool' => 'app_links_send',
            'unicodeDomain' => 'decoded_unicode_scalars',
            'maxFinalLimit' => UltronReplyFitter::MAX_CAP,
            'maxProseBudget' => UltronReplyFitter::MAX_CAP - 1,
        ];
    }

    /** The same pure factory used by the generated n8n request adapter. */
    public static function javascript(): string
    {
        $definition = json_encode(self::artifactDefinition(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $reader = UltronListTurnContract::javascript();

        return '(function boundedListReplySchema(payload, requireApp = false) {'
            .'const definition = '.$definition.';'
            .'const contract = '.$reader.'(payload);'
            .'if (!contract) throw new Error("A bounded list reply requires its rendering contract.");'
            .'if (typeof requireApp !== "boolean") throw new Error("Invalid required APP flag.");'
            .'let requested = [];'
            .'if (Object.prototype.hasOwnProperty.call(payload, "strategy")) {'
            .'const strategy = payload.strategy;'
            .'if (!strategy || typeof strategy !== "object" || (Array.isArray(strategy) && strategy.length !== 0)) throw new Error("Invalid list reply strategy.");'
            .'if (Object.prototype.hasOwnProperty.call(strategy, "tools_requested")) {'
            .'requested = strategy.tools_requested;'
            .'if (!Array.isArray(requested) || requested.some(tool => typeof tool !== "string")) throw new Error("Invalid list reply tools.");}}'
            .'requireApp = requireApp || requested.includes(definition.requiredAppTool);'
            .'if (requireApp && !contract.app_links_fits) throw new Error("The required APP block does not fit the list reply.");'
            .'const plain = {type:"string",pattern:definition.plainPattern,maxLength:contract[definition.plainLengthField]};'
            .'if (!contract.app_links_fits) return plain;'
            .'const app = {type:"string",pattern:definition.appPattern,maxLength:contract[definition.appLengthField]};'
            .'return requireApp ? app : {anyOf:[plain,app]};'
            .'})';
    }

    /** @param array<string,mixed> $payload */
    private static function strategyRequiresApp(array $payload): bool
    {
        if (! array_key_exists('strategy', $payload)) {
            return false;
        }
        $strategy = $payload['strategy'];
        // An empty PHP map decodes to [], whereas JavaScript keeps {}.
        if (! is_array($strategy) || ($strategy !== [] && array_is_list($strategy))) {
            throw new InvalidArgumentException('Invalid list reply strategy.');
        }
        $requested = array_key_exists('tools_requested', $strategy) ? $strategy['tools_requested'] : [];
        if (! is_array($requested) || ! array_is_list($requested)
            || array_filter($requested, static fn ($tool) => ! is_string($tool)) !== []) {
            throw new InvalidArgumentException('Invalid list reply tools.');
        }

        return in_array('app_links_send', $requested, true);
    }
}
