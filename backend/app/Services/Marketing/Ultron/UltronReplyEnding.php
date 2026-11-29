<?php

namespace App\Services\Marketing\Ultron;

/**
 * Obvious unfinished original prose, not a general Spanish grammar checker.
 *
 * This class never returns or repairs a replacement message. Slots, URLs and
 * quoted literals are opaque content: the detector cannot inspect catalogue
 * names or punctuation inserted later by Laravel. Ambiguous unmatched quotes
 * are left to editorial review rather than turned into automatic hard fails.
 *
 * Revisión 2 (PT-17, `.8`): un original cuyo último carácter significativo es
 * una letra o un dígito acaba en una palabra sin cierre. En la medición de la
 * `.7`, 7 borradores cortados por el límite de generación («…que puede
 * consultar directamente en », «…y cómo1») pasaron como válidos porque no
 * dejaban ni una `¿` abierta ni una coma final. Un texto que termina en una
 * ranura, una URL, un literal entre comillas o cualquier otro signo (`.`, `?`,
 * `!`, `…`, `)`, `»`, un emoji) sigue sin ser defecto, y la pregunta de cierre
 * sigue sin ser obligatoria.
 */
final class UltronReplyEnding
{
    public const VERSION = 'ultron-reply-ending/2';

    public const UNCLOSED_QUESTION = 'unclosed_question';

    public const UNCLOSED_EXCLAMATION = 'unclosed_exclamation';

    public const TRAILING_DELIMITER = 'trailing_delimiter';

    /** El original acaba en una letra o un dígito: una palabra sin punto ni signo de cierre. */
    public const UNTERMINATED_SENTENCE = 'unterminated_sentence';

    private const SLOTS = ['{{LISTA_DE_PLANES}}', '{{APP_LINKS}}'];

    private const QUOTES = ['«' => '»', '“' => '”', '‘' => '’', '"' => '"', "'" => "'"];

    /** Unicode White_Space plus BOM, explicit because PHP/JS \s differ. */
    private const WHITESPACE_RANGES = [[9, 13], [32, 32], [133, 133], [160, 160], [5760, 5760],
        [8192, 8202], [8232, 8233], [8239, 8239], [8287, 8287], [12288, 12288], [65279, 65279]];

    private const URL_STOPS = ['<', '>', '"', '«', '»', '“', '”', '‘', '’'];

    /** A reason only; the original string is never normalized or shortened. */
    public static function defect(string $raw): ?string
    {
        // The existing JSON/schema decoder owns malformed Unicode. Do not
        // repair bytes or invent an unrelated quality reason for them here.
        if (! mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        $chars = preg_split('//u', $raw, -1, PREG_SPLIT_NO_EMPTY);
        $count = count($chars);
        $question = $exclamation = 0;
        $last = null;
        $i = 0;
        while ($i < $count) {
            $character = $chars[$i];
            if ($character === '{') {
                foreach (self::SLOTS as $slot) {
                    $size = strlen($slot); // The two literal slots are ASCII.
                    if (implode('', array_slice($chars, $i, $size)) === $slot) {
                        $last = 'content';
                        $i += $size;

                        continue 2;
                    }
                }
            }

            if (isset(self::QUOTES[$character]) && ($i === 0 || $chars[$i - 1] !== '\\')
                && ! ($character === "'" && $i > 0 && $i + 1 < $count
                    && self::wordCharacter($chars[$i - 1]) && self::wordCharacter($chars[$i + 1]))) {
                $close = self::QUOTES[$character];
                $j = $i + 1;
                while ($j < $count && ($chars[$j] !== $close || $chars[$j - 1] === '\\')) {
                    $j++;
                }
                $last = 'content';
                // No closer: the remainder is an ambiguous literal, not a
                // reliable automatic claim about the model's own punctuation.
                $i = $j < $count ? $j + 1 : $count;

                continue;
            }

            if (in_array($character, ['h', 'H', 'w', 'W'], true)) {
                $remaining = implode('', array_slice($chars, $i));
                if (preg_match('~\A(?:https?://|www\.)~iu', $remaining, $prefix) === 1) {
                    $j = $i;
                    while ($j < $count && ! self::whitespace($chars[$j]) && ! in_array($chars[$j], self::URL_STOPS, true)) {
                        $j++;
                    }
                    $last = 'content';
                    $ending = $chars[$j - 1];
                    // A terminal ?/! may be the surrounding prose's closer.
                    // Internal URL query punctuation cannot close a question.
                    if ($ending === '?' && $question > 0) {
                        $question--;
                    } elseif ($ending === '!' && $exclamation > 0) {
                        $exclamation--;
                    }
                    $i = $j;

                    continue;
                }
            }

            if (! self::whitespace($character)) {
                if ($character === '¿') {
                    $question++;
                } elseif ($character === '?' && $question > 0) {
                    $question--;
                } elseif ($character === '¡') {
                    $exclamation++;
                } elseif ($character === '!' && $exclamation > 0) {
                    $exclamation--;
                }
                $last = $character;
            }
            $i++;
        }

        // Los tres motivos de la revisión 1 conservan su precedencia; el de
        // la palabra sin cierre va el último. `content` es contenido opaco
        // (ranura, URL o literal entre comillas), nunca un carácter del modelo.
        return match (true) {
            $question > 0 => self::UNCLOSED_QUESTION,
            $exclamation > 0 => self::UNCLOSED_EXCLAMATION,
            in_array($last, [',', ';', ':'], true) => self::TRAILING_DELIMITER,
            $last !== null && $last !== 'content' && self::wordCharacter($last) => self::UNTERMINATED_SENTENCE,
            default => null,
        };
    }

    public static function artifactDefinition(): array
    {
        return [
            'version' => self::VERSION,
            'reasons' => [self::UNCLOSED_QUESTION, self::UNCLOSED_EXCLAMATION, self::TRAILING_DELIMITER, self::UNTERMINATED_SENTENCE],
            'opaqueSlots' => self::SLOTS,
            'quotes' => self::QUOTES,
            'whitespaceRanges' => self::WHITESPACE_RANGES,
            'urlStops' => self::URL_STOPS,
            'terminalDelimiters' => [',', ';', ':'],
            'quoteAmbiguity' => 'opaque_to_end_not_automatic_grammar_failure',
            'urlPolicy' => 'opaque_except_possible_terminal_question_or_exclamation_closer',
            'invalidUnicode' => 'defer_to_existing_decoder_without_repair',
            'unterminatedSentence' => 'last_significant_character_is_a_unicode_letter_or_digit',
            'completeEndings' => 'opaque_slot_url_or_quoted_literal_or_any_final_character_that_is_not_a_letter_or_digit',
            'reasonPrecedence' => 'unclosed_question_then_unclosed_exclamation_then_trailing_delimiter_then_unterminated_sentence',
            'closingQuestionRequired' => false,
        ];
    }

    /** Same pure scanner, usable by offline parity tests and flow fingerprints. */
    public static function javascript(): string
    {
        $definition = json_encode(self::artifactDefinition(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return str_replace('__DEFINITION__', $definition, <<<'JS'
(function ultronReplyEnding(raw) {
  const definition=__DEFINITION__;
  if(typeof raw!=='string')throw new Error('Original reply must be a string.');
  const chars=Array.from(raw);
  if(chars.some(character=>{const point=character.codePointAt(0);return point>=0xd800&&point<=0xdfff;}))return null;
  const wordCharacter=character=>/[\p{L}\p{N}]/u.test(character);
  const whitespace=character=>{const point=character.codePointAt(0);return definition.whitespaceRanges.some(([start,end])=>point>=start&&point<=end);};
  let question=0,exclamation=0,last=null,i=0;
  while(i<chars.length){
    const character=chars[i];
    if(character==='{'){
      const slot=definition.opaqueSlots.find(value=>chars.slice(i,i+value.length).join('')===value);
      if(slot){last='content';i+=slot.length;continue;}
    }
    if(Object.prototype.hasOwnProperty.call(definition.quotes,character)&&(i===0||chars[i-1]!=='\\')
      &&!(character==="'"&&i>0&&i+1<chars.length&&wordCharacter(chars[i-1])&&wordCharacter(chars[i+1]))){
      const close=definition.quotes[character];let j=i+1;
      while(j<chars.length&&(chars[j]!==close||chars[j-1]==='\\'))j++;
      last='content';i=j<chars.length?j+1:chars.length;continue;
    }
    if(['h','H','w','W'].includes(character)){
      const prefix=/^(?:https?:\/\/|www\.)/iu.exec(chars.slice(i).join(''));
      if(prefix){
        let j=i;while(j<chars.length&&!whitespace(chars[j])&&!definition.urlStops.includes(chars[j]))j++;
        last='content';const ending=chars[j-1];
        if(ending==='?'&&question>0)question--;else if(ending==='!'&&exclamation>0)exclamation--;
        i=j;continue;
      }
    }
    if(!whitespace(character)){
      if(character==='¿')question++;else if(character==='?'&&question>0)question--;
      else if(character==='¡')exclamation++;else if(character==='!'&&exclamation>0)exclamation--;
      last=character;
    }
    i++;
  }
  if(question>0)return 'unclosed_question';
  if(exclamation>0)return 'unclosed_exclamation';
  if(definition.terminalDelimiters.includes(last))return 'trailing_delimiter';
  return last!==null&&last!=='content'&&wordCharacter(last)?'unterminated_sentence':null;
})
JS);
    }

    private static function wordCharacter(string $character): bool
    {
        return preg_match('/[\p{L}\p{N}]/u', $character) === 1;
    }

    private static function whitespace(string $character): bool
    {
        $point = mb_ord($character, 'UTF-8');
        foreach (self::WHITESPACE_RANGES as [$start, $end]) {
            if ($point >= $start && $point <= $end) {
                return true;
            }
        }

        return false;
    }
}
