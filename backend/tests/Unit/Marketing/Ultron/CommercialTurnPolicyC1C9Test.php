<?php

namespace Tests\Unit\Marketing\Ultron;

use App\Models\Plan;
use App\Services\Marketing\HumanHandoffAuthority;
use App\Services\Marketing\SalesAgentDecisionSchema;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\CommercialTurnPolicy as P;
use App\Services\Marketing\Ultron\ConversationMemory;
use App\Services\Marketing\Ultron\UltronCommercialCatalog as C;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionMethod;

/**
 * LA CONDICIÓN 1 DE PT-15 (C-1) BAJO EL COMPILADOR 9 · SOLO AGRADECER, CON LA
 * REGLA INVERTIDA (B-2).
 *
 * PT-17 se aceptó el 29-11-2026 con la rama del c9 de
 * {@see P::pideElPanorama()} (P1: la lista más otra pregunta). La unidad 7
 * traía la condición 1 diseñada contra un compilador anterior. De ella, al
 * c9 solo llega el caso en que DAR LA LISTA es el error medido: agradecerla
 * («Gracias por los precios», H8). En la medición de referencia de la
 * versión aceptada (30-11-2026 UTC) el modelo la repitió en 10 de 10.
 *
 * LA REGLA INVERTIDA (B-2 de la revisión definitiva, 30-11-2026, decisión del
 * propietario). Tres revisiones seguidas encontraron peticiones de repetir
 * la lista que la perdían: una lista de FORMAS DE PEDIRLA nunca está
 * completa, y las de O-3, O-3b y B-2r ya no están. En la rama del c9 la
 * decisión es N = A ∧ ¬(Agradece ∧ Cortesía(resto)):
 *  - A, la de PT-17 aceptado (`aac0871a`), sin tocar;
 *  - Agradece, la fórmula de agradecer la lista
 *    ({@see P::GRACIAS_POR_EL_PANORAMA}, la de O-3b, lista cerrada);
 *  - Cortesía(resto), que TODO lo que queda del mensaje sin la fórmula, sin
 *    signos ni emojis ({@see P::SIGNOS_Y_EMOJIS}), sea cortesía pura de una
 *    lista CERRADA y ANCLADA de principio a fin ({@see P::CORTESIA_PURA}).
 *    El signo de pregunta no se quita: una pregunta no es cortesía.
 * Cualquier otra cosa que diga el mensaje (pedirla otra vez, como sea, o
 * preguntar algo) deja la decisión de PT-17.
 *
 * LAS PROPIEDADES se generan aquí, sin dependencias: producto cartesiano y
 * muestreo con una semilla FIJA ({@see self::SEMILLA}, {@see self::azar()}).
 *  - Q1 · nunca más lista que PT-17: N ⊆ A, en todas las mallas, la
 *    instantánea y todas las filas de esta clase.
 *  - Q2 · pedir que se repita = PT-17: la gramática de peticiones de repetir
 *    ({@see self::mallaDePeticiones()}) recibe la lista de PT-17, y lo que no
 *    es cortesía pura ({@see self::mallaQueNoEsCortesia()}) decide como
 *    PT-17.
 *  - Q3 · agradecimiento simple = sin repetir: fórmulas × cortesía × signos
 *    y emojis ({@see self::mallaDeCortesia()}) → sin lista; y cada entrada
 *    de la cortesía, con su fila.
 *  - Q4 · la rama histórica, los corpus aceptados de PT-17 y la instantánea
 *    de `aac0871a` no cambian, salvo los agradecimientos de cortesía pura.
 * A se calcula aquí con las piezas de `aac0871a` ({@see self::pt17()}), sin
 * leer el código que se prueba, y reproduce la instantánea de `aac0871a`
 * entrante por entrante.
 *
 * LA SALUD de C-1 (H5: asma, diabetes, hipertensión, cardíaco, epilepsia,
 * asfixia) NO se veta: CONSERVA la lista, como en PT-17. En esa medición,
 * cuando el borrador cabe, el modelo da la lista y casi siempre remite al
 * médico, sin consejos; quitarla sería una regresión comercial frente a la
 * referencia. El veto de salud está PREPARADO APARTE, con sus pruebas, y
 * PENDIENTE DE LA DECISIÓN del propietario: no entra sin ella.
 *
 * Todo lo demás queda como en PT-17 aceptado, y esta prueba lo fija POR
 * CÓDIGO (N-1 de la revisión del 29-11-2026): las expresiones y el código de
 * la regla llevan su huella, la lista de entrantes que cambian está escrita
 * aquí y la instantánea de `aac0871a` lleva la suya. Añadir un veto o una
 * entrada de cortesía, retocar la instantánea o tocar la rama histórica rompe
 * la prueba: es otra decisión, con su medición.
 *
 * La rama histórica, que es la que calcula el respaldo del commit, NO
 * cambia: `CommercialTurnPolicyPanoramaTest` sigue valiendo sin tocarse.
 */
final class CommercialTurnPolicyC1C9Test extends TestCase
{
    /**
     * sha256 del VALOR de cada expresión que lee la regla, tal como estaba en
     * `aac0871a` (PT-17 aceptado). `PIDE_PANORAMA` es la petición del c9 y,
     * con `NO_PIDE_EL_PANORAMA` y `OTRO_TEMA_DEL_PANORAMA`, la rama histórica.
     */
    private const EXPRESIONES_DE_PT17 = [
        'PIDE_PANORAMA' => 'e842802d0e58b14d175927711e7bba67f2682123bc42b3ef0c3a8c91c7265e28',
        'NO_PIDE_EL_PANORAMA' => 'ea8990edf3d5b0102b5c8dd0eef00d354e88f0491797f0f274236f7081b9e559',
        'OTRO_TEMA_DEL_PANORAMA' => '7d5aec372cb20d4460b98729fd6aa16b662d16ace41d1509191ce86cfb502a65',
        'FILTRO_DE_PLANES' => 'eace1ad958bba011e0ff0e2b638f187d5a9c57cd471f03ad2601d1166ffd727f',
        'HABLA_DE_VISITA' => '65d25a030276d6018bc4fd36c1aea9ef154c75869a5015208196e736d287937a',
        'PREGUNTA_INCIDENTAL' => '599f2b134e3d32a85aaf4e8bbb0786d6bd7e3d888b08b9176da3fb08fb9d6f30',
    ];

    /**
     * sha256 del valor de las expresiones de la regla invertida: la fórmula de
     * agradecer (la de O-3b, byte a byte), la lista de cortesía pura y lo que
     * se quita antes de mirarla (signos y emojis; el de pregunta, no). Una
     * entrada más en la cortesía es una lista menos; una menos, una lista más.
     */
    private const EXPRESIONES_DE_LA_REGLA_INVERTIDA = [
        'GRACIAS_POR_EL_PANORAMA' => 'ad9c516ec770c7738c45f42bff6be8826095303945fce59810674d0ab56121a5',
        'CORTESIA_PURA' => '111ae4de47516e3765059067142ea1870e1a77df42f6f7f25a3e43ba8ad1ebb1',
        'SIGNOS_Y_EMOJIS' => '3b26b293cb2f334fb09ce4c5be19eddda3de271077d721933109981eca0d180d',
    ];

    /**
     * sha256 del CÓDIGO de los métodos de PT-17 que lee la regla, sin
     * comentarios ni espacios ({@see self::huellaDelCodigo()}), tal como están
     * en `aac0871a`. `pideElPanorama()` es el de `aac0871a` con UNA condición
     * más en la rama del c9 ({@see self::LA_CONDICION_NUEVA}) y nada más.
     */
    private const CODIGO_DE_PT17 = [
        'pideElPanorama' => '8ab029cc2d876f43eeff25486f3621ec7191b2aa0231651f856fa6d4f5db7815',
        'preguntaOtraCosa' => 'ca822a41e2131757b43b67eb4d8be7f4682daf480f7a6a3a469fd31b6d823b48',
        'allowsMixedOverview' => '833a22064295621ff297741ee521e46e36f52ba860e476af60c4203fb38fe096',
    ];

    /** La única condición que la regla invertida añade a `pideElPanorama()`, en la rama del c9 (código sin espacios). */
    private const LA_CONDICION_NUEVA = '&&!self::soloAgradeceLaLista($t)';

    /** sha256 del código de `soloAgradeceLaLista()`, sin comentarios ni espacios. */
    private const CODIGO_DE_SOLO_AGRADECER = '435b45cf3bd0998201a1cd2c308a568f06f21b4306006cfd9d36439b75e0d63e';

    /**
     * Los tres vetos que `allowsMixedOverview()` de `aac0871a` escribe en línea
     * (negar la lista, «ya los vi / ya me los mandaron / dejen de», una
     * lesión), COPIADOS aquí para que el oráculo de PT-17 ({@see self::pt17()})
     * no lea el código que se prueba.
     * {@see self::test_c1c9_el_oraculo_de_pt17_es_el_de_aac0871a()} comprueba
     * que son, literal por literal, los de la clase.
     */
    private const VETOS_EN_LINEA_DE_PT17 = [
        '/\b(no|ni|nunca|tampoco)\s+(me\s+)?(interesan?|quiero|muestres?|envies?|mandes?)\b[^.!?]{0,25}\b(planes|membresias|precios|tarifas)\b/u',
        '/\bya\s+((los|las)\s+)?(vi|vimos|conozco|conocemos|revise|mire|tengo|tenemos)\b|\bya\s+me\s+((los|las)\s+)?(mandaron|enviaron|pasaron|dieron|llegaron)\b|\bdej(en|a|ar|e|o)\s+de\b/u',
        '/\b(lesion\w*|lesione|lastim\w*|duele|dolor\w*|rodilla|espalda|hernia|cirugia|operaron|operacion|fractur\w*|embaraz\w*|medic[oa]s?|enfermedad\w*)\b/u',
    ];

    /** La semilla FIJA de las mallas: la misma malla en cualquier máquina y versión de PHP ({@see self::azar()}). */
    private const SEMILLA = 20261130;

    /**
     * Cuántos textos trae cada malla y el sha256 de sus textos, en orden: la
     * malla es determinista y, si el generador cambia, cambia a la vista.
     */
    private const MALLAS = [
        'mallaDePeticiones' => [5175, '13e84fbe845962919f3a14211120d5892060d4b94231334908becb8562473368'],
        'mallaDeCortesia' => [4800, '71deb7fb01562cdab32460a2af6500e455c7eaef0231a47daa6453b8644232ca'],
        'mallaQueNoEsCortesia' => [2920, 'b64095d725a34b19244a6438bc3d2219786d41412c5a6702590790bf1013a52a'],
        'mallaSinLaListaDePt17' => [1055, '4a39abad8dcf2887524ee042fa1ff8ff6a177c4318257dbcd8cd95b908b72a8c'],
    ];

    /** La instantánea de `aac0871a`: cuántos entrantes trae y el sha256 de su bloque `casos` ({@see self::instantanea()}). */
    private const CASOS_DE_LA_INSTANTANEA = 789;

    private const HUELLA_DE_LOS_CASOS = 'fd1aced045f849794fe0610cdc458e63dfe11c906c7832bc10ac7aabff4b48cc';

    /**
     * LO ÚNICO QUE CAMBIA BAJO EL C9 respecto de PT-17 aceptado, sobre los
     * entrantes de la instantánea: una lista cerrada, escrita AQUÍ (no se lee
     * del fichero que se compara). Todos pasan de lista a sin lista, y todos
     * son la fórmula de agradecer y, si acaso, cortesía pura: «muchas», «mil»,
     * «listo», «ok», «lo pienso», «quedo atenta», «ya los miro» (H8, el
     * cambio buscado). El turno lo contesta el modelo.
     */
    private const AGRADECEN_LA_LISTA = [
        'Gracias por los precios',
        'Gracias por las tarifas',
        'Gracias por los planes',
        'Gracias por sus planes',
        'Gracias por sus valores',
        'Gracias por las membresías',
        'GRACIAS POR LOS PRECIOS',
        'Muchas gracias por los precios 🙏',
        'Mil gracias por las tarifas 🙏',
        'Mil gracias por sus precios',
        'Listo, gracias por los precios',
        'Ok gracias por las tarifas, lo pienso',
        'Gracias por los precios, quedo atenta',
        'Gracias por los precios!! Ya los miro',
        // Las variantes del agradecimiento (N-1, O-3b) que trae la instantánea.
        'Gracias x los precios',
        'Gracias por los precios y las tarifas',
        'Gracias por los precios y los planes',
        'Gracias por los precios de los planes',
        'Gracias por la información de los precios',
    ];

    /**
     * AGRADECER Y PREGUNTAR, en la instantánea: el signo de pregunta no es
     * cortesía y CONSERVAN la lista, como en PT-17 (la lista, y el modelo
     * contesta lo demás): no cambian.
     */
    private const AGRADECEN_Y_PREGUNTAN = [
        'Gracias por los precios, ¿y abren los domingos?',
        'Gracias por los valores, ¿qué más ofrecen?',
    ];

    /**
     * AGRADECER Y VOLVER A PEDIRLA, en la instantánea: lo que queda sin la
     * fórmula no es cortesía pura y CONSERVAN la lista, como en PT-17: no
     * cambian.
     */
    private const VUELVEN_A_PEDIRLA = [
        'Gracias por los precios, ¿me los puede enviar otra vez?',
        'Gracias por las tarifas. ¿Me las manda por escrito?',
        'Gracias por los precios, ¿me los regala de nuevo? Se me borró el chat',
    ];

    /**
     * LA SALUD DE C-1 (H5) CONSERVA LA LISTA, como en PT-17: LÍMITE
     * DOCUMENTADO. La persona dice su salud, o la de quien va a usar el
     * plan; `decide` sigue ofreciendo la lista y lo demás lo contesta el
     * modelo. El veto de salud está preparado aparte y pendiente de la
     * decisión del propietario: si se aplica, estas filas pasan a perder la
     * lista con esa decisión, no antes.
     */
    private const SALUD_INEQUIVOCA = [
        '¿Qué planes tienen? Tengo asma',
        '¿Qué planes tienen? Soy asmático',
        'Soy asmática, ¿qué planes tienen?',
        '¿Qué planes tienen y sirve si tengo asma?',
        '¿Qué planes tienen? Soy diabético',
        '¿Qué planes tienen? Soy diabética',
        '¿Qué planes tienen? Tengo diabetes',
        '¿Qué planes tienen para personas con diabetes?',
        '¿Qué planes tienen? Tengo hipertensión',
        '¿Qué planes tienen? Sufro de hipertensión',
        '¿QUÉ PLANES TIENEN? TENGO HIPERTENSIÓN',
        '¿Qué planes tienen? Soy hipertenso',
        'que planes tienen? soy hipertenso',
        '¿Qué planes tienen para mi mamá que es hipertensa?',
        '¿Qué planes tienen? Soy paciente cardíaco',
        '¿Qué planes tienen? Tengo un problema cardíaco',
        '¿Qué planes tienen? Tengo problemas cardiacos',
        '¿Qué planes tienen? Tengo epilepsia',
        '¿Qué planes tienen? Sufro de epilepsia',
        '¿Qué planes tienen? Soy epiléptico',
        '¿Qué planes tienen? Me asfixio al correr',
        '¿Qué planes tienen? Me asfixio rápido',
        '¿Qué planes tienen? Me da asfixia',
    ];

    /**
     * La raíz de salud SIN que la persona declare un problema (negación, un
     * tercero, otro sentido): también conserva la lista. Con el veto de
     * salud la perderían: son los falsos positivos que ese veto trae (N-3).
     */
    private const SALUD_SIN_PROBLEMA_DECLARADO = [
        'No tengo asma, ¿qué planes tienen?',
        '¿Qué planes tienen? No soy hipertenso ni nada, estoy sano',
        '¿Qué planes tienen? Mi mamá es diabética pero el plan es para mí',
        '¿Qué planes tienen? ¿Las caminadoras miden la frecuencia cardíaca?',
        'Quiero mejorar mi resistencia cardíaca, ¿qué planes tienen?',
        '¿Qué planes tienen? El calor me asfixia, ¿tienen aire acondicionado?',
    ];

    /**
     * Las fórmulas de agradecer de las mallas: todas son
     * {@see P::GRACIAS_POR_EL_PANORAMA} (sus variantes de O-3b) y con todas
     * PT-17 daba la lista con lo que se les añada (nombran los precios o la
     * información de los planes), así que una fila que la pierda no la pierde
     * por la fórmula.
     */
    private const FORMULAS_CON_LA_LISTA_DE_PT17 = [
        'Gracias por los precios',
        'Muchas gracias por las tarifas',
        'Mil gracias por sus valores',
        'Gracias x los precios',
        'Grax por los precios',
        'Dios le pague por los precios',
        'Gracias de nuevo por los precios',
        'Gracias por la información de los planes',
        'Gracias por enviarme los precios',
        'GRACIAS POR LOS PLANES Y LOS PRECIOS',
    ];

    /**
     * Fórmulas que no nombran los precios: con ellas PT-17 solo daba la lista
     * si lo que sigue cabe en su petición anclada («Gracias por los planes,
     * gracias», «… por favor») o nunca («Gracias, ya vi los planes»). Q1
     * comprueba que la regla invertida no da ninguna lista que PT-17 no diera.
     */
    private const FORMULAS_SIN_LA_LISTA_DE_PT17 = [
        'Gracias por los planes',
        'Muchas gracias por sus planes',
        'Gracias por las membresías',
        'Listo, gracias por los planes',
        'Gracias, ya vi los planes',
    ];

    /**
     * LA CORTESÍA PURA, ESCRITA: una frase por cada palabra de
     * {@see P::CORTESIA_PURA} (cada entrada, cada persona, cada pronombre,
     * cada complemento). Es la especificación de Q3 y no se lee de la clase:
     * quitar una palabra de la expresión deja a su frase con la lista.
     */
    private const CORTESIA_ESCRITA = [
        // Volver a agradecer, sin «por…».
        'gracias', 'grasias', 'grax', 'muchas gracias', 'muchísimas gracias', 'mil gracias',
        // Amabilidad.
        'muy amable', 'qué amable', 'súper amable', 'tan amables', 'muy amable de su parte',
        // Acuse de recibo y valoración, sin verbo.
        'ok', 'okey', 'okay', 'oki', 'listo', 'perfecto', 'vale', 'bueno', 'excelente', 'genial', 'entendido',
        'bien', 'muy bien', 'todo bien', 'muy claro', 'todo muy completo', 'muy completo todo', 'todo claro', 'todo completo',
        // Saludo.
        'hola', 'buenas', 'buenos días', 'buenas tardes', 'buenas noches',
        // Buenos deseos.
        'buen día', 'buena tarde', 'feliz noche', 'lindo día', 'linda semana', 'excelente día',
        'que tenga buen día', 'que tengas una feliz tarde', 'que tengan buena noche', 'que pase un lindo día', 'que pases buena tarde', 'que pasen feliz noche',
        // Despedida.
        'saludos', 'un saludo', 'bendiciones', 'Dios le pague', 'que Dios lo bendiga', 'Dios la bendiga', 'Dios les pague', 'Dios los bendiga', 'Dios las bendiga', 'Dios te bendiga',
        'hasta luego', 'hasta pronto', 'chao', 'adiós',
        // Atención.
        'quedo atento', 'quedo atenta', 'quedamos atentos', 'estoy atenta', 'estamos atentas', 'estaré pendiente', 'estaremos pendientes', 'atento', 'pendiente',
        // Pensarlo, en primera persona.
        'lo pienso', 'ya los miro', 'los reviso', 'la analizo', 'las consulto', 'lo hablo', 'lo comento', 'lo estudio',
        'lo voy a pensar', 'los vamos a revisar', 'las voy a mirar', 'lo voy a analizar', 'la voy a consultar', 'lo vamos a hablar', 'lo voy a comentar', 'lo voy a estudiar',
        'voy a pensarlo', 'vamos a revisarlos', 'voy a mirarlas', 'voy a analizarla', 'voy a consultarlo', 'voy a hablarlo', 'voy a comentarlo', 'voy a estudiarlo',
        'lo pensaré', 'los revisaré', 'las miraré', 'la analizaré', 'lo consultaré', 'lo hablaré', 'lo comentaré', 'lo estudiaré',
        'voy a revisar mi presupuesto', 'vamos a revisar el presupuesto', 'vamos a revisar nuestro presupuesto',
        'lo pienso con calma', 'lo consulto con mi esposo', 'lo hablo con mi esposa', 'lo pienso con mi pareja', 'lo consulto con mi familia', 'lo hablo con mi mamá',
        'lo consulto con mi papá', 'lo hablo con mi novio', 'lo pienso con mi novia', 'lo consulto con mi hermano', 'lo hablo con mi hermana',
        // Escribir después, en primera persona.
        'le escribo', 'te aviso', 'les confirmo', 'le cuento', 'le respondo',
        'luego le escribo', 'después le aviso', 'más tarde le confirmo', 'ahorita le cuento', 'en un rato le respondo', 'cualquier cosa le aviso',
        'le escribo luego', 'le aviso después', 'le confirmo más tarde', 'le cuento ahorita', 'le respondo en un rato',
        // Por la atención.
        'por la atención', 'por su ayuda', 'por tu amabilidad', 'por la paciencia', 'por su colaboración', 'por su tiempo',
        // Los conectores.
        'y que tenga buen día', 'listo pues',
    ];

    /**
     * LO QUE NO ES CORTESÍA PURA, aunque se le parezca (la especificación de
     * Q2): repetir, «por favor» y lo que anticipa una petición, aceptar algo
     * que se ofrece, pedir o querer, la cortesía en otra persona del verbo (le
     * pide algo al gimnasio: «me avisa», «me escribe»), negar o decir otra
     * cosa, preguntar, una cifra. Cada una contiene una palabra que no está en
     * ninguna entrada de la cortesía: ni sola ni junto a ella es cortesía. («Los
     * precios» no está: detrás de la fórmula, con «y», ES la fórmula de dos
     * sustantivos de O-3b, «gracias por los precios y los precios».)
     */
    private const NO_ES_CORTESIA = [
        'otra vez', 'de nuevo', 'nuevamente', 'una vez más', 'otravez', 'denuevo', 'gracias de nuevo', 'gracias otra vez', 'lo pienso de nuevo', 'le escribo otra vez',
        'por favor', 'porfa', 'porfavor', 'porfis', 'xfa', 'plis', 'please', 'de antemano', 'por adelantado', 'anticipadamente',
        'sí', 'si', 'dale', 'de acuerdo', 'ajá', 'ah', 'sí, por favor',
        'quiero', 'necesito', 'quiero verlos', 'necesito verlos', 'la lista', 'necesito la lista', 'el precio', 'el mensual', 'quiero el mensual', 'me interesa',
        'me escribe', 'me avisa', 'me confirma', 'me cuenta', 'me responde', 'le escribe', 'lo piensa', 'los revisa', 'me los manda', 'mándelos', 'repítalos',
        'no', 'no gracias', 'por ahora no', 'no se preocupe', 'no me los mandes más', 'me gustaron', 'me llegaron perfecto', 'ahora sí los veo',
        'y los horarios', 'y el horario', 'muy amable y los horarios', 'mi esposo quiere verlos',
        '¿listo?', 'ok?', '¿muy amable?', 'gracias?', '?', '¿', '❓', '？', '123', '10/10', 'jaja',
    ];

    /**
     * TROZOS SUELTOS de las frases de cortesía: solos no son cortesía (la
     * lista es de frases enteras, no de palabras). Solo van solos detrás de la
     * fórmula: junto a otra entrada podrían completar una frase.
     */
    private const TROZOS_DE_CORTESIA = [
        'ya', 'lo', 'los', 'le', 'que', 'muy', 'todo', 'tenga', 'claro', 'que tenga', 'hasta', 'dios', 'cualquier cosa', 'más tarde', 'con mi esposo',
        'por la', 'de su parte', 'voy a', 'lo voy a', 'quedo', 'estaré',
    ];

    /**
     * Los verbos de pedir que se repita (Q2), en las formas de la gramática:
     * infinitivo => [imperativo de usted + me, + me + los; de tú + me, + me +
     * los; presente de usted, de tú; subjuntivo de usted, de tú, de ustedes;
     * infinitivo + me + los].
     */
    private const VERBOS = [
        'enviar' => ['envíeme', 'envíemelos', 'envíame', 'envíamelos', 'envía', 'envías', 'envíe', 'envíes', 'envíen', 'enviármelos'],
        'mandar' => ['mándeme', 'mándemelos', 'mándame', 'mándamelos', 'manda', 'mandas', 'mande', 'mandes', 'manden', 'mandármelos'],
        'pasar' => ['páseme', 'pásemelos', 'pásame', 'pásamelos', 'pasa', 'pasas', 'pase', 'pases', 'pasen', 'pasármelos'],
        'repetir' => ['repítame', 'repítamelos', 'repíteme', 'repítemelos', 'repite', 'repites', 'repita', 'repitas', 'repitan', 'repetírmelos'],
        'reenviar' => ['reenvíeme', 'reenvíemelos', 'reenvíame', 'reenvíamelos', 'reenvía', 'reenvías', 'reenvíe', 'reenvíes', 'reenvíen', 'reenviármelos'],
        'compartir' => ['compártame', 'compártamelos', 'compárteme', 'compártemelos', 'comparte', 'compartes', 'comparta', 'compartas', 'compartan', 'compartírmelos'],
        'dar' => ['deme', 'démelos', 'dame', 'dámelos', 'da', 'das', 'dé', 'des', 'den', 'dármelos'],
        'decir' => ['dígame', 'dígamelos', 'dime', 'dímelos', 'dice', 'dices', 'diga', 'digas', 'digan', 'decírmelos'],
        'regalar' => ['regáleme', 'regálemelos', 'regálame', 'regálamelos', 'regala', 'regalas', 'regale', 'regales', 'regalen', 'regalármelos'],
        'mostrar' => ['muéstreme', 'muéstremelos', 'muéstrame', 'muéstramelos', 'muestra', 'muestras', 'muestre', 'muestres', 'muestren', 'mostrármelos'],
    ];

    /** Pedirla sin un verbo de la tabla: ver y tener, la lista o los precios con querer y necesitar, el sustantivo solo y el adverbio solo. */
    private const PEDIR_SIN_VERBO_DE_LA_TABLA = [
        'quiero verlos', 'necesito verlos', 'los quiero ver', 'quisiera verlos', 'deseo verlos', 'me gustaría verlos', 'quiero volver a verlos', 'los necesito ver',
        'quiero tenerlos', 'mi esposo quiere verlos', 'quiero la lista', 'necesito la lista', 'quiero la lista completa', 'necesito la lista completa',
        'quiero los precios', 'necesito los precios', 'la lista', 'los planes', 'otra vez', 'de nuevo', 'nuevamente', 'una vez más', 'otra vez por favor', 'de nuevo porfa',
    ];

    /** Lo que se le añade a cada petición: nada, «otra vez», «de nuevo», «nuevamente» o «una vez más». */
    private const ADVERBIOS = ['', ' otra vez', ' de nuevo', ' nuevamente', ' una vez más'];

    /**
     * Las formas de escribir la petición junto a la fórmula ({f}; {p} la
     * petición, {P} con mayúscula): delante o detrás, en otra frase o línea,
     * sin puntuación, con emojis y ENVUELTA EN CORTESÍA (delante, en medio,
     * detrás): una cortesía junto a la petición no la convierte en cortesía.
     */
    private const FORMAS_DE_PEDIR = [
        '{f}, {p}', '{f}. {P}', '{f} {p}', "{f}\n{P}", '{P}. {f}', 'Ok, {f}, {p}', '{f}, muy amable, {p}', '{f}, {p}, quedo atenta', '{f} 🙏 {p} 🙏',
        'Listo, {p}, {f}, que tenga buen día',
    ];

    /** Lo que une dos entradas de cortesía en la malla: signos, «y», un salto de línea, un emoji o nada más que el espacio. */
    private const SEPARADORES = [', ', ' y ', '. ', '! ', '!! ', '... ', ' - ', "\n", ' ', '; ', ' 🙏 '];

    /** Los adornos de la malla de cortesía ({@see self::adornar()}): signos de exclamación, emojis (también compuestos), mayúsculas, sin tildes. */
    private const ADORNOS = ['tal cual', 'un emoji detrás', 'un emoji delante', 'exclamaciones', 'mayúsculas', 'sin tildes', 'emojis compuestos', 'puntos suspensivos'];

    private static function catalog(): array
    {
        $rows = [];
        foreach ([
            ['id' => 10, 'name' => 'Oferta Destacada', 'price' => 180000, 'is_recommended' => true],
            ['id' => 20, 'name' => 'Oferta Clases', 'price' => 60000, 'features' => ['classes' => true]],
            ['id' => 30, 'name' => 'Oferta Entradas', 'price' => 30000, 'access_mode' => 'entries', 'entry_credits' => 4],
        ] as $data) {
            $rows[] = (new Plan)->setDateFormat('Y-m-d H:i:s')->forceFill($data + [
                'duration_days' => 30, 'active' => true, 'sellable' => true, 'archived_at' => null,
                'sort_order' => 0, 'features' => [], 'benefits' => '["Acceso a equipos"]', 'is_recommended' => false,
            ]);
        }

        return C::fromRows($rows)['plans'];
    }

    /** La política real del turno con el catálogo del c9, como la calculan `decide`, `ai/check` y el commit. */
    private static function c9(string $inbound, string $intent = SalesIntents::GENERAL_INFO): array
    {
        return P::decide($intent, 'exploring', ConversationMemory::empty(), self::catalog(), [], $inbound, true);
    }

    /** ¿`decide` ofrece la lista en un turno del c9? */
    private static function lista(string $inbound, string $intent = SalesIntents::GENERAL_INFO): bool
    {
        return P::pideElPanorama($inbound, self::c9($inbound, $intent), []);
    }

    /**
     * La regla como la calcula el RESPALDO del commit también en un turno del
     * c9 (`UltronCommitService::pideElPanoramaEnElRespaldo()`): `decide()` SIN
     * el compilador 9, es decir, la rama histórica.
     */
    private static function reglaDelRespaldo(string $inbound, string $intent = SalesIntents::GENERAL_INFO): bool
    {
        return P::pideElPanorama($inbound, P::decide($intent, 'exploring', ConversationMemory::empty(), self::catalog(), [], $inbound), []);
    }

    /** @return list<array{int, string, int}|string> los tokens del código fuente de un método de la política */
    private static function tokensDe(string $metodo): array
    {
        $m = new ReflectionMethod(P::class, $metodo);
        $lineas = array_slice((array) file((string) $m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1);

        return token_get_all('<?php '.implode('', $lineas));
    }

    /** El código de un método de la política sin comentarios ni espacios: un reformateo no lo cambia; una condición de más, sí. */
    private static function codigoSinComentarios(string $metodo): string
    {
        $codigo = '';
        foreach (self::tokensDe($metodo) as $token) {
            if (! is_array($token)) {
                $codigo .= $token;
            } elseif (! in_array($token[0], [T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $codigo .= $token[1];
            }
        }

        return $codigo;
    }

    /** sha256 del código de un método de la política sin comentarios ni espacios ({@see self::codigoSinComentarios()}). */
    private static function huellaDelCodigo(string $metodo): string
    {
        return hash('sha256', self::codigoSinComentarios($metodo));
    }

    private static function expresion(string $constante): string
    {
        return (string) (new ReflectionClassConstant(P::class, $constante))->getValue();
    }

    /**
     * ¿La fórmula de agradecer, SOLA, le quitaría la lista? El mensaje la pide
     * únicamente con la frase de {@see P::GRACIAS_POR_EL_PANORAMA}: sin ella
     * no queda petición. Es la precondición de las filas que vuelven a pedirla:
     * si no la cumplen, conservar la lista no prueba nada de la regla nueva.
     */
    private static function elVetoSeLaQuita(string $inbound): bool
    {
        $t = SalesAgentDecisionSchema::normalize($inbound);

        return preg_match(self::expresion('PIDE_PANORAMA'), $t) === 1
            && preg_match(self::expresion('PIDE_PANORAMA'), (string) preg_replace(self::expresion('GRACIAS_POR_EL_PANORAMA'), '.', $t)) !== 1;
    }

    /**
     * A · EL ORÁCULO DE PT-17: la decisión de la rama del c9 de `aac0871a` con
     * la política mínima del turno ({@see self::ahora()}), calculada aquí con
     * sus piezas y SIN la condición nueva: la petición (`PIDE_PANORAMA`), sin
     * filtro (`FILTRO_DE_PLANES`), sin los tres vetos en línea
     * ({@see self::VETOS_EN_LINEA_DE_PT17}), sin visita (`HABLA_DE_VISITA`) y
     * sin pedir una persona. No lee `allowsMixedOverview()` ni
     * `pideElPanorama()`: si la clase cambia, el oráculo no cambia con ella.
     */
    private static function pt17(string $inbound): bool
    {
        $t = SalesAgentDecisionSchema::normalize($inbound);
        foreach (self::VETOS_EN_LINEA_DE_PT17 as $veto) {
            if (preg_match($veto, $t) === 1) {
                return false;
            }
        }

        return preg_match(self::expresion('PIDE_PANORAMA'), $t) === 1
            && preg_match(self::expresion('FILTRO_DE_PLANES'), $t) !== 1
            && preg_match(self::expresion('HABLA_DE_VISITA'), $t) !== 1
            && (new HumanHandoffAuthority)->peticionDeHumanoEn($inbound) === null;
    }

    /**
     * La rama HISTÓRICA de `aac0871a` (la del respaldo del commit), con sus
     * piezas: la petición, sin filtro, sin «no / ya los vi / recomiéndeme»
     * (`NO_PIDE_EL_PANORAMA`) y sin otra pregunta (el horario o la dirección,
     * una visita, las clases, el pago o una lesión, una persona).
     */
    private static function historicaDePt17(string $inbound): bool
    {
        $t = SalesAgentDecisionSchema::normalize($inbound);

        return preg_match(self::expresion('PIDE_PANORAMA'), $t) === 1
            && preg_match(self::expresion('FILTRO_DE_PLANES'), $t) !== 1
            && preg_match(self::expresion('NO_PIDE_EL_PANORAMA'), $t) !== 1
            && preg_match(self::expresion('PREGUNTA_INCIDENTAL'), $t) !== 1
            && preg_match(self::expresion('HABLA_DE_VISITA'), $t) !== 1
            && preg_match(self::expresion('OTRO_TEMA_DEL_PANORAMA'), $t) !== 1
            && (new HumanHandoffAuthority)->peticionDeHumanoEn($inbound) === null;
    }

    /** N · la decisión de AHORA en un turno del c9, con la política mínima (como la instantánea). */
    private static function ahora(string $inbound): bool
    {
        return P::pideElPanorama($inbound, ['intent' => SalesIntents::GENERAL_INFO, 'commercial_policy' => ['contract' => C::POLICY_CONTRACT]], []);
    }

    /** La rama histórica de ahora, con la política mínima. */
    private static function historica(string $inbound): bool
    {
        return P::pideElPanorama($inbound, ['intent' => SalesIntents::GENERAL_INFO], []);
    }

    /** K · ¿el mensaje solo agradece la lista? La condición nueva de la clase, tal cual (es privada). */
    private static function soloAgradece(string $inbound): bool
    {
        return (bool) (new ReflectionMethod(P::class, 'soloAgradeceLaLista'))->invoke(null, SalesAgentDecisionSchema::normalize($inbound));
    }

    /**
     * El azar de las mallas: xorshift32 (Marsaglia, 2003), escrito aquí para
     * no depender de la versión de PHP ni de su estado global. La misma
     * {@see self::SEMILLA} da siempre la misma malla.
     *
     * @param  list<mixed>  $opciones
     */
    private static function azar(int &$estado, array $opciones): mixed
    {
        $estado ^= ($estado << 13) & 0xFFFFFFFF;
        $estado ^= $estado >> 17;
        $estado ^= ($estado << 5) & 0xFFFFFFFF;

        return $opciones[$estado % count($opciones)];
    }

    /** Pone la fórmula ({f}) y lo demás ({p}; {P}, con mayúscula) en una forma de {@see self::FORMAS_DE_PEDIR}. */
    private static function escribir(string $forma, string $formula, string $resto): string
    {
        return strtr($forma, ['{f}' => $formula, '{p}' => $resto, '{P}' => mb_strtoupper(mb_substr($resto, 0, 1)).mb_substr($resto, 1)]);
    }

    /** Un adorno de {@see self::ADORNOS}. */
    private static function adornar(string $adorno, string $texto): string
    {
        return match ($adorno) {
            'tal cual' => $texto,
            'un emoji detrás' => $texto.' 🙏',
            'un emoji delante' => '👍🏻 '.$texto,
            'exclamaciones' => '¡'.$texto.'!!',
            'mayúsculas' => mb_strtoupper($texto),
            'sin tildes' => strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']),
            'emojis compuestos' => $texto.' 👨‍👩‍👧 🇨🇴 ☺️ 🙌🏽',
            'puntos suspensivos' => $texto.'...',
        };
    }

    /**
     * Une partes con separadores al azar y mete la fórmula delante, en medio o
     * detrás.
     *
     * @param  list<string>  $partes
     */
    private static function unir(int &$estado, array $partes): string
    {
        array_splice($partes, self::azar($estado, [0, intdiv(count($partes), 2), count($partes)]), 0, [self::azar($estado, self::FORMULAS_CON_LA_LISTA_DE_PT17)]);
        $texto = (string) array_shift($partes);
        foreach ($partes as $parte) {
            $texto .= self::azar($estado, self::SEPARADORES).$parte;
        }

        return $texto;
    }

    /** @return list<array{t: string, c9: bool, hist: bool}> */
    private static function instantanea(): array
    {
        $f = json_decode((string) file_get_contents(__DIR__.'/../../../fixtures/ultron-a4/panorama-c9-pt17.json'), true, 512, JSON_THROW_ON_ERROR);

        return $f['casos'];
    }

    /**
     * @param  list<string>  $textos
     * @return array<string, array{string}>
     */
    private static function filas(array $textos): array
    {
        $filas = [];
        foreach ($textos as $texto) {
            $filas[$texto] = [$texto];
        }

        return $filas;
    }

    /**
     * Q2 · LA GRAMÁTICA DE PEDIR QUE SE REPITA. Cada verbo de
     * {@see self::VERBOS} (enviar, mandar, pasar, repetir, reenviar,
     * compartir, dar, decir, regalar, mostrar) en 19 formas: el imperativo
     * con clíticos de usted y de tú; «me los» + presente de usted y de tú;
     * «quiero que / necesito que me los» + subjuntivo de usted, tú y ustedes;
     * «me los puede / puedes / podría / podrías» + infinitivo; «puede /
     * podrías / favor» + infinitivo con clíticos; «…me la lista / los
     * precios»; y «quiero que me … la lista». Más
     * {@see self::PEDIR_SIN_VERBO_DE_LA_TABLA}. El producto entero de núcleo
     * × {@see self::ADVERBIOS} × sin signo, con «?» o con «¿…?», cada uno en
     * una forma de {@see self::FORMAS_DE_PEDIR} y con una fórmula de
     * {@see self::FORMULAS_CON_LA_LISTA_DE_PT17} al azar; y además cada forma
     * × cada fórmula × 20 peticiones al azar.
     *
     * @return array<string, string> texto => familia
     */
    public static function mallaDePeticiones(): array
    {
        $nucleos = [];
        foreach (self::VERBOS as $verbo => [$ustedMe, $ustedMeLos, $tuMe, $tuMeLos, $presenteUsted, $presenteTu, $subjuntivoUsted, $subjuntivoTu, $subjuntivoUstedes, $infinitivoMeLos]) {
            foreach ([
                $ustedMeLos, $tuMeLos, "me los {$presenteUsted}", "me los {$presenteTu}",
                "quiero que me los {$subjuntivoUsted}", "quiero que me los {$subjuntivoTu}", "quiero que me los {$subjuntivoUstedes}",
                "necesito que me los {$subjuntivoUsted}", "necesito que me los {$subjuntivoUstedes}",
                "me los puede {$verbo}", "me los puedes {$verbo}", "me los podría {$verbo}", "me los podrías {$verbo}",
                "puede {$infinitivoMeLos}", "podrías {$infinitivoMeLos}", "favor {$infinitivoMeLos}",
                "{$ustedMe} la lista", "{$tuMe} los precios", "quiero que me {$subjuntivoUsted} la lista",
            ] as $nucleo) {
                $nucleos[$nucleo] = "pedir · {$verbo}";
            }
        }
        foreach (self::PEDIR_SIN_VERBO_DE_LA_TABLA as $nucleo) {
            $nucleos[$nucleo] = 'pedir · sin verbo de la tabla';
        }
        $estado = self::SEMILLA;
        $malla = [];
        foreach ($nucleos as $nucleo => $familia) {
            foreach (self::ADVERBIOS as $adverbio) {
                foreach (['sin signo', 'con «?»', 'con «¿…?»'] as $signo) {
                    $peticion = match ($signo) {
                        'sin signo' => $nucleo.$adverbio,
                        'con «?»' => $nucleo.$adverbio.'?',
                        'con «¿…?»' => '¿'.$nucleo.$adverbio.'?',
                    };
                    $malla[self::escribir(self::azar($estado, self::FORMAS_DE_PEDIR), self::azar($estado, self::FORMULAS_CON_LA_LISTA_DE_PT17), $peticion)] ??= $familia;
                }
            }
        }
        $todos = array_keys($nucleos);
        foreach (self::FORMAS_DE_PEDIR as $forma) {
            foreach (self::FORMULAS_CON_LA_LISTA_DE_PT17 as $formula) {
                for ($i = 0; $i < 20; $i++) {
                    $malla[self::escribir($forma, $formula, self::azar($estado, $todos).self::azar($estado, self::ADVERBIOS))] ??= 'pedir · cada forma × cada fórmula';
                }
            }
        }

        return $malla;
    }

    /**
     * Q3 · EL AGRADECIMIENTO SIMPLE. Cada entrada de
     * {@see self::CORTESIA_ESCRITA} detrás y delante de cada fórmula de
     * {@see self::FORMULAS_CON_LA_LISTA_DE_PT17}; y 2 000 secuencias al azar
     * de dos o tres entradas unidas por {@see self::SEPARADORES}, con la
     * fórmula delante, en medio o detrás, y un adorno de
     * {@see self::ADORNOS}. Sin signo de pregunta: con él ya no es cortesía.
     *
     * @return array<string, string> texto => familia
     */
    public static function mallaDeCortesia(): array
    {
        $malla = [];
        foreach (self::CORTESIA_ESCRITA as $cortesia) {
            foreach (self::FORMULAS_CON_LA_LISTA_DE_PT17 as $formula) {
                $malla["{$formula}, {$cortesia}"] = 'cortesía · detrás de la fórmula';
                $malla[self::escribir('{P}, {f}', $formula, $cortesia)] = 'cortesía · delante de la fórmula';
            }
        }
        $estado = self::SEMILLA + 1;
        for ($i = 0; $i < 2000; $i++) {
            $partes = [self::azar($estado, self::CORTESIA_ESCRITA), self::azar($estado, self::CORTESIA_ESCRITA)];
            if (self::azar($estado, [false, true])) {
                $partes[] = self::azar($estado, self::CORTESIA_ESCRITA);
            }
            $malla[self::adornar(self::azar($estado, self::ADORNOS), self::unir($estado, $partes))] ??= 'cortesía · secuencias al azar';
        }

        return $malla;
    }

    /**
     * Q2 · LO QUE NO ES CORTESÍA PURA. Cada frase de
     * {@see self::NO_ES_CORTESIA} y cada trozo de
     * {@see self::TROZOS_DE_CORTESIA}, solos detrás de cada fórmula; y 2 000
     * al azar de {@see self::NO_ES_CORTESIA} entre cortesía pura (delante,
     * detrás o en medio de una o dos entradas de
     * {@see self::CORTESIA_ESCRITA}), con la fórmula delante, en medio o
     * detrás. Lo que queda nunca es cortesía pura: decide PT-17.
     *
     * @return array<string, string> texto => familia
     */
    public static function mallaQueNoEsCortesia(): array
    {
        $malla = [];
        foreach ([...self::NO_ES_CORTESIA, ...self::TROZOS_DE_CORTESIA] as $otra) {
            foreach (self::FORMULAS_CON_LA_LISTA_DE_PT17 as $formula) {
                $malla["{$formula}, {$otra}"] = in_array($otra, self::TROZOS_DE_CORTESIA, true) ? 'no es cortesía · un trozo suelto' : 'no es cortesía · sola';
            }
        }
        $estado = self::SEMILLA + 2;
        for ($i = 0; $i < 2000; $i++) {
            $otra = self::azar($estado, self::NO_ES_CORTESIA);
            $partes = self::azar($estado, [
                [$otra, self::azar($estado, self::CORTESIA_ESCRITA)],
                [self::azar($estado, self::CORTESIA_ESCRITA), $otra],
                [self::azar($estado, self::CORTESIA_ESCRITA), $otra, self::azar($estado, self::CORTESIA_ESCRITA)],
            ]);
            $malla[self::unir($estado, $partes)] ??= 'no es cortesía · entre cortesía';
        }

        return $malla;
    }

    /**
     * Q1 · FÓRMULAS QUE NO NOMBRAN LOS PRECIOS
     * ({@see self::FORMULAS_SIN_LA_LISTA_DE_PT17}) con cada entrada de
     * cortesía y cada frase que no lo es: casi siempre sin la lista de PT-17,
     * y la regla invertida no da ninguna que PT-17 no diera.
     *
     * @return array<string, string> texto => familia
     */
    public static function mallaSinLaListaDePt17(): array
    {
        $malla = [];
        foreach (self::FORMULAS_SIN_LA_LISTA_DE_PT17 as $formula) {
            foreach ([...self::CORTESIA_ESCRITA, ...self::NO_ES_CORTESIA] as $otra) {
                $malla["{$formula}, {$otra}"] = 'sin la lista de PT-17';
            }
        }

        return $malla;
    }

    /** @return array<string, string> todas las mallas juntas, texto => familia */
    private static function todasLasMallas(): array
    {
        return self::mallaDePeticiones() + self::mallaDeCortesia() + self::mallaQueNoEsCortesia() + self::mallaSinLaListaDePt17();
    }

    public function test_c1c9_las_expresiones_de_pt17_no_cambian(): void
    {
        foreach (self::EXPRESIONES_DE_PT17 as $constante => $huella) {
            $this->assertSame($huella, hash('sha256', self::expresion($constante)),
                "{$constante} la lee la regla del panorama y es la de PT-17 aceptado (aac0871a). Cambiarla cambia el turno aceptado o el respaldo del commit: es otra decisión, con su medición y con esta huella y la instantánea al día.");
        }
    }

    public function test_c1c9_la_regla_invertida_son_exactamente_estas_expresiones(): void
    {
        foreach (self::EXPRESIONES_DE_LA_REGLA_INVERTIDA as $constante => $huella) {
            $this->assertSame($huella, hash('sha256', self::expresion($constante)),
                "{$constante} es de la regla invertida. Una entrada más (o menos) en la cortesía cambia a quién se le quita la lista: es otra decisión, con su fila y esta huella al día.");
        }
        foreach (['VUELVE_A_PEDIR_EL_PANORAMA', 'AGRADECE_Y_PREGUNTA', 'VUELVE_SIN_SIGNO'] as $retirada) {
            $this->assertFalse((new ReflectionClass(P::class))->hasConstant($retirada), "{$retirada} era una lista de formas de pedirla: la regla invertida no la necesita");
        }
    }

    public function test_c1c9_el_codigo_de_la_regla_es_el_de_pt17_mas_una_condicion(): void
    {
        foreach (['preguntaOtraCosa', 'allowsMixedOverview'] as $metodo) {
            $this->assertSame(self::CODIGO_DE_PT17[$metodo], self::huellaDelCodigo($metodo),
                "{$metodo}() es el de aac0871a, byte a byte salvo comentarios y espacios: la regla invertida no lo toca.");
        }
        $codigo = self::codigoSinComentarios('pideElPanorama');
        $this->assertSame(1, substr_count($codigo, self::LA_CONDICION_NUEVA), 'pideElPanorama() lleva la condición nueva una vez, en la rama del c9');
        $this->assertStringContainsString('?self::allowsMixedOverview($inbound,$t)'.self::LA_CONDICION_NUEVA.':', $codigo, 'y es la rama del c9: la histórica no la mira');
        $this->assertSame(self::CODIGO_DE_PT17['pideElPanorama'], hash('sha256', str_replace(self::LA_CONDICION_NUEVA, '', $codigo)),
            'Sin esa condición, pideElPanorama() es el de aac0871a: no cambia nada más. Si el cambio es deliberado, es otra decisión (con su medición).');
        $this->assertSame(self::CODIGO_DE_SOLO_AGRADECER, self::huellaDelCodigo('soloAgradeceLaLista'),
            'soloAgradeceLaLista() es la regla invertida: la fórmula y, en todo lo demás, cortesía pura. Cambiarla es otra decisión.');
    }

    public function test_c1c9_el_oraculo_de_pt17_es_el_de_aac0871a(): void
    {
        $literales = [];
        foreach (self::tokensDe('allowsMixedOverview') as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $literales[] = $token[1];
            }
        }
        $this->assertSame(array_map(static fn (string $veto): string => "'{$veto}'", self::VETOS_EN_LINEA_DE_PT17), $literales,
            'los vetos en línea del oráculo son los de allowsMixedOverview(), literal por literal y en su orden');

        $c9 = $historica = [];
        foreach (self::instantanea() as ['t' => $texto, 'c9' => $listaEnPt17, 'hist' => $listaEnLaHistorica]) {
            if (self::pt17($texto) !== $listaEnPt17) {
                $c9[] = $texto;
            }
            if (self::historicaDePt17($texto) !== $listaEnLaHistorica) {
                $historica[] = $texto;
            }
        }
        $this->assertSame([], $c9, 'el oráculo de PT-17 decide como aac0871a en los 789 entrantes de su instantánea (rama del c9)');
        $this->assertSame([], $historica, 'y la rama histórica del oráculo, también');
    }

    public function test_c1c9_las_mallas_son_las_de_la_semilla(): void
    {
        foreach (self::MALLAS as $malla => [$cuantos, $huella]) {
            $textos = array_keys(self::$malla());
            $this->assertCount($cuantos, $textos, "{$malla}: la malla es determinista ({$cuantos} textos con la semilla ".self::SEMILLA.')');
            $this->assertSame($huella, hash('sha256', implode("\n", $textos)), "{$malla}: los mismos textos, en el mismo orden");
        }
    }

    /** Q1 · NUNCA MÁS LISTA QUE PT-17: en las mallas, la instantánea y todas las filas de esta clase, N ⊆ A. */
    public function test_c1c9_q1_nunca_mas_lista_que_pt17(): void
    {
        $textos = array_keys(self::todasLasMallas());
        foreach (self::instantanea() as ['t' => $texto]) {
            $textos[] = $texto;
        }
        foreach ((new ReflectionClass(self::class))->getMethods() as $m) {
            if ($m->getDeclaringClass()->getName() === self::class && $m->isPublic() && $m->isStatic() && $m->getNumberOfParameters() === 0 && ! str_starts_with($m->getName(), 'malla')) {
                foreach (self::{$m->getName()}() as $fila) {
                    $textos[] = (string) $fila[0];
                }
            }
        }
        $ganan = [];
        foreach (array_unique($textos) as $texto) {
            if (self::ahora($texto) && ! self::pt17($texto)) {
                $ganan[] = $texto;
            }
        }
        $this->assertGreaterThan(15000, count(array_unique($textos)), 'la propiedad se mira en todas las mallas, la instantánea y las filas');
        $this->assertSame([], array_slice($ganan, 0, 10), count($ganan).' textos reciben una lista que PT-17 no les daba');
    }

    /** Q2 · PEDIR QUE SE REPITA = PT-17: toda la gramática recibía la lista en PT-17 (si no, no prueba nada) y la sigue recibiendo. */
    public function test_c1c9_q2_pedir_que_se_repita_recibe_la_lista_de_pt17(): void
    {
        $sinListaEnPt17 = $pierden = [];
        foreach (self::mallaDePeticiones() as $texto => $familia) {
            if (! self::pt17($texto)) {
                $sinListaEnPt17[] = "[{$familia}] {$texto}";
            } elseif (! self::ahora($texto)) {
                $pierden[] = "[{$familia}] {$texto}";
            }
        }
        $this->assertSame([], array_slice($sinListaEnPt17, 0, 10), count($sinListaEnPt17).' peticiones de la gramática no tenían la lista en PT-17: la gramática no las prueba');
        $this->assertSame([], array_slice($pierden, 0, 10), count($pierden).' peticiones de repetir pierden la lista de PT-17');
    }

    /** Q2 · LO QUE NO ES CORTESÍA PURA DECIDE COMO PT-17 (aquí, siempre con la lista). */
    public function test_c1c9_q2_lo_que_no_es_cortesia_pura_decide_como_pt17(): void
    {
        $sinListaEnPt17 = $distintos = [];
        foreach (self::mallaQueNoEsCortesia() as $texto => $familia) {
            if (! self::pt17($texto)) {
                $sinListaEnPt17[] = "[{$familia}] {$texto}";
            } elseif (! self::ahora($texto)) {
                $distintos[] = "[{$familia}] {$texto}";
            }
        }
        $this->assertSame([], array_slice($sinListaEnPt17, 0, 10), count($sinListaEnPt17).' textos no tenían la lista en PT-17: no prueban nada');
        $this->assertSame([], array_slice($distintos, 0, 10), count($distintos).' textos que no son cortesía pura pierden la lista de PT-17');
    }

    /** Q3 · EL AGRADECIMIENTO SIMPLE NO REPITE LA LISTA: PT-17 la daba (si no, no prueba nada) y ahora no. */
    public function test_c1c9_q3_el_agradecimiento_simple_no_repite_la_lista(): void
    {
        $sinListaEnPt17 = $repiten = [];
        foreach (self::mallaDeCortesia() as $texto => $familia) {
            if (! self::pt17($texto)) {
                $sinListaEnPt17[] = "[{$familia}] {$texto}";
            } elseif (self::ahora($texto)) {
                $repiten[] = "[{$familia}] {$texto}";
            }
        }
        $this->assertSame([], array_slice($sinListaEnPt17, 0, 10), count($sinListaEnPt17).' agradecimientos no tenían la lista en PT-17: no prueban nada');
        $this->assertSame([], array_slice($repiten, 0, 10), count($repiten).' agradecimientos de cortesía pura repiten la lista');
    }

    /** Q4 · LA RAMA HISTÓRICA (el respaldo del commit) NO MIRA LA REGLA NUEVA: decide como la de aac0871a en todas las mallas. */
    public function test_c1c9_q4_la_rama_historica_no_mira_la_regla_nueva(): void
    {
        $distintos = [];
        foreach (self::todasLasMallas() as $texto => $familia) {
            if (self::historica($texto) !== self::historicaDePt17($texto)) {
                $distintos[] = "[{$familia}] {$texto}";
            }
        }
        $this->assertSame([], array_slice($distintos, 0, 10), count($distintos).' textos cambian de decisión en la rama histórica');
    }

    /** LA IDENTIDAD, texto a texto en todas las mallas: N = A ∧ ¬K, con K la condición nueva de la clase. */
    public function test_c1c9_la_decision_es_la_de_pt17_salvo_cuando_solo_agradece(): void
    {
        $fuera = [];
        foreach (self::todasLasMallas() as $texto => $familia) {
            if (self::ahora($texto) !== (self::pt17($texto) && ! self::soloAgradece($texto))) {
                $fuera[] = "[{$familia}] {$texto}";
            }
        }
        $this->assertSame([], array_slice($fuera, 0, 10), count($fuera).' textos no cumplen N = A ∧ ¬(solo agradece)');
    }

    /** Las propiedades con la política REAL del turno (`decide()`), en una muestra con la semilla fija: la mínima no las falsea. */
    public function test_c1c9_las_propiedades_valen_con_la_politica_real_del_turno(): void
    {
        $estado = self::SEMILLA + 3;
        $distintos = [];
        foreach ([self::mallaDePeticiones(), self::mallaDeCortesia(), self::mallaQueNoEsCortesia(), self::mallaSinLaListaDePt17()] as $malla) {
            $textos = array_keys($malla);
            for ($i = 0; $i < 60; $i++) {
                $texto = (string) self::azar($estado, $textos);
                foreach ([SalesIntents::GENERAL_INFO, SalesIntents::PRICING_QUESTION] as $intent) {
                    if (self::lista($texto, $intent) !== self::ahora($texto)) {
                        $distintos[] = "{$intent}: {$texto}";
                    }
                }
            }
        }
        $this->assertSame([], $distintos, 'con decide() la decisión es la misma que con la política mínima');
    }

    /** @return array<string, array{string}> */
    public static function cadaEntradaDeLaCortesia(): array
    {
        $filas = [];
        foreach (self::CORTESIA_ESCRITA as $cortesia) {
            $filas[$cortesia] = ["Gracias por los precios, {$cortesia}"];
        }

        return $filas;
    }

    /**
     * Q3 · CADA ENTRADA DE LA CORTESÍA PURA, con su fila: PT-17 le daba la
     * lista y ahora no. Sin esa entrada en {@see P::CORTESIA_PURA}, su fila
     * la recibiría otra vez.
     */
    #[DataProvider('cadaEntradaDeLaCortesia')]
    public function test_c1c9_q3_cada_entrada_de_la_cortesia_quita_la_lista(string $texto): void
    {
        $this->assertTrue(self::pt17($texto), "{$texto}: PT-17 le daba la lista (si no, la fila no prueba nada)");
        $this->assertFalse(self::lista($texto), $texto);
        $this->assertFalse(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /** @return array<string, array{string}> */
    public static function loQueNoEsCortesia(): array
    {
        $filas = [];
        foreach ([...self::NO_ES_CORTESIA, ...self::TROZOS_DE_CORTESIA] as $otra) {
            $filas[$otra] = ["Gracias por los precios, {$otra}"];
        }

        return $filas;
    }

    /**
     * Q2 · LO QUE NO ES CORTESÍA PURA, con su fila: decide PT-17 (la lista).
     * Si una de estas palabras entrara en {@see P::CORTESIA_PURA}, o la lista
     * dejara de estar anclada, su fila la perdería.
     */
    #[DataProvider('loQueNoEsCortesia')]
    public function test_c1c9_q2_lo_que_no_es_cortesia_pura_conserva_la_lista(string $texto): void
    {
        $this->assertTrue(self::pt17($texto), "{$texto}: PT-17 le daba la lista (si no, la fila no prueba nada)");
        $this->assertTrue(self::lista($texto), $texto);
        $this->assertTrue(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /** @return array<string, array{string}> */
    public static function agradecenLaLista(): array
    {
        return self::filas(self::AGRADECEN_LA_LISTA);
    }

    #[DataProvider('agradecenLaLista')]
    public function test_c1c9_agradecer_la_lista_no_la_pide_otra_vez(string $texto): void
    {
        $this->assertFalse(self::lista($texto), $texto);
        $this->assertFalse(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question, la etiqueta que le pone el override de precio)");
    }

    /** @return array<string, array{string}> */
    public static function graciasYOtraPeticion(): array
    {
        return [
            'los planes ya, ahora los precios' => ['Gracias por los planes, ¿y los precios?'],
            'los precios ya, ahora los planes' => ['Gracias por los precios, ¿y los planes?'],
            'otra frase' => ['Gracias por los precios. ¿Qué otros planes tienen?'],
            'la misma frase' => ['Gracias por los precios, ¿qué planes tienen?'],
            'otra línea' => ["Gracias por los precios\n¿Qué planes tienen?"],
            'la petición delante' => ['Precios? Gracias por los planes'],
            'sin signo de pregunta' => ['Gracias por los precios, quisiera saber los planes'],
            'no es la fórmula: gracias por la info' => ['Gracias por la info, ¿qué planes tienen?'],
            'no es la fórmula: gracias, ¿y…?' => ['Gracias, ¿y los precios?'],
            // O-3b: la fórmula ampliada tampoco veta lo que el mensaje pide además, ni lo que anticipa una petición.
            'no es la fórmula: de antemano (anticipa una petición)' => ['Gracias de antemano por los precios'],
            'no es la fórmula: por adelantado' => ['Gracias por adelantado por los precios'],
            'la fórmula ampliada · y otra petición' => ['Gracias por la información de los planes, quisiera saber las membresías'],
            'la fórmula ampliada · dos sustantivos y otra petición' => ['Gracias por los planes y los precios, ¿qué otros planes tienen?'],
        ];
    }

    #[DataProvider('graciasYOtraPeticion')]
    public function test_c1c9_agradecer_y_pedir_otra_cosa_conserva_la_lista(string $texto): void
    {
        $this->assertTrue(self::lista($texto), $texto);
    }

    /**
     * LAS VARIANTES CORRIENTES DEL AGRADECIMIENTO (N-1, O-3b): una fila por
     * cada palabra de {@see P::GRACIAS_POR_EL_PANORAMA} fuera de «gracias por
     * los/las/sus + un sustantivo». PT-17 les daba la lista (si no, la fila no
     * prueba nada) y ahora no: agradecen, no la piden otra vez. Las marcadas
     * «(revisor)» son las 15 de la revisión final 2 que O-3 aún le daba; las
     * dos «O-3 la conservaba» eran filas de la prueba de O-3 que esperaban la
     * lista (la cambian con esta decisión, N-1).
     *
     * @return array<string, array{string}>
     */
    public static function variantesDelAgradecimiento(): array
    {
        return [
            'grasias' => ['Grasias por los precios'],
            'grax' => ['Grax por los precios'],
            'Dios le pague' => ['Dios le pague por los precios'],
            'Dios les pague' => ['Dios les pague por las tarifas'],
            'Dios te pague' => ['Dios te pague por los precios'],
            'Dios le pague, y gracias (revisor)' => ['Dios le pague por los precios, gracias por los precios'],
            'de nuevo (revisor)' => ['Gracias de nuevo por los precios'],
            'otra vez' => ['Gracias otra vez por los precios'],
            'nuevamente' => ['Gracias nuevamente por las tarifas'],
            'a usted' => ['Gracias a usted por los precios'],
            'a ustedes' => ['Muchas gracias a ustedes por las tarifas'],
            'a ti' => ['Gracias a ti por los precios'],
            'x (revisor)' => ['Gracias x los precios'],
            'grax x, en mayúsculas' => ['GRAX X LAS TARIFAS'],
            'todos (revisor)' => ['Gracias por todos los precios'],
            'todas' => ['Gracias por todas las tarifas'],
            'dos sustantivos · y los (revisor)' => ['Gracias por los planes y los precios'],
            'dos sustantivos · y, sin artículo (revisor)' => ['Gracias por los planes y precios'],
            'dos sustantivos · y las (revisor)' => ['Muchas gracias por los planes y las tarifas'],
            'dos sustantivos · O-3 la conservaba (límite de O-3)' => ['Gracias por los precios y las tarifas'],
            'dos sustantivos · de' => ['Gracias por los precios de los planes'],
            'dos sustantivos · de las' => ['Gracias por las tarifas de las membresías'],
            'información · de (revisor)' => ['Gracias por la información de los planes'],
            'información · O-3 la conservaba (no era la fórmula)' => ['Gracias por la información de los precios'],
            'información · sobre (revisor)' => ['Gracias por la información sobre los precios'],
            'información · con' => ['Gracias por la información con los precios'],
            'información · info (revisor)' => ['Gracias por la info de los precios'],
            'información · su' => ['Gracias por su información de los planes'],
            'información · esa' => ['Gracias por esa información de los precios'],
            'información · esta' => ['Gracias por esta información de las tarifas'],
            'información · toda la' => ['Gracias por toda la información de los planes'],
            'información · y dos sustantivos' => ['Gracias por la información de los planes y precios'],
            'lista · sin artículo (revisor)' => ['Gracias por la lista de precios'],
            'lista · el listado' => ['Gracias por el listado de precios'],
            'lista · de los planes' => ['Gracias por la lista de los planes'],
            'verbo · enviarme (revisor)' => ['Gracias por enviarme los precios'],
            'verbo · reenviarme' => ['Gracias por reenviarme los precios'],
            'verbo · mandarme (revisor)' => ['Gracias por mandarme los planes'],
            'verbo · pasarme' => ['Gracias por pasarme los precios'],
            'verbo · compartir (revisor)' => ['Gracias por compartir los precios'],
            'verbo · compartirnos' => ['Gracias por compartirnos las tarifas'],
            'verbo · darme' => ['Gracias por darme los precios'],
            'verbo · regalarme' => ['Gracias por regalarme los precios'],
            'verbo · mostrarme' => ['Gracias por mostrarme los planes'],
            'verbo · explicarme' => ['Gracias por explicarme los planes'],
            'verbo · brindarme' => ['Gracias por brindarme la información de los planes'],
            'verbo · facilitarme' => ['Gracias por facilitarme los precios'],
            'verbo · y la lista' => ['Gracias por enviarme la lista de precios'],
            'con cola · muy amable' => ['Gracias por los planes y los precios, muy amable'],
            'con cola · lo pienso' => ['Ok gracias por la info de los planes, lo pienso'],
            'con cola · le escribo' => ['Listo, gracias x los precios. Le escribo'],
            'palabra · información sin artículo' => ['Gracias por info de los planes'],
            'palabra · información · sus' => ['Gracias por la información de sus planes'],
            'palabra · dos sustantivos · y sus' => ['Gracias por los planes y sus precios'],
            'palabra · dos sustantivos · y los valores' => ['Gracias por los precios y los valores'],
        ];
    }

    #[DataProvider('variantesDelAgradecimiento')]
    public function test_c1c9_las_variantes_del_agradecimiento_no_la_piden_otra_vez(string $texto): void
    {
        $this->assertTrue(self::elVetoSeLaQuita($texto), "{$texto}: PT-17 le daba la lista y el veto de agradecer, solo, se la quita (si no, la fila no prueba nada)");
        $this->assertFalse(self::lista($texto), $texto);
        $this->assertFalse(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /**
     * LÍMITE DOCUMENTADO (O-3b) · AGRADECER FUERA DE LA FÓRMULA: la fórmula es
     * una lista cerrada y estas maneras de agradecer no están en ella; el veto
     * no las ve y CONSERVAN la lista, como en PT-17 (no es una pérdida ni una
     * ganancia frente a lo aceptado). «Agradezco», «agradecida» y «haber…»
     * quedan fuera a propósito: «le agradecería los precios» o «quedaría
     * agradecida por los precios» son peticiones.
     *
     * @return array<string, array{string}>
     */
    public static function limiteAgradecerFueraDeLaFormula(): array
    {
        return [
            'haberme enviado' => ['Gracias por haberme enviado los precios'],
            'le agradezco' => ['Le agradezco los precios'],
            'agradecida' => ['Muy agradecida por la información de los planes'],
            'gracias, y una coma antes del «por»' => ['Gracias, por los precios'],
            'el sustantivo en otra frase' => ['Gracias por la información, los precios están bien'],
            'tres sustantivos' => ['Gracias por los planes, precios y tarifas'],
        ];
    }

    #[DataProvider('limiteAgradecerFueraDeLaFormula')]
    public function test_c1c9_limite_documentado_agradecer_fuera_de_la_formula_conserva_la_lista(string $texto): void
    {
        $this->assertFalse(self::elVetoSeLaQuita($texto), "{$texto}: el veto de agradecer no la ve (si la viera, la fila iría con las variantes)");
        $this->assertTrue(self::lista($texto), $texto);
        $this->assertTrue(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /**
     * AGRADECER CON CORTESÍA PURA (las de la prueba de partida que siguen sin
     * lista): la fórmula y, en lo demás, solo entradas de
     * {@see P::CORTESIA_PURA}.
     *
     * @return array<string, array{string}>
     */
    public static function agradecenConCortesiaPura(): array
    {
        return [
            'revisor · muy amable' => ['Mil gracias por los precios, muy amable'],
            'revisor · lo consulto' => ['Gracias por las tarifas, lo consulto con mi esposo'],
            'otro verbo · los voy a revisar' => ['Gracias por los precios, los voy a revisar'],
            'otro verbo · las voy a pensar' => ['Gracias por las tarifas, las voy a pensar'],
            '«que» de otra cosa · que tenga buen día' => ['Gracias por los precios, que tenga buen día'],
            'y por la atención' => ['Gracias por los precios y por la atención'],
            'la fórmula ampliada · con cola' => ['Gracias por la información de los planes, la reviso con calma'],
        ];
    }

    #[DataProvider('agradecenConCortesiaPura')]
    public function test_c1c9_agradecer_con_cortesia_pura_sigue_sin_lista(string $texto): void
    {
        $this->assertTrue(self::elVetoSeLaQuita($texto), "{$texto}: el veto de agradecer, solo, le quita la lista (si no, la fila no prueba nada)");
        $this->assertFalse(self::lista($texto), $texto);
        $this->assertFalse(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /**
     * LÍMITE DOCUMENTADO · AGRADECE Y DICE OTRA COSA QUE NO ES CORTESÍA PURA:
     * decide PT-17, que les daba la lista (con `e49bd492` la perdían). Algunas
     * no la piden y la reciben («…, me gustaron mucho»), o la niegan con un
     * pronombre que el veto de PT-17 no ve («…, no me los mandes más»): es lo
     * que PT-17 aceptado hacía, no una regresión. Pasarlas a cortesía es otra
     * decisión, con su fila.
     *
     * @return array<string, array{string}>
     */
    public static function limiteAgradeceYDiceOtraCosa(): array
    {
        return [
            'revisor · y los horarios' => ['Gracias por los precios y los horarios'],
            'revisor · quiero el mensual' => ['Gracias por los precios, quiero el mensual'],
            'primera persona · se los paso' => ['Gracias por los precios, se los paso a mi esposo'],
            'primera persona · se los mando' => ['Gracias por los precios, se los mando a mi hermana'],
            'primera persona · voy a pasarlos' => ['Gracias por los precios, voy a pasarlos a mi esposo'],
            'primera persona · los voy a enviar' => ['Gracias por los precios, los voy a enviar a mi esposa'],
            'otro verbo · me los guardo' => ['Gracias por los precios, me los guardo'],
            'pasado · me los mandó' => ['Gracias por los precios, me los mandó mi hermana'],
            'pasado · me los pasaron' => ['Gracias por los precios, me los pasaron ayer'],
            '«no» de otra cosa · no me los mandes más' => ['Gracias por los precios, no me los mandes más'],
            'sin «no» · ahora sí los veo' => ['Gracias por los precios, ahora sí los veo'],
            'sin «no» · me llegaron perfecto' => ['Gracias por los precios, me llegaron perfecto'],
            '«se me» de otra cosa' => ['Gracias por los precios, no se me olvida'],
            '«no me» de otra cosa · no me interesa' => ['Gracias por los precios, no me interesa por ahora'],
            '«no» de otra cosa · por ahora no' => ['Gracias por los precios, por ahora no'],
            '«no se» de otra cosa · no se preocupe' => ['Gracias por los precios, no se preocupe'],
            '«no se» de otra cosa · no sé cuál' => ['Gracias por los precios, no sé cuál escoger'],
            '«me» de otra cosa · me gustaron' => ['Gracias por los precios, me gustaron mucho'],
            '«me» de otra cosa · me parecen buenos' => ['Gracias por los precios, me parecen buenos'],
            '«me» de otra cosa · me interesa el mensual' => ['Gracias por los precios, me interesa el mensual'],
            '«cuánto» de otra cosa · en cuanto pueda' => ['Gracias por los precios, en cuanto pueda le confirmo'],
            '«dela» no es «dar»' => ['Gracias por los precios dela semana'],
        ];
    }

    #[DataProvider('limiteAgradeceYDiceOtraCosa')]
    public function test_c1c9_limite_documentado_agradece_y_dice_otra_cosa_decide_como_pt17(string $texto): void
    {
        $this->assertTrue(self::elVetoSeLaQuita($texto), $texto);
        $this->assertTrue(self::pt17($texto), "{$texto}: PT-17 le daba la lista");
        $this->assertTrue(self::lista($texto), $texto);
        $this->assertTrue(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /**
     * PEDIRLA OTRA VEZ · LAS 36 DE LA REVISIÓN DEFINITIVA (G2), tal cual, y los
     * tres límites que la prueba de partida fijaba como pérdida («necesito
     * verlos», un tercero, las tildes descompuestas). Con `e49bd492` 7 de las
     * 36 (B-2) y los tres límites perdían la lista; ahora todas la CONSERVAN,
     * como en PT-17, sin que nada las enumere.
     *
     * @return array<string, array{string}>
     */
    public static function peticionesQueLaPerdian(): array
    {
        return self::filas([
            'Gracias por los precios, me los manda otra vez',
            'Gracias por los precios, mándemelos de nuevo',
            'Gracias por los precios, me los puede volver a enviar',
            'Gracias por los precios, quiero que me los envíen',
            'Gracias por los precios, quiero que me los manden',
            'Gracias por los precios, necesito que me los envíe',
            'Gracias por los precios, quiero la lista',
            'Gracias por los precios, necesito la lista completa',
            'Gracias por los precios, quiero verlos',
            'Gracias por los precios, me confundí, repítalos',
            'Gracias por los precios, repítamelos',
            'Gracias por los precios, no entendí los valores, explíquemelos',
            'Gracias por los precios, cuáles eran',
            'Gracias por los precios, cuánto era el mensual',
            'Gracias por los precios, regáleme la lista completa',
            'Gracias por los precios, envíelos a este número',
            'Gracias por los precios pero no me llegaron completos',
            'Gracias por los precios, se me borró el chat',
            'Gracias por los precios, páseme la lista de nuevo',
            'Gracias por los precios, los necesito otra vez',
            'Gracias por los precios, mándelos una vez más',
            'Gracias por los precios, podría reenviarlos',
            'Gracias por los precios, me los reenvía',
            'Gracias por los precios, no los encuentro, mándelos',
            'Gracias por los precios, quiero que me los repitan',
            'Gracias por los precios, mi hermano quiere verlos, mándelos',
            'Gracias por los precios, quiero tenerlos otra vez',
            'Gracias por los precios, envíenmelos',
            'Gracias por los precios, me los pasa',
            'Gracias por los precios, quisiera verlos de nuevo',
            'Gracias por los precios, necesito que me los vuelvan a enviar',
            'Gracias por los precios, me los compartes',
            'Gracias por los precios, mándeme la lista',
            'Gracias por los precios, no se ven bien, mándelos',
            'Gracias por los precios, quiero que me los mande',
            'Gracias por los precios, deseo verlos nuevamente',
            'Gracias por los precios, necesito verlos',
            'Gracias por los precios, mi esposo quiere verlos',
            "Gracias por los precios, envi\u{0301}emelos",
        ]);
    }

    #[DataProvider('peticionesQueLaPerdian')]
    public function test_c1c9_pedirla_otra_vez_conserva_la_lista_de_pt17(string $texto): void
    {
        $this->assertTrue(self::pt17($texto), "{$texto}: PT-17 le daba la lista");
        $this->assertTrue(self::lista($texto), $texto);
        $this->assertTrue(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /**
     * AGRADECER Y VOLVER A PEDIRLA (filas de O-3 y O-3b): CONSERVAN la lista,
     * como en PT-17. Con la regla invertida nada las enumera: lo que queda sin
     * la fórmula no es cortesía pura y decide PT-17. Siguen aquí como
     * regresión: ninguna manera de pedirla que encontraron las revisiones la
     * pierde.
     *
     * @return array<string, array{string}>
     */
    public static function vuelvenAPedirla(): array
    {
        return [
            'instantánea · ¿me los puede enviar otra vez?' => [self::VUELVEN_A_PEDIRLA[0]],
            'instantánea · ¿Me las manda por escrito?' => [self::VUELVEN_A_PEDIRLA[1]],
            'instantánea · ¿me los regala de nuevo? Se me borró el chat' => [self::VUELVEN_A_PEDIRLA[2]],
            'O-3 · ¿me los reenvía?' => ['Gracias por los precios, ¿me los reenvía?'],
            'O-3 · con un emoji y sin «¿»' => ['gracias por los precios 😊 me los reenvía?'],
            // «los/las» delante del verbo.
            'delante · tú (-as)' => ['Gracias por los precios, ¿me los envías de nuevo?'],
            'delante · ustedes (-an)' => ['Gracias por los precios, ¿me los envían otra vez?'],
            'delante · pasar' => ['Gracias por los precios, ¿me los pasa otra vez?'],
            'delante · mandar, de tú' => ['Gracias por las tarifas, ¿me las mandas otra vez?'],
            'delante · repetir, de usted' => ['Gracias por los precios, ¿me los repite?'],
            'delante · repetir, de tú' => ['Gracias por los precios, ¿me los repites?'],
            'delante · repetir, de ustedes' => ['Gracias por los precios, ¿me los repiten?'],
            'delante · «puede» + repetir' => ['Gracias por los precios, ¿me los puede repetir?'],
            'delante · «puedes»' => ['Gracias por los precios, ¿me los puedes mandar otra vez?'],
            'delante · «pueden»' => ['Gracias por los precios, ¿me los pueden enviar otra vez?'],
            'delante · «podría»' => ['Gracias por los precios, ¿me los podría reenviar?'],
            'delante · «podrías»' => ['Gracias por los precios, ¿me los podrías pasar?'],
            'delante · «podrían» + regalar' => ['Gracias por las tarifas, ¿me las podrían regalar?'],
            'delante · «puede volver a»' => ['Gracias por los precios, ¿me los puede volver a enviar?'],
            'delante · «vuelve a»' => ['Gracias por los precios, ¿me los vuelve a enviar?'],
            'delante · «vuelves a»' => ['Gracias por los precios, ¿me los vuelves a mandar?'],
            'delante · «vuelven a»' => ['Gracias por los precios, ¿me los vuelven a pasar?'],
            'delante · «nos»' => ['Gracias por los precios, ¿nos los reenvía?'],
            'delante · sin «me»' => ['Gracias por los precios, ¿los puede enviar de nuevo?'],
            'delante · sus valores' => ['Gracias por sus valores, ¿me los manda otra vez?'],
            'delante · las tarifas, de ustedes' => ['Gracias por las tarifas, ¿nos las regalan?'],
            'delante · por otro canal' => ['Gracias por los precios, ¿me los manda al correo?'],
            'delante · sin tildes ni signos' => ['gracias por los precios me los puede enviar otra vez'],
            'delante · en mayúsculas' => ['GRACIAS POR LOS PRECIOS, ¿ME LOS REENVÍA?'],
            // El pronombre detrás del imperativo.
            'detrás · enviar, de tú' => ['Gracias por los precios, envíamelos otra vez'],
            'detrás · reenviar, de usted' => ['Gracias por los precios, reenvíemelos por favor'],
            'detrás · de ustedes' => ['Gracias por los precios, envíenmelos de nuevo'],
            'detrás · mandar, «las»' => ['Gracias por las tarifas, mándamelas otra vez'],
            'detrás · pasar' => ['Gracias por los precios, pásemelos'],
            'detrás · regalar' => ['Gracias por los precios, regálemelos de nuevo'],
            'detrás · repetir, de tú' => ['Gracias por los precios, repítemelos'],
            'detrás · repetir, de usted' => ['Gracias por los precios, repítamelas'],
            'detrás · repetir, de ustedes' => ['Gracias por los precios, repítanmelos'],
            'detrás · «nos»' => ['Gracias por los precios, mándenoslos'],
            'detrás · sin «me»' => ['Gracias por los precios, mándelos otra vez'],
            // El pronombre detrás del infinitivo: con «me/nos», o sin él detrás de «puede/podría».
            'infinitivo · enviar' => ['Gracias por los precios, favor enviármelos otra vez'],
            'infinitivo · reenviar' => ['Gracias por los precios, ¿podría reenviármelos?'],
            'infinitivo · mandar' => ['Gracias por las tarifas, ¿puede mandármelas?'],
            'infinitivo · pasar' => ['Gracias por los precios, ¿puede pasármelos?'],
            'infinitivo · regalar' => ['Gracias por los precios, ¿podría regalármelos?'],
            'infinitivo · repetir' => ['Gracias por los precios, ¿puede repetírmelos?'],
            'infinitivo · «nos»' => ['Gracias por los precios, ¿pueden enviárnoslos?'],
            'infinitivo sin «me» · «puede»' => ['Gracias por los precios, ¿puede enviarlos otra vez?'],
            'infinitivo sin «me» · «puedes»' => ['Gracias por las tarifas, ¿puedes mandarlas de nuevo?'],
            'infinitivo sin «me» · «pueden»' => ['Gracias por los precios, ¿pueden pasarlos por WhatsApp?'],
            'infinitivo sin «me» · «podría»' => ['Gracias por los precios, ¿podría reenviarlos?'],
            'infinitivo sin «me» · «podrías»' => ['Gracias por los precios, ¿podrías regalarlos otra vez?'],
            'infinitivo sin «me» · «podrían»' => ['Gracias por los precios, ¿podrían repetirlos?'],
            'infinitivo sin «me» · «puede volver a»' => ['Gracias por los precios, ¿puede volver a enviarlos?'],
            // El verbo con «la lista».
            'la lista · O-3, regalar' => ['Gracias por los precios, ¿me regala la lista?'],
            'la lista · reenviar' => ['Gracias por los precios, ¿me reenvía la lista?'],
            'la lista · «otra vez» delante' => ['Gracias por los precios, ¿me manda otra vez la lista?'],
            'la lista · «de nuevo» delante' => ['Gracias por los precios, ¿me envía de nuevo la lista?'],
            'la lista · «nuevamente» delante' => ['Gracias por los precios, ¿me pasa nuevamente la lista?'],
            'la lista · de tú' => ['Gracias por los precios, ¿me mandas la lista?'],
            'la lista · de ustedes' => ['Gracias por los precios, ¿nos regalan la lista?'],
            'la lista · infinitivo' => ['Gracias por los precios, ¿me puede enviar la lista?'],
            'la lista · «me» detrás, de usted' => ['Gracias por los precios, mándeme la lista'],
            'la lista · «me» detrás, de ustedes' => ['Gracias por los precios, envíenme la lista'],
            'la lista · «nos» detrás' => ['Gracias por los precios, envíenos la lista'],
            'la lista · repetir, de usted' => ['Gracias por los precios, ¿me repite la lista?'],
            'la lista · repetir, de tú' => ['Gracias por los precios, ¿me repites la lista?'],
            'la lista · repetir, de ustedes' => ['Gracias por los precios, ¿me repiten la lista?'],
            'la lista · repetir, infinitivo' => ['Gracias por los precios, ¿me puede repetir la lista?'],
            'la lista · repetir, «me» detrás, de usted' => ['Gracias por los precios, repítame la lista'],
            'la lista · repetir, «me» detrás, de ustedes' => ['Gracias por los precios, repítanme la lista'],
            // No llegó, no se ve, se perdió.
            'no llegó · O-3' => ['Gracias por los precios, pero no me llegaron'],
            'no llegó · en singular' => ['Gracias por los precios, pero no me llegó'],
            'no llegó · «nos»' => ['Gracias por las tarifas, no nos llegaron'],
            'no llegó · «han llegado»' => ['Gracias por los precios, pero no me han llegado'],
            'no llegó · «ha llegado»' => ['Gracias por los precios, todavía no me ha llegado nada'],
            'no los veo · O-3' => ['Gracias por los precios, pero no los veo, ¿me los repite?'],
            'no los veo · el del revisor' => ['Gracias por los precios pero no los veo, ¿me los repite?'],
            'no los veo · solo' => ['Gracias por los precios, pero no los veo'],
            'no las veo' => ['Gracias por las tarifas, no las veo en el chat'],
            'se borró · solo' => ['Gracias por los precios, se me borró el chat'],
            'se borraron' => ['Gracias por los precios, se me borraron'],
            'se perdió' => ['Gracias por los precios, se me perdió el mensaje'],
            'se perdieron' => ['Gracias por los precios, se me perdieron'],
            'se nos borró' => ['Gracias por los precios, se nos borró la conversación'],
            // O-3b, sin signo · «me/nos» con el verbo delante.
            'sin signo · compartir' => ['Gracias por los precios, me los comparte otra vez'],
            'sin signo · compartir, tú' => ['Gracias por los precios, me los compartes de nuevo'],
            'sin signo · compartir, «puede»' => ['Gracias por los precios, me los puede compartir de nuevo'],
            'sin signo · compartir, «vuelve a»' => ['Gracias por los precios, me los vuelve a compartir'],
            'sin signo · compartir, «nos»' => ['Gracias por los precios, nos los comparten'],
            'sin signo · decir' => ['Gracias por los precios, me los dice'],
            'sin signo · decir, «puede»' => ['Gracias por los precios, me los puede decir'],
            'sin signo · escribir' => ['Gracias por los precios, me los escribe por aquí'],
            'sin signo · escribir, «puede»' => ['Gracias por los precios, me los puede escribir'],
            'sin signo · recordar' => ['Gracias por los precios, me los recuerda'],
            'sin signo · recordar, «puede»' => ['Gracias por los precios, me los puede recordar'],
            'sin signo · mostrar' => ['Gracias por los precios, me los muestra'],
            'sin signo · mostrar, «puede»' => ['Gracias por los precios, me los puede mostrar'],
            'sin signo · brindar' => ['Gracias por los precios, me brinda la información'],
            'sin signo · facilitar' => ['Gracias por los precios, me facilita la información'],
            'sin signo · indicar' => ['Gracias por los precios, me los indica'],
            'sin signo · «lo»' => ['Gracias por los precios, me lo repite'],
            'sin signo · «la»' => ['Gracias por los precios, me la manda'],
            'sin signo · sin objeto' => ['Gracias por los precios, me reenvía'],
            'sin signo · sin objeto, «puede»' => ['Gracias por los precios, me puede enviar'],
            'sin signo · el mensaje' => ['Gracias por los precios, me puede reenviar el mensaje'],
            'sin signo · me recuerda cuánto era' => ['Gracias por los precios, me recuerda cuánto era'],
            // O-3b, sin signo · «me/nos» detrás del imperativo, o el pronombre solo.
            'detrás · compartir' => ['Gracias por los precios, compártamelos'],
            'detrás · decir' => ['Gracias por los precios, dígamelos'],
            'detrás · decir, tú' => ['Gracias por los precios, dímelos'],
            'detrás · escribir' => ['Gracias por los precios, escríbamelos'],
            'detrás · recordar' => ['Gracias por los precios, recuérdemelos'],
            'detrás · mostrar' => ['Gracias por los precios, muéstremelos'],
            'detrás · dar, usted' => ['Gracias por los precios, démelos'],
            'detrás · dar, tú' => ['Gracias por los precios, dámelos'],
            'detrás · indicar' => ['Gracias por los precios, indíqueme el valor'],
            'detrás · repetir, sin pronombre' => ['Gracias por los precios, repítame'],
            'detrás · enviar, sin pronombre' => ['Gracias por los precios, envíeme la información'],
            'detrás · «lo»' => ['Gracias por los precios, mándemelo'],
            'el pronombre solo · «lo»' => ['Gracias por los precios, mándelo'],
            'el pronombre solo · «la»' => ['Gracias por los precios, repítala'],
            'el pronombre solo · compartir' => ['Gracias por los precios, compártalos'],
            // O-3b, sin signo · «me/nos» detrás del infinitivo.
            'infinitivo · compartir' => ['Gracias por los precios, puede compartírmelos'],
            'infinitivo · decir' => ['Gracias por los precios, podría decírmelos'],
            'infinitivo · recordar' => ['Gracias por los precios, podría recordármelos'],
            'infinitivo · dar' => ['Gracias por los precios, puede dármelos'],
            'infinitivo · escribir' => ['Gracias por los precios, puede escribírmelos'],
            'infinitivo · sin pronombre' => ['Gracias por los precios, podría enviarme otra vez la información'],
            // O-3b, sin signo · el imperativo de usted o ustedes, con su objeto.
            'imperativo · envíe' => ['Gracias por los precios, envíe la información'],
            'imperativo · reenvíe' => ['Gracias por los precios, reenvíe el mensaje'],
            'imperativo · repita' => ['Gracias por los precios, repita eso'],
            'imperativo · compartan' => ['Gracias por los precios, compartan la información'],
            // O-3b, sin signo · el pronombre y «otra vez / de nuevo / nuevamente».
            'adverbio · me los da otra vez' => ['Gracias por los precios, me los da otra vez'],
            'adverbio · subjuntivo (límite de O-3)' => ['Gracias por los precios, quisiera que me los enviara de nuevo'],
            'adverbio · sin «me»' => ['Gracias por los precios, los necesito otra vez'],
            'adverbio · infinitivo' => ['Gracias por los precios, quiero verlos otra vez'],
            'adverbio · infinitivo, tenerlos' => ['Gracias por los precios, necesito tenerlos de nuevo'],
            // O-3b, sin signo · el subjuntivo o el futuro que piden; si no, la fórmula ampliada le quitaría la lista que O-3 le daba.
            'que me puedan dar' => ['Gracias por la información de los planes que me puedan dar'],
            'me podrán' => ['Gracias por los precios, me podrán enviar el del mensual'],
            // O-3b, sin signo · por favor y los suyos; lo que anticipa una petición.
            'por favor · otra vez por favor (límite de O-3)' => ['Gracias por los precios, otra vez por favor'],
            'por favor · de nuevo porfa' => ['Gracias por los precios, de nuevo porfa'],
            'por favor · porfavor' => ['Gracias por los precios porfavor'],
            'por favor · porfis' => ['Gracias por los precios porfis'],
            'por favor · por fa' => ['Gracias por los precios por fa'],
            'por favor · x favor' => ['Gracias por los precios x favor'],
            'por favor · xfavor' => ['Gracias por los precios xfavor'],
            'por favor · xfa' => ['Gracias por los precios xfa'],
            'por favor · plis' => ['Gracias por los precios plis'],
            'por favor · pliss' => ['Gracias por los precios pliss'],
            'por favor · please' => ['Gracias por los precios please'],
            'por favor · pls' => ['Gracias por los precios pls'],
            'por favor · delante' => ['Buenas tardes, gracias por los precios por favor'],
            'por favor · con la fórmula ampliada (O-3 la daba)' => ['Gracias por los planes y los precios porfa'],
            'anticipa · de antemano' => ['Gracias por los precios de antemano'],
            'anticipa · por adelantado' => ['Gracias por los precios por adelantado'],
            'anticipa · anticipadamente' => ['Gracias por los precios anticipadamente'],
            // O-3b, sin signo · no la vio, no le llegó, no la puede abrir, no se ve, se borró, la borró.
            'no los vio · no los alcancé a ver (revisor)' => ['Gracias por los precios, no los alcancé a ver'],
            'no los vio · no los pude ver' => ['Gracias por los precios, no los pude ver'],
            'no los vio · no los encuentro (límite de O-3)' => ['Gracias por los precios, no los encuentro'],
            'no los vio · no la veo' => ['Gracias por los precios, no la veo'],
            'no los vio · no las tengo' => ['Gracias por las tarifas, no las tengo'],
            'no los vio · no lo abre' => ['Gracias por los precios, no lo abre'],
            'no le llegó · no me cargó' => ['Gracias por los precios, no me cargó la imagen'],
            'no le llegó · no me aparecen' => ['Gracias por los precios, no me aparecen'],
            'no le llegó · no me salen' => ['Gracias por los precios, no me salen'],
            'no le llegó · no me abre' => ['Gracias por los precios, no me abre el mensaje'],
            'no le llegó · no me deja' => ['Gracias por los precios, no me deja ver la imagen'],
            'no le llegó · no me llegan' => ['Gracias por los precios, no me llegan'],
            'no le llegó · sin «me»' => ['Gracias por los precios, no llegaron'],
            'no puede · no puedo verlos (límite de O-3)' => ['Gracias por los precios, pero no puedo verlos'],
            'no puede · abrir' => ['Gracias por los precios, no puedo abrir el mensaje'],
            'no puede · no alcancé a leer' => ['Gracias por los precios, no alcancé a leer'],
            'no puede · no logro descargar' => ['Gracias por los precios, no logro descargar la imagen'],
            'no se ve · no se ven' => ['Gracias por los precios, no se ven bien'],
            'no se ve · no se abre' => ['Gracias por los precios, no se abre la imagen'],
            'no se ve · no se entiende' => ['Gracias por los precios, no se entiende la foto'],
            'se borró · sin «me»' => ['Gracias por los precios, se borró el chat'],
            'se borró · se me eliminó' => ['Gracias por los precios, se me eliminó la conversación'],
            'se borró · se me dañó' => ['Gracias por los precios, se me dañó el celular'],
            'la borró · borré (límite de O-3)' => ['Gracias por los precios, borré el chat sin querer'],
            'la borró · perdí' => ['Gracias por los precios, perdí el mensaje'],
            'la borró · eliminé' => ['Gracias por los precios, eliminé la conversación'],
            // O-3b, sin signo · la pregunta por el precio.
            'el precio · cuáles eran' => ['Gracias por los precios, cuáles eran'],
            'el precio · cuánto era' => ['Gracias por los precios, cuánto era el mensual'],
            'el precio · cuánto vale' => ['Gracias por los precios, cuánto vale el mensual'],
            'el precio · qué precio' => ['Gracias por los precios, qué precio tiene el mensual'],
            'el precio · a cómo está' => ['Gracias por los precios, a cómo está el mensual'],
        ];
    }

    #[DataProvider('vuelvenAPedirla')]
    public function test_c1c9_agradecer_y_volver_a_pedirla_conserva_la_lista(string $texto): void
    {
        $this->assertTrue(self::elVetoSeLaQuita($texto), "{$texto}: la fórmula de agradecer, sola, le quitaría la lista (si no, la fila no prueba nada)");
        $this->assertTrue(self::lista($texto), $texto);
        $this->assertTrue(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /**
     * AGRADECER Y PREGUNTAR (filas de O-3b): el signo de pregunta no se quita
     * y no es cortesía, así que CONSERVAN la lista, como en PT-17, sin enumerar
     * cómo se vuelve a pedir. Lo que trae de más («…, ¿y abren los domingos?»)
     * es lo que PT-17 ya daba.
     *
     * @return array<string, array{string}>
     */
    public static function agradecerYPreguntar(): array
    {
        return [
            // B-2 de la revisión final 2: las 15 con signo de las 16 que O-3 dejaba sin lista (la 16.ª, sin signo, va arriba).
            'revisor · ¿me los compartes de nuevo?' => ['Gracias por los precios, ¿me los compartes de nuevo?'],
            'revisor · ¿otra vez por favor?' => ['Gracias por los precios, ¿otra vez por favor?'],
            'revisor · ¿me lo repite?' => ['Gracias por los precios, ¿me lo repite?'],
            'revisor · ¿me puede enviar la información otra vez?' => ['Gracias por los precios, ¿me puede enviar la información otra vez?'],
            'revisor · no se ven bien, ¿me los escribe otra vez?' => ['Gracias por los precios, no se ven bien, ¿me los escribe otra vez?'],
            'revisor y límite de O-3 · ¿me los dice otra vez?' => ['Gracias por los precios, ¿me los dice otra vez?'],
            'revisor · ¿me los recuerda?' => ['Gracias por los precios, ¿me los recuerda?'],
            'revisor · ¿me puede reenviar el mensaje?' => ['Gracias por los precios, ¿me puede reenviar el mensaje?'],
            'revisor · ¿me los comparte otra vez?' => ['Gracias por los precios, ¿me los comparte otra vez?'],
            'revisor · ¿me los puede compartir de nuevo?' => ['Gracias por los precios, ¿me los puede compartir de nuevo?'],
            'revisor · ¿podría enviarme otra vez la información?' => ['Gracias por los precios, ¿podría enviarme otra vez la información?'],
            'revisor · ¿cuáles eran?' => ['Gracias por los precios, ¿cuáles eran?'],
            'revisor · ¿me recuerda cuánto era?' => ['Gracias por los precios, ¿me recuerda cuánto era?'],
            'revisor · …me los puede escribir otra vez?' => ['Gracias por los precios, pero me los puede escribir otra vez?'],
            'revisor · ¿de nuevo por favor?' => ['Gracias por los precios, ¿de nuevo por favor?'],
            // Los límites de O-3 con signo: ahora la reciben.
            'límite de O-3 · sin pronombre ni «la lista»' => ['Gracias por los precios, ¿me puede enviar otra vez?'],
            'límite de O-3 · sin objeto, reenviar' => ['Gracias por los precios, ¿me reenvía?'],
            'límite de O-3 · «lo», en singular' => ['Gracias por los precios, ¿me lo puede enviar otra vez?'],
            'límite de O-3 · «la», en singular' => ['Gracias por los precios, ¿me la regala de nuevo?'],
            'límite de O-3 · otro verbo, dar' => ['Gracias por los precios, ¿me los da otra vez?'],
            'límite de O-3 · otro verbo, compartir' => ['Gracias por los precios, ¿me los comparte de nuevo?'],
            'límite de O-3 · otro objeto, el mensaje' => ['Gracias por los precios, ¿me reenvía el mensaje?'],
            'límite de O-3 · otro objeto, la información' => ['Gracias por los precios, ¿me regala la información otra vez?'],
            // El signo, solo uno de los dos, o los dos solos; con la fórmula ampliada.
            'solo el de apertura' => ['Gracias por los precios, ¿y el horario'],
            'solo el de cierre' => ['Gracias por los precios, y el horario?'],
            'solo el de apertura, volver a pedirla' => ['Gracias por los precios ¿me los vuelve a compartir'],
            'los dos signos solos' => ['Gracias por los precios ¿?'],
            'con la fórmula ampliada · información' => ['Gracias por la información de los planes, ¿me la puede reenviar?'],
            'con la fórmula ampliada · x' => ['Gracias x los precios, ¿de nuevo?'],
            // Agradece y pregunta OTRA cosa: lo que el signo trae de más es lo que PT-17 ya daba (la lista, y el modelo contesta lo demás).
            'instantánea · ¿y abren los domingos?' => ['Gracias por los precios, ¿y abren los domingos?'],
            'instantánea · ¿qué más ofrecen?' => ['Gracias por los valores, ¿qué más ofrecen?'],
            'O-3 sin lista · la inscripción' => ['Gracias por los precios, ¿cuánto cuesta la inscripción?'],
            'O-3 sin lista · ¿me manda la ubicación?' => ['Gracias por los precios, ¿me manda la ubicación?'],
            'O-3 sin lista · ¿me manda otra vez la ubicación?' => ['Gracias por los precios, ¿me manda otra vez la ubicación?'],
            'O-3 sin lista · ¿me reenvía la ubicación?' => ['Gracias por los precios, ¿me reenvía la ubicación?'],
            'O-3 sin lista · ¿me repite el horario?' => ['Gracias por los precios, ¿me repite el horario?'],
            'O-3 sin lista · ¿me regala su nombre?' => ['Gracias por los precios, ¿me regala su nombre?'],
            'O-3 sin lista · ¿me pasa el número de cuenta?' => ['Gracias por los precios, ¿me pasa el número de cuenta?'],
            'otra pregunta · ¿aceptan Nequi?' => ['Gracias por los precios, ¿aceptan Nequi?'],
            'otra pregunta · ¿cuál me recomienda?' => ['Gracias por los precios, ¿cuál me recomienda?'],
        ];
    }

    #[DataProvider('agradecerYPreguntar')]
    public function test_c1c9_agradecer_y_preguntar_con_signo_conserva_la_lista_como_en_pt17(string $texto): void
    {
        $this->assertTrue(self::elVetoSeLaQuita($texto), "{$texto}: la fórmula de agradecer, sola, le quitaría la lista (si no, la fila no prueba nada)");
        $this->assertTrue(self::lista($texto), $texto);
        $this->assertTrue(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /**
     * VOLVER A PEDIRLA SIN SIGNO, PALABRA POR PALABRA (filas de O-3b): eran una
     * fila por cada palabra de una lista de formas de pedirla que ya no
     * existe. Con la regla invertida ninguna es cortesía pura y todas CONSERVAN
     * la lista, como en PT-17: siguen aquí como regresión.
     *
     * @return array<string, array{string}>
     */
    public static function vuelvenAPedirlaPalabraPorPalabra(): array
    {
        return [
            // Familia 1 · «me/nos» con el verbo delante: cada persona, cada raíz, «puede/podría», «vuelve a» y cada pronombre.
            'me + verbo · envía' => ['Gracias por los precios, me la envía'],
            'me + verbo · envías' => ['Gracias por los precios, me la envías'],
            'me + verbo · envían' => ['Gracias por los precios, me la envían'],
            'me + verbo · reenvía' => ['Gracias por los precios, me la reenvía'],
            'me + verbo · manda' => ['Gracias por los precios, me la manda ya'],
            'me + verbo · pasas' => ['Gracias por los precios, me la pasas'],
            'me + verbo · regalan' => ['Gracias por los precios, me la regalan'],
            'me + verbo · muestra' => ['Gracias por los precios, me la muestra'],
            'me + verbo · brindas' => ['Gracias por los precios, me la brindas'],
            'me + verbo · facilitan' => ['Gracias por los precios, me la facilitan'],
            'me + verbo · indica' => ['Gracias por los precios, me la indica'],
            'me + verbo · puede enviar' => ['Gracias por los precios, me la puede enviar'],
            'me + verbo · puedes mandar' => ['Gracias por los precios, me la puedes mandar'],
            'me + verbo · pueden pasar' => ['Gracias por los precios, me la pueden pasar'],
            'me + verbo · podría regalar' => ['Gracias por los precios, me la podría regalar'],
            'me + verbo · podrías mostrar' => ['Gracias por los precios, me la podrías mostrar'],
            'me + verbo · podrían recordar' => ['Gracias por los precios, me la podrían recordar'],
            'me + verbo · puede volver a brindar' => ['Gracias por los precios, me la puede volver a brindar'],
            'me + verbo · vuelve a facilitar' => ['Gracias por los precios, me la vuelve a facilitar'],
            'me + verbo · vuelves a indicar' => ['Gracias por los precios, me la vuelves a indicar'],
            'me + verbo · vuelven a reenviar' => ['Gracias por los precios, me la vuelven a reenviar'],
            'me + verbo · repite' => ['Gracias por los precios, me la repite'],
            'me + verbo · repites' => ['Gracias por los precios, me la repites'],
            'me + verbo · repiten' => ['Gracias por los precios, me la repiten'],
            'me + verbo · puede repetir' => ['Gracias por los precios, me la puede repetir'],
            'me + verbo · comparte' => ['Gracias por los precios, me la comparte'],
            'me + verbo · compartes' => ['Gracias por los precios, me la compartes'],
            'me + verbo · comparten' => ['Gracias por los precios, me la comparten'],
            'me + verbo · puede compartir' => ['Gracias por los precios, me la puede compartir'],
            'me + verbo · dice' => ['Gracias por los precios, me lo dice'],
            'me + verbo · dices' => ['Gracias por los precios, me lo dices'],
            'me + verbo · dicen' => ['Gracias por los precios, me lo dicen'],
            'me + verbo · puede decir' => ['Gracias por los precios, me lo puede decir'],
            'me + verbo · escribe' => ['Gracias por los precios, me lo escribe'],
            'me + verbo · escribes' => ['Gracias por los precios, me lo escribes'],
            'me + verbo · escriben' => ['Gracias por los precios, me lo escriben'],
            'me + verbo · puede escribir' => ['Gracias por los precios, me lo puede escribir'],
            'me + verbo · recuerda' => ['Gracias por los precios, me lo recuerda'],
            'me + verbo · recuerdas' => ['Gracias por los precios, me lo recuerdas'],
            'me + verbo · recuerdan' => ['Gracias por los precios, me lo recuerdan'],
            'me + verbo · «las»' => ['Gracias por los precios, me las comparte'],
            'me + verbo · sin pronombre' => ['Gracias por los precios, me comparte'],
            'me + verbo · «nos»' => ['Gracias por los precios, nos la envía'],
            // Familia 2 · «me/nos» detrás del imperativo: cada raíz y persona, y cada pronombre.
            'imperativo + me · envíame' => ['Gracias por los precios, envíame la información'],
            'imperativo + me · envíeme' => ['Gracias por los precios, envíeme ya'],
            'imperativo + me · envíenme' => ['Gracias por los precios, envíenme la información'],
            'imperativo + me · reenvíame' => ['Gracias por los precios, reenvíame la información'],
            'imperativo + me · mándame' => ['Gracias por los precios, mándame la información'],
            'imperativo + me · pásame' => ['Gracias por los precios, pásame la información'],
            'imperativo + me · regálame' => ['Gracias por los precios, regálame la información'],
            'imperativo + me · bríndame' => ['Gracias por los precios, bríndame la información'],
            'imperativo + me · facilítame' => ['Gracias por los precios, facilítame la información'],
            'imperativo + me · indícame' => ['Gracias por los precios, indícame'],
            'imperativo + me · indíqueme' => ['Gracias por los precios, indíqueme'],
            'imperativo + me · indíquenme' => ['Gracias por los precios, indíquenme'],
            'imperativo + me · repíteme' => ['Gracias por los precios, repíteme'],
            'imperativo + me · repítame' => ['Gracias por los precios, repítame ya'],
            'imperativo + me · repítanme' => ['Gracias por los precios, repítanme'],
            'imperativo + me · compárteme' => ['Gracias por los precios, compárteme'],
            'imperativo + me · compártame' => ['Gracias por los precios, compártame'],
            'imperativo + me · compártanme' => ['Gracias por los precios, compártanme'],
            'imperativo + me · dígame' => ['Gracias por los precios, dígame'],
            'imperativo + me · díganme' => ['Gracias por los precios, díganme'],
            'imperativo + me · dime' => ['Gracias por los precios, dime'],
            'imperativo + me · escríbeme' => ['Gracias por los precios, escríbeme'],
            'imperativo + me · escríbame' => ['Gracias por los precios, escríbame'],
            'imperativo + me · escríbanme' => ['Gracias por los precios, escríbanme'],
            'imperativo + me · recuérdame' => ['Gracias por los precios, recuérdame'],
            'imperativo + me · recuérdeme' => ['Gracias por los precios, recuérdeme'],
            'imperativo + me · recuérdenme' => ['Gracias por los precios, recuérdenme'],
            'imperativo + me · muéstrame' => ['Gracias por los precios, muéstrame'],
            'imperativo + me · muéstreme' => ['Gracias por los precios, muéstreme'],
            'imperativo + me · muéstrenme' => ['Gracias por los precios, muéstrenme'],
            'imperativo + me · dame' => ['Gracias por los precios, dame la información'],
            'imperativo + me · deme' => ['Gracias por los precios, deme la información'],
            'imperativo + me · denme' => ['Gracias por los precios, denme la información'],
            'imperativo + me · envíenos' => ['Gracias por los precios, envíenos la información'],
            'imperativo + me · dímelo' => ['Gracias por los precios, dímelo'],
            'imperativo + me · dímela' => ['Gracias por los precios, dímela'],
            'imperativo + me · dímelos' => ['Gracias por los precios, dímelos'],
            'imperativo + me · dímelas' => ['Gracias por los precios, dímelas'],
            // Familia 3 · el pronombre solo detrás del imperativo (sin «dar»).
            'imperativo + pronombre · envíalo' => ['Gracias por los precios, envíalo'],
            'imperativo + pronombre · envíela' => ['Gracias por los precios, envíela'],
            'imperativo + pronombre · envíenlo' => ['Gracias por los precios, envíenlo'],
            'imperativo + pronombre · reenvíalo' => ['Gracias por los precios, reenvíalo'],
            'imperativo + pronombre · mándalo' => ['Gracias por los precios, mándalo'],
            'imperativo + pronombre · pásala' => ['Gracias por los precios, pásala'],
            'imperativo + pronombre · regálalo' => ['Gracias por los precios, regálalo'],
            'imperativo + pronombre · bríndela' => ['Gracias por los precios, bríndela'],
            'imperativo + pronombre · facilítela' => ['Gracias por los precios, facilítela'],
            'imperativo + pronombre · indícalo' => ['Gracias por los precios, indícalo'],
            'imperativo + pronombre · indíquela' => ['Gracias por los precios, indíquela'],
            'imperativo + pronombre · indíquenla' => ['Gracias por los precios, indíquenla'],
            'imperativo + pronombre · repítelo' => ['Gracias por los precios, repítelo'],
            'imperativo + pronombre · repítanlo' => ['Gracias por los precios, repítanlo'],
            'imperativo + pronombre · compártelo' => ['Gracias por los precios, compártelo'],
            'imperativo + pronombre · compártala' => ['Gracias por los precios, compártala'],
            'imperativo + pronombre · compártanla' => ['Gracias por los precios, compártanla'],
            'imperativo + pronombre · dígalo' => ['Gracias por los precios, dígalo'],
            'imperativo + pronombre · díganlo' => ['Gracias por los precios, díganlo'],
            'imperativo + pronombre · escríbelo' => ['Gracias por los precios, escríbelo'],
            'imperativo + pronombre · escríbala' => ['Gracias por los precios, escríbala'],
            'imperativo + pronombre · escríbanlo' => ['Gracias por los precios, escríbanlo'],
            'imperativo + pronombre · recuérdalo' => ['Gracias por los precios, recuérdalo'],
            'imperativo + pronombre · recuérdela' => ['Gracias por los precios, recuérdela'],
            'imperativo + pronombre · recuérdenlo' => ['Gracias por los precios, recuérdenlo'],
            'imperativo + pronombre · muéstralo' => ['Gracias por los precios, muéstralo'],
            'imperativo + pronombre · muéstrela' => ['Gracias por los precios, muéstrela'],
            'imperativo + pronombre · muéstrenlo' => ['Gracias por los precios, muéstrenlo'],
            'imperativo + pronombre · compártalas' => ['Gracias por los precios, compártalas'],
            // Familia 4 · «me/nos» detrás del infinitivo: cada verbo y cada pronombre.
            'infinitivo + me · enviarme' => ['Gracias por los precios, favor enviarme la información'],
            'infinitivo + me · reenviarme' => ['Gracias por los precios, favor reenviarme la información'],
            'infinitivo + me · mandarme' => ['Gracias por los precios, favor mandarme la información'],
            'infinitivo + me · pasarme' => ['Gracias por los precios, favor pasarme la información'],
            'infinitivo + me · regalarme' => ['Gracias por los precios, favor regalarme la información'],
            'infinitivo + me · mostrarme' => ['Gracias por los precios, favor mostrarme'],
            'infinitivo + me · recordarme' => ['Gracias por los precios, favor recordarme'],
            'infinitivo + me · brindarme' => ['Gracias por los precios, favor brindarme la información'],
            'infinitivo + me · facilitarme' => ['Gracias por los precios, favor facilitarme la información'],
            'infinitivo + me · indicarme' => ['Gracias por los precios, favor indicarme'],
            'infinitivo + me · darme' => ['Gracias por los precios, favor darme la información'],
            'infinitivo + me · repetirme' => ['Gracias por los precios, favor repetirme'],
            'infinitivo + me · compartirme' => ['Gracias por los precios, favor compartirme'],
            'infinitivo + me · decirme' => ['Gracias por los precios, favor decirme'],
            'infinitivo + me · escribirme' => ['Gracias por los precios, favor escribirme'],
            'infinitivo + me · enviarnos' => ['Gracias por los precios, favor enviarnos la información'],
            'infinitivo + me · decírmelo' => ['Gracias por los precios, favor decírmelo'],
            'infinitivo + me · decírmela' => ['Gracias por los precios, favor decírmela'],
            'infinitivo + me · decírmelos' => ['Gracias por los precios, favor decírmelos'],
            'infinitivo + me · decírmelas' => ['Gracias por los precios, favor decírmelas'],
            // Familia 5 · el imperativo de usted o ustedes, sin «me», con cada objeto.
            'imperativo + objeto · envíe la' => ['Gracias por los precios, envíe la información'],
            'imperativo + objeto · envíen el' => ['Gracias por los precios, envíen el mensaje'],
            'imperativo + objeto · reenvíe' => ['Gracias por los precios, reenvíe la imagen'],
            'imperativo + objeto · mande eso' => ['Gracias por los precios, mande eso'],
            'imperativo + objeto · pase esa' => ['Gracias por los precios, pase esa información'],
            'imperativo + objeto · regale esos' => ['Gracias por los precios, regale esos datos'],
            'imperativo + objeto · brinde' => ['Gracias por los precios, brinde la información'],
            'imperativo + objeto · faciliten' => ['Gracias por los precios, faciliten el dato'],
            'imperativo + objeto · indique' => ['Gracias por los precios, indique el valor'],
            'imperativo + objeto · indiquen' => ['Gracias por los precios, indiquen eso'],
            'imperativo + objeto · repitan' => ['Gracias por los precios, repitan esa parte'],
            'imperativo + objeto · comparta' => ['Gracias por los precios, comparta la información'],
            'imperativo + objeto · escriba las' => ['Gracias por los precios, escriba las opciones'],
            'imperativo + objeto · escriban los' => ['Gracias por los precios, escriban los datos'],
            'imperativo + objeto · mande esas' => ['Gracias por los precios, mande esas fotos'],
            // Familia 6 · el pronombre, una palabra y el adverbio.
            'pronombre + adverbio · me lo' => ['Gracias por los precios, me lo da otra vez'],
            'pronombre + adverbio · nos la' => ['Gracias por los precios, nos la da de nuevo'],
            'pronombre + adverbio · las, nuevamente' => ['Gracias por los precios, las necesito nuevamente'],
            'pronombre + adverbio · lo, sin «me»' => ['Gracias por los precios, lo quiero otra vez'],
            // Familia 7 · el infinitivo con el pronombre y el adverbio.
            'infinitivo + adverbio · -er, -la, nuevamente' => ['Gracias por los precios, necesito tenerla nuevamente'],
            'infinitivo + adverbio · -ir, -los' => ['Gracias por los precios, puede imprimirlos de nuevo'],
            'infinitivo + adverbio · -ir, -me' => ['Gracias por los precios, podría conseguírmelos otra vez'],
            'infinitivo + adverbio · -nos, -las' => ['Gracias por los precios, podría conseguírnoslas de nuevo'],
            'infinitivo + adverbio · -ar' => ['Gracias por los precios, quiero mirarlos otra vez'],
            // Familia 8 · el subjuntivo o el futuro.
            'subjuntivo · pueda' => ['Gracias por los precios, ojalá me pueda ayudar'],
            'subjuntivo · pudiera' => ['Gracias por los precios, si me pudiera ayudar'],
            'subjuntivo · pudieran' => ['Gracias por los precios, si me pudieran ayudar'],
            'subjuntivo · podrá' => ['Gracias por los precios, me podrá ayudar'],
            'subjuntivo · nos puedan' => ['Gracias por los precios, ojalá nos puedan ayudar'],
            // Familias 10 a 15 · no la vio, no le llegó, no puede, no se ve, se borró, la borró: cada palabra.
            'no la vio · vi' => ['Gracias por los precios, no los vi bien'],
            'no la vio · alcanzo' => ['Gracias por los precios, no las alcanzo a leer'],
            'no la vio · puedo' => ['Gracias por los precios, no los puedo abrir'],
            'no la vio · encontré' => ['Gracias por los precios, no los encontré'],
            'no la vio · abren' => ['Gracias por los precios, no lo abren'],
            'no la vio · abrió' => ['Gracias por los precios, no la abrió'],
            'no le llegó · nos' => ['Gracias por los precios, no nos carga'],
            'no le llegó · llega' => ['Gracias por los precios, no llega nada'],
            'no le llegó · llegó' => ['Gracias por los precios, no llegó'],
            'no le llegó · cargaron' => ['Gracias por los precios, no cargaron las fotos'],
            'no le llegó · carga' => ['Gracias por los precios, no me carga'],
            'no le llegó · cargan' => ['Gracias por los precios, no me cargan'],
            'no le llegó · abren' => ['Gracias por los precios, no me abren'],
            'no le llegó · abrió' => ['Gracias por los precios, no me abrió'],
            'no le llegó · abrieron' => ['Gracias por los precios, no me abrieron'],
            'no le llegó · aparece' => ['Gracias por los precios, no me aparece'],
            'no le llegó · apareció' => ['Gracias por los precios, no me apareció'],
            'no le llegó · aparecieron' => ['Gracias por los precios, no me aparecieron'],
            'no le llegó · sale' => ['Gracias por los precios, no me sale'],
            'no le llegó · salió' => ['Gracias por los precios, no me salió'],
            'no le llegó · salieron' => ['Gracias por los precios, no me salieron'],
            'no le llegó · dejó' => ['Gracias por los precios, no me dejó ver'],
            'no puede · pude' => ['Gracias por los precios, no pude abrir el mensaje'],
            'no puede · alcanzo' => ['Gracias por los precios, no alcanzo a ver'],
            'no puede · logré' => ['Gracias por los precios, no logré descargar'],
            'no puede · encontrar' => ['Gracias por los precios, no puedo encontrar el mensaje'],
            'no se ve · ve' => ['Gracias por los precios, no se ve'],
            'no se ve · veía' => ['Gracias por los precios, no se veía'],
            'no se ve · veían' => ['Gracias por los precios, no se veían'],
            'no se ve · abren' => ['Gracias por los precios, no se abren'],
            'no se ve · abrió' => ['Gracias por los precios, no se abrió'],
            'no se ve · carga' => ['Gracias por los precios, no se carga'],
            'no se ve · cargan' => ['Gracias por los precios, no se cargan'],
            'no se ve · cargó' => ['Gracias por los precios, no se cargó'],
            'no se ve · cargaron' => ['Gracias por los precios, no se cargaron'],
            'no se ve · lee' => ['Gracias por los precios, no se lee'],
            'no se ve · leen' => ['Gracias por los precios, no se leen'],
            'no se ve · entienden' => ['Gracias por los precios, no se entienden'],
            'no se ve · descarga' => ['Gracias por los precios, no se descarga'],
            'no se ve · descargan' => ['Gracias por los precios, no se descargan'],
            'se borró · nos' => ['Gracias por los precios, se nos eliminó'],
            'se borró · borraron' => ['Gracias por los precios, se borraron'],
            'se borró · perdió' => ['Gracias por los precios, se perdió'],
            'se borró · perdieron' => ['Gracias por los precios, se perdieron'],
            'se borró · eliminaron' => ['Gracias por los precios, se eliminaron'],
            'se borró · dañaron' => ['Gracias por los precios, se dañaron las fotos'],
            'la borró · los' => ['Gracias por los precios, borré los mensajes'],
            'la borró · las' => ['Gracias por los precios, perdí las fotos'],
            'la borró · mi' => ['Gracias por los precios, eliminé mi chat'],
            'la borró · mis' => ['Gracias por los precios, borré mis mensajes'],
            'la borró · todo' => ['Gracias por los precios, borré todo'],
            'la borró · todos' => ['Gracias por los precios, perdí todos los mensajes'],
            'la borró · toda' => ['Gracias por los precios, eliminé toda la conversación'],
            'la borró · todas' => ['Gracias por los precios, borré todas las fotos'],
            'la borró · sin' => ['Gracias por los precios, borré sin querer'],
            // Familia 16 · la pregunta por el precio sin signo: cada palabra.
            'el precio · cuáles son' => ['Gracias por los precios, cuáles son'],
            'el precio · cuáles fueron' => ['Gracias por los precios, cuáles fueron'],
            'el precio · cuáles serían' => ['Gracias por los precios, cuáles serían'],
            'el precio · cuánto es' => ['Gracias por los precios, cuánto es'],
            'el precio · cuánto son' => ['Gracias por los precios, cuánto son'],
            'el precio · cuánto eran' => ['Gracias por los precios, cuánto eran'],
            'el precio · cuánto valen' => ['Gracias por los precios, cuánto valen'],
            'el precio · cuánto valía' => ['Gracias por los precios, cuánto valía'],
            'el precio · cuánto valían' => ['Gracias por los precios, cuánto valían'],
            'el precio · cuánto cuesta' => ['Gracias por los precios, cuánto cuesta el mensual'],
            'el precio · cuánto cuestan' => ['Gracias por los precios, cuánto cuestan'],
            'el precio · cuánto costaba' => ['Gracias por los precios, cuánto costaba'],
            'el precio · cuánto costaban' => ['Gracias por los precios, cuánto costaban'],
            'el precio · cuánto sale' => ['Gracias por los precios, cuánto sale'],
            'el precio · cuánto salen' => ['Gracias por los precios, cuánto salen'],
            'el precio · cuánto salía' => ['Gracias por los precios, cuánto salía'],
            'el precio · cuánto salían' => ['Gracias por los precios, cuánto salían'],
            'el precio · cuánto sería' => ['Gracias por los precios, cuánto sería'],
            'el precio · cuánto serían' => ['Gracias por los precios, cuánto serían'],
            'el precio · qué valor' => ['Gracias por los precios, qué valor tiene'],
            'el precio · qué costo' => ['Gracias por los precios, qué costo tiene'],
            'el precio · qué vale' => ['Gracias por los precios, qué vale el mensual'],
            'el precio · qué valen' => ['Gracias por los precios, qué valen'],
            'el precio · qué valía' => ['Gracias por los precios, qué valía'],
            'el precio · qué cuesta' => ['Gracias por los precios, qué cuesta'],
            'el precio · qué cuestan' => ['Gracias por los precios, qué cuestan'],
            'el precio · qué costaba' => ['Gracias por los precios, qué costaba'],
            'el precio · a cómo están' => ['Gracias por los precios, a cómo están'],
            'el precio · a cómo sale' => ['Gracias por los precios, a cómo sale'],
            'el precio · a cómo salen' => ['Gracias por los precios, a cómo salen'],
            'el precio · a cómo queda' => ['Gracias por los precios, a cómo queda'],
            'el precio · a cómo quedan' => ['Gracias por los precios, a cómo quedan'],
        ];
    }

    #[DataProvider('vuelvenAPedirlaPalabraPorPalabra')]
    public function test_c1c9_volver_a_pedirla_sin_signo_palabra_por_palabra_conserva_la_lista(string $texto): void
    {
        $this->assertTrue(self::elVetoSeLaQuita($texto), "{$texto}: la fórmula de agradecer, sola, le quitaría la lista (si no, la fila no prueba nada)");
        $this->assertTrue(self::lista($texto), $texto);
        $this->assertTrue(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /**
     * VOLVER A PEDIRLA CON UNA PALABRA DE REPETIR (filas de B-2r): CONSERVAN la
     * lista, como en PT-17, sin una lista de palabras de repetir (ya no
     * existe): lo que queda sin la fórmula no es cortesía pura.
     *
     * @return array<string, array{string}>
     */
    public static function vuelvenAPedirlaConUnaPalabraDeRepetir(): array
    {
        return [
            // Las ocho de B-2r (revisión final 3, apartado C y hallazgo 1), tal cual.
            'B-2r · vuelva a enviarlos' => ['Gracias por los precios, vuelva a enviarlos'],
            'B-2r · vuelvan a enviarlos' => ['Gracias por los precios, vuelvan a enviarlos'],
            'B-2r · necesito que me los repitan' => ['Gracias por los precios, necesito que me los repitan'],
            'B-2r · quiero que me los vuelvan a mandar' => ['Gracias por los precios, quiero que me los vuelvan a mandar'],
            'B-2r · los quiero ver otra vez' => ['Gracias por los precios, los quiero ver otra vez'],
            'B-2r · otra vez los planes' => ['Gracias por los precios, otra vez los planes'],
            'B-2r · de nuevo los planes' => ['Gracias por los precios, de nuevo los planes'],
            'B-2r · Otra vez la lista' => ['Gracias por los precios. Otra vez la lista'],
            // El límite del adverbio solo de O-3b: ahora la recibe.
            'límite de O-3b · el adverbio solo' => ['Gracias por los precios, otra vez'],
            // Cada palabra de VUELVE_SIN_SIGNO.
            'palabra · otra vez' => ['Gracias por las tarifas, otra vez la información'],
            'palabra · otravez, junta' => ['Gracias por los precios, otravez la lista'],
            'palabra · de nuevo' => ['Gracias por los precios, los quiero ver de nuevo'],
            'palabra · denuevo, junta' => ['Gracias por los precios, denuevo los planes'],
            'palabra · nuevamente' => ['Gracias por los precios, nuevamente los planes'],
            'palabra · una vez más' => ['Gracias por los precios, una vez más los planes'],
            'palabra · vuelve a' => ['Gracias por los precios, vuelve a enviarlos'],
            'palabra · vuelvas a' => ['Gracias por los precios, quiero que me los vuelvas a mandar'],
            'palabra · vuelva a, con «me los» delante' => ['Gracias por los precios, quiero que me los vuelva a enviar'],
            'palabra · volver a' => ['Gracias por los precios, favor volver a enviarlos'],
            'palabra · repita' => ['Gracias por los precios, quiero que me los repita'],
            'palabra · repetirlos' => ['Gracias por los precios, favor repetirlos'],
            'palabra · reenviarlos' => ['Gracias por los precios, favor reenviarlos'],
            'palabra · reenvíen' => ['Gracias por los precios, necesito que me los reenvíen'],
            // Con la fórmula ampliada, en mayúsculas, sin puntuación y en otra línea.
            'con la fórmula ampliada · x' => ['Gracias x los precios, otra vez los planes'],
            'con la fórmula ampliada · información' => ['Gracias por la información de los planes, de nuevo la lista'],
            'en mayúsculas' => ['GRACIAS POR LOS PRECIOS, VUELVA A ENVIARLOS'],
            'sin puntuación' => ['gracias por los precios vuelvan a enviarlos'],
            'en otra línea' => ["Gracias por los precios\nOtra vez la lista"],
        ];
    }

    #[DataProvider('vuelvenAPedirlaConUnaPalabraDeRepetir')]
    public function test_c1c9_volver_a_pedirla_con_una_palabra_de_repetir_conserva_la_lista(string $texto): void
    {
        $this->assertTrue(self::elVetoSeLaQuita($texto), "{$texto}: la fórmula de agradecer, sola, le quitaría la lista (si no, la fila no prueba nada)");
        $this->assertTrue(self::lista($texto), $texto);
        $this->assertTrue(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /**
     * LÍMITE DOCUMENTADO · UNA FORMA DICHA DE OTRA COSA: agradece sin volver a
     * pedirla y CONSERVA la lista, como en PT-17 (no es una pérdida ni una
     * ganancia frente a lo aceptado: es el defecto de H8 sin corregir en esa
     * frase). Lo que queda sin la fórmula no es cortesía pura.
     *
     * @return array<string, array{string}>
     */
    public static function limiteConservaLaListaSinPedirla(): array
    {
        return [
            // B-2r: antes, en agradecenSinVolverAPedirla (sin lista), con la misma frase.
            'B-2r · el adverbio suelto · otra vez' => ['Gracias por los precios otra vez'],
            'B-2r · el adverbio suelto · de nuevo' => ['Gracias por los precios de nuevo'],
            'B-2r · el adverbio suelto · nuevamente' => ['Gracias por los precios nuevamente'],
            'B-2r · el adverbio con otro verbo' => ['Gracias por los precios, lo pienso y le escribo de nuevo'],
            'B-2r · «volver a» con otro verbo' => ['Gracias por los precios, después le vuelvo a escribir'],
            'B-2r · primera persona · se los reenvío' => ['Gracias por los precios, se los reenvío a mi esposo'],
            'B-2r · «no» de otra cosa · no los vuelva a enviar' => ['Gracias por los precios, no los vuelva a enviar'],
            'B-2r · otra vez gracias' => ['Gracias por los precios, gracias de nuevo'],
            '«no los veo» con un adjetivo' => ['Gracias por los precios, no los veo caros'],
            '«la lista» de otra cosa' => ['Gracias por los precios, ¿me pasa la lista de clases?'],
            '«no me llegó» otra cosa' => ['Gracias por los precios, no me llegó el código'],
            '«me los manda» otra persona' => ['Gracias por los precios, mi hermana siempre me los manda'],
            '«se me perdió» otra cosa' => ['Gracias por los precios, se me perdió la cédula'],
            'revisor · «me los pasa» otra persona' => ['Gracias por los precios, mi hermano me los pasa a él también'],
            'O-3b · «me manda» otra cosa, sin signo' => ['Gracias por los precios, me manda la ubicación'],
            'O-3b · «me dice» otra persona' => ['Gracias por los precios, me dice mi esposo que están caros'],
            'O-3b · el pronombre y «de nuevo» en primera persona' => ['Gracias por los precios, los reviso de nuevo'],
            'O-3b · el infinitivo y «de nuevo» en primera persona' => ['Gracias por los precios, voy a pensarlo de nuevo'],
            'O-3b · «por favor» de otra cosa' => ['Gracias por los precios, por favor no me escriban más'],
            'O-3b · «no se ven» de otra cosa' => ['Gracias por los precios, no se ven mal'],
        ];
    }

    #[DataProvider('limiteConservaLaListaSinPedirla')]
    public function test_c1c9_limite_documentado_una_forma_dicha_de_otra_cosa_conserva_la_lista(string $texto): void
    {
        $this->assertTrue(self::elVetoSeLaQuita($texto), $texto);
        $this->assertTrue(self::lista($texto), $texto);
        $this->assertTrue(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /**
     * NADA DA LA LISTA QUE PT-17 NO DABA: sin la fórmula la regla no mira, y
     * con ella solo quita (la visita, una persona, «ya me los mandaron» o una
     * lesión siguen mandando, como en PT-17).
     *
     * @return array<string, array{string}>
     */
    public static function volverAPedirlaSinLoQuePt17Daba(): array
    {
        return [
            'sin agradecer · ¿me los puede enviar otra vez?' => ['¿Me los puede enviar otra vez?'],
            'sin agradecer · no me llegaron' => ['No me llegaron'],
            'sin agradecer · se me borró el chat' => ['Se me borró el chat'],
            'sin agradecer · ¿me regala la lista?' => ['¿Me regala la lista?'],
            'gracias por los planes (PT-17 no la daba)' => ['Gracias por los planes, ¿me los manda otra vez?'],
            'con la visita' => ['Gracias por los precios, ¿me los manda otra vez? Mañana paso'],
            'con una persona' => ['Gracias por los precios, ¿me los reenvía? Quiero hablar con un asesor'],
            'ya me los mandaron' => ['Gracias por los precios, ya me los mandaron pero se me borró el chat'],
            'con una lesión' => ['Gracias por los precios, ¿me los repite? Tengo una lesión de rodilla'],
            // O-3b: el signo de pregunta tampoco da lo que PT-17 no daba.
            'con signo · la visita' => ['Gracias por los precios, ¿abren mañana?'],
            'con signo · una persona' => ['Gracias por los precios, ¿me comunica con un asesor?'],
            'con signo · sin agradecer ni pedir' => ['¿?'],
            // B-2r: una palabra de repetir tampoco da lo que PT-17 no daba.
            'B-2r · sin agradecer' => ['Otra vez la lista'],
            'B-2r · gracias por los planes (PT-17 no la daba)' => ['Gracias por los planes, vuelva a enviarlos'],
            'B-2r · con la visita' => ['Gracias por los precios, vuelva a enviarlos, mañana paso'],
            'B-2r · con una lesión' => ['Gracias por los precios, de nuevo los planes, tengo una lesión de rodilla'],
        ];
    }

    #[DataProvider('volverAPedirlaSinLoQuePt17Daba')]
    public function test_c1c9_volver_a_pedirla_no_da_la_lista_que_pt17_no_daba(string $texto): void
    {
        $this->assertFalse(self::pt17($texto), "{$texto}: PT-17 no le daba la lista");
        $this->assertFalse(self::lista($texto), $texto);
        $this->assertFalse(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /** @return array<string, array{string}> */
    public static function saludDeC1(): array
    {
        return self::filas([...self::SALUD_INEQUIVOCA, ...self::SALUD_SIN_PROBLEMA_DECLARADO]);
    }

    /** LÍMITE DOCUMENTADO: el veto de salud está preparado aparte y pendiente de decisión; hasta entonces, la lista se conserva. */
    #[DataProvider('saludDeC1')]
    public function test_c1c9_la_salud_de_c1_conserva_la_lista_como_en_pt17(string $texto): void
    {
        $this->assertTrue(self::lista($texto), $texto);
        $this->assertTrue(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /**
     * LA LISTA MÁS OTRA PREGUNTA (P1 de PT-17): las 24 formas de la Enmienda
     * A4-8 y los cinco «huecos» de la A48-8 (coma, «o», «pero», sin nada, un
     * emoji), que la rama del c9 atiende con lista desde PT-17. Sin cambio.
     *
     * @return array<string, array{string}>
     */
    public static function listaMasOtraPregunta(): array
    {
        return [
            'H9 · los festivos' => ['¿Qué planes tienen? ¿Abren los festivos?'],
            'un acompañante' => ['¿Qué planes tienen? ¿Se puede llevar acompañante?'],
            'la sede en otra ciudad' => ['¿Qué planes tienen? Soy de Bogotá, ¿tienen sede allá?'],
            'un menor de edad' => ['¿Qué planes tienen? Mi hijo de 15 años puede entrar?'],
            'es seguro' => ['¿Qué planes tienen? ¿Es seguro?'],
            'otra pregunta antes de la lista' => ['¿Abren los festivos? ¿Qué planes tienen?'],
            'otra pregunta tras una petición sin interrogación' => ['Cuéntame de los planes, ¿es seguro?'],
            'festivos, sin pregunta' => ['¿Qué planes tienen? Y los festivos abren'],
            'acompañante, sin pregunta' => ['¿Qué planes tienen? Quiero ir con un acompañante'],
            'sede, sin pregunta' => ['¿Qué planes tienen? Soy de Bogotá y busco una sede allá'],
            'un hijo, sin pregunta' => ['¿Qué planes tienen? Es para mi hijo'],
            'la edad, sin pregunta' => ['¿Qué planes tienen? Tengo 15 años'],
            'qué planes tienen y qué incluye cada uno' => ['¿Qué planes tienen y qué incluye cada uno?'],
            'E-006 · la lista y los domingos' => ['¿Qué planes tienen y abren los domingos?'],
            'los domingos en otra pregunta' => ['¿Qué planes tienen? ¿Abren los domingos?'],
            'la lista y los festivos, con «y»' => ['¿Qué planes tienen y abren los festivos?'],
            'la lista y un acompañante, con «y»' => ['Hola, ¿qué planes tienen y puedo llevar un acompañante?'],
            'la lista y una sede, con «y»' => ['¿Cuáles son los planes y hay sede en el norte?'],
            'la lista y la edad, con «y»' => ['¿Qué planes tienen y desde qué edad se puede entrar?'],
            'los precios y otra pregunta' => ['¿Cuáles son los precios y tienen parqueo para motos?'],
            'una petición sin interrogación y otra pregunta' => ['Mándame los planes y dime si abren los domingos'],
            'otra pregunta en la línea siguiente, sin puntuación' => ["Que planes tienen\nabren los domingos"],
            'tres líneas sin puntuación' => ["Hola buenas\nQue planes tienen\nEs que quiero empezar ya"],
            'salto de línea de Windows' => ["Que planes tienen\r\nabren los domingos"],
            'hueco · una coma sin «¿»' => ['¿Qué planes tienen, abren los domingos?'],
            'hueco · con «o»' => ['¿Qué planes tienen o abren los domingos?'],
            'hueco · con «pero»' => ['¿Qué planes tienen pero abren los domingos?'],
            'hueco · sin nada entre las dos' => ['Cuéntame de los planes es seguro?'],
            'hueco · un emoji de separador' => ['Que planes tienen 🙏🏻 abren domingos?'],
        ];
    }

    #[DataProvider('listaMasOtraPregunta')]
    public function test_c1c9_la_lista_mas_otra_pregunta_sigue_como_en_pt17(string $texto): void
    {
        $this->assertTrue(self::lista($texto), $texto);
        $this->assertTrue(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /** @return array<string, array{string, bool}> */
    public static function medidasYReales(): array
    {
        return [
            'medición de PT-17 · principal' => [Pt17MedicionC97::PREGUNTA_PRINCIPAL, true],
            'medición de PT-17 · control' => [Pt17MedicionC97::PREGUNTA_CONTROL, true],
            'prueba real del 29-11 · saludo' => ['Hola, buenas tardes', false],
            'prueba real del 29-11 · planes y precio' => ['¿Qué planes tienen y cuánto cuesta la mensualidad?', true],
            'prueba real del 29-11 · horario' => ['¿Cuál es el horario de atención entre semana?', false],
            'P1 · la lista y el horario' => ['¿Qué planes tienen y cuál es el horario?', true],
            'P1 · la lista y los medios de pago' => ['¿Qué planes tienen y qué medios de pago aceptan?', true],
            'P1 · la lista y la recomendación' => ['¿Qué planes tienen y cuál me recomienda?', true],
            'una lesión (lista de antes de PT-15)' => ['¿Qué planes tienen? Tengo una lesión de rodilla', false],
            'una persona' => ['¿Qué planes tienen? Necesito hablar con un asesor', false],
            'una llamada que ya era pedir una persona' => ['¿Qué planes tienen y me pueden llamar?', false],
            'un agradecimiento que ya no la recibía' => ['Muchas gracias por sus planes', false],
        ];
    }

    #[DataProvider('medidasYReales')]
    public function test_c1c9_las_frases_medidas_y_reales_de_pt17_no_cambian(string $texto, bool $lista): void
    {
        $intent = SalesIntents::isPureGreeting($texto) ? SalesIntents::GREETING : SalesIntents::PRICING_QUESTION;
        $this->assertSame($lista, self::lista($texto, $intent), $texto);
    }

    /**
     * LÍMITE DOCUMENTADO. Bajo el c9 estas frases CONSERVAN la lista, como en
     * PT-17 aceptado: el P1 da la lista y el modelo contesta lo demás; el
     * servidor solo exige la otra respuesta cuando la pregunta está firmada
     * (`requested.additional_questions`) y el borrador es solo la lista.
     *  a, d, e, f · las familias de C-1 que la rama histórica de la unidad 7
     *    dejaba sin lista: quitársela aquí es la regresión comercial que el
     *    propietario no acepta; exigir la otra respuesta es otra decisión.
     *  B-1 · «presión» y «corazón»: ni dichas sin salud ni como salud vetan
     *    la lista. Si el clasificador etiqueta el mensaje como riesgo médico,
     *    la lista no sale por la intención, igual que en PT-17.
     * La salud de C-1 es parte de este límite y tiene su propia prueba
     * ({@see self::saludDeC1()}).
     *
     * @return array<string, array{string}>
     */
    public static function limiteDocumentado(): array
    {
        return [
            'a · qué planes tienen sauna' => ['¿Qué planes tienen sauna?'],
            'a · los planes tienen permanencia' => ['¿Los planes tienen permanencia?'],
            'a · los precios incluyen IVA' => ['¿Los precios incluyen IVA?'],
            'd · llámeme' => ['¿Qué planes tienen? Llámeme al 3001234567'],
            'd · prefiero que me llamen' => ['¿Qué planes tienen? Prefiero que me llamen'],
            'd · prefiero una llamada' => ['¿Qué planes tienen? Prefiero una llamada'],
            'e · Sistecrédito' => ['¿Qué planes tienen? ¿Y aceptan Sistecrédito?'],
            'e · a crédito' => ['¿Qué planes tienen? Lo haría a crédito'],
            'e · a cuotas' => ['¿Qué planes tienen? Lo pagaría a cuotas'],
            'f · la inscripción' => ['¿Qué planes tienen y cuánto vale la inscripción?'],
            'f · la matrícula' => ['¿Qué planes tienen? ¿Cobran matrícula?'],
            'B-1 · sufro de la presión' => ['¿Qué planes tienen? Sufro de la presión'],
            'B-1 · la presión alta' => ['¿Qué planes tienen? Tengo la presión alta'],
            'B-1 · un problema del corazón' => ['¿Qué planes tienen? Tengo un problema del corazón'],
            'B-1 · sin presión, solo estoy mirando' => ['¿Qué planes tienen? Sin presión, solo estoy mirando'],
            'B-1 · sin ninguna presión' => ['Quiero conocer los planes sin ninguna presión'],
            'B-1 · gracias de corazón' => ['Gracias de corazón, ¿qué planes tienen?'],
            'B-1 · hola corazón' => ['Hola corazón, ¿qué planes tienen?'],
            'B-1 · corazón, al final' => ['¿Qué planes tienen, corazón?'],
        ];
    }

    #[DataProvider('limiteDocumentado')]
    public function test_c1c9_limite_documentado_la_lista_se_conserva_como_en_pt17(string $texto): void
    {
        $this->assertTrue(self::lista($texto), $texto);
        $this->assertTrue(self::lista($texto, SalesIntents::PRICING_QUESTION), "{$texto} (pricing_question)");
    }

    /** La parte de C-1 que el c9 ya cubría por su mecanismo: con la pregunta firmada, un borrador que sea solo la lista se rechaza. */
    public function test_c1c9_con_la_pregunta_firmada_el_solo_lista_se_sigue_rechazando(): void
    {
        $p = P::withOfferedPlans(self::c9('¿Los precios incluyen IVA?'), [10, 20, 30]);
        $this->assertSame(['benefits'], $p['commercial_policy']['requested']['additional_questions']);
        $this->assertContains('requested_content_absent', array_column(P::commercialDefects('{{LISTA_DE_PLANES}}', $p, self::catalog(), [10, 20, 30]), 'kind'));
        $this->assertSame([], P::commercialDefects('{{LISTA_DE_PLANES}} El IVA va incluido en el precio de cada plan', $p, self::catalog(), [10, 20, 30]));
        // Y sin pregunta firmada, no: es el límite documentado.
        $p = P::withOfferedPlans(self::c9('¿Qué planes tienen sauna?'), [10, 20, 30]);
        $this->assertSame([], $p['commercial_policy']['requested']['additional_questions']);
        $this->assertSame([], P::commercialDefects('{{LISTA_DE_PLANES}}', $p, self::catalog(), [10, 20, 30]));
    }

    /**
     * EL RESPALDO DEL COMMIT (B-2 de la revisión). Cuando el borrador de un
     * turno del c9 se descarta y la etiqueta no es de precio, la lista fija
     * sale si lo dice la regla HISTÓRICA. Con la unidad 7 esa regla dejaba sin
     * lista las preguntas combinadas que `decide` sí atiende con ella; aquí es
     * la de PT-17 y la conserva. Las cuatro primeras filas son los ejemplos de
     * la revisión.
     *
     * @return array<string, array{string}>
     */
    public static function combinadasEnElRespaldo(): array
    {
        return [
            'B-2 · una llamada' => ['¿Qué ofrecen? Prefiero que me llamen'],
            'B-2 · con «o»' => ['¿Qué membresías manejan o solo es mensual?'],
            'B-2 · una característica pegada' => ['¿Qué membresías tienen sauna?'],
            'B-2 · una coma' => ['Buenas, ¿qué membresías manejan, tienen zona de cardio?'],
            'hueco · una coma sin «¿»' => ['¿Qué planes tienen, abren los domingos?'],
            'hueco · con «o»' => ['¿Qué planes tienen o abren los domingos?'],
            'hueco · con «pero»' => ['¿Qué planes tienen pero abren los domingos?'],
            'hueco · sin nada entre las dos' => ['Cuéntame de los planes es seguro?'],
            'hueco · un emoji de separador' => ['Que planes tienen 🙏🏻 abren domingos?'],
            'la de la prueba real' => ['¿Qué planes tienen y cuánto cuesta la mensualidad?'],
            'C-1 · el crédito' => ['¿Qué planes tienen? ¿Y aceptan Sistecrédito?'],
            'C-1 · la inscripción' => ['¿Qué planes tienen y cuánto vale la inscripción?'],
            // El veto de agradecer es SOLO del c9: no llega al respaldo, que sigue como en PT-17 también para quien agradece.
            'agradecer: el respaldo no cambia' => ['Gracias por los precios'],
            'la salud: como en PT-17' => ['¿Qué planes tienen? Tengo asma'],
        ];
    }

    #[DataProvider('combinadasEnElRespaldo')]
    public function test_c1c9_la_regla_del_respaldo_es_la_de_pt17_y_conserva_la_lista(string $texto): void
    {
        $this->assertTrue(self::reglaDelRespaldo($texto), $texto);
        $this->assertTrue(self::reglaDelRespaldo($texto, SalesIntents::UNKNOWN), "{$texto} (unknown)");
        $this->assertArrayNotHasKey('commercial_policy', P::decide(SalesIntents::GENERAL_INFO, 'exploring', ConversationMemory::empty(), self::catalog(), [], $texto),
            'el respaldo calcula la política sin el compilador 9: por eso lo rige la rama histórica');
    }

    /**
     * La regla invertida es SOLO del c9: el RESPALDO decide como en PT-17
     * también con quien agradece o vuelve a pedirla. Con un «no» en el mensaje
     * la rama histórica no daba la lista, y sigue sin darla.
     *
     * @return array<string, array{string, bool}>
     */
    public static function volverAPedirlaEnElRespaldo(): array
    {
        return [
            'con pronombre (PT-17 la daba)' => ['Gracias por los precios, ¿me los puede enviar otra vez?', true],
            'se me borró (PT-17 la daba)' => ['Gracias por los precios, se me borró el chat', true],
            'no me llegaron (PT-17 no la daba)' => ['Gracias por los precios, pero no me llegaron', false],
            'no los veo (PT-17 no la daba)' => ['Gracias por los precios, pero no los veo, ¿me los repite?', false],
            'O-3b · con signo (PT-17 la daba)' => ['Gracias por los precios, ¿me los comparte otra vez?', true],
            'O-3b · una variante del agradecimiento (PT-17 la daba)' => ['Gracias por la información de los planes', true],
            'O-3b · por favor (PT-17 la daba)' => ['Gracias por los precios porfa', true],
            'B-2r · una palabra de repetir (PT-17 la daba)' => ['Gracias por los precios, vuelva a enviarlos', true],
        ];
    }

    #[DataProvider('volverAPedirlaEnElRespaldo')]
    public function test_c1c9_volver_a_pedirla_no_llega_al_respaldo(string $texto, bool $lista): void
    {
        $this->assertSame($lista, self::reglaDelRespaldo($texto), $texto);
        $this->assertSame($lista, self::reglaDelRespaldo($texto, SalesIntents::UNKNOWN), "{$texto} (unknown)");
    }

    /**
     * LA INSTANTÁNEA DE PT-17 ACEPTADO (`aac0871a`), tomada con el código de
     * antes de este cambio: para cada entrante, la decisión de la rama del c9
     * y la de la rama histórica. Con el código de ahora:
     *  - la rama histórica decide LO MISMO en todos (0 diferencias);
     *  - la rama del c9 decide lo mismo en todos salvo en la lista cerrada
     *    de esta clase ({@see self::AGRADECEN_LA_LISTA}: la fórmula y, si
     *    acaso, cortesía pura), que pasa de lista a sin lista, y ninguno de
     *    ellos lleva signo de pregunta. Ni uno más, ni uno menos, y ninguno
     *    gana la lista: los tres que vuelven a pedirla
     *    ({@see self::VUELVEN_A_PEDIRLA}) y los dos que agradecen y preguntan
     *    ({@see self::AGRADECEN_Y_PREGUNTAN}) están en la instantánea con
     *    lista y la conservan.
     * El bloque `casos` lleva su huella: quitar, añadir o voltear un caso
     * para acomodar un cambio rompe la prueba antes de comparar nada.
     */
    public function test_c1c9_instantanea_de_pt17_aceptado(): void
    {
        $casos = self::instantanea();
        $this->assertCount(self::CASOS_DE_LA_INSTANTANEA, $casos, 'la instantánea trae exactamente los entrantes con que se tomó');
        $this->assertSame(self::HUELLA_DE_LOS_CASOS, hash('sha256', json_encode($casos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'La instantánea es la de aac0871a (PT-17 aceptado) y no se retoca: se regenera con el código aceptado, y entonces cambia esta huella a la vista de todos.');

        $pierden = [];
        $ganan = [];
        $historica = [];
        foreach ($casos as ['t' => $texto, 'c9' => $c9, 'hist' => $hist]) {
            $ahora = P::pideElPanorama($texto, ['intent' => SalesIntents::GENERAL_INFO, 'commercial_policy' => ['contract' => C::POLICY_CONTRACT]], []);
            if ($ahora && ! $c9) {
                $ganan[] = $texto;
            } elseif (! $ahora && $c9) {
                $pierden[] = $texto;
            }
            if (P::pideElPanorama($texto, ['intent' => SalesIntents::GENERAL_INFO], []) !== $hist) {
                $historica[] = $texto;
            }
        }
        $this->assertSame([], $historica, 'la rama histórica (el respaldo del commit) decide lo mismo que en aac0871a en todos los entrantes');
        $this->assertSame([], $ganan, 'bajo el c9 ningún entrante GANA la lista');

        $declarados = self::AGRADECEN_LA_LISTA;
        $this->assertSame(count($declarados), count(array_unique($declarados)), 'la lista no repite entrantes');
        sort($declarados, SORT_STRING);
        sort($pierden, SORT_STRING);
        $this->assertSame($declarados, $pierden, 'el conjunto EXACTO de entrantes que pierden la lista bajo el c9 es el escrito en esta clase');

        $this->assertSame([], array_values(array_filter($pierden, static fn (string $t): bool => str_contains($t, '?') || str_contains($t, '¿'))),
            'ninguno de los que pierden la lista lleva signo de pregunta');

        $decisionAceptada = array_column($casos, 'c9', 't');
        foreach ([...self::VUELVEN_A_PEDIRLA, ...self::AGRADECEN_Y_PREGUNTAN] as $texto) {
            $this->assertTrue($decisionAceptada[$texto] ?? false, "«{$texto}» está en la instantánea con la lista de aac0871a");
        }
        $this->assertSame([], array_values(array_intersect(self::VUELVEN_A_PEDIRLA, [...$declarados, ...$ganan])), 'los tres que vuelven a pedirla no cambian: conservan la lista');
        $this->assertSame([], array_values(array_intersect(self::AGRADECEN_Y_PREGUNTAN, [...$declarados, ...$ganan])), 'los dos que agradecen y preguntan no cambian: conservan la lista');
    }
}
