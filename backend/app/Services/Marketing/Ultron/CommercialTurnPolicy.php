<?php

namespace App\Services\Marketing\Ultron;

use App\Services\Marketing\HumanHandoffAuthority;
use App\Services\Marketing\SalesAgentDecisionSchema;
use App\Services\Marketing\SalesIntents;

/**
 * QUÉ TIENE QUE HACER ESTE TURNO. EL CÓMO LO ESCRIBE EL MODELO.
 *
 * Nace de una prueba física en la que las reglas comerciales estaban escritas
 * —en el prompt— y aun así no se cumplieron:
 *
 *   · «quisiera información del gimnasio» se contestó preguntando el objetivo,
 *     sin contar nada. El Critic lo aprobó: nada en el backend decía que
 *     responder fuera obligatorio antes de interrogar.
 *   · el segundo turno volvió a abrir con «Buenas tardes». El prompt pedía no
 *     repetir el saludo, pero no existía ningún estado que dijera si ya se
 *     había saludado.
 *   · y se ofreció el Plan Mensual cuando el plan insignia es otro, porque en
 *     el prompt conviven dos reglas y ganó la más imperativa: «usa EXACTAMENTE
 *     default_plan_id».
 *
 * La lección es la misma que este sistema aprendió con el dinero y con las
 * promesas: una regla que sólo vive en el prompt es una sugerencia. Aquí las
 * decisiones comerciales del turno se resuelven ANTES de redactar, con datos
 * del CRM, y quedan como hechos que el texto tiene que respetar.
 *
 * Lo que esto NO hace: escribir por el modelo. No hay respuestas enlatadas
 * aquí, ni se le quita libertad de redacción. Se le fija el QUÉ —saluda o no,
 * responde antes de preguntar, este plan y no otro— y se comprueba después que
 * el borrador lo cumpla.
 */
final class CommercialTurnPolicy
{
    /** Intenciones en las que la persona PIDE INFORMACIÓN: primero se responde. */
    private const INFORMATIVAS = [
        SalesIntents::GENERAL_INFO,
        SalesIntents::PRICING_QUESTION,
        SalesIntents::LOCATION_QUESTION,
        SalesIntents::SCHEDULE_QUESTION,
        SalesIntents::GREETING,
    ];

    /**
     * Intenciones en las que el plan YA está elegido y no se toca.
     *
     * Cerrar o pedir el enlace son turnos sobre un plan concreto, casi siempre
     * el que la persona nombró. Imponerles el insignia cambiaría el precio que
     * se cotiza debajo de un texto que habla de otro plan: la prioridad
     * comercial es para RECOMENDAR, no para corregir a quien ya eligió.
     */
    private const PLAN_YA_ELEGIDO = [
        SalesIntents::HIGH_INTENT_CLOSE,
        SalesIntents::PAYMENT_LINK_REQUEST,
    ];

    /** Lo que un primer turno de información general NO puede hacer. */
    public const PROHIBIDO_EN_INFO = [
        'goal_discovery_only',
        'plan_recommendation',
        'registration',
        'payment',
        'checkout',
    ];

    public const VIOLACION_SOLO_DESCUBRIMIENTO = 'policy_general_info_only_discovery';

    public const VIOLACION_SALUDO_REPETIDO = 'policy_greeting_repeated';

    public const VIOLACION_PLAN_EQUIVOCADO = 'policy_wrong_first_plan';

    /** Con una visita a medio concretar, el turno se puso a vender. */
    public const VIOLACION_OBJETIVO_PERDIDO = 'policy_active_goal_lost';

    /** Un saludo puro contestado vendiendo, cotizando o preguntando el objetivo. */
    public const VIOLACION_SALUDO_COMERCIAL = 'policy_greeting_sells';

    /** Lo que no cabe en un saludo: se recibe, no se conduce todavía. */
    public const PROHIBIDO_EN_RECEPCION = ['discovery', 'plan_recommendation', 'payment', 'checkout', 'registration'];

    /** Una pregunta de memoria contestada vendiendo o preguntando el objetivo. */
    public const VIOLACION_MEMORIA_VENDE = 'policy_memory_turn_sells';

    /** Lo que convierte un recuerdo en una venta: se nombra el plan, se cotiza o se manda a pagar. */
    private const VENDE_EN_MEMORIA = '/\b(pag(o|ar|as|uelo)|link|enlace|inscri\w*|matric\w*|membres\w*|precio|tarifa|mensualidad|total access|plan elite|tu plan|el plan|descarg\w* la app|te (cuento|explico) (mas )?(sobre|de) (las clases|los planes|el plan))\b/u';

    /**
     * Lo mismo, DE USTED (H4-9; añadido del lead del 19-11): «su plan», «le
     * cuento / le explico sobre los planes». Solo con la versión en
     * «profesional»; sin ella, {@see self::VENDE_EN_MEMORIA} sola, como siempre.
     */
    private const VENDE_EN_MEMORIA_DE_USTED = '/\b(su plan|le (cuento|explico) (mas )?(sobre|de) (las clases|los planes|el plan))\b/u';

    /** Lo que convierte un saludo en una venta o en un formulario. */
    private const VENDE_EN_SALUDO = '/\b(pag(o|ar|as|uelo)|link|enlace|inscri\w*|matric\w*|membres\w*|precio|tarifa|mensualidad|plan(es)?|total access|objetivo|meta|bajar (de )?peso|bajar grasa|ganar (masa|musculo)|tonific\w*|descarg\w* la app|la app)\b/u';

    /** Pidió información del gimnasio y el texto no trae ni un hecho del CRM. */
    public const VIOLACION_SIN_HECHO = 'policy_answer_without_fact';

    /**
     * Pidió el panorama de planes y el borrador no lo da (H4-10): con precio,
     * nunca puede (un borrador cotiza un solo plan); sin precio, no nombra al
     * menos dos. La pone el commit, no {@see self::violations()}.
     */
    public const VIOLACION_PANORAMA = 'policy_plans_overview';

    /**
     * Las únicas intenciones validadas en las que la lista contesta lo que se
     * pregunta (G1.1 del lead, tras B-1 y S-4): el precio, la información
     * general, un saludo con pregunta y lo que no se pudo etiquetar. Ninguna
     * otra, aunque el texto pida los planes: una queja, un pago reclamado,
     * una lesión, pedir una persona, un «no me interesa», el horario, la
     * dirección, un objetivo o una objeción tienen su propia respuesta.
     */
    public const INTENCIONES_DEL_PANORAMA = [
        SalesIntents::PRICING_QUESTION, SalesIntents::GENERAL_INFO, SalesIntents::GREETING, SalesIntents::UNKNOWN,
    ];

    /**
     * El panorama de planes PEDIDO con una petición (G1.3 del lead, tras B-1 e
     * I-2), lista cerrada sobre el texto normalizado:
     *  - qué/cuáles (son los) planes, membresías, precios o tarifas;
     *  - planes/membresías + tienen, hay, manejan, ofrecen, y al revés
     *    («¿tienen planes?»); «qué ofrecen»; «qué otros hay» (con un plan ya
     *    nombrado, pedir los demás);
     *  - «opciones» SOLO con «de planes / de membresías»: «¿qué opciones de
     *    pago/horario hay?» no;
     *  - cuánto valen/cuestan los planes o las membresías; el precio, valor o
     *    tarifa DE los planes; los precios, las tarifas o los valores en
     *    plural; info, información o la lista de planes o de precios;
     *  - «los planes» dentro de una petición de conocerlos (saber, conocer,
     *    ver, mándame, cuénteme…). «Los planes» dentro de otra frase no basta
     *    («Me gustaron los planes»);
     *  - EL MENSAJE ENTERO es solo eso (añadido del lead, 19-11): «Precios?»,
     *    «¿Planes?», «¿Y los planes?», «Hola, precios por favor», «Info
     *    planes». Es la forma más corriente por WhatsApp y recibía un solo
     *    plan. Anclada de principio a fin: saludo y cortesía, el sustantivo en
     *    plural y nada más («Precios del mensual» y «Precio?» no).
     * «La mensualidad» y «el precio del Mensual», en singular, no están: piden
     * un plan, y cuál lo decide el catálogo (H4-8).
     */
    private const PIDE_PANORAMA = '/\b(que|cuales)\s+(son\s+)?((los|las|sus)\s+)?(planes|membresias|precios|tarifas)\b'
        .'|\b(planes|membresias)\s+(tienen|hay|manejan|ofrecen)\b'
        .'|\b(tienen|hay|manejan|ofrecen)\s+(planes|membresias)\b'
        .'|\bque\s+ofrecen\b'
        .'|\b(que|cuales)\s+otr[oa]s\s+(planes|membresias|hay|tienen|manejan|ofrecen)\b'
        .'|\bopciones\s+de\s+(planes|membresias)\b'
        .'|\bcuanto\s+(valen|cuestan|salen)\s+((los|las|sus)\s+)?(planes|membresias)\b'
        .'|\b(precios?|valor(es)?|tarifas?|costos?)\s+de\s+(los|las|sus)\s+(planes|membresias)\b'
        .'|\b(los|las|sus)\s+(precios|tarifas|valores)\b'
        .'|\b(info|informacion|lista|listado)\s+(de|sobre|con)\s+((los|las|sus)\s+)?(planes|membresias|precios|tarifas|valores)\b'
        .'|\b(saber|conocer|ver|mirar|revisar|consultar|contar|explicar|mostrar|enviar|mandar|pasar'
        .'|dime|digame|cuentame|cuenteme|contarme|explicame|expliqueme|explicarme|muestrame|muestreme|mostrarme'
        .'|mandame|mandeme|mandarme|enviame|envieme|enviarme|pasame|paseme|pasarme|regalame|regaleme|compartame|compartirme|indicame|indiqueme)\b'
        .'[^.!?]{0,25}\b(los|todos\s+los|las|todas\s+las|sus)\s+(planes|membresias)\b'
        .'|^\W*((hola|buenas|buenos|buen|dias?|tardes?|noches?|por|favor|porfa|porfavor|gracias|info|informacion|y|e|de|sobre|los|las|sus)\W+)*'
        .'(planes|precios|tarifas|membresias)'
        .'(\W+(y|e|de|los|las|sus|planes|precios|tarifas|membresias|por|favor|porfa|porfavor|gracias))*\W*$/u';

    /**
     * Lo que NUNCA es pedir el panorama, aunque el texto nombre los planes
     * (G1.3, tras B-1 y S-4), lista cerrada: la negación en cualquier punto
     * del mensaje («no me interesan los planes», «dejen de mandarme los
     * planes»), el «ya vi / ya conozco / ya me los mandaron» y la petición de
     * RECOMENDACIÓN («¿cuál de los planes me recomienda?», «¿qué planes me
     * recomienda?»): ésa la contesta el modelo con un plan, no una lista.
     */
    private const NO_PIDE_EL_PANORAMA = '/\b(no|ni|nunca|tampoco|jamas)\b|\bdej(en|a|ar|e|o)\s+de\b'
        .'|\bya\s+((los|las)\s+)?(vi|vimos|conozco|conocemos|revise|mire|tengo|tenemos)\b'
        .'|\bya\s+me\s+((los|las)\s+)?(mandaron|enviaron|pasaron|dieron|llegaron)\b'
        .'|\b(recomiend\w*|recomendar\w*|recomendari\w*|aconsej\w*|me\s+conviene|cual\s+de\s+(los|las|estos|esos|estas|esas)|cual\s+es\s+(el|la)\s+mejor|cual\s+me\s+(sirve|conviene))\b/u';

    /**
     * OTRO TEMA en el mismo mensaje que la lista no contesta (G1.4, tras
     * I-3), lo que NO cubren ya {@see self::PREGUNTA_INCIDENTAL} (horario,
     * dirección), {@see self::HABLA_DE_VISITA} (una visita) ni
     * {@see HumanHandoffAuthority::peticionDeHumanoEn()} (una persona). Lista
     * cerrada, cada caso con su prueba: las clases, los medios de pago y una
     * lesión o un problema de salud.
     */
    private const OTRO_TEMA_DEL_PANORAMA = '/\bclases?\b'
        .'|\b(pag(o|os|ar|a|as|an|ue|uen|uelo|ado)|medios?\s+de\s+pago|tarjetas?|nequi|daviplata|pse|efectivo|transferencias?|link|enlace)\b'
        .'|\b(lesion\w*|lesione|lastim\w*|duele|dolor\w*|rodilla|espalda|hernia|cirugia|operaron|operacion|fractur\w*|embaraz\w*|medic[oa]s?|enfermedad\w*)\b/u';

    /**
     * Dar las gracias POR la lista (H8 de C-1, condición 1 de PT-15), SOLO en
     * la rama del compilador 9 ({@see self::soloAgradeceLaLista()}): la
     * fórmula de agradecer. Sus variantes corrientes (O-3b, 30-11-2026; N-1
     * de la revisión final 2), lista cerrada: «grasias», «grax», «Dios
     * le/les/te pague»; «de nuevo», «otra vez», «nuevamente» o «a
     * usted/ustedes/ti» antes del «por»; «x» por «por»; «todos/todas los»;
     * dos sustantivos con «y» o «de» («los planes y los precios», «los precios
     * de los planes»); la información, la info, la lista o el listado de,
     * sobre o con los planes o los precios; y «por enviarme, reenviarme,
     * mandarme, pasarme, compartir, darme, regalarme, mostrarme, explicarme,
     * brindarme o facilitarme» los precios. «De antemano» o «por adelantado»
     * no están: anticipan una petición. La fórmula SOLA no quita nada: la
     * lista deja de repetirse solo si todo lo demás del mensaje es cortesía
     * pura ({@see self::CORTESIA_PURA}).
     */
    private const GRACIAS_POR_EL_PANORAMA = '/\b(gracias|grasias|grax|dios\s+(le|les|te)\s+pague)\s+((de\s+nuevo|otra\s+vez|nuevamente|a\s+usted|a\s+ustedes|a\s+ti)\s+)?(por|x)\s+'
        .'(((re)?enviar|mandar|pasar|compartir|dar|regalar|mostrar|explicar|brindar|facilitar)(me|nos)?\s+)?'
        .'(((todos|todas)\s+)?(los|las|sus)\s+|((la|el|su|esa|esta|toda\s+la)\s+)?(info|informacion|lista|listado)\s+(de|sobre|con)\s+((los|las|sus)\s+)?)'
        .'(planes|membresias|precios|tarifas|valores)(\s+(y|de)\s+((los|las|sus)\s+)?(planes|membresias|precios|tarifas|valores))?\b/u';

    /**
     * CORTESÍA PURA (B-2 de la revisión definitiva, 30-11-2026: la regla
     * invertida que decidió el propietario). Lo ÚNICO que puede acompañar a
     * la fórmula de agradecer ({@see self::GRACIAS_POR_EL_PANORAMA}) para que
     * la lista no se repita. Lista CERRADA y ANCLADA de principio a fin, sobre
     * lo que queda del mensaje normalizado sin la fórmula y sin signos ni
     * emojis ({@see self::SIGNOS_Y_EMOJIS}): nada, o una secuencia de
     *  - volver a agradecer: gracias, grasias, grax, muchas, muchísimas, mil;
     *  - amabilidad: muy, qué, súper o tan amable(s) (de su parte);
     *  - acuse de recibo: ok, okey, okay, oki, listo, perfecto, vale, bueno,
     *    excelente, genial, entendido; bien, muy bien, todo bien; (todo) muy
     *    claro o muy completo (todo); todo claro, todo completo;
     *  - saludo: hola, buenas, buenos días, buenas tardes, buenas noches;
     *  - buenos deseos: (que tenga/tengas/tengan o pase/pases/pasen (un/una))
     *    buen, buena, feliz, lindo, linda o excelente día, tarde, noche o
     *    semana;
     *  - despedida: saludos, un saludo, bendiciones, (que) Dios
     *    le/la/lo/les/los/las/te pague o bendiga, hasta luego, hasta pronto,
     *    chao, adiós;
     *  - atención: (quedo, quedamos, estoy, estamos, estaré o estaremos)
     *    atento, atenta, atentos, atentas, pendiente o pendientes;
     *  - pensarlo, en primera persona: (ya) lo/la/los/las pienso, reviso,
     *    miro, analizo, consulto, hablo, comento o estudio; lo/la/los/las
     *    voy/vamos a pensar, revisar…; voy/vamos a pensarlo, revisarlos…;
     *    lo/la/los/las pensaré, revisaré…; voy/vamos a revisar mi/el/nuestro
     *    presupuesto; cada una, si acaso, con calma o con mi esposo, esposa,
     *    pareja, familia, mamá, papá, novio, novia, hermano o hermana;
     *  - escribir después, en primera persona: (cualquier cosa, luego,
     *    después, más tarde, ahorita, en un rato) le/te/les escribo, aviso,
     *    confirmo, cuento o respondo (luego, después, más tarde, ahorita, en
     *    un rato);
     *  - por la/su/tu atención, ayuda, amabilidad, paciencia, colaboración o
     *    tiempo;
     *  - y, pues.
     * Cualquier otra palabra (una pregunta, un verbo de pedir, «otra vez»,
     * «por favor», «sí», «dale», «quiero», «necesito», un sustantivo, una
     * cifra) deja la decisión de PT-17, sin enumerar cómo se pide. Cada
     * entrada tiene su fila (`CommercialTurnPolicyC1C9Test`); añadir una es
     * otra decisión, con su fila y su huella.
     */
    private const CORTESIA_PURA = '/^(\s*(gracias|grasias|grax|muchas|muchisimas|mil'
        .'|(muy|que|super|tan)\s+amables?(\s+de\s+su\s+parte)?'
        .'|ok|okey|okay|oki|listo|perfecto|vale|bueno|excelente|genial|entendido'
        .'|((muy|todo)\s+)?bien|(todo\s+)?muy\s+(claro|completo)(\s+todo)?|todo\s+(claro|completo)'
        .'|hola|buenas|buenos\s+dias|buenas\s+(tardes|noches)'
        .'|(que\s+(tenga|tengas|tengan|pase|pases|pasen)\s+((un|una)\s+)?)?(buen|buena|feliz|lindo|linda|excelente)\s+(dia|tarde|noche|semana)'
        .'|saludos|un\s+saludo|bendiciones|(que\s+)?dios\s+(le|la|lo|les|los|las|te)\s+(pague|bendiga)|hasta\s+luego|hasta\s+pronto|chao|adios'
        .'|((quedo|quedamos|estoy|estamos|estare|estaremos)\s+)?(atento|atenta|atentos|atentas|pendiente|pendientes)'
        .'|((ya\s+)?(lo|la|los|las)\s+(pienso|reviso|miro|analizo|consulto|hablo|comento|estudio)'
        .'|(lo|la|los|las)\s+(voy|vamos)\s+a\s+(pensar|revisar|mirar|analizar|consultar|hablar|comentar|estudiar)'
        .'|(voy|vamos)\s+a\s+(pensar|revisar|mirar|analizar|consultar|hablar|comentar|estudiar)(lo|la|los|las)'
        .'|(lo|la|los|las)\s+(pensare|revisare|mirare|analizare|consultare|hablare|comentare|estudiare)'
        .'|(voy|vamos)\s+a\s+revisar\s+(mi|el|nuestro)\s+presupuesto)'
        .'(\s+(con\s+calma|con\s+mi\s+(esposo|esposa|pareja|familia|mama|papa|novio|novia|hermano|hermana)))?'
        .'|((cualquier\s+cosa|luego|despues|mas\s+tarde|ahorita|en\s+un\s+rato)\s+)?(le|te|les)\s+(escribo|aviso|confirmo|cuento|respondo)'
        .'(\s+(luego|despues|mas\s+tarde|ahorita|en\s+un\s+rato))?'
        .'|por\s+(la|su|tu)\s+(atencion|ayuda|amabilidad|paciencia|colaboracion|tiempo)'
        .'|y|pues)\b)*\s*$/u';

    /**
     * Lo que NO es palabra en lo que queda del mensaje sin la fórmula de
     * agradecer: todo salvo letras (\p{L}), cifras (\p{N}), espacios y signos
     * de pregunta. Se cambia por un espacio antes de mirar
     * {@see self::CORTESIA_PURA}: así los signos y los emojis no cuentan, y
     * sin propiedades emoji, que el PCRE del servidor (10.39) no conoce. Los
     * signos de pregunta (¿ ? y sus formas ？ ❓ ❔ ⁇ ⁈ ⁉ ‽) se quedan a
     * propósito: una pregunta no es cortesía y deja la decisión de PT-17.
     */
    private const SIGNOS_Y_EMOJIS = '/[^\p{L}\p{N}\s?¿\x{FF1F}\x{2753}\x{2754}\x{2047}\x{2048}\x{2049}\x{203D}]+/u';

    /**
     * Un FILTRO sobre los planes: para quién, de qué duración, con qué. La
     * lista de los de un mes no contesta «¿qué planes tienen para
     * estudiantes?», y pisaría una respuesta del modelo que sí puede hacerlo.
     * Lista cerrada, cada caso con su prueba (`CommercialTurnPolicyPanoramaTest`).
     * Las duraciones van con palabras genéricas del calendario, nunca con
     * nombres de plan («Trimestre», «Semestre» son planes del catálogo: la
     * guarda `UltronCatalogStaticGuardsTest` los rechaza en el código).
     */
    private const FILTRO_DE_PLANES = '/\bpara\s+(estudiantes?|universitarios?|parejas?|dos|2|ninos?|ninas?|menores|jovenes|adultos(\s+mayores)?|mayores|abuelos|familias?|empresas?|empleados|grupos?|principiantes|mujeres|hombres)\b'
        .'|\b(por|de\s+un|de\s+una|de\s+varios|de)\s+(dias?|semanas?|mes|meses|anos?)\b'
        .'|\b(familiar(es)?|empresarial(es)?|estudiantil(es)?|corporativ[oa]s?)\b'
        .'|\b(descuentos?|promocion(es)?|promos?|ofertas?)\b'
        .'|\bcon\s+(entrenador|clases|nutricion|asesoria|valoracion)\b|\bpersonalizad[oa]s?\b/u';

    /**
     * La persona duda de un precio que ya se le dio, o ve dos distintos.
     *
     * No es una objeción —no dice que sea caro— y no es una pregunta nueva:
     * es una VERIFICACIÓN. La etiqueta del modelo la confundió con objeción
     * en la prueba física y eso desvió la estrategia a «resolver barrera».
     * La respuesta correcta es el precio actual del CRM, y nada más.
     */
    private const PRECIO_EN_DUDA = '/\b(seguro que|segur[oa] de que|en serio|de verdad)\b[^.!?]{0,40}\b(cuesta|vale|precio|cobra|sale)\b'
        .'|\b(cuesta|vale|sale)\s+eso\b'
        .'|\bpor\s?que\b[^.!?]{0,30}\b(antes|anterior|primero|luego|ahora|otro precio|otra cifra)\b[^.!?]{0,40}\b(precio|cuesta|vale|mil|k)\b'
        .'|\bme\s+(dices|dijiste|dijo|dijeron|decias|habias dicho|habian dicho)\b[^.!?]{0,40}\b(y|luego|ahora|despues)\b[^.!?]{0,30}\b(precio|cuesta|vale|\d)'
        // Dos cifras de dinero en el mismo mensaje, unidas por «y luego / y
        // ahora»: la persona está mostrando la discrepancia, con la ortografía
        // que sea («80mil», «45 mil», «80k»).
        .'|\b\d{2,3}\s?(mil|k)\b[^.!?]{0,50}\b(y|luego|ahora|despues|pero)\b[^.!?]{0,40}\b\d{2,3}\s?(mil|k)\b'
        // Y con las cifras peladas, atadas por «antes … ahora/luego»: «antes 80 y ahora 45».
        .'|\b(antes|primero|al principio)\b[^.!?]{0,15}\b\d{2,3}\b[^.!?]{0,20}\b(y|luego|ahora|despues)\b[^.!?]{0,15}\b\d{2,3}\b'
        .'|\bcual (es|seria) el precio (real|correcto|verdadero|de verdad)\b/u';

    /** Una pregunta de precio hecha con palabras, sea cual sea la etiqueta del modelo. */
    private const PREGUNTA_PRECIO = '/\b(cuanto (vale|valen|cuesta|cuestan|es|son|sale|salen|seria|serian)|que precio|precios?\b|precio de|a cuanto|(la )?mensualidad|cuanto (me )?(cobran|cobrarian))\b/u';

    /**
     * La persona RECHAZA la visita con sus palabras, aunque el resolutor no
     * lo lea como «no» a la última oferta: «prefiero no ir por ahora», «ya no
     * quiero la visita», «después te digo». Cierra el objetivo; sin esto se
     * retomaba durante veinticuatro horas una visita que ya habían rechazado.
     */
    private const NIEGA_VISITA = '/\b(prefiero no\b|no (quiero|puedo|voy a poder|me interesa|me sirve)\s+(ir|pasar|visitar|la visita|conocer|asistir|por ahora)|ya no (quiero|me interesa)\b|mejor (no|luego|despues|otro dia)\b|(despues|luego|otro dia|mas adelante|la otra semana) (te|les) (digo|aviso|confirmo|escribo)|(lo|la) (pienso|dejamos|vemos) (y te|luego|despues)|cancela(r|me|la)?\s+(la\s+)?(visita|cita)|olvidalo|dejalo asi)\b/u';

    /** El mensaje es una PREGUNTA: se contesta primero, con la visita a medias o sin ella. */
    private const ES_PREGUNTA = '/\?|^\s*(que|q|cual|cuales|cuanto|cuanta|cuantos|cuantas|como|donde|cuando|hay|tienen|tiene|puedo|se puede|hasta|a que hora|por que|porque)\b/u';

    /** El texto sigue hablando de la visita: eso es retomar el objetivo. */
    private const HABLA_DE_VISITA = '/\b(visita|cortesia|conocer (el gimnasio|las instalaciones)|pasar (a conocer|por el gimnasio)|que dia|que hora|a que hora|el dia|la hora|mañana|manana|hoy|el (lunes|martes|miercoles|jueves|viernes|sabado|domingo))\b/u';

    /**
     * La persona PIDE información con sus palabras.
     *
     * La etiqueta `general_info` la pone el modelo y la pone a casi todo
     * —«mañana en la noche» llegó etiquetada así—, de modo que exigir un
     * hecho del gimnasio por la etiqueta mataba turnos que no pedían nada.
     * El hecho se exige cuando lo pidieron y todavía no se les ha dado.
     */
    private const PIDE_INFO = '/\b(informacion|info|informarme|informes|saber (mas|sobre|de|del|que)|conocer (mas|el gimnasio|sobre|del)|que (es|ofrecen|tienen|manejan|hay)|cuentame|me cuentas|me cuente|hablame|como (es|funciona))\b/u';

    /**
     * Una pregunta incidental hecha con palabras: horario, ubicación, algo
     * concreto del gimnasio. Con la visita a medias se contesta y se retoma.
     * Por texto y no solo por etiqueta, porque «hasta q hora abren» llega
     * etiquetada como cualquier cosa.
     */
    private const PREGUNTA_INCIDENTAL = '/\b(hasta (que|q) hora|a (que|q) hora (abren|cierran|atienden)|(que|q) horario|horarios?\b|donde (quedan|estan|queda|es)|direccion|ubicacion|ubicados|como llego|tienen (parqueadero|clases|pilates|yoga|duchas|zumba|crossfit|casilleros|lockers)|hay (parqueadero|clases|duchas|casilleros))\b/u';

    /** Una cifra de dinero ya puesta, o el marcador que la traerá. */
    private const HAY_PRECIO = '/\$\s?\d|\d{2,3}[.,]\d{3}|\bcop\b|\{\{\s*plan_price\s*\}\}/u';

    /**
     * Palabras con las que la gente pide OTRA cosa. Si aparecen, el plan
     * insignia deja de ser obligatorio: insistir con el mismo es no escuchar.
     */
    private const PIDE_OTRO = '/\b(otro\s+plan|otra\s+opcion|mas\s+economic|mas\s+barat|muy\s+caro|esta\s+caro|no\s+quiero\s+ese|algo\s+mas\s+(barato|economico)'
        // «muéstrame otro», «hay otra?», «dame otro»: pedir otro sin decir «plan».
        .'|(muestrame|mostrarme|dame|mencioname|ensename|tienes|hay|cual\s+es|conoces)\s+otr[oa]\b|^\s*otr[oa]\s*[?.!]*\s*$)/u';

    /**
     * «No quiero el X» delante del nombre, o «el X no me sirve» detrás.
     *
     * Atada al plan que niega, no al mensaje entero: «no quiero esperar más,
     * dame el plan mensual» no niega ningún plan, y leerlo así vetaba el
     * insignia para siempre y ofrecía otro a quien pidió uno por su nombre.
     */
    private const NIEGA_ANTES = '/\b(no\s+(quiero|me\s+sirve|me\s+interesa|me\s+gusta|me\s+convence|lo\s+quiero|me\s+llama)|nada\s+de|ni\s+loco)\s+(el\s+|la\s+|ese\s+|esa\s+|con\s+el\s+|con\s+la\s+|de\s+|un\s+)?$/u';

    private const NIEGA_DESPUES = '/^\s*(no\s+(me\s+(sirve|interesa|gusta|convence|llama)|lo\s+quiero)|ese\s+no|esa\s+no|no,?\s+gracias)\b/u';

    /**
     * Cuándo la persona está pidiendo que le RECOMIENDEN.
     *
     * Es más estrecho que «habla de planes» a propósito. «¿Cuánto vale el
     * trimestre?» habla de planes y no pide recomendación: ahí manda el plan
     * que nombró ella. Lo que abre la puerta a la prioridad comercial es
     * preguntar en abierto —qué planes hay, cuál recomiendan, qué ofrecen—.
     */
    private const PIDE_RECOMENDACION = '/\b(planes|membresias|recomendad|recomiendas|recomienda|que\s+ofrecen|que\s+opciones|opciones\s+(hay|tienen))/u';

    /**
     * Las intenciones que nunca se contestan en modo memoria: el pago, el
     * cierre y el precio se contestan como tales, y lo sensible (una queja,
     * un riesgo médico, un reclamo de pago, pedir una persona, no querer
     * seguir, no querer mensajes) tiene su propio texto y su propia marca.
     */
    private const NUNCA_EN_MEMORIA = [
        SalesIntents::PAYMENT_LINK_REQUEST, SalesIntents::HIGH_INTENT_CLOSE, SalesIntents::PRICING_QUESTION,
        SalesIntents::NOT_INTERESTED, SalesIntents::DO_NOT_CONTACT_REQUEST,
        ...SalesIntents::STAFF_REVIEW_INTENTS,
    ];

    /**
     * ¿ESTE turno es una pregunta de memoria sobre la visita? Un solo criterio
     * —el MISMO— para la política, las pistas del estratega y el respaldo con
     * el critic caído: cuando eran tres, divergían y el respaldo contestaba con
     * la visita a una queja. Sin intención sensible, de pago o de plan ya
     * elegido; sin precio, planes nombrados ni plan referido en el mismo
     * mensaje (entonces se contesta ESO, con la memoria de contexto); y con
     * {@see SalesIntents::isMemoryQuestion()}.
     *
     * @param  array<int,array{id:int,name:string}>  $activePlans
     * @param  array<string,mixed>  $resolution  lo que resolvió {@see ReferenceResolver}
     */
    public static function esTurnoDeMemoria(string $intent, string $inbound, array $activePlans = [], array $resolution = []): bool
    {
        if (in_array($intent, self::NUNCA_EN_MEMORIA, true) || in_array($intent, self::PLAN_YA_ELEGIDO, true)
            || ! SalesIntents::isMemoryQuestion($inbound)) {
            return false;
        }
        $texto = SalesAgentDecisionSchema::normalize($inbound);

        return preg_match(self::PREGUNTA_PRECIO, $texto) !== 1
            && preg_match(self::PRECIO_EN_DUDA, $texto) !== 1
            && preg_match(self::PIDE_RECOMENDACION, $texto) !== 1
            && self::plansNamedIn($inbound, $activePlans) === []
            && self::planDeLaReferencia($resolution, $activePlans) === null;
    }

    /**
     * @param  array<int,array<string,mixed>>  $activePlans  catálogo del CRM, ya ordenado
     * @param  array<string,mixed>  $resolution  lo que resolvió {@see ReferenceResolver}
     * @return array<string,mixed>
     */
    public static function decide(
        string $intent,
        string $phase,
        ConversationMemory $memory,
        array $activePlans,
        array $resolution,
        string $inbound,
        bool $commercialC9 = false,
    ): array {
        $texto = SalesAgentDecisionSchema::normalize($inbound);
        $yaSaludamos = $memory->get('greeted') !== null;
        $yaDimosBienvenida = $memory->get('initial_welcome_delivered') !== null;

        $insignia = self::planInsignia($activePlans);
        $pideOtro = preg_match(self::PIDE_OTRO, $texto) === 1;
        $pideRecomendacion = preg_match(self::PIDE_RECOMENDACION, $texto) === 1;

        $rechazados = $memory->rejectedPlans();

        /*
         * Si la persona NOMBRA un plan, ese manda. Nombrarlo es la forma más
         * clara que hay de elegir, y la prioridad comercial no está para
         * corregir a quien ya eligió.
         */
        $nombradoEnTexto = self::planNombradoEn($texto, $activePlans);
        $referido = $nombradoEnTexto ?? self::planDeLaReferencia($resolution, $activePlans);

        /*
         * UN PLAN NOMBRADO Y NEGADO ES UN RECHAZO, NO UNA ELECCIÓN.
         *
         * «No quiero Total Access, muéstrame otro» nombra el insignia, y
         * leerlo como elección lo convertía en OBLIGATORIO: justo lo contrario
         * de lo que la persona dijo. Se rechaza ese plan en este turno y se
         * pide otro; el «no» de la memoria lo anota commit.
         */
        $negados = ($resolution['type'] ?? null) === ReferenceResolver::CHOOSE_PLAN
            ? []
            : self::planesNegadosEn($texto, $activePlans);
        if ($negados !== []) {
            $pideOtro = true;
            if ($referido !== null && in_array($referido, $negados, true)) {
                // El primero que nombra está negado: el referido es el
                // siguiente nombrado que NO lo esté («el mensual está bien,
                // no me gusta el trimestral» elige el mensual).
                $referido = null;
                foreach (self::plansNamedIn($texto, $activePlans) as $id) {
                    if (! in_array($id, $negados, true)) {
                        $referido = $id;
                        break;
                    }
                }
            }
        }

        /*
         * NOMBRAR DOS PLANES ES COMPARAR, NO ELEGIR. «¿Por qué el Semana vale
         * 45 y el Mensual 80?» no obliga a ninguno: forzar el primero cotizaba
         * el Semana bajo una frase que hablaba del Mensual.
         */
        $elegibles = array_values(array_diff(self::plansNamedIn($texto, $activePlans), $negados));
        if (count($elegibles) > 1 && ($resolution['type'] ?? null) !== ReferenceResolver::CHOOSE_PLAN) {
            $referido = null;
        }

        $planYaElegido = in_array($intent, self::PLAN_YA_ELEGIDO, true);
        $hablaDePlanes = $pideRecomendacion || $referido !== null;

        /*
         * QUÉ ESTÁ HACIENDO ESTA CONVERSACIÓN, antes de decidir qué hacer.
         *
         * Una visita a medio concretar es un objetivo vivo. Mientras lo esté,
         * vender es cambiar de tema: la persona dijo «mañana en la noche» y
         * recibió un plan con precio, y eso se midió en una prueba física.
         * La excepción es que la propia persona saque los planes o el precio:
         * entonces se contesta ESO primero y se retoma la visita después.
         */
        $objetivo = $memory->activeGoal();
        $rechazaVisita = self::declinesVisit($texto);
        $visitaAbierta = $objetivo !== null
            && $objetivo['kind'] === ConversationMemoryService::GOAL_COURTESY
            && $objetivo['status'] === ConversationMemoryService::GOAL_COLLECTING
            && ! $rechazaVisita;
        if ($rechazaVisita && $objetivo !== null && $objetivo['kind'] === ConversationMemoryService::GOAL_COURTESY) {
            // Este turno ya no tiene objetivo: la memoria lo cierra al enviar.
            $objetivo = null;
        }
        $dudaDePrecio = preg_match(self::PRECIO_EN_DUDA, $texto) === 1;
        $preguntaPrecio = $dudaDePrecio
            || $intent === SalesIntents::PRICING_QUESTION
            || preg_match(self::PREGUNTA_PRECIO, $texto) === 1;
        $sacaLosPlanes = $hablaDePlanes || $preguntaPrecio || $planYaElegido;
        /*
         * UNA PREGUNTA SE CONTESTA, con la visita a medias o sin ella.
         *
         * La revisión secuestró «¿cuánto cuestan las clases de yoga?» con la
         * visita abierta: la política prohibía el plan, el texto nombraba uno
         * y el respaldo pidió el día y la hora. La pregunta se perdió entera.
         * Lo que manda la visita es un FRAGMENTO («mañana en la noche», «tipo
         * 7»); una pregunta, sea de lo que sea, se contesta y luego se retoma.
         */
        $preguntaIncidental = preg_match(self::PREGUNTA_INCIDENTAL, $texto) === 1
            || preg_match(self::ES_PREGUNTA, $texto) === 1
            || in_array($intent, [SalesIntents::SCHEDULE_QUESTION, SalesIntents::LOCATION_QUESTION], true);
        $visitaManda = $visitaAbierta && ! $sacaLosPlanes && ! $preguntaIncidental;
        $retomarVisita = $visitaAbierta && ($sacaLosPlanes || $preguntaIncidental);

        /*
         * El plan OBLIGATORIO del turno, y sus excepciones, que son las que
         * distinguen una prioridad comercial de una imposición sorda:
         *   · la persona pidió otro, o dijo que está caro;
         *   · ya lo rechazó antes;
         *   · viene hablando de otro plan sin ambigüedad;
         *   · el insignia no está a la venta.
         */
        $obligatorio = null;
        $origen = null;

        /*
         * PREFERENCIA COMERCIAL y OBLIGACIÓN son dos cosas distintas.
         *
         * El insignia es lo que el negocio quiere que se presente PRIMERO
         * cuando se habla de planes: una preferencia, gobernada, que se
         * evapora si la persona lo rechazó, pide otro, o está concretando una
         * visita. El plan que la persona NOMBRA es un hecho, y ése sí obliga.
         * Mezclarlos daba una obligación torpe: el insignia se imponía donde
         * nadie había pedido un plan.
         */
        $preferido = ($insignia !== null && ! $pideOtro && ! in_array($insignia, $rechazados, true) && ! $visitaManda)
            ? $insignia
            : null;

        if ($pideRecomendacion && ! $planYaElegido && $preferido !== null && $referido === null) {
            $obligatorio = $preferido;
            $origen = 'commercial_priority';
        }
        if ($referido !== null) {
            $obligatorio = $referido;
            /*
             * Escrito por la persona («quiero el plan mensual») o deducido por
             * el resolutor («mándamelo» sobre el link vivo). Los dos obligan;
             * sólo el primero puede PISAR el plan de la propuesta en commit:
             * el resolutor sobre un link vivo devuelve el plan del link, y
             * pisar con él cuando la persona acaba de nombrar OTRO en corto
             * («mejor el trimestral») reenviaba el link viejo en vez de
             * frenar el cambio de plan.
             */
            $origen = $nombradoEnTexto !== null && $nombradoEnTexto === $referido ? 'named_by_person' : 'resolved_reference';
        }

        /*
         * Cuando la persona duda de un precio, el plan del turno es el que
         * está en duda: el que nombró, o el último del que se hablaba. Se
         * marca como nombrado por ella para que commit NO lo pise con la
         * prioridad comercial: contestar «seguro que el Semana vale eso?»
         * cotizando el insignia sería exactamente el fallo que se investiga.
         */
        if ($dudaDePrecio && $obligatorio === null) {
            $enDuda = $memory->pendingPlanId();
            if ($enDuda !== null && in_array($enDuda, array_map(static fn (array $p) => (int) $p['id'], $activePlans), true)) {
                $obligatorio = $enDuda;
                $origen = 'named_by_person';
            }
        }

        // Y cuando pide otro, el insignia queda PROHIBIDO en este turno.
        $prohibidos = [];
        if ($pideOtro && $insignia !== null) {
            $prohibidos[] = $insignia;
        }
        foreach ($negados as $negado) {
            $prohibidos[] = $negado;
        }
        foreach ($rechazados as $r) {
            $prohibidos[] = $r;
        }

        /*
         * Volver a preguntar por un plan lo saca de la lista de rechazados.
         *
         * Sin esto, el mismo plan salía OBLIGATORIO y PROHIBIDO en el mismo
         * turno: la persona lo rechazó ayer y hoy pregunta por él, y la
         * política se contradecía a sí misma. Quien vuelve a nombrarlo lo está
         * reabriendo; el «no» de antes se acabó ahí.
         */
        if ($obligatorio !== null) {
            $prohibidos = array_values(array_diff($prohibidos, [(int) $obligatorio]));
        }

        $prohibidos = array_values(array_unique($prohibidos));

        $ids = array_map(static fn (array $p) => (int) $p['id'], $activePlans);
        $permitidos = array_values(array_diff($ids, $prohibidos));

        $informativo = in_array($intent, self::INFORMATIVAS, true) || $dudaDePrecio || $preguntaPrecio;
        $primeraInfo = $intent === SalesIntents::GENERAL_INFO && ! $hablaDePlanes;

        /*
         * El hecho del gimnasio se exige cuando lo PIDIERON y aún no lo tienen.
         * «Todavía no entregada» se lee de la memoria: ningún hecho de la
         * base de conocimiento ha salido en esta conversación.
         */
        $pideInfo = preg_match(self::PIDE_INFO, $texto) === 1;
        $sinHechosAun = ! self::algunHechoEntregado($memory);
        $exigeHecho = $primeraInfo && $pideInfo && $sinHechosAun;

        $prohibidasAcciones = $primeraInfo ? self::PROHIBIDO_EN_INFO : [];
        if ($visitaManda) {
            $prohibidasAcciones = array_values(array_unique(array_merge(
                $prohibidasAcciones,
                ['plan_recommendation', 'payment', 'checkout'],
            )));
        }

        $siguientes = $primeraInfo
            ? ['answer', 'orient', 'open_question']
            : ['answer', 'orient', 'open_question', 'recommend_plan'];
        if ($visitaManda) {
            $siguientes = ['answer', 'orient', 'open_question', 'continue_goal'];
        } elseif ($retomarVisita) {
            $siguientes[] = 'resume_goal';
        }

        /*
         * MODO RECEPCIÓN: un saludo y nada más se contesta con saludo,
         * bienvenida y una apertura. Nada de planes, precios, objetivo, pago
         * ni inscripción, y la prioridad comercial no entra: el insignia se
         * recomienda cuando la persona diga qué busca, no cuando dice «hola».
         *
         * Antes este turno era «informativo» (answer_first) y un saludo cuyo
         * único contenido era la apertura se juzgaba como puro
         * descubrimiento y se descartaba; y con la memoria comercial del lead
         * (READY_TO_BUY) el modelo vendía ante el saludo, el Critic lo
         * tumbaba y salía el respaldo genérico. Medido en dos turnos reales.
         */
        $recepcion = $intent === SalesIntents::GREETING && SalesIntents::isPureGreeting($inbound);
        if ($recepcion) {
            $informativo = false;
            $exigeHecho = false;
            $obligatorio = null;
            $origen = null;
            $preferido = null;
            $prohibidasAcciones = self::PROHIBIDO_EN_RECEPCION;
            $siguientes = ['greet', 'welcome', 'open_question'];
        }

        /*
         * MODO MEMORIA: «me acuerdas a qué hora agendé» se resuelve, se
         * confirma el compromiso y se espera. No es una oportunidad
         * comercial: a esa pregunta se le contestó en una prueba física con
         * la hora y con el plan Élite, y eso es lo que aquí deja de pasar.
         */
        $memoria = ! $recepcion && self::esTurnoDeMemoria($intent, $inbound, $activePlans, $resolution);
        if ($memoria) {
            $informativo = true;
            $exigeHecho = false;
            $obligatorio = null;
            $origen = null;
            $preferido = null;
            $prohibidasAcciones = self::PROHIBIDO_EN_RECEPCION;
            $siguientes = ['answer', 'confirm_commitment', 'wait'];
        }

        $policy = [
            'intent' => $intent,
            'commercial_phase' => $phase,
            'greet_required' => ! $yaSaludamos,
            'welcome_required' => ! $yaDimosBienvenida,
            'answer_first' => $informativo,
            'required_plan_id' => $obligatorio,
            /*
             * De dónde sale esa obligación, porque decide si puede PISAR al
             * plan que eligió el modelo. Sólo la prioridad comercial lo pisa:
             * si el plan lo nombró la persona, el id que trae la propuesta ya
             * es el correcto y tocarlo cambiaría el precio que se cotiza bajo
             * un texto que habla de otro plan. Eso está fijado en los tests de
             * dinero y no se toca.
             */
            'required_plan_source' => $origen,
            // Lo que OBLIGA (un hecho: la persona lo nombró) y lo que el
            // negocio PREFIERE (una prioridad, que cede ante la persona).
            'hard_required_plan' => $referido,
            'preferred_commercial_plan' => $preferido,
            'allowed_plan_ids' => $permitidos,
            'forbidden_plan_ids' => $prohibidos,
            'forbidden_actions' => $prohibidasAcciones,
            'required_facts' => $exigeHecho ? ['gym_identity'] : [],
            'allowed_next_actions' => $siguientes,
            'wants_alternative' => $pideOtro,
            // Los que la persona NEGÓ con palabras en este turno. Commit
            // rechaza ésos, no el que acaba de aceptar: «el mensual está bien,
            // no me gusta el trimestral» dejaba vetado el Mensual.
            'rejected_plan_ids' => $negados,
            'price_verification' => $dudaDePrecio,
            'active_goal' => $objetivo === null ? null : [
                'kind' => $objetivo['kind'],
                'status' => $objetivo['status'],
                'data' => $objetivo['data'],
            ],
            /*
             * La decisión, dicha con su nombre: este turno es de la visita
             * (se sigue concretando y no se vende) o no lo es. `violations()`
             * la leía deducida de `forbidden_actions`, y ahí
             * `plan_recommendation` también entra por la regla de
             * `general_info`: con esa etiqueta, una pregunta que `decide()`
             * había mandado contestar y retomar se daba por secuestro.
             */
            'goal_takes_turn' => $visitaManda,
            'resume_goal_after_answer' => $retomarVisita,
            // Un saludo y nada más: se recibe, no se vende ni se descubre.
            'reception_mode' => $recepcion,
            // Una pregunta de memoria: se resuelve y se espera.
            'memory_mode' => $memoria,
        ];

        return $commercialC9 ? self::withCommercialPolicy($policy, $activePlans, $inbound, $memory) : $policy;
    }

    /**
     * Owner-approved P1-P4. Only callers with the current signed c9 catalogue
     * opt in; the historical policy above stays byte-for-byte in its outputs.
     * No revenue preference becomes a customer-need fact or an obligation.
     */
    private static function withCommercialPolicy(array $policy, array $activePlans, string $inbound, ConversationMemory $memory): array
    {
        $deferred = in_array($policy['intent'] ?? null, [...SalesIntents::STAFF_REVIEW_INTENTS,
            SalesIntents::NOT_INTERESTED, SalesIntents::DO_NOT_CONTACT_REQUEST,
            SalesIntents::PAYMENT_LINK_REQUEST, SalesIntents::HIGH_INTENT_CLOSE, SalesIntents::SPAM_LOW_QUALITY], true)
            || ($policy['reception_mode'] ?? false) || ($policy['memory_mode'] ?? false)
            || ($policy['goal_takes_turn'] ?? false)
            || (new HumanHandoffAuthority)->peticionDeHumanoEn($inbound) !== null;
        if ($deferred) {
            // P2 never grants authority over a sensitive or already reserved
            // turn. Keep its original decisions and defer commercial advice.
            $commercial = UltronCommercialCatalog::decisionFacts($activePlans, $inbound, (array) ($policy['allowed_plan_ids'] ?? []));
            $commercial['recommendation']['requested'] = false;
            $commercial['recommendation']['mode'] = 'none';
            $commercial['recommendation']['candidate_plan_ids'] = [];
            $commercial['recommendation']['deferred_by_authority'] = true;
            $policy['commercial_policy'] = $commercial;

            return $policy;
        }
        // Reject the customer's actual previous option, never an arbitrary
        // flagship solely because the customer asked for a cheaper option.
        $forbidden = array_values(array_unique([...$memory->rejectedPlans(), ...($policy['rejected_plan_ids'] ?? [])]));
        if (($policy['wants_alternative'] ?? false) && $memory->pendingPlanId() !== null) {
            $forbidden[] = $memory->pendingPlanId();
        }
        if (is_int($policy['hard_required_plan'] ?? null)) {
            $forbidden = array_values(array_diff($forbidden, [$policy['hard_required_plan']]));
        }
        $eligible = array_map('intval', array_column($activePlans, 'id'));
        $policy['forbidden_plan_ids'] = array_values(array_unique(array_intersect($forbidden, $eligible)));
        $policy['allowed_plan_ids'] = array_values(array_diff($eligible, $policy['forbidden_plan_ids']));
        $commercial = UltronCommercialCatalog::decisionFacts($activePlans, $inbound,
            (array) ($policy['allowed_plan_ids'] ?? []), self::confirmedNeedText($memory, $inbound));
        if (($policy['required_plan_source'] ?? null) === 'commercial_priority') {
            $policy['required_plan_id'] = null;
            $policy['required_plan_source'] = null;
        }
        $policy['preferred_commercial_plan'] = null;
        $recommendation = $commercial['recommendation'];
        if ($recommendation['requested'] && ($policy['hard_required_plan'] ?? null) === null) {
            // Restrict a recommendation, not the list of all official plans or
            // a direct information query about an otherwise unsuitable plan.
            $policy['allowed_plan_ids'] = $recommendation['candidate_plan_ids'];
            $policy['required_facts'] = [];
            $policy['forbidden_actions'] = array_values(array_diff((array) $policy['forbidden_actions'], ['plan_recommendation']));
            if (! in_array('recommend_plan', $policy['allowed_next_actions'], true)) {
                $policy['allowed_next_actions'][] = 'recommend_plan';
            }
            if ($recommendation['mode'] !== 'supported_candidates') {
                $policy['allowed_next_actions'] = array_values(array_diff($policy['allowed_next_actions'], ['recommend_plan']));
                $policy['forbidden_actions'][] = 'plan_recommendation';
                // A relevant clarification is the requested answer when no
                // supported fit exists. It must not trigger the old generic
                // information-only discovery fallback.
                $policy['answer_first'] = false;
            }
        }
        $policy['commercial_policy'] = $commercial;

        return $policy;
    }

    /**
     * A previous verbatim customer question is usable only when complete and
     * the new message merely asks for the recommendation. Inferred profiles,
     * agent offers and truncated memory are not confirmed customer needs.
     */
    private static function confirmedNeedText(ConversationMemory $memory, string $inbound): string
    {
        $current = SalesAgentDecisionSchema::normalize($inbound);
        if (preg_match('/^\W*(y\s+)?(cual\s+(me\s+)?(recomienda\w*|aconseja\w*|conviene|sirve)|que\s+(me\s+)?recomienda\w*)(\s+(entonces|por\s+favor))?\W*$/u', $current) !== 1) {
            return '';
        }
        $prior = $memory->get('last_user_question');
        $text = is_array($prior) ? ($prior['text'] ?? null) : null;

        return is_array($prior) && ($prior['source'] ?? null) === 'lead_verbatim'
            && is_string($text) && mb_check_encoding($text, 'UTF-8') && mb_strlen($text, 'UTF-8') < MemoryRedactor::MAX
            // questionIn truncates before redaction; a long discarded tail
            // can therefore look short after PII becomes a placeholder.
            && preg_match('/\[(numero|correo|precio)\]/iu', $text) !== 1
            ? $text : '';
    }

    /** Add the exact official list scope after selection, never guess all. */
    public static function withOfferedPlans(array $policy, array $offeredIds): array
    {
        if (($policy['commercial_policy']['contract'] ?? null) !== UltronCommercialCatalog::POLICY_CONTRACT) {
            return $policy;
        }
        $eligible = $policy['commercial_policy']['coverage']['eligible_plan_ids'];
        $offered = array_values(array_unique(array_filter($offeredIds,
            static fn ($id): bool => is_int($id) && in_array($id, $eligible, true))));
        $policy['commercial_policy']['coverage']['offered_plan_ids'] = $offered;
        $policy['commercial_policy']['coverage']['full_catalogue_represented'] = $eligible !== []
            && array_diff($eligible, $offered) === [];

        return $policy;
    }

    /**
     * Conservative P1–P4 assertions on original prose, not a second writer.
     * Unknown paraphrases/omissions stay unproven. Questions, quoted client
     * text and URLs cannot become affirmative commercial evidence here.
     * Existing evidence codes flow through the current closed protocol.
     *
     * @return list<array{code:string,kind:string,evidence:string}>
     */
    public static function commercialDefects(string $raw, array $policy, array $catalog, array $po = [], ?int $recommendedPlanId = null): array
    {
        if (! self::isCurrentCommercialPolicy($policy) || ! mb_check_encoding($raw, 'UTF-8')) {
            return [];
        }
        $facts = $policy['commercial_policy'];
        $visible = preg_replace(['~https?://[^\s<>]+~u', '/«[^»]*»|“[^”]*”|"[^"\n]*"/u', '/¿[^?]*\?|[^.!?\n]*\?/u'], ' ', $raw) ?? '';
        $defects = [];
        $add = static function (string $code, string $kind, string $evidence) use (&$defects): void {
            $defects[$code.':'.$kind] = ['code' => $code, 'kind' => $kind, 'evidence' => $evidence];
        };
        if (($facts['requested']['additional_questions'] ?? []) !== [] && self::isOnlyPlanList($raw)) {
            $add(self::VIOLACION_SIN_HECHO, 'requested_content_absent', $raw);
        }
        $coverage = $facts['coverage'];
        $represented = array_values(array_unique([...array_filter($po, 'is_int'), ...self::plansNamedIn($visible, $catalog)]));
        $actualAll = $coverage['eligible_plan_ids'] !== [] && array_diff($coverage['eligible_plan_ids'], $represented) === [];
        foreach (preg_split('/[.!\n]+/u', $visible) ?: [] as $clause) {
            $text = SalesAgentDecisionSchema::normalize($clause);
            if ($text === '' || preg_match('/\b(no|nunca|ni|sin|todavia|pendiente|faltan?|falta|no todos|no son todos)\b/u', $text) === 1) {
                continue;
            }
            if (! $actualAll && preg_match('/\b(?:estos\s+son|aqui\s+(?:tienes?|tiene[n]?|estan)|(?:te|le)\s+(?:muestro|presento|comparto)|(?:mostramos|presentamos))\s+(?:aqui\s+)?(?:todos\s+(?:los\s+)?planes|todas\s+las\s+(?:opciones|membresias))\b/u', $text) === 1) {
                $add(UltronCommercialEvidence::ANNOUNCED_CONTENT_ABSENT, 'incomplete_catalogue_claimed_complete', trim($clause));
            }
            $targets = self::plansNamedIn($clause, $catalog);
            if (preg_match('/\{\{PLAN_NAME\}\}/', $clause) === 1 && $recommendedPlanId !== null) {
                $targets[] = $recommendedPlanId;
            }
            foreach ($po as $index => $id) {
                $ordinal = [0 => 'primero', 1 => 'segundo', 2 => 'tercero'][$index] ?? null;
                if ($ordinal !== null && preg_match('/\bel\s+'.$ordinal.'\b/u', $text) === 1) {
                    $targets[] = $id;
                }
            }
            $targets = array_values(array_unique(array_filter($targets, 'is_int')));
            $assertsRecommendation = preg_match('/\b(?:le\s+|te\s+)?(?:recomiendo|aconsejo)\b|\b(?:es|resulta)\s+(?:el\s+)?(?:ideal|perfect[oa]|adecuad[oa])\s+para\s+(?:ti|usted|tus?|sus?)\b|\b(?:te|le)\s+conviene\b/u', $text) === 1;
            if ($assertsRecommendation && $targets !== [] && ($facts['recommendation']['requested'] ?? false)) {
                $allowed = $facts['recommendation']['candidate_plan_ids'];
                if (($facts['recommendation']['mode'] ?? null) !== 'supported_candidates'
                    || array_diff($targets, $allowed) !== []) {
                    $add(UltronCommercialEvidence::UNSUPPORTED_COMMERCIAL_CLAIM, 'recommendation_without_verified_fit', trim($clause));
                }
            }
            // Strict relative operators differ from a tied lowest-total
            // superlative: A cheaper than B requires A<B, not A<=B.
            foreach ([
                -1 => '/\b(?:(?:es|resulta)\s+mas\s+(?:barat[oa]|economic[oa])|(?:cuesta|vale)\s+menos|(?:tiene|ofrece)\s+(?:un|el)\s+precio\s+(?:menor|mas\s+bajo))\s+que\b/u',
                1 => '/\b(?:(?:es|resulta)\s+mas\s+car[oa]|(?:cuesta|vale)\s+mas|(?:tiene|ofrece)\s+(?:un|el)\s+precio\s+(?:mayor|mas\s+alto))\s+que\b/u',
                0 => '/\b(?:(?:cuesta|vale)\s+(?:igual|lo\s+mismo)|(?:tiene|ofrece)\s+(?:(?:un|el)\s+precio\s+igual|el\s+mismo\s+precio))\s+que\b/u',
            ] as $expected => $pattern) {
                if (preg_match($pattern, $text, $relation, PREG_OFFSET_CAPTURE) !== 1) {
                    continue;
                }
                $subjects = self::priceAssertionSubjects(substr($text, 0, $relation[0][1]), $catalog, $po, $recommendedPlanId);
                $others = array_values(array_diff($targets, $subjects));
                if (count($subjects) === 1 && count($others) === 1) {
                    $actual = UltronCommercialCatalog::compareTotalPrices($catalog, $subjects[0], $others[0]);
                    if ($actual !== null && $actual !== $expected) {
                        $add(UltronCommercialEvidence::UNSUPPORTED_COMMERCIAL_CLAIM, 'false_relative_total_price', trim($clause));
                    }
                }
            }
            if (preg_match('/\b(?:es|tiene|resulta)\s+(?:el\s+)?(?:precio\s+)?mas\s+(?:barat[oa]|economic[oa]|bajo)\b|\b(?:es|tiene)\s+el\s+menor\s+precio\b/u', $text, $priceAssertion, PREG_OFFSET_CAPTURE) === 1) {
                // In "A is cheapest among A and B", A is the subject while
                // A+B is the scope. A second name cannot hide a false rank.
                $subjects = self::priceAssertionSubjects(substr($text, 0, $priceAssertion[0][1]), $catalog, $po, $recommendedPlanId);
                if ($subjects === [] && count($targets) === 1) {
                    $subjects = $targets;
                }
                $scope = $facts['comparison']['scope_plan_ids'];
                $global = UltronCommercialCatalog::hasGlobalComparisonScope($clause);
                $namedSubset = count($targets) >= 2 && preg_match('/\bentre\b|\bmas\s+(?:barat[oa]|economic[oa]|bajo)\s+que\b/u', $text) === 1;
                $deicticSubset = preg_match('/\bentre\s+(estos|esos|los)\s+(dos|2)\b/u', $text) === 1;
                if ($global) {
                    $scope = UltronCommercialCatalog::comparisonScope($clause, $catalog);
                } elseif ($namedSubset) {
                    $scope = $targets;
                }
                // A deictic subset without a known pair is ambiguous, not a
                // proved global superlative. Do not fabricate a rejection.
                $rank = $deicticSubset && count($scope) !== 2 ? [] : UltronCommercialCatalog::cheapestTotalPlanIds($catalog, $scope);
                if (count($subjects) === 1 && $rank !== [] && in_array($subjects[0], $scope, true)
                    && ! in_array($subjects[0], $rank, true)) {
                    $add(UltronCommercialEvidence::UNSUPPORTED_COMMERCIAL_CLAIM, 'false_lowest_total_price', trim($clause));
                }
            }
            if (count($targets) > 1 && preg_match('/\b(?:son\s+(?:equivalentes|iguales)|(?:ofrecen|tienen|incluyen)\s+lo\s+mismo|(?:mismo|igual)\s+alcance)\b/u', $text) === 1) {
                $equivalent = false;
                foreach ($facts['comparison']['equivalent_scope_groups'] as $group) {
                    if (array_diff($targets, $group) === []) {
                        $equivalent = true;
                        break;
                    }
                }
                if (! $equivalent && self::knownDifferentScope($targets, $catalog)) {
                    $add(UltronCommercialEvidence::UNSUPPORTED_COMMERCIAL_CLAIM, 'different_plan_scopes_claimed_equivalent', trim($clause));
                }
            }
            if (($facts['comparison']['unit_value_ranking_available'] ?? true) === false && $targets !== []
                && preg_match('/\b(?:es|tiene|resulta)\s+(?:el\s+)?(?:mejor\s+valor|mas\s+(?:barat[oa]|economic[oa]))\s+(?:por\s+(?:mes|entrada)|mensual)\b/u', $text) === 1) {
                $add(UltronCommercialEvidence::UNSUPPORTED_COMMERCIAL_CLAIM, 'unit_price_ranking_not_available', trim($clause));
            }
        }

        return array_values($defects);
    }

    /** Only an official slot, or that slot with a structural list heading. */
    private static function isOnlyPlanList(string $raw): bool
    {
        if (! str_contains($raw, '{{LISTA_DE_PLANES}}')) {
            return false;
        }
        $rest = str_replace(['{{LISTA_DE_PLANES}}', '{{APP_LINKS}}'], '', $raw);
        $normal = SalesAgentDecisionSchema::normalize($rest);
        $normal = trim((string) preg_replace('/[\s:,.!;\-]+/u', ' ', $normal));
        if ($normal === '') {
            return true;
        }

        return preg_match('/^(?:(?:estos|estas)\s+son\s+|aqui\s+(?:estan|tiene|tienes)\s+|(?:le|te)\s+(?:presento|comparto|muestro)\s+|tenemos\s+)?(?:(?:nuestros|nuestras|los|las|estos|estas|sus)\s+)?(?:planes|opciones|precios|tarifas)(?:\s+(?:disponibles|oficiales))?$/u', $normal) === 1;
    }

    /** Resolve the grammatical subject before a supported price assertion. */
    private static function priceAssertionSubjects(string $subjectProse, array $catalog, array $po, ?int $recommendedPlanId): array
    {
        $subjects = self::plansNamedIn($subjectProse, $catalog);
        if (str_contains($subjectProse, '{{plan_name}}') && $recommendedPlanId !== null) {
            $subjects[] = $recommendedPlanId;
        }
        foreach ($po as $index => $id) {
            $ordinal = [0 => 'primero', 1 => 'segundo', 2 => 'tercero'][$index] ?? null;
            if ($ordinal !== null && preg_match('/\bel\s+'.$ordinal.'\b/u', $subjectProse) === 1) {
                $subjects[] = $id;
            }
        }

        return array_values(array_unique(array_filter($subjects, 'is_int')));
    }

    /** Different official dimensions prove non-equivalence; absence does not. */
    private static function knownDifferentScope(array $ids, array $catalog): bool
    {
        $byId = array_column($catalog, null, 'id');
        $shapes = [];
        foreach ($ids as $id) {
            $p = $byId[$id] ?? null;
            if ($p === null) {
                return false;
            }
            $shapes[] = json_encode([(int) ($p['duration_days'] ?? 0), $p['access'] ?? null,
                $p['access_classes'] ?? null], JSON_THROW_ON_ERROR);
        }

        return count(array_unique($shapes)) > 1;
    }

    /**
     * Lo que el borrador incumple, por su nombre. Vacío = cumple.
     *
     * Con `$tono` = «profesional» (la versión del Studio de este turno, H4-9),
     * los detectores de texto entienden además el usted; sin él (la llamada
     * de hoy, Legacy, cualquier otro tono), son exactamente los de siempre.
     *
     * @param  array<string,mixed>  $policy
     * @param  array<int,array<string,mixed>>  $activePlans
     * @return string[]
     */
    public static function violations(string $draft, array $policy, array $activePlans, array $knownFacts = [], ?string $tono = null): array
    {
        $t = SalesAgentDecisionSchema::normalize($draft);
        $fallos = [];

        /*
         * 00. En modo recepción no se vende ni se descubre.
         *
         * Un saludo puro se contesta recibiendo: si el borrador nombra un
         * plan, trae una cifra o su marcador, pregunta el objetivo o habla de
         * pago, enlace, app o inscripción, se cambió de tema antes de que la
         * persona dijera nada. La bienvenida con una apertura pasa.
         */
        if (($policy['reception_mode'] ?? false)
            && (self::plansNamedIn($t, $activePlans) !== []
                || preg_match(self::HAY_PRECIO, $t) === 1
                || StrategyContract::asksDiscovery($t, $tono)
                || preg_match(self::VENDE_EN_SALUDO, $t) === 1)) {
            $fallos[] = self::VIOLACION_SALUDO_COMERCIAL;
        }

        // 000. En modo memoria tampoco: resolver y esperar. Un plan, una
        // cifra o una pregunta de descubrimiento convierten el recuerdo en venta.
        if (($policy['memory_mode'] ?? false)
            && (self::plansNamedIn($t, $activePlans) !== []
                || preg_match(self::HAY_PRECIO, $t) === 1
                || StrategyContract::asksDiscovery($t, $tono)
                || preg_match(self::VENDE_EN_MEMORIA, $t) === 1
                || (UltronFormalReplies::aplica($tono) && preg_match(self::VENDE_EN_MEMORIA_DE_USTED, $t) === 1))) {
            $fallos[] = self::VIOLACION_MEMORIA_VENDE;
        }

        /*
         * 0. Con una visita a medio concretar, el turno NO vende.
         *
         * Se mide contra el texto y no contra la etiqueta: si nombra un plan o
         * trae una cifra —o el marcador que la traerá— mientras el objetivo es
         * cerrar el día y la hora, se cambió de tema. Si este turno es de la
         * visita lo dijo `decide()` en `goal_takes_turn`, y se lee de ahí: se
         * deducía de que `plan_recommendation` estuviera prohibido, y eso
         * también lo prohíbe la regla de `general_info`, así que una pregunta
         * («cuánto cuestan las clases de yoga?») que `decide()` había mandado
         * contestar y retomar se tomaba por secuestro y perdía la respuesta.
         */
        $visitaManda = (bool) ($policy['goal_takes_turn'] ?? false);
        if ($visitaManda && (self::plansNamedIn($t, $activePlans) !== [] || preg_match(self::HAY_PRECIO, $t) === 1)) {
            $fallos[] = self::VIOLACION_OBJETIVO_PERDIDO;
        }

        /*
         * 0.bis Pedir información del gimnasio y no recibir ni un hecho.
         *
         * `soloPregunta()` mide que haya ALGO además de la pregunta, y una
         * prueba física demostró que «para darte la mejor información sobre
         * el gimnasio» ya era «algo»: veintiún caracteres de relleno y ni un
         * dato. `required_facts` llevaba semanas declarado y nadie lo leía.
         * Ahora se exige que el texto contenga al menos un hecho del CRM de
         * los que se pasan aquí; sin lista, no se puede medir y no se mide.
         */
        if (($policy['answer_first'] ?? false)
            && in_array('gym_identity', (array) ($policy['required_facts'] ?? []), true)
            && $knownFacts !== []
            && ! self::factPresent($t, $knownFacts)) {
            $fallos[] = self::VIOLACION_SIN_HECHO;
        }

        /*
         * 1. Pedir información y recibir un interrogatorio.
         *
         * Lo que se mide no es que pregunte —una pregunta abierta al final es
         * justo lo que queremos— sino que SÓLO pregunte: un turno que no
         * cuenta nada y devuelve la pelota deja a la persona igual que estaba.
         */
        if (($policy['answer_first'] ?? false) && self::soloPregunta($t)) {
            $fallos[] = self::VIOLACION_SOLO_DESCUBRIMIENTO;
        }

        // 2. Saludar dos veces.
        if (! ($policy['greet_required'] ?? true) && self::abreSaludando($t)) {
            $fallos[] = self::VIOLACION_SALUDO_REPETIDO;
        }

        // 3. Nombrar otro plan antes que el obligatorio.
        $obligatorio = $policy['required_plan_id'] ?? null;
        if ($obligatorio !== null) {
            $primero = self::primerPlanNombrado($t, $activePlans);
            if ($primero !== null && $primero !== (int) $obligatorio) {
                $fallos[] = self::VIOLACION_PLAN_EQUIVOCADO;
            }
        }

        // 4. Nombrar un plan prohibido (el que acaba de rechazar).
        foreach ((array) ($policy['forbidden_plan_ids'] ?? []) as $prohibido) {
            if (self::nombraElPlan($t, (int) $prohibido, $activePlans)) {
                $fallos[] = self::VIOLACION_PLAN_EQUIVOCADO;
                break;
            }
        }

        return array_values(array_unique($fallos));
    }

    /**
     * Quita el saludo repetido SIN tirar el resto del mensaje.
     *
     * Un borrador que vuelve a saludar suele traer, detrás del saludo, toda la
     * información que la persona pidió. Descartarlo entero por abrir mal sería
     * cambiar un defecto de forma por uno de fondo: la persona pasaría de leer
     * «buenas tardes» dos veces a no recibir la dirección que preguntó. Se
     * recorta la fórmula y se deja lo demás tal cual lo escribió el modelo.
     */
    public static function withoutRepeatedGreeting(string $draft): string
    {
        $limpio = (string) preg_replace(
            '/^\s*(hola[,!\s]*)?(muy\s+)?buen(os|as)\s+(d[ií]as|tardes|noches)[,.!\s]*/iu',
            '',
            $draft,
        );

        $limpio = trim($limpio);
        if ($limpio === '') {
            return trim($draft);
        }

        // La frase recortada empieza en minúscula si arrastraba el saludo.
        return mb_strtoupper(mb_substr($limpio, 0, 1)).mb_substr($limpio, 1);
    }

    /**
     * Un respaldo que SÍ sirve cuando lo que falla es el plan.
     *
     * Si el borrador nombró el plan equivocado, mandar un «cuéntame qué
     * necesitas» cambia un plan mal elegido por una respuesta vacía: la
     * persona preguntó por planes y se queda sin ninguno. Aquí se arma la
     * respuesta con el CATÁLOGO DEL CRM —el nombre y los beneficios que ya
     * están en la ficha— y sin cifras, que las pone el motor de precios.
     *
     * No es copia de ventas escrita a mano: si mañana el negocio cambia de
     * plan insignia o le cambia los beneficios, esto cambia con él.
     *
     * @param  array<string,mixed>  $policy
     * @param  array<int,array<string,mixed>>  $activePlans
     */
    public static function planReply(array $policy, array $activePlans): ?string
    {
        $elegido = $policy['required_plan_id'] ?? null;

        // Sin plan obligatorio —pidió otro— se ofrece el primero permitido.
        if ($elegido === null) {
            $permitidos = (array) ($policy['allowed_plan_ids'] ?? []);
            $elegido = $permitidos[0] ?? null;
        }

        if ($elegido === null) {
            return null;
        }

        foreach ($activePlans as $p) {
            if ((int) $p['id'] !== (int) $elegido) {
                continue;
            }

            $nombre = trim((string) ($p['name'] ?? ''));
            if ($nombre === '') {
                return null;
            }

            $beneficios = array_values(array_filter(array_map(
                static fn ($b) => trim((string) $b),
                (array) ($p['benefits'] ?? []),
            )));

            $detalle = $beneficios === []
                ? ''
                : ' Incluye '.mb_strtolower(implode(' y ', array_slice($beneficios, 0, 2))).'.';

            // «el Anualidad» y «el Élite» suenan a máquina. El artículo sólo
            // cabe cuando el nombre empieza por «Plan».
            $articulo = preg_match('/^plan\b/iu', $nombre) === 1 ? 'el ' : '';

            $encabezado = ($policy['wants_alternative'] ?? false) === true
                ? 'Claro, otra opción es '
                : 'El que más recomendamos es ';

            return $encabezado.$articulo.$nombre.'.'.$detalle.' ¿Quieres que te cuente los demás?';
        }

        return null;
    }

    /** El plan que el negocio quiere ofrecer primero, si está a la venta. */
    public static function planInsignia(array $activePlans): ?int
    {
        foreach ($activePlans as $p) {
            if (($p['is_recommended'] ?? false) === true) {
                return (int) $p['id'];
            }
        }

        return null;
    }

    /**
     * El plan que la persona nombró en su mensaje, si nombró alguno.
     *
     * Por PALABRA COMPLETA, no por subcadena. «Pro» es un plan real del
     * catálogo y `str_contains` lo encontraba dentro de «aprovechar»,
     * «problema» y «promoción»: un «quiero aprovechar, ¿cuánto vale el
     * mensual?» acababa nombrando el Pro en el texto mientras el precio y el
     * `plan_id` grabados seguían siendo los del Mensual. Dos planes distintos
     * en el mismo turno es exactamente lo que las guardas del dinero impiden.
     */
    /**
     * Los planes que el texto NOMBRA, por orden de aparición.
     *
     * Es la mitad visible de la invariante plan/precio: el precio que se
     * inyecta tiene que ser el del plan que estas palabras nombran, y para
     * saberlo hay que leer las palabras. Público porque commit lo necesita
     * ANTES de rellenar el marcador, no después.
     *
     * @param  array<int,array{id:int,name:string}>  $activePlans
     * @return int[]
     */
    public static function plansNamedIn(string $draft, array $activePlans): array
    {
        $t = SalesAgentDecisionSchema::normalize($draft);
        // Sin tildes pero con mayúsculas: «el Mensual» es el producto, «el mensual» puede ser el mes.
        $conMayusculas = strtr($draft, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N']);
        $posiciones = [];
        foreach ($activePlans as $p) {
            $nombre = SalesAgentDecisionSchema::normalize((string) ($p['name'] ?? ''));
            if ($nombre === '') {
                continue;
            }
            $core = trim(preg_replace('/^plan\s+/u', '', $nombre) ?? $nombre);
            $q = preg_quote($core, '/');
            $pos = null;
            // 1. El nombre entero.
            if (self::nombraPalabraCompleta($t, $nombre)) {
                $pos = mb_strpos($t, $nombre);
            }
            // 2. El nombre corto regido por «el/la/del/plan»; NO si el nombre es
            //    palabra de calendario: «toda la semana» no es el Plan Semana.
            if ($pos === null && ! ReferenceResolver::isCalendarWord($core)
                && preg_match('/\b(el|la|del|plan) '.$q.'\b/u', $t, $m, PREG_OFFSET_CAPTURE) === 1) {
                $pos = mb_strlen(substr($t, 0, (int) $m[0][1]));
            }
            // 3. El nombre corto en mayúscula inicial, como se escribe un producto.
            if ($pos === null && preg_match('/\b'.mb_strtoupper(mb_substr($q, 0, 1)).mb_substr($q, 1).'\b/u', $conMayusculas, $m, PREG_OFFSET_CAPTURE) === 1) {
                $pos = mb_strlen(substr($conMayusculas, 0, (int) $m[0][1]));
            }
            if ($pos !== null) {
                $posiciones[(int) $p['id']] = $pos === false ? PHP_INT_MAX : $pos;
            }
        }
        asort($posiciones);

        return array_keys($posiciones);
    }

    /**
     * El plan al que pertenece el marcador de precio: el último nombrado
     * ANTES del marcador dentro de la misma oración, o null si no hay.
     *
     * «Tienes el Mensual y el Trimestral; el precio es {{PLAN_PRICE}}» no
     * tiene dueño —el marcador va en otra oración— y no se adivina. «…pero
     * el Mensual cuesta {{PLAN_PRICE}}» sí: el Mensual.
     *
     * @param  array<int,array{id:int,name:string}>  $activePlans
     */
    public static function planOwningPrice(string $draft, array $activePlans): ?int
    {
        $pos = mb_stripos($draft, '{{');
        if ($pos === false) {
            return null;
        }
        $antes = mb_substr($draft, 0, $pos);
        // Solo la oración que contiene el marcador.
        $trozos = preg_split('/[.;!?]/u', $antes) ?: [];
        $oracion = (string) end($trozos);

        $nombrados = self::plansNamedIn($oracion, $activePlans);

        return $nombrados === [] ? null : (int) end($nombrados);
    }

    /**
     * Un hecho del CRM está en el texto si aparece el arranque de alguno.
     *
     * Misma regla que usa la memoria para anotar «hecho entregado»: los
     * primeros veinticinco caracteres del contenido normalizado. Así lo que
     * exige la política y lo que anota la memoria es la misma cosa.
     *
     * @param  string[]  $knownFacts  contenidos normalizados
     */
    public static function factPresent(string $t, array $knownFacts): bool
    {
        foreach ($knownFacts as $hecho) {
            $h = SalesAgentDecisionSchema::normalize(trim((string) $hecho));
            if (mb_strlen($h) < 12) {
                continue;
            }
            if (str_contains($t, mb_substr($h, 0, min(25, mb_strlen($h))))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lo que el CRM sabe del gimnasio, como lista de contenidos: los
     * `$knownFacts` de {@see self::violations()}. Son las categorías que
     * describen QUÉ es Iron Body —identidad, lo que ofrece, dónde está, cuándo
     * abre— más los nombres de las clases.
     *
     * Extraída tal cual del commit (`hechosDelGimnasio()`) para que la
     * comprobación de solo lectura (`ai/check`, «regenerar antes de
     * sustituir», ola 4b) mire la regla del hecho con los MISMOS hechos. Pura:
     * quien llama pasa los elementos de la base de conocimiento y las clases.
     *
     * @param  iterable<object>  $items  los elementos activos de la base de conocimiento (`category`, `content`)
     * @param  array<int,mixed>  $classes  `GymFactsProvider::forPrompt()['classes']`
     * @return list<string>
     */
    public static function knownFacts(iterable $items, array $classes): array
    {
        $hechos = [];
        foreach ($items as $item) {
            if (in_array($item->category, ['business_identity', 'gym_info', 'location', 'schedule'], true)) {
                $hechos[] = trim((string) $item->content);
            }
        }
        foreach ($classes as $clase) {
            if (is_array($clase) && ! empty($clase['name'])) {
                $hechos[] = (string) $clase['name'];
            }
        }

        return array_values(array_filter($hechos, fn ($h) => $h !== ''));
    }

    /** La persona rechaza la visita con sus palabras. */
    public static function declinesVisit(string $inbound): bool
    {
        return preg_match(self::NIEGA_VISITA, SalesAgentDecisionSchema::normalize($inbound)) === 1;
    }

    /**
     * ¿Trae el mensaje, además de la visita, algo que se contesta como lo que
     * es: el precio, los planes, el horario o la ubicación del gimnasio? Quien
     * se queda el turno para la visita (la hora ambigua) no secuestra eso: va
     * por el camino normal, que contesta y retoma la visita.
     *
     * @param  array<int,array{id:int,name:string}>  $activePlans
     */
    public static function traeOtroTema(string $inbound, array $activePlans): bool
    {
        $t = SalesAgentDecisionSchema::normalize($inbound);

        return preg_match(self::PREGUNTA_INCIDENTAL, $t) === 1
            || preg_match(self::PREGUNTA_PRECIO, $t) === 1
            || preg_match(self::PRECIO_EN_DUDA, $t) === 1
            || preg_match(self::PIDE_RECOMENDACION, $t) === 1
            || self::plansNamedIn($inbound, $activePlans) !== [];
    }

    /**
     * ¿LA PERSONA PIDE EL PANORAMA DE PLANES? (cierre V2, apartado 4, H4-10;
     * plan del arquitecto §3, decisión P-1 del lead; endurecida tras las
     * revisiones, G1: B-1, S-4, I-2 e I-3).
     *
     * Medido en la prueba real del 18-11: a «¿Qué planes tienen y cuánto
     * cuesta la mensualidad?» el modelo contestó con UN plan. No es un fallo
     * de redacción: un borrador solo puede cotizar el precio de un plan (el
     * marcador se resuelve contra uno), así que esta pregunta la contesta la
     * lista del catálogo. Esto solo la reconoce; qué se exige lo decide el
     * commit, con la versión del Studio aplicada y sin herramientas en el
     * turno (G1.2, que es del commit).
     *
     * La revisión midió la lista SUSTITUYENDO respuestas correctas («¿qué
     * opciones de pago tienen?», «no me interesan los planes», «quiero hablar
     * con un asesor sobre los planes», una queja, una lesión, el horario), y
     * por eso es panorama solo si se cumplen las tres cosas que son del texto
     * y de la política:
     *  1. la intención validada está en {@see self::INTENCIONES_DEL_PANORAMA};
     *  2. el texto PIDE los planes con una petición ({@see self::PIDE_PANORAMA}),
     *     no pide un filtro ({@see self::FILTRO_DE_PLANES}) y no los niega, no
     *     dice que ya los vio ni pide una recomendación
     *     ({@see self::NO_PIDE_EL_PANORAMA});
     *  3. no pregunta además otra cosa en el mismo mensaje: el horario o la
     *     dirección ({@see self::PREGUNTA_INCIDENTAL}), una visita
     *     ({@see self::HABLA_DE_VISITA}), una persona
     *     ({@see HumanHandoffAuthority::peticionDeHumanoEn()}), las clases, los
     *     medios de pago o una lesión ({@see self::OTRO_TEMA_DEL_PANORAMA}).
     * Y nunca si la persona elige entre opciones ya dadas (`choose_plan`) ni en
     * un turno de recepción, de memoria o de la visita a medias.
     *
     * Un plan nombrado NO lo excluye si además pide el panorama («¿Cuánto
     * cuesta el Mensual y qué otros hay?»: la lista pone primero el nombrado).
     * Un plan nombrado a secas («¿Cuánto cuesta el Mensual?») no es panorama
     * porque no pide los planes.
     *
     * Bajo el compilador 9, además, un mensaje que SOLO agradece la lista no
     * la pide otra vez ({@see self::soloAgradeceLaLista()}: la condición 1 de
     * PT-15, H8, con la regla invertida de B-2): solo QUITA la lista que la
     * rama del c9 de PT-17 ({@see self::allowsMixedOverview()}) daba, nunca
     * la da, y la rama histórica no la mira.
     *
     * PURA. No cambia {@see self::decide()} ni {@see self::violations()}.
     *
     * @param  array<string,mixed>  $policy  la del turno ({@see self::decide()}), con su `intent`
     * @param  array<string,mixed>  $resolution  lo que resolvió {@see ReferenceResolver}
     */
    public static function pideElPanorama(string $inbound, array $policy, array $resolution): bool
    {
        if (! in_array($policy['intent'] ?? null, self::INTENCIONES_DEL_PANORAMA, true)
            || ($resolution['type'] ?? null) === ReferenceResolver::CHOOSE_PLAN
            || ($policy['reception_mode'] ?? false) || ($policy['memory_mode'] ?? false) || ($policy['goal_takes_turn'] ?? false)) {
            return false;
        }
        $t = SalesAgentDecisionSchema::normalize($inbound);

        return preg_match(self::PIDE_PANORAMA, $t) === 1
            && preg_match(self::FILTRO_DE_PLANES, $t) !== 1
            && (self::isCurrentCommercialPolicy($policy)
                ? self::allowsMixedOverview($inbound, $t) && ! self::soloAgradeceLaLista($t)
                : preg_match(self::NO_PIDE_EL_PANORAMA, $t) !== 1 && ! self::preguntaOtraCosa($inbound, $t));
    }

    public static function isCurrentCommercialPolicy(array $policy): bool
    {
        return ($policy['commercial_policy']['contract'] ?? null) === UltronCommercialCatalog::POLICY_CONTRACT;
    }

    /**
     * P1 allows a real list request plus other informational needs. Payment,
     * health, human handoff and a chosen/active-goal turn retain precedence.
     * A negation of an unrelated need is not a rejection of the plan list.
     */
    private static function allowsMixedOverview(string $inbound, string $normalizado): bool
    {
        return preg_match('/\b(no|ni|nunca|tampoco)\s+(me\s+)?(interesan?|quiero|muestres?|envies?|mandes?)\b[^.!?]{0,25}\b(planes|membresias|precios|tarifas)\b/u', $normalizado) !== 1
            && preg_match('/\bya\s+((los|las)\s+)?(vi|vimos|conozco|conocemos|revise|mire|tengo|tenemos)\b|\bya\s+me\s+((los|las)\s+)?(mandaron|enviaron|pasaron|dieron|llegaron)\b|\bdej(en|a|ar|e|o)\s+de\b/u', $normalizado) !== 1
            && preg_match('/\b(lesion\w*|lesione|lastim\w*|duele|dolor\w*|rodilla|espalda|hernia|cirugia|operaron|operacion|fractur\w*|embaraz\w*|medic[oa]s?|enfermedad\w*)\b/u', $normalizado) !== 1
            && preg_match(self::HABLA_DE_VISITA, $normalizado) !== 1
            && (new HumanHandoffAuthority)->peticionDeHumanoEn($inbound) === null;
    }

    /**
     * Condición 1 de PT-15 bajo el compilador 9 (H8), REGLA INVERTIDA (B-2 de
     * la revisión definitiva, 30-11-2026, por decisión del propietario): ¿el
     * mensaje SOLO agradece la lista? La fórmula de agradecer
     * ({@see self::GRACIAS_POR_EL_PANORAMA}) y, en todo lo demás, cortesía
     * pura ({@see self::CORTESIA_PURA}), sin signos ni emojis
     * ({@see self::SIGNOS_Y_EMOJIS}). Entonces la lista no se repite.
     * Cualquier otra cosa (pedirla otra vez, sin importar cómo, o preguntar)
     * deja la decisión de PT-17, y si una expresión fallara, también.
     */
    private static function soloAgradeceLaLista(string $normalizado): bool
    {
        $resto = preg_replace([self::GRACIAS_POR_EL_PANORAMA, self::SIGNOS_Y_EMOJIS], ' ', $normalizado);

        return preg_match(self::GRACIAS_POR_EL_PANORAMA, $normalizado) === 1
            && $resto !== null
            && preg_match(self::CORTESIA_PURA, $resto) === 1;
    }

    /**
     * ¿El mensaje pregunta, además de los planes, algo que la lista no
     * contesta? (G1.4). Reutiliza los detectores que la política ya tiene
     * antes que escribir otros: horario y dirección, visita y persona; lo
     * nuevo es la lista cerrada {@see self::OTRO_TEMA_DEL_PANORAMA}.
     */
    private static function preguntaOtraCosa(string $inbound, string $normalizado): bool
    {
        return preg_match(self::PREGUNTA_INCIDENTAL, $normalizado) === 1
            || preg_match(self::HABLA_DE_VISITA, $normalizado) === 1
            || preg_match(self::OTRO_TEMA_DEL_PANORAMA, $normalizado) === 1
            || (new HumanHandoffAuthority)->peticionDeHumanoEn($inbound) !== null;
    }

    /**
     * ¿La persona pregunta un precio con sus palabras? El mismo criterio que
     * usa {@see self::decide()} para «responde antes de preguntar»; público
     * para que el commit sepa si el panorama pide precio (H4-10, P-1).
     */
    public static function preguntaPorPrecio(string $inbound): bool
    {
        return preg_match(self::PREGUNTA_PRECIO, SalesAgentDecisionSchema::normalize($inbound)) === 1;
    }

    /** El texto sigue hablando de la visita: eso es retomar el objetivo. */
    public static function mentionsVisit(string $draft): bool
    {
        return preg_match(self::HABLA_DE_VISITA, SalesAgentDecisionSchema::normalize($draft)) === 1;
    }

    /**
     * La frase que retoma la visita, construida desde lo que ya se sabe.
     *
     * Se usa de dos formas: como respaldo entero cuando el turno se puso a
     * vender con la visita a medias, y como cola cuando la persona hizo una
     * pregunta incidental y el texto contestó pero olvidó retomar. No es una
     * plantilla de respuesta: es el estado —qué dato falta— dicho en una
     * frase, y no afirma que nada quede registrado ni agendado.
     */
    public static function courtesyResumption(array $policy): ?string
    {
        $objetivo = $policy['active_goal'] ?? null;
        if (! is_array($objetivo) || ($objetivo['kind'] ?? null) !== ConversationMemoryService::GOAL_COURTESY) {
            return null;
        }
        $data = (array) ($objetivo['data'] ?? []);
        $tieneDia = ! empty($data['date']);
        $tieneHora = ! empty($data['time']);

        if (($objetivo['status'] ?? null) === ConversationMemoryService::GOAL_REQUESTED) {
            return 'Y sobre tu visita: la solicitud ya quedó anotada y el equipo la revisa.';
        }

        return 'Y sobre tu visita: '.self::loQueFaltaDeLaVisita($tieneDia, $tieneHora);
    }

    /** El respaldo entero cuando el turno debía seguir con la visita y se puso a vender. */
    public static function courtesyReply(array $policy): ?string
    {
        $objetivo = $policy['active_goal'] ?? null;
        if (! is_array($objetivo) || ($objetivo['kind'] ?? null) !== ConversationMemoryService::GOAL_COURTESY) {
            return null;
        }
        $data = (array) ($objetivo['data'] ?? []);

        return 'Perfecto. Para tu visita al gimnasio, '.self::loQueFaltaDeLaVisita(! empty($data['date']), ! empty($data['time']));
    }

    /** Qué dato falta para la visita, dicho como pregunta. */
    private static function loQueFaltaDeLaVisita(bool $tieneDia, bool $tieneHora): string
    {
        return match (true) {
            $tieneDia && ! $tieneHora => 'ya tengo el día y solo me falta la hora: ¿a qué hora te queda bien?',
            ! $tieneDia && $tieneHora => 'ya tengo la hora y solo me falta el día: ¿qué día te queda bien?',
            default => '¿qué día y a qué hora te queda bien?',
        };
    }

    /**
     * Los planes que el texto nombra Y niega, por su posición.
     *
     * @param  array<int,array{id:int,name:string}>  $activePlans
     * @return int[]
     */
    private static function planesNegadosEn(string $texto, array $activePlans): array
    {
        $negados = [];
        foreach ($activePlans as $p) {
            $nombre = SalesAgentDecisionSchema::normalize((string) ($p['name'] ?? ''));
            if ($nombre === '' || ! self::nombraPalabraCompleta($texto, $nombre)) {
                continue;
            }
            $pos = mb_strpos($texto, $nombre);
            if ($pos === false) {
                continue;
            }
            $antes = mb_substr($texto, max(0, $pos - 25), min(25, $pos));
            $despues = mb_substr($texto, $pos + mb_strlen($nombre), 20);
            if (preg_match(self::NIEGA_ANTES, $antes) === 1 || preg_match(self::NIEGA_DESPUES, $despues) === 1) {
                $negados[] = (int) $p['id'];
            }
        }

        return $negados;
    }

    /** ¿Ya salió algún hecho de la base de conocimiento en esta conversación? */
    private static function algunHechoEntregado(ConversationMemory $memory): bool
    {
        foreach ((array) $memory->get('facts_delivered') as $f) {
            if (str_starts_with((string) ($f['key'] ?? ''), 'kb:')) {
                return true;
            }
        }

        return false;
    }

    private static function planNombradoEn(string $texto, array $activePlans): ?int
    {
        foreach ($activePlans as $p) {
            $nombre = SalesAgentDecisionSchema::normalize((string) ($p['name'] ?? ''));
            if ($nombre !== '' && self::nombraPalabraCompleta($texto, $nombre)) {
                return (int) $p['id'];
            }
        }

        return null;
    }

    /** ¿Aparece ese nombre como palabra, y no dentro de otra? */
    private static function nombraPalabraCompleta(string $texto, string $nombre): bool
    {
        return preg_match('/(?<![a-z0-9])'.preg_quote($nombre, '/').'(?![a-z0-9])/u', $texto) === 1;
    }

    /** @param array<string,mixed> $resolution */
    private static function planDeLaReferencia(array $resolution, array $activePlans): ?int
    {
        $id = $resolution['plan_id'] ?? null;
        if ($id === null) {
            return null;
        }

        $ids = array_map(static fn (array $p) => (int) $p['id'], $activePlans);

        return in_array((int) $id, $ids, true) ? (int) $id : null;
    }

    /** ¿El borrador es sólo una pregunta, sin contar nada? */
    private static function soloPregunta(string $t): bool
    {
        // Sin interrogación no hay interrogatorio.
        if (! str_contains($t, '?')) {
            return false;
        }

        /*
         * Se quita SÓLO la oración interrogativa, no todo lo que va delante.
         *
         * Cortar hasta el `?` desde el punto anterior se llevaba por delante
         * la respuesta: en español la pregunta suele ir detrás de una coma, y
         * «Estamos en la Calle 10, ¿te queda cerca?» perdía la dirección y se
         * juzgaba como puro interrogatorio. Una guarda que descarta la
         * respuesta correcta reproduce el incidente que vino a impedir. La
         * coma y el punto y coma cortan igual que el punto.
         */
        $sinPreguntas = (string) preg_replace(
            [
                // La oración interrogativa ENTERA, de apertura a cierre. Hace
                // falta porque una sola pregunta con enumeración dentro
                // —«¿cuál es tu objetivo: bajar grasa, ganar músculo o
                // mejorar?»— dejaba la enumeración de residuo y el
                // interrogatorio pasaba por respuesta.
                '/¿[^?]*\?/u',
                // Y las que se escriben sin abrir, cortando por coma para no
                // llevarse la respuesta que va delante.
                '/[^.!?;,]*\?/u',
            ],
            '',
            $t,
        );

        /*
         * Y fuera las fórmulas de cortesía, que ocupan sitio sin informar de
         * nada. Sin esto, «gracias por escribirnos. Para orientarte mejor,»
         * sumaba caracteres suficientes para parecer una respuesta.
         */
        $sinRelleno = (string) preg_replace(
            '/\b(hola|buenas|buenos)\s*(dias|tardes|noches)?\b'
            .'|gracias por escribirnos|para (orientarte|ayudarte|entenderte|darte la mejor informacion)( mejor)?'
            .'|por ejemplo|con gusto|claro que si|claro|perfecto|listo/u',
            '',
            $sinPreguntas,
        );

        /*
         * El umbral es bajo a propósito. «Sí, tenemos parqueadero» son veintidós
         * caracteres y es una respuesta completa: pedir más descartaba
         * contestaciones cortas y correctas. Lo que se busca aquí no es
         * elocuencia, es que haya ALGO además de la pregunta.
         */
        return mb_strlen(trim((string) preg_replace('/[^a-z0-9]+/u', ' ', $sinRelleno))) < 15;
    }

    /** ¿Abre con un saludo de los que sólo se dan una vez? */
    private static function abreSaludando(string $t): bool
    {
        return preg_match('/^\s*[^.!?]{0,20}\b(buenos\s+dias|buenas\s+tardes|buenas\s+noches)\b/u', $t) === 1;
    }

    private static function primerPlanNombrado(string $t, array $activePlans): ?int
    {
        $mejor = null;
        $posicion = PHP_INT_MAX;

        foreach ($activePlans as $p) {
            $nombre = SalesAgentDecisionSchema::normalize((string) ($p['name'] ?? ''));
            if ($nombre === '') {
                continue;
            }
            if (! self::nombraPalabraCompleta($t, $nombre)) {
                continue;
            }
            $i = mb_strpos($t, $nombre);
            if ($i !== false && $i < $posicion) {
                $posicion = $i;
                $mejor = (int) $p['id'];
            }
        }

        return $mejor;
    }

    private static function nombraElPlan(string $t, int $planId, array $activePlans): bool
    {
        foreach ($activePlans as $p) {
            if ((int) $p['id'] !== $planId) {
                continue;
            }
            $nombre = SalesAgentDecisionSchema::normalize((string) ($p['name'] ?? ''));

            return $nombre !== '' && self::nombraPalabraCompleta($t, $nombre);
        }

        return false;
    }
}
