<?php

namespace Tests\Unit\UltronStudio;

use App\Services\UltronStudio\StudioLabPrompts as P;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Offline schema semantics, not provider compatibility or commercial quality. */
class StudioLabSchemaValidatorTest extends TestCase
{
    public static function validCases(): array
    {
        $plain = ['type' => 'string', 'pattern' => '^[^{}]*\\{\\{LISTA_DE_PLANES\\}\\}[^{}]*$', 'maxLength' => 264];
        $app = ['type' => 'string', 'pattern' => '^[^{}]*\\{\\{LISTA_DE_PLANES\\}\\}[^{}]*\\{\\{APP_LINKS\\}\\}$', 'maxLength' => 231];
        $reply = ['anyOf' => [$plain, $app]];

        return [
            'zero allows empty' => [['type' => 'string', 'maxLength' => 0], '', true],
            'zero rejects one' => [['type' => 'string', 'maxLength' => 0], 'a', false],
            'astral is one scalar' => [['type' => 'string', 'maxLength' => 1], '😀', true],
            'two astrals exceed one' => [['type' => 'string', 'maxLength' => 1], '😀😀', false],
            'NFC is one scalar' => [['type' => 'string', 'maxLength' => 1], 'é', true],
            'NFD is two scalars' => [['type' => 'string', 'maxLength' => 1], "e\u{0301}", false],
            'NFD at boundary' => [['type' => 'string', 'maxLength' => 2], "e\u{0301}", true],
            'ZWJ is not a single scalar' => [['type' => 'string', 'maxLength' => 3], '👩🏽‍💻', false],
            'ZWJ four scalars' => [['type' => 'string', 'maxLength' => 4], '👩🏽‍💻', true],
            'CRLF two characters' => [['type' => 'string', 'maxLength' => 1], "\r\n", false],
            'CRLF boundary' => [['type' => 'string', 'maxLength' => 2], "\r\n", true],
            'line separators' => [['type' => 'string', 'maxLength' => 2], "\u{2028}\u{2029}", true],
            'decoded JSON escapes' => [['type' => 'string', 'maxLength' => 3], "\"\n\\", true],
            'JSON NUL counts' => [['type' => 'string', 'maxLength' => 1], "\0a", false],
            'not bytes' => [['type' => 'string', 'maxLength' => 3], 'ñ😀é', true],
            'plain left boundary' => [$reply, str_repeat('ñ', 245).'{{LISTA_DE_PLANES}}', true],
            'plain right boundary' => [$reply, '{{LISTA_DE_PLANES}}'.str_repeat('😀', 245), true],
            'combined excess' => [$reply, str_repeat('a', 123).'{{LISTA_DE_PLANES}}'.str_repeat('a', 123), false],
            'APP joint boundary' => [$reply, str_repeat('a', 100).'{{LISTA_DE_PLANES}}'.str_repeat('b', 99).'{{APP_LINKS}}', true],
            'APP one excess' => [$reply, '{{LISTA_DE_PLANES}}'.str_repeat('a', 200).'{{APP_LINKS}}', false],
            'duplicate list' => [$reply, '{{LISTA_DE_PLANES}}{{LISTA_DE_PLANES}}', false],
            'duplicate APP' => [$reply, '{{LISTA_DE_PLANES}}{{APP_LINKS}}{{APP_LINKS}}', false],
            'APP must be terminal' => [$reply, '{{LISTA_DE_PLANES}}{{APP_LINKS}}a', false],
            'required APP missing' => [$app, '{{LISTA_DE_PLANES}}', false],
            'missing slot' => [$reply, 'Estos son los planes.', false],
            'raw URLs consume length' => [$reply, 'https://example.test/'.str_repeat('a', 250).'{{LISTA_DE_PLANES}}', false],
            'union no type string' => [['anyOf' => [['type' => 'integer'], ['type' => 'string']]], 'a', true],
            'union no type integer' => [['anyOf' => [['type' => 'integer'], ['type' => 'string']]], 7, true],
            'union no type rejects bool' => [['anyOf' => [['type' => 'integer'], ['type' => 'string']]], true, false],
            'union is inclusive' => [['anyOf' => [['type' => 'string'], ['type' => 'string', 'pattern' => '^a$']]], 'a', true],
            'length sibling applies' => [['anyOf' => [['type' => 'string'], ['type' => 'null']], 'maxLength' => 1], 'aa', false],
            'length sibling ignores null' => [['anyOf' => [['type' => 'string'], ['type' => 'null']], 'maxLength' => 1], null, true],
            'pattern sibling applies' => [['anyOf' => [['type' => 'string'], ['type' => 'integer']], 'pattern' => '^a$'], 'b', false],
            'string constraints ignore integer' => [['anyOf' => [['type' => 'string'], ['type' => 'integer']], 'pattern' => '^a$', 'maxLength' => 0], 7, true],
            'type sibling still applies' => [['type' => 'string', 'anyOf' => [['type' => 'string'], ['type' => 'integer']]], 7, false],
            'enum sibling still applies' => [['anyOf' => [['type' => 'string'], ['type' => 'integer']], 'enum' => ['ok']], 'other', false],
            'object constraints alongside union' => [['anyOf' => [['type' => 'object']], 'properties' => ['reply' => ['type' => 'string', 'maxLength' => 1]], 'required' => ['reply'], 'additionalProperties' => false], ['reply' => 'aa'], false],
            'nested object union' => [['type' => 'object', 'properties' => ['reply_draft' => $reply], 'required' => ['reply_draft'], 'additionalProperties' => false], ['reply_draft' => '{{LISTA_DE_PLANES}}'], true],
            'nested array union' => [['type' => 'array', 'items' => ['anyOf' => [['type' => 'string', 'maxLength' => 1], ['type' => 'integer']]]], ['ñ', 3, 'aa'], false],
            'safe integer maximum length' => [['type' => 'string', 'maxLength' => 9007199254740991], 'a', true],
        ];
    }

    #[DataProvider('validCases')]
    public function test_schema_semantics(array $schema, mixed $value, bool $expected): void
    {
        $before = $value;
        $this->assertSame($expected, P::conforms($schema, $value));
        $this->assertSame($before, $value, 'Validation never normalizes, inserts or crops the value.');
    }

    public static function invalidSchemas(): array
    {
        return [
            'empty union' => [['anyOf' => []]],
            'union map' => [['anyOf' => ['branch' => ['type' => 'string']]]],
            'union string' => [['anyOf' => 'string']],
            'union bool branch' => [['anyOf' => [['type' => 'string'], true]]],
            'union list branch' => [['anyOf' => [['type' => 'string'], ['string']]]],
            'union empty branch' => [['anyOf' => [['type' => 'string'], []]]],
            'unknown unused branch' => [['anyOf' => [['type' => 'string'], ['type' => 'string', 'minLength' => 1]]]],
            'bad length unused branch' => [['anyOf' => [['type' => 'string'], ['type' => 'string', 'maxLength' => -1]]]],
            'bad pattern unused branch' => [['anyOf' => [['type' => 'string'], ['type' => 'string', 'pattern' => '[']]]],
            'unknown absent property' => [['type' => 'object', 'properties' => ['absent' => ['type' => 'string', 'unknown' => true]]]],
            'unknown unvisited item' => [['type' => 'array', 'items' => ['type' => 'string', 'unknown' => true]]],
            'negative maxLength' => [['type' => 'string', 'maxLength' => -1]],
            'float maxLength' => [['type' => 'string', 'maxLength' => 3.5]],
            'string maxLength' => [['type' => 'string', 'maxLength' => '3']],
            'bool maxLength' => [['type' => 'string', 'maxLength' => true]],
            'null maxLength' => [['type' => 'string', 'maxLength' => null]],
            'unsafe maxLength' => [['type' => 'string', 'maxLength' => 9007199254740992]],
            'unknown root keyword' => [['type' => 'string', 'unknown' => true]],
            'unknown second type' => [['type' => ['string', 'unknown']]],
            'empty types' => [['type' => []]],
            'duplicate types' => [['type' => ['string', 'string']]],
            'bad properties value' => [['type' => 'object', 'properties' => ['x' => false]]],
            'bad additional properties' => [['type' => 'object', 'additionalProperties' => 'false']],
            'bad required' => [['type' => 'object', 'required' => [1]]],
            'duplicate required' => [['type' => 'object', 'required' => ['a', 'a']]],
            'empty enum' => [['type' => 'string', 'enum' => []]],
        ];
    }

    #[DataProvider('invalidSchemas')]
    public function test_malformed_schemas_fail_closed_before_value_or_branch_selection(array $schema): void
    {
        $this->expectException(InvalidArgumentException::class);
        P::conforms($schema, 'accepted by the first branch');
    }

    public function test_invalid_utf8_is_rejected_without_repair_under_max_length(): void
    {
        foreach (["\xff", "\xed\xa0\x80", "a\xc3"] as $invalid) {
            $before = $invalid;
            $this->assertFalse(P::conforms(['type' => 'string', 'maxLength' => 264], $invalid));
            $this->assertSame($before, $invalid);
        }
    }

    public function test_javascript_matches_php_in_all_cases_and_rejects_orphan_surrogates(): void
    {
        $samples = [];
        foreach (self::validCases() as $label => [$schema, $value, $expected]) {
            $samples[] = ['label' => $label, 'schema' => $schema, 'value' => $value, 'expected' => $expected];
        }
        foreach (self::invalidSchemas() as $label => [$schema]) {
            $samples[] = ['label' => $label, 'schema' => $schema, 'value' => 'first branch would pass', 'expected' => 'error'];
        }
        $node = P::schemaValidatorJavascript()."\n".
            'const samples = '.json_encode($samples, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).';'.
            'const checked=samples.map(sample=>{let actual;try{actual=conforms(sample.schema,sample.value);}catch(error){actual="error";}return {label:sample.label,actual};});'.
            'const orphan=String.fromCharCode(0xd800);'.
            'const unicode={orphanBounded:conforms({type:"string",maxLength:1},orphan),orphanScalarOnly:conforms({type:"string"},orphan,true),orphanHistorical:conforms({type:"string"},orphan,false),astral:conforms({type:"string",maxLength:1},"😀"),astralHistorical:conforms({type:"string"},"😀",false)};'.
            'process.stdout.write(JSON.stringify({checked,unicode}));';
        $process = new Process(['node', '-e', $node]);
        $process->mustRun();
        $result = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        foreach ($samples as $n => $sample) {
            $this->assertSame($sample['expected'], $result['checked'][$n]['actual'], $sample['label']);
        }
        $this->assertSame(['orphanBounded' => false, 'orphanScalarOnly' => false, 'orphanHistorical' => true, 'astral' => true, 'astralHistorical' => true], $result['unicode']);
        $this->assertSame('decoded_unicode_scalars', P::schemaValidationDefinition()['maxLengthUnit']);
    }
}
