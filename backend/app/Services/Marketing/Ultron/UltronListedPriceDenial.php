<?php

namespace App\Services\Marketing\Ultron;

use App\Services\Marketing\SalesAgentDecisionSchema;

/**
 * PRECIO NEGADO JUNTO A LA LISTA QUE LO MUESTRA (PT-17, revisión `.8` del
 * contrato c9).
 *
 * En el turno de lista, Laravel sustituye la ranura por la lista oficial, que
 * lleva el nombre Y EL PRECIO de cada plan. El modelo no ve las cifras y a
 * veces escribe que no puede darlas («no puedo indicar cifras exactas aquí»)
 * o manda a buscarlas a otro sitio («consulte los precios en la app»), justo
 * al lado de la lista que las muestra. En la medición de la `.7`, de las 17
 * respuestas válidas 12 negaban el precio y otras 2 remitían a otro sitio, y
 * nada lo frenaba.
 *
 * Es un detector conservador de formas evidentes, no un juez semántico del
 * español. Mira SOLO la prosa original fuera de las ranuras y de las URL,
 * frase a frase, en minúsculas y sin tildes. No devuelve ni repara un texto:
 * da un motivo o null. Una paráfrasis que no reconoce se queda sin marcar.
 *
 * ANTE LA DUDA, NO MARCA. Vetar un texto correcto cuesta una respuesta del
 * modelo; dejar pasar una paráfrasis rara, no. Por eso una remisión solo
 * cuenta cuando lo consultado es el precio, y nunca en una frase que dice que
 * el precio está en la lista o que no hace falta ir a otro sitio
 * ({@see self::NOT_A_REDIRECTION}): la guía del redactor pide justo esas frases.
 *
 * PURA. Dónde aplica (solo el contrato c9 de lista explícita) lo decide
 * {@see UltronDraftDefects::listedPriceDenied()}.
 */
final class UltronListedPriceDenial
{
    public const VERSION = 'ultron-listed-price-denial/1';

    /** Niega o retiene el precio: «no puedo dar cifras», «no se incluyen precios». */
    public const PRICE_WITHHELD = 'price_withheld';

    /** Remite a otro sitio por el precio: «consulte los precios en la app». */
    public const PRICE_REDIRECTED = 'price_redirected';

    private const SLOTS = ['{{LISTA_DE_PLANES}}', '{{APP_LINKS}}'];

    /** Como en {@see UltronReplyEnding}: hasta un espacio o un delimitador de cita. */
    private const URL = '~(?:https?://|www\.)[^\s<>"«»“”‘’]*~iu';

    /** Lo que cierra una frase. El punto y coma no: «los precios varían; puede consultarlos en la app» es una sola. */
    private const SENTENCE_BREAK = '/[.!?¡¿…\r\n]+/u';

    /**
     * NO REMITE quien sitúa el precio en la lista («los precios son los de la
     * lista», «mire la lista de arriba», «aquí mismo le comparto los precios»)
     * ni quien dice que no hace falta ir a otro sitio («sin necesidad de
     * consultar la app», «no necesita…», «no hace falta…»). Una frase así no
     * se mira para {@see self::PRICE_REDIRECTED}; negar el precio sigue
     * contando aunque nombre la lista.
     */
    private const NOT_A_REDIRECTION = '/\b(?:lista|arriba)\b|\baqui\s+mismo\b|\baqui\s+(?:(?:le|les|te)\s+)?(?:comparto|dejo|presento|muestro|envio|tiene|tienen|encuentra|estan|van)\b|\b(?:estan|van|aparecen|figuran)\s+aqui\b|\bsin\s+necesidad\s+de\b|\bno\s+(?:necesita[ns]?|hace\s+falta|es\s+necesario)\b/u';

    // ── Vocabulario, sobre el texto ya en minúsculas y sin tildes ───────────

    /** El precio, como lo nombra la prosa. */
    private const PRICE = '(?:precios?|cifras?|valor(?:es)?|costos?|costes?|tarifas?|montos?|importes?|cuanto\s+(?:cuestan?|valen?))';

    /**
     * Lo que NO es el precio de la lista aunque lleve una de sus palabras: un
     * recargo, un precio rebajado o distinto («no puedo darle un precio
     * especial») y las cifras de otra cosa («cifras exactas de pérdida de peso»).
     */
    private const NOT_THE_LISTED_PRICE = '(?!\s+(?:adicional(?:es)?|extras?|ocult[oa]s?|especial(?:es)?|diferencial(?:es)?|diferentes?|distint[oa]s?|preferencial(?:es)?|promocional(?:es)?|reducid[oa]s?|rebajad[oa]s?|menor(?:es)?|mayor(?:es)?|mejor(?:es)?|mas\s+(?:baj[oa]s?|alt[oa]s?|economic[oa]s?)|con\s+descuento|(?:de|por)\s+(?:la\s+)?(?:inscripcion|matricula|afiliacion|cancelacion|mantenimiento|reactivacion)|(?:(?:exact|especific|precis|concret)[oa]s?\s+)?(?:de|sobre)\s+(?:(?:la|el|los|las|su|sus)\s+)?(?:peso|perdida|resultados?|kilos?|calorias|grasa|masa|medidas|asistencia|aforo|ocupacion|tiempos?|plazos?|avances?|progreso)))';

    private const DETERMINER = '(?:los|las|el|la|sus|su|nuestros|nuestras|esos|esas|estos|estas|dichos|dichas)';

    private const CLITIC = '(?:le|les|te|se|me|nos|lo|los|la|las)';

    /** Quien niega: «no puedo», «tampoco puedo», «nunca compartimos», «ni damos». */
    private const NEGATION = '(?:no|tampoco|nunca|ni)';

    /** Lo que sigue a la negación: poder, deber o estar autorizado. `poder`, por «lamento no poder compartir…». */
    private const MODAL = '(?:puedo|podemos|puede|pueden|poder|podria|podriamos|podre|podremos|debo|debemos|debe|deberia|est(?:oy|amos)\s+(?:autorizad|facultad|habilitad)[oa]s?|(?:tengo|tenemos)\s+(?:permitido|permiso|autorizacion)|(?:me|nos)\s+es\s+posible|es\s+posible|esta\s+permitido|(?:me|nos)\s+permiten|se\s+(?:me\s+|nos\s+)?permite|se\s+pueden?)';

    /** Entre el modal y su infinitivo: «no puedo por este medio indicar», «no estoy autorizado a dar». */
    private const TO_VERB = '(?:\s+(?:a|para|de|en|por|este|esta|medio|canal|mensaje|momento|via|ahora|aqui|aun|todavia|ya|lamentablemente|actualmente|directamente)){0,4}\s+';

    /** Dar el dato, en infinitivo. `ofrecer` queda fuera a propósito: «no puedo ofrecer descuentos». */
    private const GIVE = '(?:dar|indicar|compartir|informar|proporcionar|brindar|mencionar|incluir|detallar|decir|confirmar|facilitar|suministrar|enviar|especificar|precisar|revelar|mostrar|hablar)';

    /**
     * Decir el dato. Con «la mensualidad» solo cuentan estos verbos: la
     * mensualidad es también la membresía, y «no puede compartir la
     * mensualidad con otra persona» no niega ningún precio.
     */
    private const TELL = '(?:indicar|informar|decir|mencionar|confirmar|especificar|precisar|detallar|revelar)';

    /** Dar el dato, en primera persona. La tercera persona suelta («el plan no incluye…») no cuenta. */
    private const I_GIVE = '(?:incluyo|incluimos|detallo|detallamos|comparto|compartimos|doy|damos|indico|indicamos|informo|informamos|menciono|mencionamos|muestro|mostramos|proporciono|proporcionamos|brindo|brindamos|facilito|facilitamos|envio|enviamos|especifico|especificamos)';

    /** Dar el dato, con «se»: «no se incluyen», «no se detallan». */
    private const IS_GIVEN = '(?:incluyen?|detallan?|comparten?|indican?|informan?|mencionan?|muestran?|envian?|especifican?|dan|facilitan?|proporcionan?|brindan?)';

    /** Tener el dato: «no manejo precios por este medio», «no cuento con los precios». */
    private const HAVES = '(?:manejo|manejamos|tengo|tenemos|cuento\s+con|contamos\s+con|dispongo\s+de|disponemos\s+de)';

    /**
     * Entre el verbo y el precio: sin cambiar de oración, sin descuentos ni
     * otro precio, y sin que el precio sea un complemento («no se incluyen
     * clases por ese precio»).
     */
    private const GAP = '(?:(?!\b(?:pero|aunque|sino|porque|descuent\w{0,20}|rebaj\w{0,20}|promocion\w{0,20}|ofert\w{0,20}|otr[oa]s?|mejor(?:es)?|menor(?:es)?|mayor(?:es)?)\b|\b(?:(?:por|a|con)\s+(?:es[eo]s?|est[eo]s?|el|un|dicho|su|tal)|al)\s+(?:mism[oa]s?\s+)?'.self::PRICE.'\b)[^,;:]){0,40}?';

    /** Calificativos del precio: «los precios exactos de cada plan». */
    private const QUALIFIERS = '(?:\s+(?:de|del|la|las|los|el|cada|en|por|mensualidad(?:es)?|mensual(?:es)?|plan(?:es)?|(?:exact|especific|precis|concret)[oa]s?|oficial(?:es)?|actual(?:es)?|aun|todavia|ahora|este|medio|canal|mensaje|momento|aqui)){0,6}';

    /** Consultar en sentido estricto: su complemento no es el propio destino («acceder al gimnasio» no entra). */
    private const CONSULT = '(?:consult\w{0,20}|verifi\w{0,20}|averigu\w{0,20}|pregunt\w{0,20}|contact\w{0,20})';

    /** Ir al destino. Solo cuenta detrás de un tema que ya es el precio: «para más información sobre precios, visite nuestra app». */
    private const GO = '(?:visit\w{0,20}|descarg\w{0,20}|acer(?:c|qu)\w{0,20}|comuni(?:c|qu)\w{0,20}|escrib\w{0,20}|llam\w{0,20}|ingres\w{0,20}|diri[gj]\w{0,20}|revis\w{0,20})';

    /** Enterarse del precio: solo cuenta cuando el precio es su complemento. */
    private const LEARN = '(?:consult\w{0,20}|verifi\w{0,20}|averigu\w{0,20}|pregunt\w{0,20}|obten\w{0,20}|obtien\w{0,20}|obteng\w{0,20}|revis\w{0,20}|solicit\w{0,20}|conoc\w{0,20}|conozc\w{0,20}|ver|vea|vean|encontr\w{0,20}|encuentr\w{0,20})';

    /** Los mismos verbos con el precio como pronombre pegado: «consultarlos», «verlas», «obténgalo». */
    private const LEARN_IT = '(?:(?:consult|verifi|averigu|pregunt|obten|obteng|revis|solicit|conoc|conozc|encontr|encuentr)\w{0,8}?|ver|vea)l[oa]s?';

    /** «cómo/dónde … el precio»: el infinitivo de la pregunta indirecta. */
    private const FIND_OUT = '(?:obtener|conseguir|consultar|conocer|averiguar|verificar|revisar|ver|encontrar|solicitar)';

    private const HOW = '\b(?:como|donde)\s+(?:(?:se\s+)?(?:puede|pueden|podria|podra|pueda|puedo|podemos)\s+)?';

    private const MAY = '(?:puede|pueden|puedes|podra|podran|podria|podrian)';

    /** A dónde se remite. */
    private const DESTINATION = '(?:app|aplicacion|gimnasio|sedes?|recepcion|asesor(?:a|es|as)?|canal(?:es)?|pagina|sitio|web|sucursal(?:es)?|instalaciones)';

    /** Del verbo al destino, sin otro complemento en medio: «directamente en nuestra app», «a un asesor». */
    private const ADVERB = '(?:directamente|tambien|siempre|facilmente|unicamente|solo|exclusivamente)';

    private const AT = '(?:en|a|al|con|desde|por|mediante|a\s+traves\s+de)';

    private const ITS = '(?:la|el|los|las|un|una|nuestr[oa]s?|su|sus)';

    /** De qué habla la frase, para «cómo obtener esa información». */
    private const PRICE_TOPIC = '(?:precios?|cifras?|valor(?:es)?|costos?|costes?|tarifas?|montos?|importes?|mensualidad(?:es)?|cuanto\s+(?:cuestan?|valen?))';

    /**
     * Las familias, en su orden de precedencia. Cada patrón se aplica a UNA
     * frase y todo cuantificador sobre un comodín, una clase o `\w` lleva
     * tope (solo `\s+` queda abierto, y la frase llega con los espacios ya
     * colapsados): no hay retroceso sin límite por largo que sea el texto.
     *
     * @return array<string,array<string,string>> motivo → [familia => patrón]
     */
    public static function patterns(): array
    {
        $price = '\b'.self::PRICE.'\b';
        $listed = $price.self::NOT_THE_LISTED_PRICE;
        $no = '\b'.self::NEGATION.'\s+(?:'.self::CLITIC.'\s+){0,2}';
        $enclitic = '(?:l[eao]s?|te|nos|se(?:l[oa]s?)?)?\b';
        $give = self::GIVE.$enclitic;
        $prefers = '\b(?:prefiero|prefiere|prefieren|preferimos|preferiria|prefeririamos)\s+no\s+';
        // El destino como lugar («consultarlos en la app») y el destino como complemento del verbo («consulte la app»).
        $at = '(?:\s+'.self::ADVERB.')?\s+'.self::AT.'\s+(?:'.self::ITS.'\s+)?'.self::DESTINATION.'\b';
        $to = '(?:\s+'.self::ADVERB.')?(?:\s+'.self::AT.')?(?:\s+'.self::ITS.')?\s+'.self::DESTINATION.'\b';

        return [
            self::PRICE_WITHHELD => [
                // «no puedo indicar cifras exactas», «tampoco puedo indicarle los precios», «lamento no poder compartir los precios».
                'cannot_give' => '/'.$no.self::MODAL.'\b'.self::TO_VERB.$give.self::GAP.$listed.'/u',
                // «no puedo indicarle la mensualidad por este medio», «prefiero no decirle la mensualidad».
                'cannot_tell_fee' => '/(?:'.$no.self::MODAL.'\b'.self::TO_VERB.'|'.$prefers.')'.self::TELL.$enclitic.'\s+(?:'.self::DETERMINER.'\s+)?mensualidad(?:es)?\b'.self::NOT_THE_LISTED_PRICE.'/u',
                // «no incluyo precios», «no se detallan los precios», «no compartimos cifras».
                'does_not_give' => '/'.$no.'(?:'.self::I_GIVE.'|se\s+'.self::IS_GIVEN.')\b'.self::GAP.$listed.'/u',
                // «no manejo precios por este medio», «no cuento con los precios exactos».
                'does_not_have' => '/'.$no.self::HAVES.'\s+(?:(?:acceso\s+a|informacion\s+(?:de|sobre)|datos\s+de|detalles?\s+de)\s+)?(?:'.self::DETERMINER.'\s+)?'.$price.'(?=\s*$|\s*,|\s+(?:(?:exact|especific|precis|concret)[oa]s?|oficial(?:es)?|actual(?:es)?|disponibles?|a\s+la\s+mano|aqui|ahora|por\s+(?:este|esta|aqui|ahora|el\s+momento)|en\s+est[ea]|de\s+(?:los|las|la|cada|nuestros)|para\s+(?:dar|compartir|indicar|enviar))\b)/u',
                // «este mensaje no incluye precios», «este canal no muestra las cifras». «No incluye TODOS los planes y precios» dice otra cosa: que la lista es parcial.
                'message_lacks' => '/\b(?:mensaje|canal|medio|chat|conversacion|respuesta|lista)\s+no\s+(?:incluye|contiene|muestra|detalla|trae|lleva|indica)\b(?![^,;:]{0,40}?\btod[oa]s?\b)'.self::GAP.$listed.'/u',
                // «prefiero no dar cifras específicas».
                'prefers_not' => '/'.$prefers.$give.self::GAP.$listed.'/u',
                // «los precios no están disponibles por este medio», «no hay precios disponibles». De «precios especiales» no habla.
                'unavailable' => '/(?:'.$listed.self::QUALIFIERS.'\s+no\s+(?:estan?|estaran?|se\s+encuentran?)\s+(?:aun\s+|todavia\s+)?disponibles?\b|\bno\s+hay\s+(?:'.self::DETERMINER.'\s+)?'.$listed.'(?:\s+[a-z]{1,30}){0,2}?\s+disponibles?\b)/u',
                // «los precios no los menciono aquí», «los precios no los puedo compartir», «sobre el costo mensual, no puedo indicarlo».
                'does_not_give_them' => '/'.$price.self::QUALIFIERS.',?\s+no\s+(?:(?:le|les|se|me|nos)\s+)?(?:(?:los|las|lo|la)\s+(?:'.self::I_GIVE.'\b|'.self::MODAL.'\b'.self::TO_VERB.self::GIVE.'\b)|'.self::MODAL.'\b'.self::TO_VERB.self::GIVE.'(?:se)?l[oa]s?\b)/u',
                // «los precios no se comparten por este medio», «…, pero los precios no se pueden indicar».
                'are_not_given' => '/(?:^|[,:]\s*|\b(?:y|pero|que|aunque)\s+)'.self::DETERMINER.'\s+'.$price.self::QUALIFIERS.'\s+no\s+se\s+(?:'.self::IS_GIVEN.'|pueden?'.self::TO_VERB.self::GIVE.')\b/u',
            ],
            self::PRICE_REDIRECTED => [
                /*
                 * Lo consultado ES el precio, en una de estas formas:
                 *  - antepuesto, con su pronombre delante o pegado al verbo: «los precios específicos los puede
                 *    consultar en nuestra app», «los precios puede consultarlos en la app»;
                 *  - con el pronombre pegado, tras un corte de oración y sin otro sustantivo delante del verbo:
                 *    «los precios varían…; puede consultarlos en la app» sí, «…; las formas de pago puede consultarlas» no;
                 *  - en relativa: «un precio diferente que puede consultar en la app».
                 */
                'price_then_consult' => '/'.$price.'(?:'
                    .self::QUALIFIERS.',?\s+(?:(?:los|las|lo|la)\s+(?:'.self::MAY.'\s+)?'.self::LEARN.'|(?:(?:usted|tambien)\s+)?'.self::MAY.'\s+'.self::LEARN_IT.')\b'
                    .'|[^:]{0,60}?(?:[,;]\s*|\b(?:y|pero|aunque)\s+)(?:(?:usted|tambien|si\s+(?:desea|quiere|gusta),?|por\s+favor)\s+){0,2}(?:(?:'.self::MAY.'|le\s+recomiendo|le\s+invito\s+a|le\s+sugiero)\s+)?'.self::LEARN_IT.'\b'
                    .'|[^,;:]{0,30}?\bque\s+(?:(?:usted|tambien)\s+)?'.self::MAY.'\s+'.self::FIND_OUT.'\b'
                    .')'.$at.'/u',
                // «puede conocer las tarifas en nuestra sede», «verifique el costo exacto con un asesor».
                'learn_price_at' => '/\b'.self::LEARN.'\b[^,;:]{0,30}?'.$price.self::QUALIFIERS.'(?:\s+(?:directamente|tambien|siempre|facilmente))?\s+(?:en|a|al|con|desde|por|mediante|a\s+traves\s+de)\s+(?:[a-z]{1,30}\s+){0,3}?'.self::DESTINATION.'\b/u',
                // «consulte la app para conocer los precios», «pregunte en recepción por las tarifas».
                'consult_for_price' => '/\b'.self::CONSULT.'\b[^,;:]{0,40}?\b'.self::DESTINATION.'\b[^;:]{0,40}?\b(?:para|por|sobre|acerca\s+de|respecto\s+a)\b[^,;:]{0,30}?'.$price.'/u',
                // «le invito a descargar nuestra app para conocer los precios exactos»: el destino y, detrás, para qué.
                'destination_for_price' => '/\b'.self::DESTINATION.'\b[^;:]{0,40}?\bpara\s+(?:'.self::FIND_OUT.'|saber)\s+(?:'.self::DETERMINER.'\s+)?'.$price.'/u',
                // El precio es el tema y el verbo manda al destino: «sobre precios, consulte la app», «para conocer los precios exactos, le invito a descargar nuestra app».
                // El verbo va tras la PRIMERA coma, sin otra cláusula en medio: «sobre el costo, es el que aparece junto a cada plan, y puede descargar nuestra app para inscribirse» responde y no remite.
                'to_learn_price_go' => '/\b(?:(?:sobre|respecto\s+al?|en\s+cuanto\s+al?|acerca\s+del?)\s+(?:'.self::DETERMINER.'\s+)?|para\s+(?:(?:'.self::FIND_OUT.'|saber)\s+)?(?:'.self::DETERMINER.'\s+)?)'.$price.'[^,;:]{0,60}?,\s*(?:(?:por\s+favor|le\s+invito\s+a|le\s+recomiendo|le\s+sugiero|puede|pueden|podra|usted|tambien|si\s+(?:desea|quiere|gusta),?)\s+){0,3}(?:'.self::CONSULT.'|'.self::GO.')\b'.$to.'/u',
                // «los precios están disponibles en nuestra app», «los precios se manejan directamente en el gimnasio».
                'price_is_at' => '/'.$price.self::QUALIFIERS.'\s+(?:tambien\s+)?(?:estan?|estaran?|se\s+(?:encuentran?|manejan?|consultan?|informan?|indican?|dan|entregan?|confirman?|obtienen?|solicitan?|ven))(?:\s+(?:disponibles?|publicad[oa]s?|actualizad[oa]s?))?'.$at.'/u',
                // «cómo puede consultar los precios», «dónde ver el costo».
                'how_to_get_price' => '/'.self::HOW.'(?:'.self::FIND_OUT.'|acceder\s+a)\s+(?:(?:a|de)\s+)?(?:'.self::DETERMINER.'\s+)?'.$price.'/u',
                // «cómo obtener esa información», «cómo consultarlos»: solo si la frase habla del precio.
                'how_to_get_it' => '/^(?=.{0,400}?\b'.self::PRICE_TOPIC.'\b).{0,400}?'.self::HOW.'(?:'.self::FIND_OUT.'l[oa]s?\b|(?:'.self::FIND_OUT.'|acceder\s+a)\s+(?:esa|esta|dicha|la|mas|toda\s+la)\s+informacion\b)/u',
            ],
        ];
    }

    /** Un motivo o null. El original no se normaliza ni se acorta para quien llama. */
    public static function defect(string $raw): ?string
    {
        // Como en {@see UltronReplyEnding}: el Unicode roto es del decodificador, no de esta regla.
        if (! mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        $sentences = self::sentences($raw);
        foreach (self::patterns() as $reason => $patterns) {
            foreach ($sentences as $sentence) {
                if ($reason === self::PRICE_REDIRECTED && preg_match(self::NOT_A_REDIRECTION, $sentence) === 1) {
                    continue;
                }
                foreach ($patterns as $pattern) {
                    if (preg_match($pattern, $sentence) === 1) {
                        return $reason;
                    }
                }
            }
        }

        return null;
    }

    /** Entra en la huella del motor: cambiar un patrón cambia la huella. */
    public static function artifactDefinition(): array
    {
        return [
            'version' => self::VERSION,
            'reasons' => [self::PRICE_WITHHELD, self::PRICE_REDIRECTED],
            'opaqueSlots' => self::SLOTS,
            'url' => self::URL,
            'sentenceBreak' => self::SENTENCE_BREAK,
            'normalization' => 'lowercase_without_accents',
            'scope' => 'one_sentence_of_original_prose_outside_slots_and_urls',
            'patterns' => self::patterns(),
            'notARedirection' => self::NOT_A_REDIRECTION,
            'whenInDoubt' => 'unmarked',
            'unknownParaphrases' => 'unmarked_not_automatic_failure',
            'invalidUnicode' => 'defer_to_existing_decoder_without_repair',
            'repairs' => false,
        ];
    }

    /**
     * La prosa frase a frase, sin ranuras ni URL, en minúsculas y sin tildes.
     *
     * @return list<string>
     */
    private static function sentences(string $raw): array
    {
        // La ranura corta la frase: lo que va antes y después de la lista no es la misma oración.
        $prose = str_replace(self::SLOTS, "\n", $raw);
        $prose = (string) preg_replace(self::URL, ' ', $prose);
        $normal = strtr(SalesAgentDecisionSchema::normalize($prose), ['ü' => 'u']);
        // Tildes descompuestas (NFD): la letra base ya está, sobra la marca.
        $normal = (string) preg_replace('/[\x{0300}-\x{036F}]/u', '', $normal);
        $out = [];
        foreach (preg_split(self::SENTENCE_BREAK, $normal) ?: [] as $sentence) {
            $sentence = trim((string) preg_replace('/\s+/u', ' ', $sentence));
            if ($sentence !== '') {
                $out[] = $sentence;
            }
        }

        return $out;
    }
}
