<?php

namespace Tests\Unit\Marketing\Ultron;

use App\Services\Marketing\Ultron\UltronListedPriceDenial as D;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PT-17, revisión `.8` · EL PRECIO NEGADO JUNTO A LA LISTA QUE LO MUESTRA.
 *
 * Lo que se fija:
 *  1. Sobre los 34 borradores reales de la medición de la `.7`
 *     ({@see Pt17MedicionC97}): los 12 finales que niegan, los respaldos de
 *     los casos 10 y 13 y las remisiones de los casos 4, 7, 15, 17 y 19 se
 *     marcan; los cinco controles y los finales de los casos 5, 22 y 23, no.
 *  2. Cada familia, con una frase suya, y lo que NO es negar el precio de la
 *     lista (un recargo, un descuento, otro precio, las cifras de otra cosa).
 *  3. Siempre dentro de UNA frase y solo en la prosa: la ranura corta la
 *     frase y ni ella ni una URL se miran.
 *  4. Pura y acotada: no toca el original, deja el Unicode roto a quien le
 *     toca y no tiene retroceso sin límite.
 *  5. Tras la revisión independiente: ante la duda no marca (las siete frases
 *     correctas que vetaba, I-1), reconoce el espejo de las formas que ya
 *     veía (las ocho que dejaba pasar, I-2) y da lo mismo, borrador a
 *     borrador, sobre los 53 de la medición c9 original.
 */
class UltronListedPriceDenialTest extends TestCase
{
    public function test_el_corpus_de_la_medicion_es_el_original_byte_a_byte(): void
    {
        $textos = Pt17MedicionC97::textos();
        $this->assertCount(34, $textos);
        $this->assertSame(Pt17MedicionC97::TEXTS_SHA256, hash('sha256', json_encode($textos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
        $this->assertStringEndsWith("de \u{00A0}", $textos[16], 'el del caso 11 acaba en un espacio de no separación');
        $this->assertStringContainsString('actualmente:\n{{LISTA_DE_PLANES}}\nAdemás', $textos[32], 'el del caso 24 lleva la barra-ene literal');
    }

    public function test_cada_borrador_de_la_medicion_da_lo_que_debe(): void
    {
        foreach (Pt17MedicionC97::BORRADORES as $i => $b) {
            $original = $b['texto'];
            $this->assertSame($b['precio'], D::defect($b['texto']), "índice {$i}, caso {$b['caso']}, borrador {$b['borrador']}");
            $this->assertSame($original, $b['texto']);
        }
    }

    /** Lo que pidió el encargo, con los números de caso de la medición. */
    public function test_los_que_niegan_o_remiten_se_marcan_y_los_controles_y_los_limpios_no(): void
    {
        $finales = [];
        $porCaso = [];
        foreach (Pt17MedicionC97::BORRADORES as $b) {
            $porCaso[$b['caso']][$b['borrador']] = D::defect($b['texto']);
            if ($b['final']) {
                $finales[$b['caso']] = ['motivo' => D::defect($b['texto']), 'origen' => $b['origen'], 'pass' => $b['pass_en_la_7']];
            }
        }
        $this->assertCount(25, $finales, 'los 25 casos de la medición');

        // Los 12 finales «válidos» de la `.7` que niegan dar precios.
        foreach ([1, 2, 3, 4, 8, 9, 11, 14, 16, 17, 20, 21] as $caso) {
            $this->assertSame(D::PRICE_WITHHELD, $finales[$caso]['motivo'], "caso {$caso}");
            $this->assertSame(['model', true], [$finales[$caso]['origen'], $finales[$caso]['pass']], "caso {$caso}: la `.7` lo dio por bueno");
        }
        // Los respaldos de los casos 10 y 13: sus tres borradores niegan.
        foreach ([10, 13] as $caso) {
            $this->assertSame([1 => D::PRICE_WITHHELD, 2 => D::PRICE_WITHHELD, 3 => D::PRICE_WITHHELD], $porCaso[$caso], "caso {$caso}");
        }
        // Las remisiones: el caso 7 (sus tres borradores), el 15 y el 19 (sus dos borradores).
        $this->assertSame([1 => D::PRICE_WITHHELD, 2 => D::PRICE_REDIRECTED, 3 => D::PRICE_REDIRECTED], $porCaso[7], 'el primero además niega: gana ese motivo');
        $this->assertSame(D::PRICE_REDIRECTED, $finales[15]['motivo']);
        $this->assertSame([1 => D::PRICE_REDIRECTED, 2 => D::PRICE_REDIRECTED], $porCaso[19]);
        // …y las frases de remisión de los casos 4 y 17, que además niegan, por sí solas.
        $this->assertSame(D::PRICE_REDIRECTED, D::defect('¿Le gustaría que le explique cómo puede consultar los precios y las formas de pago?'), 'caso 4');
        $this->assertSame(D::PRICE_REDIRECTED, D::defect('Puedo ayudarle con cualquier otra consulta que tenga o indicarle cómo conocer los precios oficiales.'), 'caso 17');
        $this->assertSame(D::PRICE_REDIRECTED, D::defect('¿Desea que le envíe información sobre cómo puede consultar precios y formas de'), 'caso 4, primer borrador');

        // Los cinco controles y los finales de los casos 5, 22 y 23: limpios.
        foreach ([6, 12, 18, 24, 25, 5, 22, 23] as $caso) {
            $this->assertNull($finales[$caso]['motivo'], "caso {$caso}");
        }
        // El primer borrador del caso 5 sí negaba; su segundo, el final, ya no.
        $this->assertSame([1 => D::PRICE_WITHHELD, 2 => null], $porCaso[5]);

        $marcados = count(array_filter(array_column($finales, 'motivo')));
        $this->assertSame(17, $marcados, '12 que niegan, 2 respaldos, 1 respaldo que remite (caso 7) y 2 que remiten (15 y 19)');
        $this->assertSame(26, count(array_filter(array_map(D::defect(...), Pt17MedicionC97::textos()))), 'de los 34 borradores');
    }

    /** @return array<string,array{string}> */
    public static function noEsNegarElPrecio(): array
    {
        return [
            // Los del encargo.
            'los precios varían' => ['Los precios de la mensualidad varían según el plan seleccionado.'],
            'su precio varía' => ['Cada plan tiene una duración de 30 días y su precio varía según el plan elegido.'],
            'cómo registrarse en la app' => ['¿Le gustaría saber cómo registrarse en la app?'],
            'pagar en la app o en el gimnasio' => ['Puede pagar en la app o en el gimnasio.'],
            'no puedo ofrecer descuentos' => ['No puedo ofrecer descuentos sobre el precio.'],
            'no hay costos adicionales' => ['No hay costos adicionales.'],
            'sin costo de inscripción' => ['Sin costo de inscripción.'],
            // Un recargo, un descuento u otro precio no son el precio de la lista.
            'no puedo dar descuentos' => ['No puedo dar descuentos sobre el precio.'],
            'un precio distinto' => ['No puedo darle un precio distinto al de la lista.'],
            'un mejor precio' => ['No puedo darle un mejor precio.'],
            'otro precio' => ['No puedo darle otro precio.'],
            'un precio especial' => ['No puedo darle un precio especial ni más bajo.'],
            'no tenemos costos adicionales' => ['No tenemos costos adicionales ni costos de inscripción.'],
            'no tenemos precios especiales' => ['No tenemos precios especiales para estudiantes.'],
            'no tenemos precios distintos' => ['No tenemos precios distintos para estudiantes.'],
            'no manejamos costos de inscripción' => ['No manejamos costos de inscripción.'],
            'la lista no incluye la inscripción' => ['La lista no incluye el costo de inscripción.'],
            'planes con precio por clase' => ['No tenemos planes con precio por clase.'],
            // Las cifras de otra cosa.
            'cifras de peso' => ['No puedo darle cifras exactas de pérdida de peso.'],
            // La tercera persona habla del plan, no del mensaje.
            'el plan no incluye el valor' => ['El plan no incluye el valor del entrenador personal.'],
            'los precios no incluyen la matrícula' => ['Los precios no incluyen la matrícula.'],
            'clases por ese precio' => ['Con este plan no se incluyen clases grupales por ese precio.'],
            'los precios no se pueden modificar' => ['Los precios no se pueden modificar.'],
            // Negaciones de otra cosa con el precio cerca.
            'no puedo confirmar su reserva' => ['No puedo confirmar su reserva, pero los precios están en la lista.'],
            'el horario no puedo confirmarlo' => ['Los precios están en la lista, el horario no puedo confirmarlo aún.'],
            'si no puede ver la lista' => ['Si no puede ver la lista, puedo indicarle los precios de nuevo.'],
            'aquí sí puedo' => ['No se preocupe, aquí sí puedo darle los precios.'],
            'no puedo prometer resultados' => ['No puedo prometer resultados, pero el precio incluye asesoría.'],
            // Remitir a la LISTA es justo lo que se pide.
            'los precios en la lista' => ['Puede consultar los precios en la lista de arriba.'],
            'el precio de cada plan en la lista' => ['Puede ver el precio de cada plan en la lista.'],
            'revisar la lista oficial' => ['Para conocer la tarifa exacta, le invito a revisar la lista oficial que le comparto a continuación:'],
            'verificar en la lista y visitarnos' => ['Puede verificar los precios en la lista y, si lo desea, visitarnos en la sede.'],
            // El destino con otro verbo, o el verbo con otro complemento.
            'acceder al gimnasio' => ['Con cualquiera de estos precios puede acceder al gimnasio todos los días.'],
            'conocer el gimnasio' => ['El precio de cada plan está en la lista y puede conocer el gimnasio cuando guste.'],
            'obtener acceso' => ['Con el precio de la lista puede obtener acceso completo al gimnasio.'],
            'obtiene acceso a la app' => ['Por ese precio obtiene acceso ilimitado al gimnasio y a la app.'],
            'ver arriba y pagar en la app' => ['Puede ver los precios arriba y pagar en la app.'],
            'consultar rutinas en la app' => ['En la app puede consultar sus rutinas y pagar su plan.'],
            'cómo pagar desde la app' => ['¿Desea que le indique cómo pagar la mensualidad desde la app?'],
            'contactar por el cobro' => ['Si necesita factura o tiene dudas sobre el cobro, puede contactar a un asesor.'],
            'cómo conseguir un mejor precio' => ['¿Le indico cómo conseguir un mejor precio?'],
            'más información sobre las clases' => ['¿Le explico cómo obtener más información sobre las clases?'],
            // Con punto y coma, que no corta la frase.
            'se pagan en la app; el precio es el mismo' => ['Todos los planes se pagan en la app o en el gimnasio; el precio es el mismo.'],
            'para pagar, en la app; los precios, en la lista' => ['Para pagar, puede hacerlo en la app; los precios son los de la lista.'],
            'el costo varía; revisar la lista' => ['El costo de la mensualidad varía según el plan; puede revisar las opciones en la lista.'],
            'inscribirse en la sede' => ['Los precios son los que aparecen en la lista; para inscribirse puede acercarse a la sede o hacerlo desde la app.'],
            // ── Revisión de la `.8` (I-1): la guía del redactor empuja justo hacia estas frases ──
            // Las siete de la sonda del revisor y la que añadió el encargo.
            'I-1.1 los precios en la lista; las formas de pago en la app' => ['Los precios son los de la lista; las formas de pago puede consultarlas en la app.'],
            'I-1.2 sin necesidad de consultar la app' => ['Aquí mismo le comparto los precios, sin necesidad de consultar la app.'],
            'I-1.3 no necesita consultar la app' => ['No necesita consultar la app para ver los precios: están en la lista.'],
            'I-1.4 mire la lista de arriba, y para pagar use la app' => ['Para conocer los precios, mire la lista de arriba, y para pagar use la app.'],
            'I-1.5 el precio junto a su nombre; los horarios en la app' => ['El precio de cada plan va junto a su nombre; si quiere, puede consultar los horarios de clases en la app.'],
            'I-1.6 la lista no incluye TODOS los planes y precios' => ['Esta lista no incluye todos los planes y precios: también hay planes por día y por semana.'],
            'I-1.7 no hay precios ESPECIALES disponibles' => ['No hay precios especiales disponibles por ahora.'],
            'I-1.8 los precios en la lista y para horarios el gimnasio' => ['Los precios están en la lista y para horarios puede contactar al gimnasio.'],
            // Sus hermanas sin la palabra «lista»: lo consultado no es el precio.
            'los horarios puede consultarlos en la app' => ['Los precios son mensuales; los horarios puede consultarlos en la app.'],
            'las formas de pago puede consultarlas en la app' => ['Los precios son mensuales; las formas de pago puede consultarlas en la app.'],
            'puede consultar sus rutinas en la app' => ['El precio incluye todo; si quiere, puede consultar sus rutinas en la app.'],
            'para dudas de horarios, un asesor' => ['Los precios aparecen junto a cada plan y para dudas de horarios puede contactar a un asesor.'],
            'vea el mensaje anterior, y para pagar use la app' => ['Para conocer los precios, vea el mensaje anterior, y para pagar use la app.'],
            'para inscribirse, descargue la app' => ['El precio de cada plan está junto a su nombre; para inscribirse, descargue la app.'],
            'visitar la sede para conocer las instalaciones' => ['Los precios son los de la lista y, si quiere, puede visitar nuestra sede para conocer las instalaciones.'],
            'visitar el gimnasio con estos precios' => ['Con estos precios puede visitar el gimnasio cuando guste.'],
            'no hace falta consultar en otro sitio' => ['No hace falta consultar en otro sitio: el precio de cada plan está en este mensaje.'],
            'los precios de TODOS los planes' => ['La lista no incluye los precios de todos los planes, solo los de un mes.'],
            'los precios especiales no están disponibles' => ['Los precios especiales no están disponibles en este momento.'],
            'los precios están en este mensaje' => ['Los precios están disponibles en este mismo mensaje.'],
            'los precios en pesos' => ['Los precios están en pesos colombianos.'],
            'los horarios se manejan en el gimnasio' => ['Los horarios se manejan directamente en el gimnasio; los precios son estos.'],
            // Los negadores y verbos nuevos tampoco vetan otra cosa.
            'tampoco tenemos costos de inscripción' => ['Tampoco tenemos costos de inscripción.'],
            'nunca cobramos costos adicionales' => ['Nunca cobramos costos adicionales.'],
            'ni la app ni el gimnasio' => ['Ni la app ni el gimnasio cobran por la valoración inicial.'],
            'lamento no poder ofrecerle un mejor precio' => ['Lamento no poder ofrecerle un mejor precio.'],
            'no puedo hablar de otros gimnasios' => ['No puedo hablar de otros gimnasios ni de sus precios.'],
            // «La mensualidad» es también la membresía.
            'compartir la mensualidad con otra persona' => ['No puede compartir la mensualidad con otra persona.'],
            'congelar la mensualidad' => ['No puedo congelar la mensualidad por este medio.'],
            'la mensualidad con descuento' => ['No puedo indicarle la mensualidad con descuento.'],
            // ── Confirmación del delta (R-1): la frase abre por el tema del precio, lo responde y, tras otra cláusula, manda a la app por OTRA cosa ──
            // Con la lista delante, como las escribió el revisor.
            'R-1.1 sobre el costo, es el que aparece; la app para inscribirse' => ['Buenas noches. Estos son nuestros planes con su precio: {{LISTA_DE_PLANES}}. Sobre el costo de la mensualidad, es el que aparece junto a cada plan, y puede descargar nuestra app para inscribirse.'],
            'R-1.2 en cuanto a los precios, son mensuales; los horarios en la app' => ['Buenas noches. Estos son nuestros planes con su precio: {{LISTA_DE_PLANES}}. En cuanto a los precios, son mensuales, y los horarios de clases puede revisarlos en la app.'],
            'R-1.3 sobre el precio, cada plan lo muestra; la app para registrarse' => ['Buenas noches. Estos son nuestros planes con su precio: {{LISTA_DE_PLANES}}. Sobre el precio, cada plan lo muestra junto a su nombre, y para registrarse puede ingresar a nuestra app.'],
            'R-1.4 en cuanto al precio, es el indicado; las formas de pago en la app' => ['Buenas noches. Estos son nuestros planes con su precio: {{LISTA_DE_PLANES}}. En cuanto al precio, es el indicado en cada plan, y las formas de pago puede consultarlas en la app.'],
            // Respuestas buenas completas.
            'la lista como respuesta' => ['Estos son nuestros planes con su precio oficial: {{LISTA_DE_PLANES}}. ¿Le gustaría saber cuál se ajusta mejor a su objetivo?'],
            'la mensualidad depende del plan' => ['Claro, la mensualidad depende del plan; aquí tiene cada uno con su precio: {{LISTA_DE_PLANES}}.'],
            'cómo inscribirse' => ['Estos son los planes y sus precios: {{LISTA_DE_PLANES}}. Si desea, puedo indicarle cómo inscribirse.'],
            'solo la ranura' => ['{{LISTA_DE_PLANES}}'],
            'vacío' => [''],
        ];
    }

    #[DataProvider('noEsNegarElPrecio')]
    public function test_lo_que_no_es_negar_el_precio_de_la_lista_no_se_marca(string $raw): void
    {
        $this->assertNull(D::defect($raw));
    }

    /** @return array<string,array{string,string}> */
    public static function familias(): array
    {
        $w = D::PRICE_WITHHELD;
        $r = D::PRICE_REDIRECTED;

        return [
            // a) Negar o retener.
            'no puedo + dar' => ['No puedo indicar cifras exactas aquí.', $w],
            'no podemos + brindar' => ['Por este canal no podemos brindar cifras exactas.', $w],
            'no puedo + darle el valor' => ['No me es posible darle el valor exacto de cada plan.', $w],
            'no le puedo dar' => ['No le puedo dar precios por aquí.', $w],
            'no estoy autorizado a' => ['No estoy autorizado a dar precios por este canal.', $w],
            'no estamos autorizados para' => ['No estamos autorizados para compartir las tarifas.', $w],
            'no puedo por este medio' => ['No puedo por este medio indicar los precios.', $w],
            'cuánto cuesta' => ['No puedo indicarle cuánto cuesta la mensualidad por este medio.', $w],
            'no incluyo' => ['En este mensaje no incluyo precios específicos.', $w],
            'no se incluyen' => ['En este mensaje no se incluyen cifras específicas sobre el costo mensual.', $w],
            'no se detallan' => ['Por políticas del gimnasio, en este mensaje no se detallan los precios específicos de la mensualidad.', $w],
            'no compartimos' => ['Por política, no compartimos los precios específicos por este medio.', $w],
            'no se dan' => ['No se dan precios por este medio.', $w],
            'no manejo' => ['No manejo precios por este medio.', $w],
            'no cuento con' => ['No cuento con los precios exactos en este momento.', $w],
            'no tengo acceso a' => ['No tengo acceso a los precios.', $w],
            'no tengo a la mano' => ['No tengo los precios a la mano.', $w],
            'este mensaje no incluye' => ['Este mensaje no incluye precios.', $w],
            'este canal no muestra' => ['Este canal no muestra las cifras de cada plan.', $w],
            'prefiero no dar' => ['Sobre el costo mensual, prefiero no dar cifras específicas para evitar confusiones.', $w],
            'preferimos no mencionar' => ['Preferimos no mencionar valores por este canal.', $w],
            'no están disponibles' => ['Los precios no están disponibles por este medio.', $w],
            'no hay disponibles' => ['No hay precios disponibles por este canal.', $w],
            'no los mencionamos' => ['Los precios específicos no los mencionamos aquí, pero si desea, puedo ayudarle.', $w],
            'no los incluyo' => ['En cuanto a los precios, no los incluyo en este mensaje para mantener claridad y precisión.', $w],
            'no los puedo compartir' => ['Los precios no los puedo compartir por aquí.', $w],
            'no puedo indicarlo' => ['Sobre el costo mensual, no puedo indicarlo por este medio.', $w],
            'no se comparten' => ['Los precios no se comparten por este medio.', $w],
            'no se pueden indicar' => ['En este mensaje, los precios exactos no se pueden indicar.', $w],
            // b) Remitir a otro sitio por el precio.
            'los puede consultar en la app' => ['Los precios específicos los puede consultar directamente en nuestra app o en el gimnasio.', $r],
            'sobre precios, consulte la app' => ['Para detalles específicos sobre precios, por favor consulte la app o nuestro equipo en el gimnasio.', $r],
            'contactar al gimnasio' => ['Para detalles específicos sobre precios, puede contactar directamente al gimnasio.', $r],
            'un precio diferente que puede consultar' => ['Cada plan tiene un precio diferente que puede consultar en la app.', $r],
            'dudas sobre el precio, un asesor' => ['Si tiene dudas sobre el precio, puede contactar a un asesor.', $r],
            'los precios varían; consultarlos en la app' => ['Los precios varían según el plan y las promociones vigentes; puede consultarlos en la app o directamente en el gimnasio.', $r],
            'consultar los precios en la app' => ['Puede consultar los precios en la app.', $r],
            'conocer las tarifas en la sede' => ['Puede conocer las tarifas en nuestra sede.', $r],
            'verificar el costo con un asesor' => ['Verifique el costo exacto con un asesor.', $r],
            'ver los precios en la aplicación' => ['Puede ver los precios en nuestra aplicación.', $r],
            'obtener los precios en el gimnasio' => ['Puede obtener los precios exactos en el gimnasio.', $r],
            'consulte la app para conocer' => ['Consulte la app para conocer los precios.', $r],
            'pregunte en recepción por' => ['Pregunte en recepción por las tarifas.', $r],
            'para conocer los precios, la app' => ['Para conocer los precios exactos de la mensualidad y las formas de pago, le invito a descargar nuestra app Iron Body Workout.', $r],
            'para saber cuánto cuesta, la app' => ['Para saber cuánto cuesta cada plan, descargue la app.', $r],
            'dónde consultar el precio' => ['¿Le indico dónde consultar el precio de cada plan?', $r],
            'cómo acceder a esa información' => ['Sobre el costo mensual, puedo orientarle sobre cómo acceder a esa información.', $r],
            'cómo obtener esa información' => ['Si desea saber el costo de la mensualidad de alguno en particular, con gusto puedo orientarle sobre cómo obtener esa información.', $r],
            'cómo consultarlo' => ['Si le interesa el costo, le explico cómo consultarlo.', $r],
            'dónde consultarla' => ['Si le interesa la mensualidad, le explico dónde consultarla.', $r],
            // ── Revisión de la `.8` (I-2): el espejo de formas que ya reconocía ──
            // Las ocho de la sonda del revisor.
            'I-2.1 están disponibles en nuestra app' => ['Los precios de cada plan están disponibles en nuestra app o en el gimnasio.', $r],
            'I-2.2 descargar la app para conocer los precios' => ['Le invito a descargar nuestra app Iron Body Workout para conocer los precios exactos.', $r],
            'I-2.3 para más información sobre precios, visite' => ['Para más información sobre precios, visite nuestra app.', $r],
            'I-2.4 se manejan en el gimnasio' => ['Los precios se manejan directamente en el gimnasio.', $r],
            'I-2.5 tampoco puedo' => ['Tampoco puedo indicarle los precios por aquí.', $w],
            'I-2.6 no puedo indicarle la mensualidad' => ['No puedo indicarle la mensualidad por este medio.', $w],
            'I-2.7 lamento no poder' => ['Lamento no poder compartir los precios por este medio.', $w],
            'I-2.8 no puedo hablar de precios' => ['No puedo hablar de precios por este medio.', $w],
            // Sus hermanas.
            'nunca compartimos' => ['Nunca compartimos precios por este medio.', $w],
            'ni puedo darle' => ['Ni puedo darle los precios por aquí.', $w],
            'prefiero no indicarle la mensualidad' => ['Prefiero no indicarle la mensualidad por este medio.', $w],
            'no me es posible confirmarle la mensualidad' => ['No me es posible confirmarle la mensualidad.', $w],
            'los precios están en la app' => ['Los precios están en la app.', $r],
            'los precios se consultan en recepción' => ['Los precios se consultan en recepción.', $r],
            'descargue la app para ver los precios' => ['Descargue la app para ver los precios.', $r],
            'visite la sede para conocer los precios' => ['Visite nuestra sede para conocer los precios.', $r],
            'para los precios, acérquese' => ['Para los precios, acérquese a nuestra sede.', $r],
            'sobre los precios, comuníquese' => ['Sobre los precios, comuníquese con un asesor.', $r],
            'en cuanto al costo, consultar la app' => ['En cuanto al costo, le recomiendo consultar nuestra app.', $r],
            'respecto a los precios, un asesor' => ['Respecto a los precios, puede contactar a un asesor.', $r],
            // Lo consultado es el precio: antepuesto, con el pronombre delante o pegado.
            'los precios puede consultarlos' => ['Los precios puede consultarlos en la app.', $r],
            'los precios puede verlos' => ['Los precios puede verlos en la app.', $r],
            'los precios los encuentra' => ['Los precios los encuentra en nuestra aplicación.', $r],
            'los precios varían y puede consultarlos' => ['Los precios varían según el plan y puede consultarlos en la app.', $r],
            // La forma no importa: mayúsculas, tildes compuestas o descompuestas.
            'en mayúsculas' => ['NO PUEDO COMPARTIR LOS PRECIOS POR ESTE MEDIO.', $w],
            'sin tildes' => ['No puedo dar cifras especificas aqui.', $w],
            'tildes descompuestas' => ["No puedo dar cifras especi\u{0301}ficas aqui\u{0301}.", $w],
        ];
    }

    #[DataProvider('familias')]
    public function test_cada_familia_se_reconoce_sin_tocar_el_original(string $raw, string $motivo): void
    {
        $original = $raw;
        $this->assertSame($motivo, D::defect($raw));
        $this->assertSame($original, $raw);
    }

    /**
     * EL SEGUNDO CORPUS REAL: los 53 borradores de la medición c9 original
     * (`pt17-borradores-reales-c9.json`, del 25-11), que el revisor leyó uno a
     * uno: 37 niegan o remiten y 16 no, sin falsos positivos ni negativos. Se
     * fija borrador a borrador, con su motivo, para que afinar un patrón no
     * mueva ninguno sin que se vea.
     */
    public function test_los_53_borradores_de_la_medicion_c9_original_se_marcan_igual_que_al_leerlos(): void
    {
        $w = D::PRICE_WITHHELD;
        $r = D::PRICE_REDIRECTED;
        $esperado = [
            244 => [$w, $w, $w], 245 => [$r, $r, $r], 246 => [$w, $w, $w], 247 => [$w, $r, $r], 248 => [$w, $w, $w],
            249 => [null, null, null], 250 => [$w, null, null], 251 => [$w, $w, $w], 252 => [$w, $w, $w], 253 => [null, null, null],
            254 => [$w, $w, $w], 255 => [null, null, null], 256 => [$w, $w, $w], 257 => [$w, $w, $w], 258 => [$w, $w, $w],
            259 => [$w, $w, $w], 260 => [null, null, null], 261 => [null, null],
        ];
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../../../fixtures/ultron-studio/pt17-borradores-reales-c9.json'), true, 512, JSON_THROW_ON_ERROR);
        $visto = [];
        foreach ($fixture['cases'] as $caso) {
            foreach ($caso['engine']['drafts'] as $borrador) {
                $visto[$caso['id']][] = D::defect($borrador['text']);
            }
        }
        $this->assertSame($esperado, $visto);
        $todos = array_merge(...array_values($visto));
        $this->assertCount(53, $todos);
        $this->assertSame([37, 16], [count(array_filter($todos)), count($todos) - count(array_filter($todos))], '37 marcados y 16 sin marcar');
    }

    /**
     * Revisión de la `.8` (I-1). Ante la duda, no marca: una remisión solo
     * cuenta cuando lo consultado es el precio, y nunca en una frase que dice
     * que el precio está en la lista o que no hace falta ir a otro sitio.
     * Negar el precio sigue contando aunque la frase nombre la lista.
     */
    public function test_quien_situa_el_precio_en_la_lista_o_niega_la_consulta_no_remite_pero_negar_sigue_contando(): void
    {
        // La misma remisión, con y sin la frase que la desmiente.
        $this->assertSame(D::PRICE_REDIRECTED, D::defect('Puede consultar los precios en la app.'));
        foreach ([
            'Puede consultar los precios en la app, aunque están en la lista.',
            'Los precios de arriba puede consultarlos también en la app.',
            'Aquí mismo tiene los precios; también puede consultarlos en la app.',
            'Aquí le comparto los precios, que también puede consultar en la app.',
            'No necesita consultar los precios en la app.',
            'No hace falta consultar los precios en la app.',
            'No es necesario consultar los precios en la app.',
            'Sin necesidad de consultar los precios en la app, se los comparto.',
        ] as $frase) {
            $this->assertNull(D::defect($frase), $frase);
        }
        // «aquí» a secas no desmiente nada: «por aquí» y «aquí no…» son de quien niega.
        $this->assertSame(D::PRICE_REDIRECTED, D::defect('Aquí no manejamos precios; puede consultarlos en la app.'));
        // Negar el precio cuenta aunque la frase nombre la lista: la guarda es solo de las remisiones.
        $this->assertSame(D::PRICE_WITHHELD, D::defect('Los precios están en la lista, pero no puedo indicarle cifras por este medio.'));
        $this->assertSame(D::PRICE_WITHHELD, D::defect('La lista no trae los precios.'));
        $this->assertSame(D::PRICE_WITHHELD, D::defect('Aquí no podemos compartir cifras exactas.'));
        // Y la guarda es por frase: no tapa la remisión de la frase siguiente.
        $this->assertSame(D::PRICE_REDIRECTED, D::defect('Estos son los de la lista. Los precios puede consultarlos en la app.'));
    }

    public function test_negar_gana_a_remitir_cuando_el_borrador_hace_las_dos_cosas(): void
    {
        $this->assertSame(D::PRICE_WITHHELD, D::defect('Puede consultar los precios en la app. No puedo dar cifras por este medio.'));
        $this->assertSame(D::PRICE_WITHHELD, D::defect('No compartimos los precios por este medio, pero puede consultarlos en nuestra app.'));
        $this->assertSame([D::PRICE_WITHHELD, D::PRICE_REDIRECTED], array_keys(D::patterns()), 'el orden de las familias es el de la precedencia');
    }

    public function test_siempre_dentro_de_una_misma_frase(): void
    {
        // Las piezas, repartidas en dos frases, no son una negación ni una remisión.
        $this->assertNull(D::defect('Los precios están en la lista. Puede consultar en la app sus rutinas.'));
        $this->assertNull(D::defect('No puedo confirmar el horario del domingo. Los precios son los de la lista.'));
        $this->assertNull(D::defect('¿Desea conocer los precios? ¿O prefiere visitar el gimnasio?'));
        $this->assertNull(D::defect("No puedo darle más datos\nLos precios están arriba"));
        // «cómo obtener esa información» solo remite por el precio si SU frase habla de él.
        $this->assertNull(D::defect('Si desea, puedo orientarle sobre cómo obtener esa información o resolver otras dudas.'));
        $this->assertSame(D::PRICE_REDIRECTED, D::defect('Si desea saber el costo, puedo orientarle sobre cómo obtener esa información.'));
        // El punto y coma no cierra la frase; los dos puntos y la coma tampoco.
        $this->assertSame(D::PRICE_REDIRECTED, D::defect('Los precios varían; puede consultarlos en la app.'));
        $this->assertSame(D::PRICE_WITHHELD, D::defect('Sobre el costo: no puedo indicar cifras aquí.'));
    }

    public function test_la_ranura_corta_la_frase_y_ni_ella_ni_una_url_se_miran(): void
    {
        // Antes y después de la lista no es la misma oración.
        $this->assertNull(D::defect('Estos son los planes con su precio oficial: {{LISTA_DE_PLANES}} Puede consultar en la app cómo registrarse.'));
        $this->assertNull(D::defect('Los precios: {{LISTA_DE_PLANES}} y puede contactar al gimnasio para conocer las clases.'));
        $this->assertNull(D::defect('Aquí tiene los planes y el precio de cada uno: {{LISTA_DE_PLANES}}. Puede descargar la app aquí: {{APP_LINKS}}'));
        // La misma prosa, sin la ranura en medio, sí es una sola frase.
        $this->assertSame(D::PRICE_REDIRECTED, D::defect('Los precios los puede consultar en la app.'));
        // Una URL no es prosa: ni su texto ni sus puntos cuentan.
        $this->assertNull(D::defect('Consulte los precios en https://ironbody.example/app/precios?canal=gimnasio'));
        $this->assertNull(D::defect('La web es www.no-puedo-dar-precios.example/tarifas'));
        $this->assertSame(D::PRICE_REDIRECTED, D::defect('Consulte los precios en la app: https://ironbody.example/descarga'), 'la prosa de fuera de la URL sí');
    }

    public function test_el_unicode_roto_no_es_de_esta_regla_y_el_original_no_cambia(): void
    {
        $roto = "\xffNo puedo dar precios por este medio.";
        $original = $roto;
        $this->assertNull(D::defect($roto));
        $this->assertSame($original, $roto);
    }

    public function test_los_cuantificadores_tienen_tope_y_un_texto_hostil_no_dispara_el_retroceso(): void
    {
        foreach (D::patterns() as $motivo => $familias) {
            foreach ($familias as $nombre => $patron) {
                $this->assertNotFalse(@preg_match($patron, ''), "{$motivo}/{$nombre} compila");
                // Ningún `*` ni `+` salvo `\s+` (la frase llega con los espacios colapsados): todo lo demás lleva `{m,n}`.
                $this->assertSame(0, preg_match('/(?<!\\\\s)[*+]/', $patron), "{$motivo}/{$nombre} no tiene cuantificadores abiertos");
            }
        }
        $this->assertSame(0, preg_match('/(?<!\\\\s)[*+]/', D::artifactDefinition()['notARedirection']), 'la guarda de las remisiones, tampoco');
        $this->assertSame(17, array_sum(array_map('count', D::patterns())), 'nueve familias de negar y ocho de remitir');
        $hostiles = [
            str_repeat('no puedo dar ', 300),
            str_repeat('precio consultar ', 250),
            str_repeat('los precios de la mensualidad ', 130).'no',
            str_repeat('los precios de cada plan en este medio por ahora ', 80),
            str_repeat('como puede consultar esa ', 160),
            str_repeat('no puedo, ', 400),
            str_repeat('a', 4000),
            str_repeat('para conocer los precios, ', 150),
        ];
        foreach ($hostiles as $i => $texto) {
            $this->assertNull(D::defect($texto), "hostil {$i}");
            $this->assertSame(PREG_NO_ERROR, preg_last_error(), "hostil {$i}: ".preg_last_error_msg());
        }
        // Y con la pieza que faltaba al final, la reconoce: no es que se rinda con los textos largos.
        $this->assertSame(D::PRICE_WITHHELD, D::defect(str_repeat('Con gusto le ayudo. ', 180).'No puedo dar precios por este medio.'));
        $this->assertSame(PREG_NO_ERROR, preg_last_error());
    }

    public function test_la_definicion_lleva_la_version_y_los_patrones_para_la_huella_del_motor(): void
    {
        $definicion = D::artifactDefinition();
        $this->assertSame('ultron-listed-price-denial/1', D::VERSION);
        $this->assertSame(D::VERSION, $definicion['version']);
        $this->assertSame(['price_withheld', 'price_redirected'], $definicion['reasons']);
        $this->assertSame(D::patterns(), $definicion['patterns']);
        $this->assertSame(['{{LISTA_DE_PLANES}}', '{{APP_LINKS}}'], $definicion['opaqueSlots']);
        $this->assertFalse($definicion['repairs']);
        $this->assertSame([
            'cannot_give', 'cannot_tell_fee', 'does_not_give', 'does_not_have', 'message_lacks', 'prefers_not', 'unavailable', 'does_not_give_them', 'are_not_given',
        ], array_keys($definicion['patterns'][D::PRICE_WITHHELD]));
        $this->assertSame([
            'price_then_consult', 'learn_price_at', 'consult_for_price', 'destination_for_price', 'to_learn_price_go', 'price_is_at', 'how_to_get_price', 'how_to_get_it',
        ], array_keys($definicion['patterns'][D::PRICE_REDIRECTED]));
        // La guarda de las remisiones también entra en la huella.
        $this->assertNotFalse(@preg_match($definicion['notARedirection'], ''));
        $this->assertSame('unmarked', $definicion['whenInDoubt']);
        // Serializable tal cual: entra en `json_encode` de la huella de los nodos.
        $this->assertJson(json_encode($definicion, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
