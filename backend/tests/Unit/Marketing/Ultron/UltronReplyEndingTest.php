<?php

namespace Tests\Unit\Marketing\Ultron;

use App\Services\Marketing\Ultron\UltronReplyEnding as E;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Original prose only: no network, repair, business-rule change or LLM score. */
class UltronReplyEndingTest extends TestCase
{
    private const FIXTURE = __DIR__.'/../../../fixtures/ultron-studio/pt17-borradores-reales-c9.json';

    private const FAILED = 'Claro, le presento los planes que tenemos disponibles en Iron Body: {{LISTA_DE_PLANES}}. Cada plan ofrece diferentes beneficios, como acceso ilimitado al gimnasio, asesoría con entrenadores y acceso a la app con funciones variadas. ¿Le gustaría que le ayude a ver,';

    public static function examples(): array
    {
        return [
            'real original 264 character response' => [self::FAILED, E::UNCLOSED_QUESTION],
            'unfinished question alone' => ['¿Le gustaría que le ayude a ver,', E::UNCLOSED_QUESTION],
            'question left open at period' => ['¿Le gustaría conocer el gimnasio.', E::UNCLOSED_QUESTION],
            'question crosses list slot' => ['¿Desea comparar {{LISTA_DE_PLANES}}', E::UNCLOSED_QUESTION],
            'question left open before app' => ['{{LISTA_DE_PLANES}} ¿Le gustaría ver, {{APP_LINKS}}', E::UNCLOSED_QUESTION],
            'question crossed slots closes' => ['¿Desea información sobre {{LISTA_DE_PLANES}}? {{APP_LINKS}}', null],
            'unfinished exclamation' => ['¡Gracias por escribir', E::UNCLOSED_EXCLAMATION],
            'closed exclamation' => ['¡Gracias por escribir!', null],
            'comma at end' => ['Le comparto las opciones,', E::TRAILING_DELIMITER],
            'semicolon at end' => ['Le comparto las opciones;', E::TRAILING_DELIMITER],
            'colon without content' => ['Estas son las opciones:', E::TRAILING_DELIMITER],
            'trailing whitespace does not repair comma' => ["Le comparto las opciones, \n\t", E::TRAILING_DELIMITER],
            'colon followed by list is complete' => ['Planes: {{LISTA_DE_PLANES}}', null],
            'colon followed by app is complete' => ['Enlaces: {{APP_LINKS}}', null],
            'both slots are content' => ['Planes: {{LISTA_DE_PLANES}}. App: {{APP_LINKS}}', null],
            'no CTA required' => ['Estos son nuestros planes: {{LISTA_DE_PLANES}}', null],
            'no terminal period required' => ['Gracias', null],
            'short complete answer' => ['En recepción', null],
            'empty text not owned by this detector' => ['', null],
            'question without Spanish opener not new rejection' => ['Desea visitarnos?', null],
            'complete invitation' => ['{{LISTA_DE_PLANES}} ¿Le gustaría visitarnos?', null],
            'abbreviations are not broken sentences' => ['El horario es de 8:00 a.m. a 2:00 p.m.', null],
            'ellipsis is not proof of a truncated sentence' => ['Podemos revisar otras opciones…', null],
            'final preposition not a new NLP rejection' => ['El horario depende de', null],
            'Unicode question is complete' => ['¿Prefiere una sesión de movilidad o fuerza? 💪', null],
            'NFD text preserves punctuation' => ["¿Prefiere cafe\u{0301} o agua?", null],
            'nonbreaking whitespace after delimiter' => ["Le comparto las opciones:\u{00A0}", E::TRAILING_DELIMITER],
            'BOM after delimiter has explicit PHP JS semantics' => ["Le comparto las opciones,\u{FEFF}", E::TRAILING_DELIMITER],
            'NEL after delimiter has explicit PHP JS semantics' => ["Le comparto las opciones,\u{0085}", E::TRAILING_DELIMITER],
            'Unicode line separator after delimiter' => ["Le comparto las opciones;\u{2028}", E::TRAILING_DELIMITER],
            'tab CRLF after delimiter' => ["Le comparto las opciones;\t\r\n", E::TRAILING_DELIMITER],
            'guillemet literal with unmatched question mark' => ['El cartel decía «¿Qué». Estos son los planes: {{LISTA_DE_PLANES}}', null],
            'curly quote literal with a comma' => ['El mensaje citado era “¿Le gustaría ver,”', null],
            'straight quote literal with comma' => ['El mensaje citado era "¿Le gustaría ver,"', null],
            'single quote literal' => ["El mensaje citado era '¿Le gustaría ver,'", null],
            'word apostrophe is not a quote' => ["D'Angelo puede orientarle. ¿Desea visitarnos?", null],
            'quoted question does not close outer question' => ['¿Desea la opción «¿Qué?»', E::UNCLOSED_QUESTION],
            'ambiguous unmatched quote left for review' => ['El mensaje citado era «¿Le gustaría ver,', null],
            'quoted marker is opaque content' => ['La ranura es «{{LISTA_DE_PLANES}}»', null],
            'URL query is not a natural question' => ['https://example.test/download?platform=ios', null],
            'URL punctuation cannot close outside question' => ['¿Desea abrir https://example.test/download?platform=ios', E::UNCLOSED_QUESTION],
            'question can end next to a URL' => ['¿Puede abrir https://example.test/download?', null],
            'URL followed by separate closer' => ['¿Puede abrir https://example.test/download?platform=ios ?', null],
            'URL path punctuation opaque' => ['Descarga: https://example.test/path,', null],
            'www query opaque' => ['La web es www.example.test/search?q=hola', null],
            'NEL ends URL before dangling punctuation' => ["La web es https://example.test/search?q=hola\u{0085},", E::TRAILING_DELIMITER],
            'BOM ends URL before dangling punctuation' => ["La web es https://example.test/search?q=hola\u{FEFF},", E::TRAILING_DELIMITER],
            'invalid slot remains another validator responsibility' => ['{{PLAN_PRICE}}', null],
        ];
    }

    #[DataProvider('examples')]
    public function test_obvious_incomplete_endings_without_changing_original(string $raw, ?string $expected): void
    {
        $original = $raw;
        $this->assertSame($expected, E::defect($raw));
        $this->assertSame($original, $raw, 'The scanner never returns repaired prose or changes the input.');
    }

    public function test_original_failed_probe_and_53_historical_drafts_are_preserved(): void
    {
        $this->assertSame(264, mb_strlen(self::FAILED));
        $this->assertSame(E::UNCLOSED_QUESTION, E::defect(self::FAILED));
        $fixture = json_decode(file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
        $texts = array_map(static fn (array $case): array => array_column($case['engine']['drafts'], 'text'), $fixture['cases']);
        $this->assertSame($fixture['textsSha256'], hash('sha256', json_encode($texts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
        $count = 0;
        foreach ($fixture['cases'] as $case) {
            foreach ($case['engine']['drafts'] as $draft) {
                $this->assertNull(E::defect($draft['text']), $case['id'].'/'.$draft['n'].' has no new obvious ending defect; its historical length failure remains.');
                $count++;
            }
        }
        $this->assertSame(53, $count);
        $this->assertSame('FAIL', $fixture['historical']['result']);
    }

    public function test_invalid_unicode_is_not_repaired_or_mislabelled_as_writing_quality(): void
    {
        $invalid = "\xff¿Le gustaría ver,";
        $original = $invalid;
        $this->assertNull(E::defect($invalid));
        $this->assertSame($original, $invalid);
    }

    public function test_php_and_generated_javascript_scan_the_same_original_strings(): void
    {
        $cases = array_values(self::examples());
        $fixture = json_decode(file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
        foreach ($fixture['cases'] as $case) {
            foreach ($case['engine']['drafts'] as $draft) {
                $cases[] = [$draft['text'], null];
            }
        }
        $process = new Process(['node', '-e', 'const fs=require("fs");const data=JSON.parse(fs.readFileSync(0,"utf8"));const scan=eval(data.source);process.stdout.write(JSON.stringify(data.raws.map(scan)));']);
        $process->setInput(json_encode(['source' => E::javascript(), 'raws' => array_column($cases, 0)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process->mustRun();
        $actual = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(array_column($cases, 1), $actual);
        foreach ($cases as $i => [$raw, $expected]) {
            $this->assertSame(E::defect($raw), $actual[$i]);
        }
    }

    public function test_the_artifact_describes_a_detector_not_a_text_repairer(): void
    {
        $definition = E::artifactDefinition();
        $this->assertSame(E::VERSION, $definition['version']);
        $this->assertSame(['unclosed_question', 'unclosed_exclamation', 'trailing_delimiter'], $definition['reasons']);
        $this->assertTrue($definition['noQuestionOrTerminalPeriodRequired']);
        $this->assertSame(['{{LISTA_DE_PLANES}}', '{{APP_LINKS}}'], $definition['opaqueSlots']);
    }
}
