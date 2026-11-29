<?php

namespace Tests\Unit\Marketing\Ultron;

use App\Models\Plan;
use App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler;
use App\Services\Marketing\Ultron\UltronPlansOverview;
use App\Services\Marketing\Ultron\UltronRegenerationNotes as N;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

/**
 * «REGENERAR ANTES DE SUSTITUIR» · CORRECCIONES TRAS LAS REVISIONES · C8
 * (encargo `encargo-be-r6.md`): EL DOCUMENTO DE LOS TEXTOS FIJOS NUEVOS, que
 * aprueba el propietario (gate 4-H).
 *
 * `docs/ultron-studio/plans/informes-motores/a4-textos-regenerar.md` sale de
 * aquí, con las clases reales, y la prueba lo FIJA: si un texto cambia en el
 * código y no en el documento (o al revés), falla. Se regenera con
 * `A4_REGENERAR=escribir` (el mismo mecanismo que `a4-textos-usted.md`).
 *
 * Lleva, en este orden y para leerse de corrido, con una frase que dice cuándo
 * sale cada texto:
 *  1. las dos instrucciones del parche del motor (`T_PLANS_COMPOSER` y
 *     `T_PLANS_CRITIC`, del compilador);
 *  2. todas las notas de reescritura, cada una con su plantilla y un ejemplo ya
 *     rellena (el trato, la longitud, las seis de la lista, la del beneficio y
 *     las seis de la política);
 *  2 bis. las tres variantes con el presupuesto de la lista (22-11-2026: la
 *     falta de la lista, la mezclada o repetida y la longitud, con la lista y
 *     el tope), con los números del turno 2 de la prueba real;
 *  2 ter. las siete variantes con la lista del servidor (PT-17, puerta 2, L1;
 *     compilador 8: las seis de la lista y la longitud con la lista, que
 *     aprobó el propietario el 24-11-2026), con los números de la misma
 *     prueba con el tope de la lista (X = 75, N = 320, R = 245);
 *  3. el formato de la expansión de la lista, con tres ejemplos del catálogo de
 *     prueba («Nombre ($65.000 COP)», uno con duración y «1 día»), y la lista
 *     que compone Laravel con el compilador 8 (en la ranura y sin ella).
 *
 * Cada nota histórica está en el documento c8 y ninguna lleva llaves. Las
 * notas posteriores c9 (el cierre incompleto y, con la revisión `.8`, el
 * precio negado) se verifican aparte: no reescriben esta evidencia aprobada.
 * Pura: sin base de datos (los `Plan` son instancias en memoria),
 * sin config, sin reloj.
 */
class UltronRegenerarTextosFijosTest extends TestCase
{
    private const DOC = 'docs/ultron-studio/plans/informes-motores/a4-textos-regenerar.md';

    /**
     * Cuándo sale cada nota, y los parámetros del ejemplo. En el orden de la
     * tabla de `UltronRegenerationNotes` (el de la respuesta de `ai/check`).
     *
     * @return array<string, array{string, string, array<string,mixed>}> `código` o `código/detalle` → [título, cuándo sale, parámetros del ejemplo]
     */
    private static function notas(): array
    {
        return [
            'register_tuteo' => ['El trato de usted', 'Con el tono «profesional», cuando el borrador (ya expandido) tutea. Entre paréntesis van las marcas de tuteo que encontró el detector, de su lista cerrada y como mucho cinco.', ['MARCAS' => ['te', 'quieres']]],
            'length_over_cap' => ['La longitud', 'Con un tope publicado distinto del de la línea base, cuando el borrador expandido pasa del tope (cada marcador cuenta como el texto que lo sustituye). L es su medida, N el tope publicado y M lo que se le pide al redactor (el 80 % del tope, en decenas: 160 con 200).', ['L' => 241, 'N' => 200, 'M' => UltronPromptCompiler::composerTargetChars(200)]],
            'plans_overview/missing' => ['La lista: falta la lista', 'En un turno con la lista ofrecida (la persona pidió los planes o los precios en general) y sin herramientas, cuando el borrador no nombra al menos dos planes de la lista con sus marcadores. También si no lleva ninguno aunque nombre un plan a mano (el borrador típico del 18-11, «El Plan Valera cuesta {{PLAN_PRICE}}…»).', []],
            'plans_overview/mixed' => ['La lista: marcadores mezclados', 'Con la lista, cuando el borrador mezcla sus marcadores con PLAN_NAME, PLAN_PRICE o PLAN_DURATION, o repite uno.', []],
            'plans_overview/name_written' => ['La lista: el nombre escrito a mano', 'Con la lista y al menos uno de sus marcadores, cuando el borrador escribe además a mano el nombre de un plan de la lista.', []],
            'plans_overview/unknown_marker' => ['La lista: un marcador que no existe', 'Con la lista, cuando el borrador usa un marcador que no es de ella (PLAN_4 con tres planes, PLAN_0, PLAN_01, plan_1), haya o no herramientas en el turno. K es cuántos planes tiene la lista.', ['K' => 3]],
            'plans_overview/no_list' => ['La lista: un marcador sin lista', 'En un turno sin lista (no se ofreció, o es un turno de cobro), cuando el borrador usa PLAN_1, PLAN_2 o PLAN_3.', []],
            'plans_overview/price_written' => ['La lista: una cifra escrita', 'Con la lista, cuando el borrador escribe una cifra o un precio (los pone el backend).', []],
            'benefit_misattributed' => ['El beneficio de otro plan', 'Cuando una frase del borrador nombra un solo plan y le atribuye un beneficio que en el catálogo es de otro. PLAN es su marcador sin llaves si el borrador lo nombra con él, su nombre del catálogo si lo escribe a mano, o «ese plan» si el nombre queda vacío al sanearlo; BENEFICIO es el texto del catálogo, sin llaves ni saltos de línea y a 60 caracteres.', ['PLAN' => 'PLAN_1', 'BENEFICIO' => 'Entrenador personal dedicado']],
            'policy_greeting_sells' => ['La política: el saludo que vende', 'Cuando la persona solo saludó (modo recepción) y el borrador nombra planes, precios o pagos, o pregunta ya su objetivo.', []],
            'policy_active_goal_lost' => ['La política: la visita a medias', 'Cuando hay una visita de cortesía a medio concretar, la persona está dando sus datos y el borrador no la retoma (nombra un plan o una cifra).', []],
            'policy_wrong_first_plan' => ['La política: el primer plan equivocado', 'Cuando el turno tiene un plan obligatorio (commercial_turn_policy.required_plan_id) y el borrador nombra otro primero, o cuando nombra un plan que la persona rechazó (fuera de commercial_turn_policy.allowed_plan_ids). Las dos claves le llegan al redactor en commercial_turn_policy.', []],
            'policy_answer_without_fact' => ['La política: la información sin el dato', 'Cuando la persona pidió información del gimnasio y el borrador no copia ningún dato de knowledge_base (la dirección, el horario o los servicios).', []],
            'policy_general_info_only_discovery' => ['La política: solo preguntas', 'Cuando la persona pidió información (también el horario o el precio) y el borrador solo pregunta.', []],
            'policy_memory_turn_sells' => ['La política: la memoria que vende', 'Cuando la persona preguntó por algo ya acordado (su visita) y el borrador vende o pregunta su objetivo.', []],
        ];
    }

    /**
     * Las variantes con el presupuesto de la lista, en el orden de
     * `UltronRegenerationNotes::budgetEntries()`, con los números del turno 2
     * de la prueba real del 22-11 (X = 25 + 26 + 20 = 71; M = 160; R = 89; el
     * borrador 3 expandido medía 251).
     *
     * @return array<string, array{string, string, array<string,mixed>}>
     */
    private static function notasConPresupuesto(): array
    {
        return [
            'length_over_cap' => ['La longitud, con la lista', 'Con la lista y el tope, en lugar de la de la longitud de arriba: cuando el borrador expandido pasa del tope.', ['L' => 251, 'N' => 200, 'M' => 160, 'X' => 71, 'R' => 89]],
            'plans_overview/missing' => ['La lista: falta la lista, con el presupuesto', 'Con la lista y el tope, en lugar de «falta la lista» de arriba.', ['K' => 3, 'X' => 71, 'R' => 89, 'M' => 160]],
            'plans_overview/mixed' => ['La lista: marcador repetido o mezclado, con el presupuesto', 'Con la lista y el tope, en lugar de «marcadores mezclados» de arriba: el borrador repite un marcador de la lista o lo mezcla con PLAN_NAME, PLAN_PRICE o PLAN_DURATION.', ['K' => 3, 'X' => 71, 'R' => 89, 'M' => 160]],
        ];
    }

    /**
     * Las variantes con la lista del servidor (PT-17, puerta 2, L1), en el
     * orden de `UltronRegenerationNotes::serverEntries()`, con los números de
     * la prueba real con el tope de la lista (X = 25 + 2 + 26 + 2 + 20 = 75;
     * N = 320; R = 245; un mensaje de 339 con la lista).
     *
     * @return array<string, array{string, string, array<string,mixed>}>
     */
    private static function notasDelServidor(): array
    {
        return [
            'plans_overview/missing' => ['La lista del servidor: falta la lista', 'Con la lista del servidor, cuando el borrador cotiza un plan con PLAN_NAME, PLAN_PRICE o PLAN_DURATION en vez de dejar la lista, o cuando con los marcadores PLAN_1 a PLAN_3 no pone todos los de la lista.', ['X' => 75, 'N' => 320, 'R' => 245]],
            'plans_overview/mixed' => ['La lista del servidor: las dos formas mezcladas', 'Con la lista del servidor, cuando el borrador pone la ranura y además marcadores PLAN_, la repite, la junta con PLAN_NAME, PLAN_PRICE o PLAN_DURATION o la escribe sin sus dos llaves; cuando pone los marcadores PLAN_1 a PLAN_3 fuera de su orden o repetidos; o cuando, por lo demás bien, deja restos con forma de marcador (PLAN_1 sin llaves, una sola llave).', ['X' => 75, 'N' => 320, 'R' => 245]],
            'plans_overview/name_written' => ['La lista del servidor: el nombre escrito a mano', 'Con la lista del servidor, cuando el borrador escribe a mano el nombre de un plan de la lista (el backend ya lo pone en la lista, con su precio).', []],
            'plans_overview/unknown_marker' => ['La lista del servidor: un marcador que no existe', 'Con la lista del servidor, cuando el borrador escribe la ranura con otra caja (en minúsculas) o un PLAN_k que no es de la lista.', []],
            'plans_overview/no_list' => ['La lista del servidor: la ranura sin lista', 'Con el compilador 8, en un turno sin lista (no se ofreció, o es un turno de cobro), cuando el borrador usa la ranura, una variante suya o PLAN_1 a PLAN_3. En el commit, la ranura fuera de su turno es un marcador desconocido (422).', []],
            'plans_overview/price_written' => ['La lista del servidor: una cifra escrita', 'Con la lista del servidor, cuando el borrador escribe una cifra o un precio (los pone el backend en la lista).', []],
            'length_over_cap' => ['La longitud, con la lista del servidor', 'Con la lista del servidor, cuando el mensaje con la lista ya puesta pasa del tope de la lista del turno: pide acortar la prosa, nunca quitar planes. Si el último borrador sigue sin caber, sale la lista fija entera.', ['L' => 339, 'N' => 320, 'X' => 75, 'R' => 245]],
        ];
    }

    /** Del catálogo de prueba (el de producción del 18-11): uno de un mes, uno con duración y el de un día. */
    private const EJEMPLOS = [['Plan Valera', 65000, 30], ['Plan Semana', 45000, 7], ['PLAN DÍA', 10000, 1]];

    private static function constante(string $nombre): string
    {
        return (string) (new ReflectionClassConstant(UltronPromptCompiler::class, $nombre))->getValue();
    }

    private static function plan(string $nombre, float $precio, int $dias): Plan
    {
        return (new Plan)->forceFill(['name' => $nombre, 'price' => $precio, 'duration_days' => $dias]);
    }

    /** Eran una (el cierre incompleto); con la revisión `.8` de PT-17 son dos (el precio negado junto a la lista). */
    public function test_las_notas_posteriores_c9_se_verifican_sin_regenerar_el_documento_historico(): void
    {
        $historicas = array_keys(self::notas());
        $posteriores = array_values(array_filter(N::entries(), function (array $e) use ($historicas): bool {
            $key = $e[1] === null ? $e[0] : $e[0].'/'.$e[1];

            return ! in_array($key, $historicas, true);
        }));
        $literal = 'CIERRE INCOMPLETO: reescribe el mensaje completo y breve, respondiendo a la persona y conservando la lista oficial. Como mucho una pregunta completa, solo si aporta y cabe; si no, omitela antes de empezarla. No recortes, completes ni repares el borrador anterior.';
        $precio = 'PRECIO NEGADO: la lista ya muestra el precio de cada plan. No digas que no puedes darlo ni remitas a otro canal.';
        $this->assertSame([[N::INCOMPLETE_ENDING, null, [], $literal], [N::LISTED_PRICE_DENIED, null, [], $precio]], $posteriores);
        $this->assertSame('naturalness', N::issue(N::INCOMPLETE_ENDING));
        $this->assertSame($literal, N::note(N::INCOMPLETE_ENDING));
        $this->assertLessThanOrEqual(N::MAX_NOTES, mb_strlen($literal));
        $this->assertSame('relevance', N::issue(N::LISTED_PRICE_DENIED));
        $this->assertSame($precio, N::note(N::LISTED_PRICE_DENIED));
        $this->assertLessThanOrEqual(N::MAX_NOTES, mb_strlen($precio));
    }

    public function test_los_textos_fijos_de_regenerar_que_aprueba_el_propietario(): void
    {
        $notas = self::notas();

        // El documento fija exclusivamente el contrato aprobado c8. Las dos
        // entradas posteriores (el cierre incompleto y, con la revisión `.8`,
        // el precio negado) están enumeradas y verificadas en la prueba de arriba.
        $historicas = array_values(array_filter(N::entries(), fn (array $e): bool => ! in_array($e[0], [N::INCOMPLETE_ENDING, N::LISTED_PRICE_DENIED], true)));
        $claves = array_map(fn (array $e): string => $e[1] === null ? $e[0] : $e[0].'/'.$e[1], $historicas);
        $this->assertSame($claves, array_keys($notas), 'cada nota de UltronRegenerationNotes, en su orden');

        $md = "# A4 · «Regenerar antes de sustituir» · Los textos fijos nuevos (para aprobar)\n\n";
        $md .= 'Generado por `UltronRegenerarTextosFijosTest::test_los_textos_fijos_de_regenerar_que_aprueba_el_propietario` (no a mano), con las clases reales: ';
        $md .= '`UltronPromptCompiler` (las dos instrucciones del parche del motor), `UltronRegenerationNotes` (las notas de reescritura) y `UltronPlansOverview::item()` (la expansión de la lista). ';
        $md .= "Si un texto cambia en el código y no aquí, la prueba falla: se regenera con `A4_REGENERAR=escribir` y se vuelve a aprobar.\n\n";
        $md .= 'Todo esto existe solo con la versión del Studio aplicada; sin ella (Legacy) no sale ninguno de estos textos. ';
        $md .= 'Las instrucciones y las notas son para el modelo (sin tildes, como el resto de los prompts) y la persona no las lee; lo único que lee la persona es la expansión de la lista (§3). ';
        $md .= "Las notas no llevan nada de lo que escribió la persona: solo marcas de una lista cerrada, números y textos del catálogo saneados.\n\n";

        // 1. El parche del motor.
        $md .= "## 1. Las instrucciones del parche del motor\n\n";
        $md .= 'Salen en el paquete de prompts de toda versión del Studio que gobierna algún parámetro (con la línea base no hay parches y no salen), al final de los parches. ';
        // PT-17, puerta 2: con el compilador 8 la lista la compone Laravel (L1) y la guía lleva una sola cifra (L5).
        $md .= "Con el compilador 8 (PT-17, puerta 2) le dicen al redactor que la lista la escribe el backend: él pone la ranura LISTA_DE_PLANES entre dobles llaves donde va la lista, o nada y el backend la pone antes de su pregunta final; y al revisor, que esa lista no la juzga. La lista solo viene cuando la persona pide los planes o los precios en general.\n\n";
        // Compilador 6 (Enmienda A4-6): van al FINAL de cada prompt (tras su última línea); <L> lo pone el compilador con el tope publicado.
        $md .= "Desde el compilador 6 (Enmienda A4-6) van al final de cada prompt. En el del redactor, <L> = el tope publicado y nunca menos de 320 (la cifra con la que el servidor mide la respuesta con la lista): con un tope de 200, 320. Desde el compilador 8 es su única cifra.\n\n";
        foreach ([
            ['Al redactor (`T_PLANS_COMPOSER`)', 'en `composer` y en `composer_retry`, en la línea siguiente a la última de la base (`'.self::constante('A_FIN_COMPOSER').'…`): la última del prompt', self::constante('T_PLANS_COMPOSER')],
            ['Al revisor (`T_PLANS_CRITIC`)', 'en `critic` y en `critic_retry`, la última línea del prompt (tras `'.self::constante('A_FIN_CRITIC').'…` y la de abajo)', self::constante('T_PLANS_CRITIC')],
            ['Al revisor, lo que ya comprueba el backend (`T_PLANS_CRITIC_CHECKED`)', 'en `critic` y en `critic_retry`, en la línea siguiente a la última de la base (`'.self::constante('A_FIN_CRITIC').'…`), justo antes de la de arriba', self::constante('T_PLANS_CRITIC_CHECKED')],
        ] as [$titulo, $donde, $texto]) {
            $this->assertMatchesRegularExpression('/^[\x20-\x7E]+$/', $texto, 'ASCII imprimible, sin tildes ni llaves');
            $this->assertDoesNotMatchRegularExpression('/[{}]/', $texto);
            $md .= "### {$titulo}\n\n";
            $md .= "Va {$donde}.\n\n";
            $md .= "> {$texto}\n\n";
        }

        // 2. Las notas.
        $md .= "## 2. Las notas de reescritura\n\n";
        $md .= 'Las devuelve la comprobación del servidor (`ai/check`) cuando el borrador tiene un defecto que el modelo puede corregir reescribiendo, y n8n se las pasa al redactor en `critic_notes`, como ya hacía con las del revisor. ';
        $md .= 'Solo se pide la reescritura si queda presupuesto: como mucho dos reescrituras (tres borradores) y 25 s desde `decide`. ';
        $md .= 'Si hay varios defectos, van primero los cuatro de la forma (la lista, el trato, la longitud, el beneficio) y después los de la política, unidas por un espacio y cortadas a '.N::MAX_NOTES." caracteres por notas enteras. Si los intentos se agotan, sale el respaldo de siempre.\n\n";
        $md .= "Entre llaves, en la plantilla, lo que rellena el servidor; debajo, un ejemplo ya relleno.\n\n";
        $plantillas = [];
        foreach (N::entries() as [$code, $detail, , $plantilla]) {
            $plantillas[$detail === null ? $code : $code.'/'.$detail] = $plantilla;
        }
        $i = 0;
        foreach ($notas as $clave => [$titulo, $cuando, $params]) {
            [$code, $detail] = array_pad(explode('/', $clave, 2), 2, null);
            $ejemplo = N::note($code, $detail, $params);
            $this->assertDoesNotMatchRegularExpression('/[{}]/', $ejemplo, $clave);
            $md .= '### 2.'.(++$i).' '.$titulo.' (`'.$clave.'`, `'.N::issue($code, $detail)."`)\n\n";
            $md .= '**Cuándo sale:** '.mb_strtolower(mb_substr($cuando, 0, 1)).mb_substr($cuando, 1)."\n\n";
            if ($plantillas[$clave] !== $ejemplo) {
                $md .= "- **Plantilla:** «{$plantillas[$clave]}»\n";
            }
            $md .= "- **Texto** ({$this->medida($ejemplo)}): «{$ejemplo}»\n\n";
        }

        // 2 bis. Las variantes con el presupuesto de la lista (22-11-2026, corrección (1) del turno 2 de la tercera prueba real).
        $conPresupuesto = self::notasConPresupuesto();
        $claves = array_map(fn (array $e): string => $e[1] === null ? $e[0] : $e[0].'/'.$e[1], N::budgetEntries());
        $this->assertSame($claves, array_keys($conPresupuesto), 'cada variante con el presupuesto, en su orden');
        $md .= "## 2 bis. Con la lista y el tope: el esqueleto y el presupuesto\n\n";
        $md .= 'Con los marcadores (compilador 7 o anterior; con el 8, las de §2 ter), cuando el turno tiene la lista de planes Y un tope publicado, tres de las notas de arriba salen en esta variante en lugar de la suya: llevan, en palabras, cómo escribir la lista (una frase con los marcadores, cada uno una vez y con «para quién es» en su mención; si no caben, dos; una pregunta corta o ninguna) y cuánto ocupan los marcadores una vez expandidos. ';
        $md .= 'K es cuántos planes tiene la lista; X, lo que miden juntos sus marcadores ya expandidos (el servidor lo calcula con el catálogo de ese momento; el modelo nunca ve un precio); M, lo que se le pide al redactor; R = M − X, lo que le queda para todo lo demás. ';
        $md .= "Sin tope, o sin lista, salen las de arriba tal cual. El código y el `issue` son los de la nota de arriba. El ejemplo es el turno 2 de la prueba real del 22-11 (Plan Valera, Plan Mensual y Élite; tope 200).\n\n";
        $plantillas = [];
        foreach (N::budgetEntries() as [$code, $detail, , $plantilla]) {
            $plantillas[$detail === null ? $code : $code.'/'.$detail] = $plantilla;
        }
        $i = 0;
        foreach ($conPresupuesto as $clave => [$titulo, $cuando, $params]) {
            [$code, $detail] = array_pad(explode('/', $clave, 2), 2, null);
            $ejemplo = N::budgetNote($code, $detail, $params);
            $this->assertDoesNotMatchRegularExpression('/[{}]/', $ejemplo, $clave);
            $md .= '### 2 bis.'.(++$i).' '.$titulo.' (`'.$clave.'`, `'.N::issue($code, $detail)."`)\n\n";
            $md .= '**Cuándo sale:** '.mb_strtolower(mb_substr($cuando, 0, 1)).mb_substr($cuando, 1)."\n\n";
            $md .= "- **Plantilla:** «{$plantillas[$clave]}»\n";
            $md .= "- **Texto** ({$this->medida($ejemplo)}): «{$ejemplo}»\n\n";
        }

        // 2 ter. Con la lista del servidor (PT-17, puerta 2, L1; compilador 8).
        $delServidor = self::notasDelServidor();
        $claves = array_map(fn (array $e): string => $e[1] === null ? $e[0] : $e[0].'/'.$e[1], N::serverEntries());
        $this->assertSame($claves, array_keys($delServidor), 'cada variante con la lista del servidor, en su orden');
        $md .= "## 2 ter. Con la lista del servidor (compilador 8)\n\n";
        $md .= 'Con el compilador 8 la lista la compone Laravel (PT-17, puerta 2, L1): el redactor ya no ve marcadores de plan, y las seis notas de la lista y la de la longitud de un mensaje con la lista salen en esta variante en lugar de las de arriba, con el mismo código y el mismo `issue`. Hablan de la ranura LISTA_DE_PLANES (en palabras: una nota no lleva llaves). ';
        $md .= 'N es el tope de la lista del turno; X, lo que mide la lista que compone Laravel con el catálogo de ese momento (el modelo nunca ve un precio); R = N − X, lo que le queda a la prosa (nunca menos de 0); L, lo que mide el mensaje con la lista puesta. ';
        $md .= "El ejemplo es el de la prueba real del 22-11 (Plan Valera, Plan Mensual y Élite; tope 200, así que el de la lista es 320): X = 75 y R = 245.\n\n";
        $plantillas = [];
        foreach (N::serverEntries() as [$code, $detail, , $plantilla]) {
            $plantillas[$detail === null ? $code : $code.'/'.$detail] = $plantilla;
        }
        $i = 0;
        foreach ($delServidor as $clave => [$titulo, $cuando, $params]) {
            [$code, $detail] = array_pad(explode('/', $clave, 2), 2, null);
            $ejemplo = N::serverNote($code, $detail, $params);
            $this->assertDoesNotMatchRegularExpression('/[{}]/', $ejemplo, $clave);
            $md .= '### 2 ter.'.(++$i).' '.$titulo.' (`'.$clave.'`, `'.N::issue($code, $detail)."`)\n\n";
            $md .= '**Cuándo sale:** '.mb_strtolower(mb_substr($cuando, 0, 1)).mb_substr($cuando, 1)."\n\n";
            if ($plantillas[$clave] !== $ejemplo) {
                $md .= "- **Plantilla:** «{$plantillas[$clave]}»\n";
            }
            $md .= "- **Texto** ({$this->medida($ejemplo)}): «{$ejemplo}»\n\n";
        }

        // 3. La expansión de la lista.
        $md .= "## 3. La expansión de la lista (lo que lee la persona)\n\n";
        $md .= 'Cuando el borrador nombra los planes de la lista con sus marcadores (`{{PLAN_1}}` a `{{PLAN_3}}`), el commit sustituye cada uno por el nombre y el precio del plan leídos del catálogo en ese momento. ';
        $md .= 'Si el plan es de un mes (28 a 31 días), sin duración; si no, con la duración en las palabras de la lista fija («7 días», «tres meses», «un año»…) y «1 día» en singular. ';
        $md .= "El nombre sale sin llaves (si alguien escribe una en el CRM, no se convierte en un marcador), y si lo que sale tiene aún forma de marcador, no sale: va el último recurso de siempre.\n\n";
        foreach (self::EJEMPLOS as [$nombre, $precio, $dias]) {
            $md .= '- '.$dias.' '.($dias === 1 ? 'día' : 'días').': «'.UltronPlansOverview::item(self::plan($nombre, $precio, $dias))."»\n";
        }
        $borrador = 'Claro. Tenemos {{PLAN_1}}, {{PLAN_2}} y {{PLAN_3}}. ¿Cuál le interesa más?';
        $textos = [];
        foreach (self::EJEMPLOS as $k => [$nombre, $precio, $dias]) {
            $textos[$k + 1] = UltronPlansOverview::item(self::plan($nombre, $precio, $dias));
        }
        $expandido = UltronPlansOverview::expand($borrador, $textos, [1, 2, 3])['text'];
        $md .= "\nUn borrador entero, «{$borrador}», sale así ({$this->medida($expandido)}): «{$expandido}»\n";

        // Con el compilador 8: la lista que compone Laravel (PT-17, puerta 2, L1).
        $md .= "\nCon el compilador 8 la lista la compone Laravel: el borrador lleva la ranura `{{".UltronPlansOverview::SLOT.'}}` o nada, y el commit pone la lista ENTERA, con todos los planes de la lista firmada, en su orden y unidos por «'.UltronPlansOverview::SEPARATOR.'», con el nombre y el precio leídos del catálogo en ese momento. ';
        $md .= 'Va en la ranura o, sin ella, en una frase propia justo antes de la pregunta final (o al final), con el encabezado de la lista fija sin «Claro. »: «'.UltronPlansOverview::HEADER_ALL_MONTHLY.'», «'.UltronPlansOverview::HEADER_SOME_MONTHLY.'», «'.UltronPlansOverview::HEADER_ALL.'» o «'.UltronPlansOverview::HEADER_SOME.'». Las frases del modelo no se tocan. ';
        $md .= "Si un plan de la lista ya no se vende, no sale una lista a medias: sale la lista fija del catálogo de ese momento, entera.\n\n";
        $activos = array_map(fn (int $k): array => ['id' => $k, 'duration_days' => self::EJEMPLOS[$k - 1][2]], [1, 2, 3]);
        foreach (['Con la ranura' => 'Claro, con gusto. Estos son: {{'.UltronPlansOverview::SLOT.'}}. ¿Cuál le interesa más?', 'Sin ranura' => 'Claro, con gusto. ¿Cuál le interesa más?'] as $caso => $conLista) {
            $puesta = UltronPlansOverview::render($conLista, [1, 2, 3], $textos, $activos, true);
            $this->assertTrue($puesta['placed'], $caso);
            $md .= "- {$caso}, «{$conLista}» sale así ({$this->medida($puesta['text'])}): «{$puesta['text']}»\n";
        }

        $doc = dirname(__DIR__, 4).'/'.self::DOC;
        if (getenv('A4_REGENERAR') === 'escribir') {
            file_put_contents($doc, $md);
        }
        $this->assertFileExists($doc);
        $this->assertSame((string) file_get_contents($doc), $md, 'los textos cambiaron: regenerar con A4_REGENERAR=escribir y volver a aprobarlos');
    }

    private function medida(string $texto): string
    {
        return mb_strlen($texto).' caracteres';
    }
}
