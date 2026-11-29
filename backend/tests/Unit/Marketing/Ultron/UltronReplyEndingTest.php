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
            // Revisión 2 (PT-17, `.8`): estas tres acababan en una palabra y eran null; ahora son `unterminated_sentence`.
            'a bare final word is unterminated since revision 2' => ['Gracias', E::UNTERMINATED_SENTENCE],
            'a short answer still needs its closing mark since revision 2' => ['En recepción', E::UNTERMINATED_SENTENCE],
            'empty text not owned by this detector' => ['', null],
            'question without Spanish opener not new rejection' => ['Desea visitarnos?', null],
            'complete invitation' => ['{{LISTA_DE_PLANES}} ¿Le gustaría visitarnos?', null],
            'abbreviations are not broken sentences' => ['El horario es de 8:00 a.m. a 2:00 p.m.', null],
            'ellipsis is not proof of a truncated sentence' => ['Podemos revisar otras opciones…', null],
            'a final preposition is a word without closure since revision 2' => ['El horario depende de', E::UNTERMINATED_SENTENCE],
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
            // ── Revisión 2: el original acaba en una letra o un dígito ──────
            'word after the list' => ['{{LISTA_DE_PLANES}} Con gusto le ayudo', E::UNTERMINATED_SENTENCE],
            'cut in the middle of a clause' => ['Cada plan tiene un costo diferente que puede consultar directamente en ', E::UNTERMINATED_SENTENCE],
            'digit glued to the last word' => ['Puedo orientarle sobre cuál se ajusta mejor y cómo1', E::UNTERMINATED_SENTENCE],
            'number at the end' => ['Cada plan tiene una duración de 30', E::UNTERMINATED_SENTENCE],
            'accented final letter' => ['Con gusto le ayudaré', E::UNTERMINATED_SENTENCE],
            'final ñ' => ['Lo esperamos en la mañana y en el otoñ', E::UNTERMINATED_SENTENCE],
            'nonbreaking space after the last word' => ["Le puedo orientar por los canales de \u{00A0}", E::UNTERMINATED_SENTENCE],
            'line breaks after the last word' => ["Con gusto le ayudo\r\n\t", E::UNTERMINATED_SENTENCE],
            'unclosed question wins over the bare word' => ['Estos son los planes. ¿Desea que le', E::UNCLOSED_QUESTION],
            'unclosed exclamation wins over the bare word' => ['¡Con gusto le ayudo', E::UNCLOSED_EXCLAMATION],
            'period closes' => ['Con gusto le ayudo.', null],
            'question closes' => ['{{LISTA_DE_PLANES}} ¿Cuál le interesa?', null],
            'exclamation closes' => ['¡Con gusto le ayudo!', null],
            'closing parenthesis is not a bare word' => ['Abrimos todos los días (también festivos)', null],
            'closing guillemet belongs to a quoted literal' => ['El plan más pedido es el «primero»', null],
            'emoji after the last word' => ['Con gusto le ayudo 💪', null],
            'other final symbol' => ['La ocupación a esa hora es del 80 %', null],
            'ends in the list slot' => ['Con gusto, estos son los planes {{LISTA_DE_PLANES}}', null],
            'ends in the app slot' => ['Planes: {{LISTA_DE_PLANES}}. Descargue la app {{APP_LINKS}}', null],
            'ends in a URL' => ['Descárguela en https://example.test/app', null],
            'slot then whitespace is still content' => ["Planes: {{LISTA_DE_PLANES}} \n", null],
            // Límite declarado: una tilde descompuesta (NFD) al final es una marca, no una letra.
            'decomposed final accent is left unmarked' => ["Con gusto le ayudare\u{0301}", null],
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

    /**
     * PT-17, revisión `.8`. Los 34 borradores de la medición de la `.7`
     * ({@see Pt17MedicionC97}): 20 de los 29 de los casos principales llegaron
     * al límite de generación (264 caracteres crudos) y la revisión 1 solo vio
     * 12, los que dejaban una `¿` abierta. De los otros 8, uno cierra bien
     * justo en el límite y 7 acababan en una palabra: pasaron `ai/check` y
     * fueron la respuesta del turno.
     */
    public function test_the_seven_truncated_drafts_that_revision_1_accepted_are_now_incomplete(): void
    {
        $counts = ['unterminated_sentence' => 0, 'unclosed_question' => 0, 'complete' => 0];
        foreach (Pt17MedicionC97::BORRADORES as $i => $draft) {
            $original = $draft['texto'];
            $this->assertSame($draft['cierre'], E::defect($draft['texto']), "index {$i}, case {$draft['caso']}, draft {$draft['borrador']}");
            $this->assertSame($original, $draft['texto']);
            $counts[$draft['cierre'] ?? 'complete']++;
            // What `ai/check` said in `.7` is exactly what revision 1 could see.
            if ($draft['pass_en_la_7'] === false) {
                $this->assertSame(E::UNCLOSED_QUESTION, $draft['cierre'], "index {$i}: revision 1 already rejected it");
            }
        }
        $this->assertSame(['unterminated_sentence' => 7, 'unclosed_question' => 12, 'complete' => 15], $counts);

        $passed = [];
        foreach (Pt17MedicionC97::CORTADOS_QUE_PASARON as $i) {
            $draft = Pt17MedicionC97::BORRADORES[$i];
            $this->assertSame([true, 'model', true], [$draft['final'], $draft['origen'], $draft['pass_en_la_7']], "index {$i}: sent as a valid model reply in `.7`");
            $this->assertSame(E::UNTERMINATED_SENTENCE, E::defect($draft['texto']), "index {$i}");
            $passed[] = $draft['caso'];
        }
        $this->assertSame([1, 3, 9, 11, 15, 20, 21], $passed, 'the seven cases whose truncated text was delivered');

        // Every draft that reached the 264-character raw limit is now an incomplete ending…
        foreach (Pt17MedicionC97::BORRADORES as $i => $draft) {
            if (mb_strlen($draft['texto']) === 264 && ! preg_match('/[.?!]\z/u', $draft['texto'])) {
                $this->assertNotNull(E::defect($draft['texto']), "index {$i}");
            }
        }
        // …and none of the 15 that end in a closing mark is touched, including the five controls.
        foreach ([6, 12, 18, 24, 25] as $control) {
            $finals = array_values(array_filter(Pt17MedicionC97::BORRADORES, static fn (array $d): bool => $d['caso'] === $control && $d['final']));
            $this->assertCount(1, $finals);
            $this->assertNull(E::defect($finals[0]['texto']), "control case {$control}");
        }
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
        // Revision 2: the `.7` measurement, with its unterminated sentences.
        foreach (Pt17MedicionC97::BORRADORES as $draft) {
            $cases[] = [$draft['texto'], $draft['cierre']];
        }
        $this->assertContains(E::UNTERMINATED_SENTENCE, array_column($cases, 1));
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
        $this->assertSame('ultron-reply-ending/2', E::VERSION);
        $this->assertSame(E::VERSION, $definition['version']);
        // Revision 2: the fourth reason comes last, so the first three keep their precedence.
        $this->assertSame(['unclosed_question', 'unclosed_exclamation', 'trailing_delimiter', 'unterminated_sentence'], $definition['reasons']);
        // Revision 2 replaces `noQuestionOrTerminalPeriodRequired => true`: a closing question is
        // still optional, but an original that ends in a letter or a digit is no longer complete.
        $this->assertArrayNotHasKey('noQuestionOrTerminalPeriodRequired', $definition);
        $this->assertFalse($definition['closingQuestionRequired']);
        $this->assertSame('last_significant_character_is_a_unicode_letter_or_digit', $definition['unterminatedSentence']);
        $this->assertSame('opaque_slot_url_or_quoted_literal_or_any_final_character_that_is_not_a_letter_or_digit', $definition['completeEndings']);
        $this->assertSame('unclosed_question_then_unclosed_exclamation_then_trailing_delimiter_then_unterminated_sentence', $definition['reasonPrecedence']);
        $this->assertSame(['{{LISTA_DE_PLANES}}', '{{APP_LINKS}}'], $definition['opaqueSlots']);
        $this->assertStringContainsString($definition['version'], E::javascript(), 'The JavaScript twin embeds the same definition.');
    }
}
