<?php

namespace Tests\Unit\Marketing\Ultron;

use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\CommercialTurnPolicy as P;
use App\Services\Marketing\Ultron\UltronCommercialCatalog;
use App\Services\Marketing\Ultron\UltronDraftDefects as D;
use App\Services\Marketing\Ultron\UltronPlansOverview as O;
use App\Services\Marketing\Ultron\UltronRegenerationNotes as N;
use App\Services\Marketing\Ultron\UltronReplyFitter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * «REGENERAR ANTES DE SUSTITUIR» · OLA 1 · LOS DEFECTOS DE UN BORRADOR (plan
 * del arquitecto `plan-arquitecto-a4-regenerar.md` §4.1, paso 4, y §4.4).
 *
 * Dados el borrador sin expandir (con su intención y sus herramientas), el
 * expandido, el `sp` firmado, la lista `po`, el catálogo y el entrante: la
 * lista ORDENADA de defectos, uno por código, cada uno con su detalle, su
 * `issue` y su nota. El orden es el de §4.1: (a) la lista de planes, (b) el
 * tuteo, (c) la longitud y (d) el beneficio de otro plan. Sin versión del
 * Studio, ninguno. Pura: aún no la llama nadie (la usará la ola 4).
 *
 * OLA 4b (decisión L-3 del lead): `ofPolicy()` da, DESPUÉS de esos cuatro, las
 * seis reglas de política corregibles que `CommercialTurnPolicy::violations()`
 * marca sobre el texto que miraría el commit (con el recorte de la pregunta
 * final por el tope o por el registro con un bloque de Laravel, y el saludo
 * repetido recortado como hace el commit), en el orden de
 * `UltronRegenerationNotes::POLICY_CODES`. El saludo repetido no entra.
 */
class UltronDraftDefectsTest extends TestCase
{
    public function test_el_cierre_incompleto_se_aplica_solo_a_la_lista_explicita_c9_firmada(): void
    {
        $raw = '{{LISTA_DE_PLANES}} ¿Le gustaría que le ayude a ver,';
        $sp = self::SP + ['k' => 9];
        $this->assertNotNull(D::incompleteEnding($raw, $sp, [3, 4, 8]));
        foreach ([array_replace($sp, ['k' => 8]), array_replace($sp, ['k' => '9']), array_replace($sp, ['o' => 0]), array_replace($sp, ['m' => 'legacy'])] as $historical) {
            $this->assertNull(D::incompleteEnding($raw, $historical, [3, 4, 8]));
        }
        $this->assertNull(D::incompleteEnding($raw, $sp, []));
        $this->assertNull(D::incompleteEnding($raw, $sp, [3, 3]));
        $expanded = O::render($raw, [3, 4, 8], self::TEXTOS, self::catalogo(), true, true)['text'];
        $defects = D::of(['reply_draft' => $raw, 'intent' => SalesIntents::PRICING_QUESTION, 'tools_requested' => []], $expanded, $sp, [3, 4, 8], self::catalogo(), self::PANORAMA, self::TEXTOS);
        $this->assertSame([N::INCOMPLETE_ENDING], array_column($defects, 'code'));
        $this->assertSame('naturalness', $defects[0]['issue']);
        $this->assertFalse(D::isListFinal($raw, $sp, [3, 4, 8], self::catalogo(), $defects), 'Un fallo blando del critico no puede ignorar el defecto determinista');
        $this->assertSame($raw, '{{LISTA_DE_PLANES}} ¿Le gustaría que le ayude a ver,');
    }

    private const SP = ['m' => 'studio', 'r' => null, 'h' => 'x', 'v' => 'v', 'c' => 'c', 'e' => 'e', 's' => 1, 'n' => 200, 't' => 'profesional', 'o' => 1];

    /** @return list<array{id:int,name:string,duration_days:int,benefits:list<string>}> */
    private static function catalogo(): array
    {
        return [
            ['id' => 3, 'name' => 'Plan Valera', 'duration_days' => 30, 'benefits' => ['Acceso ilimitado al gimnasio']],
            ['id' => 4, 'name' => 'Plan Mensual', 'duration_days' => 30, 'benefits' => ['Clases grupales', 'Acceso ilimitado al gimnasio']],
            ['id' => 8, 'name' => 'Élite', 'duration_days' => 30, 'benefits' => ['Plan nutricional personalizado']],
        ];
    }

    private const TEXTOS = [3 => 'Plan Valera ($65.000 COP)', 4 => 'Plan Mensual ($80.000 COP)', 8 => 'Élite ($180.000 COP)'];

    private const PANORAMA = '¿Qué planes tienen y cuánto cuesta la mensualidad?';

    /** @return list<array{code:string,detail:?string,issue:string,note:string}> */
    private static function defectos(string $borrador, array $sp = self::SP, array $po = [3, 4, 8], string $entrante = self::PANORAMA, string $intent = SalesIntents::PRICING_QUESTION, array $tools = []): array
    {
        $expandido = O::expand($borrador, self::TEXTOS, $po)['text'];

        // Con los textos de la lista, como los pasa `ai/check` (22-11-2026: el presupuesto de las notas).
        return D::of(['reply_draft' => $borrador, 'intent' => $intent, 'tools_requested' => $tools], $expandido, $sp, $po, self::catalogo(), $entrante, array_intersect_key(self::TEXTOS, array_flip($po)));
    }

    /** @param list<array{code:string,detail:?string}> $d */
    private static function codigos(array $d): array
    {
        return array_map(fn (array $x) => $x['detail'] === null ? $x['code'] : $x['code'].'/'.$x['detail'], $d);
    }

    public function test_un_borrador_bueno_no_tiene_defectos(): void
    {
        $this->assertSame([], self::defectos('Claro. Tenemos {{PLAN_1}} y {{PLAN_2}}. ¿Cuál le interesa?'));
    }

    public function test_sin_version_del_studio_ninguno(): void
    {
        $malo = 'Tienes {{PLAN_1}}. '.str_repeat('Te cuento mucho más. ', 20);
        $this->assertSame([], self::defectos($malo, ['m' => 'legacy', 'r' => 'prompts_off']));
        $this->assertSame([], self::defectos($malo, []));
        $this->assertNotSame([], self::defectos($malo));
    }

    public function test_el_orden_de_los_cuatro(): void
    {
        $borrador = 'Te cuento: {{PLAN_1}} incluye clases grupales. '.str_repeat('Es una gran opción para empezar a entrenar. ', 5);
        $d = self::defectos($borrador);
        $this->assertSame(['plans_overview/missing', 'register_tuteo', 'length_over_cap', 'benefit_misattributed'], self::codigos($d));
        foreach ($d as $x) {
            $this->assertSame(N::issue($x['code'], $x['detail']), $x['issue']);
            $this->assertNotSame('', $x['note']);
            $this->assertStringNotContainsString('{{', $x['note']);
        }
    }

    public function test_la_lista_solo_cuando_hay_lista_sin_herramientas_y_se_pide_el_precio_o_faltan_planes(): void
    {
        $uno = 'Tenemos {{PLAN_1}}. ¿Le interesa?';
        $this->assertSame(['plans_overview/missing'], self::codigos(self::defectos($uno)));
        $this->assertSame([], self::codigos(self::defectos('Tenemos varios planes.', po: [])), 'sin lista no se pide');
        $this->assertSame([], self::codigos(self::defectos('Tenemos varios planes.', tools: ['app_links_send'])), 'con herramientas no se pide');

        // Sin pedir el precio y con dos planes nombrados (a mano, sin marcadores), no se mira la lista: como en el commit.
        $aMano = 'Tenemos el Plan Valera y el Plan Mensual. ¿Cuál le interesa?';
        $this->assertSame([], self::codigos(self::defectos($aMano, entrante: '¿Qué planes tienen?', intent: SalesIntents::GENERAL_INFO)));
        // Correcciones, C2 (I-2): sin ningún marcador de la lista, lo que falta es la lista (antes, `name_written`).
        $this->assertSame(['plans_overview/missing'], self::codigos(self::defectos($aMano)), 'pidiendo el precio, sí: falta la lista');
        $this->assertSame(['plans_overview/missing'], self::codigos(self::defectos('Tenemos varios planes.', entrante: '¿Qué planes tienen?', intent: SalesIntents::GENERAL_INFO)), 'menos de dos nombrados');
    }

    public function test_cada_detalle_de_la_lista_con_su_nota(): void
    {
        $casos = [
            O::MISSING => 'Tenemos {{PLAN_2}}.',
            O::MIXED => 'Tenemos {{PLAN_1}} y {{PLAN_2}} desde {{PLAN_PRICE}}.',
            O::NAME_WRITTEN => 'Tenemos el Plan Valera {{PLAN_1}} y {{PLAN_2}}.',
            O::UNKNOWN_MARKER => 'Tenemos {{PLAN_1}} y {{PLAN_4}}.',
            O::PRICE_WRITTEN => 'Tenemos {{PLAN_1}} y {{PLAN_2}} desde $50.000.',
        ];
        foreach ($casos as $detalle => $borrador) {
            $d = self::defectos($borrador);
            $this->assertSame('plans_overview/'.$detalle, self::codigos($d)[0] ?? null, $detalle);
            // 22-11-2026: con la lista y el tope, la que falta y la mezclada llevan el esqueleto y el presupuesto (71 de los tres; 160 − 71 = 89).
            $this->assertSame(match ($detalle) {
                O::MISSING, O::MIXED => N::budgetNote(N::PLANS_OVERVIEW, $detalle, ['K' => 3, 'X' => 71, 'R' => 89, 'M' => 160]),
                O::UNKNOWN_MARKER => N::note(N::PLANS_OVERVIEW, $detalle, ['K' => 3]),
                default => N::note(N::PLANS_OVERVIEW, $detalle),
            }, $d[0]['note'], $detalle);
        }
        $this->assertStringContainsString('solo tiene PLAN_1 a PLAN_2.', self::defectos('{{PLAN_1}} y {{PLAN_3}}', po: [3, 4])[0]['note'], 'K = count(po)');
    }

    /** Sin lista (no se ofreció o es un turno de cobro: quien llama pasa `po` vacía), un PLAN_k siempre es defecto, también con herramientas. */
    public function test_no_list(): void
    {
        foreach ([[], ['payment_link_send']] as $tools) {
            $d = self::defectos('Tenemos {{PLAN_1}} y {{PLAN_2}}.', po: [], tools: $tools, intent: SalesIntents::PAYMENT_LINK_REQUEST);
            $this->assertSame(['plans_overview/no_list'], self::codigos($d));
            $this->assertSame(N::note(N::PLANS_OVERVIEW, O::NO_LIST), $d[0]['note']);
        }
    }

    /**
     * DECISIÓN DEL LEAD (encargo de la ola 4; laguna de §4.1, paso 4a): un
     * `PLAN_k` que no es de la lista hace que el commit rechace el turno (422
     * `unknown_placeholder` → rendición) se pida o no el panorama, con
     * herramientas o sin ellas y aunque haya otros marcadores válidos. Es justo
     * el defecto que una reescritura arregla: la comprobación lo señala SIEMPRE.
     */
    public function test_un_marcador_que_no_es_de_la_lista_se_senala_siempre(): void
    {
        $borrador = 'Tenemos {{PLAN_1}}, {{PLAN_2}} y {{PLAN_4}}. ¿Cuál le interesa?';

        // Sin pedir el precio y con dos planes nombrados: la lista no se mira, el marcador sí.
        $d = self::defectos($borrador, entrante: '¿Qué planes tienen?', intent: SalesIntents::GENERAL_INFO);
        $this->assertSame(['plans_overview/unknown_marker'], self::codigos($d));
        $this->assertSame(N::note(N::PLANS_OVERVIEW, O::UNKNOWN_MARKER, ['K' => 3]), $d[0]['note']);
        $this->assertSame('relevance', $d[0]['issue']);

        // Con herramientas en el turno, igual.
        $this->assertSame(['plans_overview/unknown_marker'], self::codigos(self::defectos($borrador, tools: ['app_links_send'])));
        $this->assertSame(['plans_overview/unknown_marker'], self::codigos(self::defectos($borrador, entrante: '¿Qué planes tienen?', intent: SalesIntents::GENERAL_INFO, tools: ['staff_review'])));

        // Cualquier forma que no sea exactamente PLAN_1..n.
        foreach (['{{PLAN_0}}', '{{PLAN_01}}', '{{plan_1}}', '{{ PLAN_3 }}'] as $marcador) {
            $d = self::defectos('Tenemos {{PLAN_1}} y '.$marcador.'.', po: [3, 4], entrante: '¿Qué planes tienen?', intent: SalesIntents::GENERAL_INFO, tools: ['app_links_send']);
            $this->assertSame(['plans_overview/unknown_marker'], self::codigos($d), $marcador);
            $this->assertStringContainsString('solo tiene PLAN_1 a PLAN_2.', $d[0]['note'], $marcador);
        }

        // Fuera de la condición del panorama, lo demás de la lista sigue sin mirarse (como en el commit).
        $this->assertSame([], self::codigos(self::defectos('Tenemos {{PLAN_1}}.', tools: ['app_links_send'])), 'falta un plan: no es de esta regla');
        $this->assertSame([], self::codigos(self::defectos('Tenemos {{PLAN_1}} y {{PLAN_1}} con {{PLAN_PRICE}}.', tools: ['app_links_send'])), 'mezcla y repetido: tampoco');
    }

    public function test_el_tuteo_solo_con_profesional_y_sobre_el_expandido(): void
    {
        $tutea = 'Claro, te cuento: {{PLAN_1}} y {{PLAN_2}}. ¿Cuál quieres?';
        $d = self::defectos($tutea);
        $this->assertSame(['register_tuteo'], self::codigos($d));
        $this->assertSame(N::note(N::REGISTER_TUTEO, null, ['MARCAS' => ['te', 'quieres']]), $d[0]['note']);

        $this->assertSame([], self::defectos($tutea, ['t' => 'cercano'] + self::SP));
        $this->assertSame([], self::defectos($tutea, array_diff_key(self::SP, ['t' => 1])));
        $this->assertSame([], self::defectos($tutea, ['t' => 7] + self::SP), 'un tono que no es texto no se mira');
        $this->assertSame([], self::defectos('Usted escribió «¿tú qué me recomiendas?»: tenemos {{PLAN_1}} y {{PLAN_2}}. ¿Cuál le interesa?'), 'la cita de la persona no cuenta');
    }

    public function test_la_longitud_sobre_el_expandido_con_sus_numeros(): void
    {
        // 150 sin expandir; con los dos nombres y precios, más de 200.
        $borrador = 'Claro. Tenemos {{PLAN_1}} y {{PLAN_2}}. '.str_repeat('Le explico cada uno con calma. ', 4).'¿Cuál le interesa?';
        $expandido = O::expand($borrador, self::TEXTOS, [3, 4, 8])['text'];
        $this->assertLessThanOrEqual(200, mb_strlen($borrador));
        $this->assertGreaterThan(200, mb_strlen($expandido));

        $d = self::defectos($borrador);
        $this->assertSame(['length_over_cap'], self::codigos($d));
        // 22-11-2026: con la lista, la nota de la longitud lleva su presupuesto.
        $this->assertSame(N::budgetNote(N::LENGTH_OVER_CAP, null, ['L' => mb_strlen($expandido), 'N' => 200, 'M' => 160, 'X' => 71, 'R' => 89]), $d[0]['note']);

        $this->assertSame([], self::defectos($borrador, array_diff_key(self::SP, ['n' => 1])), 'sin tope firmado no se mide');
        $this->assertSame([], self::defectos($borrador, ['n' => 999] + self::SP), 'un tope fuera del rango del compilador no se mide');
        $this->assertSame(['length_over_cap'], self::codigos(self::defectos($borrador, ['n' => 160] + self::SP)));
    }

    public function test_el_beneficio_con_el_marcador_o_con_el_nombre(): void
    {
        $d = self::defectos('{{PLAN_1}} incluye clases grupales. También {{PLAN_2}}.');
        $this->assertSame(['benefit_misattributed'], self::codigos($d));
        $this->assertSame(N::note(N::BENEFIT_MISATTRIBUTED, null, ['PLAN' => 'PLAN_1', 'BENEFICIO' => 'Clases grupales']), $d[0]['note'], 'nombrado por su marcador: el marcador, sin llaves');

        $d = self::defectos('El Élite incluye clases grupales.', po: [], entrante: '¿El Élite tiene clases?', intent: SalesIntents::GENERAL_INFO);
        $this->assertSame(['benefit_misattributed'], self::codigos($d));
        $this->assertSame(N::note(N::BENEFIT_MISATTRIBUTED, null, ['PLAN' => 'Élite', 'BENEFICIO' => 'Clases grupales']), $d[0]['note'], 'nombrado a mano: el nombre del catálogo');
    }

    /**
     * C6 · R-8 de seguridad: una nota no tumba la puerta. Si el nombre del plan
     * queda vacío al sanearlo (solo llaves), la nota lo llama por su marcador
     * si el plan es de la lista y, si no, «ese plan».
     */
    public function test_un_nombre_que_queda_vacio_se_nombra_por_su_marcador_o_ese_plan(): void
    {
        $catalogo = self::catalogo();
        $catalogo[0]['name'] = '{{}}';
        $borrador = 'El {{}} incluye clases grupales.';

        $d = D::of(['reply_draft' => $borrador, 'intent' => SalesIntents::GENERAL_INFO, 'tools_requested' => []], $borrador, self::SP, [3, 4, 8], $catalogo, '¿Qué incluye?');
        $this->assertContains('benefit_misattributed', self::codigos($d));
        $this->assertSame(N::note(N::BENEFIT_MISATTRIBUTED, null, ['PLAN' => 'PLAN_1', 'BENEFICIO' => 'Clases grupales']), $d[array_search('benefit_misattributed', self::codigos($d), true)]['note'], 'de la lista: su marcador');

        // El mismo plan, en un turno sin lista: «ese plan».
        $d = D::of(['reply_draft' => $borrador, 'intent' => SalesIntents::GENERAL_INFO, 'tools_requested' => []], $borrador, self::SP, [], $catalogo, '¿Qué incluye?');
        $this->assertSame(['benefit_misattributed'], self::codigos($d));
        $this->assertSame(N::note(N::BENEFIT_MISATTRIBUTED, null, ['PLAN' => 'ese plan', 'BENEFICIO' => 'Clases grupales']), $d[0]['note'], 'fuera de la lista: «ese plan»');
    }

    /** C6 · R-8: y si la nota lanza de todos modos, el defecto va sin nota (la puerta no responde 500). */
    public function test_si_la_nota_lanza_el_defecto_va_sin_nota(): void
    {
        $defecto = new \ReflectionMethod(D::class, 'defecto');

        $d = $defecto->invoke(null, N::BENEFIT_MISATTRIBUTED, null, ['PLAN' => '{{}}', 'BENEFICIO' => '}}']);

        $this->assertSame(['code' => N::BENEFIT_MISATTRIBUTED, 'detail' => null, 'issue' => 'factuality', 'note' => ''], $d);
        $this->assertSame('', N::merge([$d['note']]), 'y la mezcla no la cuenta');
    }

    // ── Ola 4b · las reglas de política corregibles ─────────────────────────

    /** La política mínima de un turno: lo que lee `violations()`. */
    private static function politica(array $cambios = []): array
    {
        return array_replace([
            'greet_required' => true, 'answer_first' => false, 'required_plan_id' => null, 'forbidden_plan_ids' => [],
            'required_facts' => [], 'goal_takes_turn' => false, 'reception_mode' => false, 'memory_mode' => false,
        ], $cambios);
    }

    private const HECHOS = ['Lunes a viernes de 5:00 a. m. a 10:00 p. m. Sabados de 8:00 a. m. a 2:00 p. m.'];

    /** @return array<string, array{string, array<string,mixed>, list<string>}> */
    public static function reglas(): array
    {
        $hecho = ['answer_first' => true, 'required_facts' => ['gym_identity']];

        return [
            'saludo que vende' => ['¡Hola! Bienvenido a Iron Body. El Plan Mensual es el más pedido.', ['reception_mode' => true], [P::VIOLACION_SALUDO_COMERCIAL]],
            'saludo que recibe' => ['¡Hola! Bienvenido a Iron Body. ¿En qué le puedo ayudar?', ['reception_mode' => true], []],
            'visita a medias que vende' => ['Perfecto. Mientras tanto, el Plan Mensual le sirve para empezar.', ['goal_takes_turn' => true], [P::VIOLACION_OBJETIVO_PERDIDO]],
            'visita a medias que la retoma' => ['Perfecto. ¿A qué hora le queda bien venir?', ['goal_takes_turn' => true], []],
            'otro plan primero' => ['El Plan Valera y el Plan Mensual son de un mes.', ['required_plan_id' => 4], [P::VIOLACION_PLAN_EQUIVOCADO]],
            'el obligatorio primero' => ['El Plan Mensual y el Plan Valera son de un mes.', ['required_plan_id' => 4], []],
            'un plan rechazado' => ['Con el Plan Valera puede venir cuando quiera.', ['forbidden_plan_ids' => [3]], [P::VIOLACION_PLAN_EQUIVOCADO]],
            'sin el dato' => ['Con gusto le cuento: somos un gimnasio para entrenar a su ritmo. ¿Qué le gustaría saber?', $hecho, [P::VIOLACION_SIN_HECHO]],
            'con el dato' => ['Abrimos de lunes a viernes de 5:00 a. m. a 10:00 p. m. ¿Le gustaría venir?', $hecho, []],
            'solo pregunta' => ['¿Para qué día le gustaría saber el horario?', ['answer_first' => true], [P::VIOLACION_SOLO_DESCUBRIMIENTO]],
            'pregunta con respuesta' => ['Abrimos a las 5:00 a. m. ¿Le sirve?', ['answer_first' => true], []],
            'memoria que vende' => ['No veo una visita registrada todavía. Si quiere, le cuento sobre los planes.', ['memory_mode' => true, 'answer_first' => true], [P::VIOLACION_MEMORIA_VENDE]],
            'memoria que contesta' => ['No veo una visita registrada todavía. ¿Qué día le gustaría venir?', ['memory_mode' => true, 'answer_first' => true], []],
        ];
    }

    /** @param list<string> $esperadas */
    #[DataProvider('reglas')]
    public function test_cada_regla_de_la_politica_con_su_issue_y_su_nota(string $texto, array $politica, array $esperadas): void
    {
        $d = D::ofPolicy($texto, self::SP, self::politica($politica), self::catalogo(), self::HECHOS);

        $this->assertSame($esperadas, array_column($d, 'code'));
        $this->assertSame($esperadas, array_values(array_intersect(P::violations($texto, self::politica($politica), self::catalogo(), self::HECHOS, 'profesional'), $esperadas)), 'lo mismo que violations()');
        foreach ($d as $x) {
            $this->assertNull($x['detail']);
            $this->assertSame(N::issue($x['code']), $x['issue']);
            $this->assertSame(N::note($x['code']), $x['note']);
        }
    }

    public function test_la_politica_sin_version_del_studio_ninguna(): void
    {
        $vende = '¡Hola! Bienvenido. El Plan Mensual es el más pedido.';
        $this->assertNotSame([], D::ofPolicy($vende, self::SP, self::politica(['reception_mode' => true]), self::catalogo(), []));
        $this->assertSame([], D::ofPolicy($vende, ['m' => 'legacy', 'r' => 'prompts_off'], self::politica(['reception_mode' => true]), self::catalogo(), []));
        $this->assertSame([], D::ofPolicy($vende, [], self::politica(['reception_mode' => true]), self::catalogo(), []));
    }

    /** En el orden de `POLICY_CODES`, no en el de `violations()` (que pone la memoria antes que la visita). */
    public function test_el_orden_de_la_politica(): void
    {
        $politica = self::politica(['memory_mode' => true, 'answer_first' => true, 'goal_takes_turn' => true, 'forbidden_plan_ids' => [3]]);
        $d = D::ofPolicy('¿Le cuento del Plan Valera?', self::SP, $politica, self::catalogo(), []);

        $this->assertSame([P::VIOLACION_OBJETIVO_PERDIDO, P::VIOLACION_PLAN_EQUIVOCADO, P::VIOLACION_SOLO_DESCUBRIMIENTO, P::VIOLACION_MEMORIA_VENDE], array_column($d, 'code'));
        $this->assertSame(array_column($d, 'code'), array_values(array_intersect(N::POLICY_CODES, array_column($d, 'code'))), 'un subconjunto, en el orden de POLICY_CODES');
        $this->assertLessThanOrEqual(D::MAX_DEFECTS - 4, count($d), 'como mucho cuatro de política a la vez');
    }

    /**
     * El saludo repetido no es un código (lo arregla el commit recortando), y
     * las demás se miran sobre el texto recortado, como en el commit. Hoy el
     * recorte no cambia ninguna de las seis (ninguna mira la fórmula del
     * principio): quitarlo es una mutación equivalente (M1), y se hace igual
     * para que la paridad no dependa de eso si mañana una regla la mira.
     */
    public function test_el_saludo_repetido_se_recorta_como_en_el_commit(): void
    {
        $politica = self::politica(['greet_required' => false, 'answer_first' => true]);
        $texto = 'Buenas tardes. Abrimos de lunes a viernes de 5:00 a. m. a 10:00 p. m. ¿Le sirve?';
        $this->assertContains(P::VIOLACION_SALUDO_REPETIDO, P::violations($texto, $politica, self::catalogo(), [], 'profesional'));

        $this->assertSame([], D::ofPolicy($texto, self::SP, $politica, self::catalogo(), []));
        $this->assertSame([P::VIOLACION_SOLO_DESCUBRIMIENTO], array_column(D::ofPolicy('Buenas tardes. ¿Qué le gustaría saber?', self::SP, $politica, self::catalogo(), []), 'code'));
    }

    /**
     * El commit mira la política DESPUÉS de quitar la pregunta final a un
     * borrador que se pasa del tope (F1) o que tutea solo en ella con un bloque
     * de Laravel: la comprobación mira ese mismo texto.
     */
    public function test_mira_el_texto_que_miraria_el_commit_tras_sus_recortes(): void
    {
        $recepcion = self::politica(['reception_mode' => true]);
        $largo = 'Hola, muy buenas tardes. Bienvenido a Iron Body, qué gusto atenderle por aquí. Estamos para resolver cualquier duda que tenga sobre el gimnasio y para acompañarle desde el primer día, con calma. ¿Cuál es su objetivo?';
        $this->assertGreaterThan(200, UltronReplyFitter::measure($largo));
        $this->assertNotNull(UltronReplyFitter::draft($largo, 200), 'el commit lo recorta (F1)');

        $this->assertSame([], D::ofPolicy($largo, self::SP, $recepcion, self::catalogo(), []), 'con tope 200: la pregunta del objetivo no llega a la política');
        $this->assertSame([P::VIOLACION_SALUDO_COMERCIAL], array_column(D::ofPolicy($largo, ['n' => 480] + self::SP, $recepcion, self::catalogo(), []), 'code'), 'con 480 cabe entero y vende');

        // El registro: el tuteo SOLO en la pregunta final y un bloque de Laravel (los enlaces de la app) → el commit la quita.
        $corto = 'Hola, bienvenido a Iron Body, qué gusto atenderle. ¿Cuál es tu objetivo?';
        $this->assertSame([], D::ofPolicy($corto, self::SP, $recepcion, self::catalogo(), [], true), 'con el bloque: recortada');
        $this->assertSame([P::VIOLACION_SALUDO_COMERCIAL], array_column(D::ofPolicy($corto, self::SP, $recepcion, self::catalogo(), [], false), 'code'), 'sin bloque: el commit la descarta entera y la política la ve');
        $this->assertSame([P::VIOLACION_SALUDO_COMERCIAL], array_column(D::ofPolicy($corto, ['t' => 'cercano'] + self::SP, $recepcion, self::catalogo(), [], true), 'code'), 'sin «profesional» no hay recorte por registro');
    }

    public function test_el_entrante_con_datos_personales_no_sale_en_las_notas(): void
    {
        $entrante = 'Soy Ramiro Pérez, mi celular es 3001234567. ¿Qué planes tienen y cuánto valen?';
        $d = self::defectos('Hola Ramiro, te cuento: {{PLAN_1}}. '.str_repeat('Muy completo. ', 20), entrante: $entrante);
        $this->assertNotSame([], $d);
        foreach ($d as $x) {
            $this->assertStringNotContainsString('3001234567', $x['note']);
            $this->assertStringNotContainsString('Ramiro', $x['note']);
        }
    }

    // ── PT-17, revisión `.8` · el precio negado junto a la lista ────────────

    /** El `sp` firmado de un turno de lista c9 y lo que ocupa su lista: 75 de 320, quedan 245. */
    private const SP_C9 = self::SP + ['k' => 9];

    private const PRESUPUESTO_C9 = ['X' => 75, 'N' => 320, 'R' => 245];

    /** @return list<array{code:string,detail:?string,issue:string,note:string}> */
    private static function defectosC9(string $raw, array $sp = self::SP_C9, array $po = [3, 4, 8], string $entrante = self::PANORAMA): array
    {
        $expandido = O::render($raw, $po, self::TEXTOS, self::catalogo(), O::serverList($sp), O::requiresExplicitSlot($sp))['text'];

        return D::of(['reply_draft' => $raw, 'intent' => SalesIntents::PRICING_QUESTION, 'tools_requested' => []], $expandido, $sp, $po, self::catalogo(), $entrante, self::TEXTOS);
    }

    public function test_el_precio_negado_se_aplica_solo_a_la_lista_explicita_c9_firmada(): void
    {
        $raw = 'Estos son los planes: {{LISTA_DE_PLANES}}. Por políticas del gimnasio, no puedo compartir los precios exactos por este medio.';
        $cortado = '{{LISTA_DE_PLANES}} ¿Le gustaría que le ayude a ver,';
        $this->assertSame('price_withheld', D::listedPriceDenied($raw, self::SP_C9, [3, 4, 8]));
        $this->assertSame('price_redirected', D::listedPriceDenied('{{LISTA_DE_PLANES}}. Puede consultar los precios en la app.', self::SP_C9, [3, 4, 8]));
        $this->assertNull(D::listedPriceDenied('{{LISTA_DE_PLANES}}. Los precios varían según el plan.', self::SP_C9, [3, 4, 8]));

        // c8, un `k` que no es entero, sin la oferta firmada, Legacy, sin lista (o un turno de cobro) y una lista que no es la firmada.
        $fuera = [
            'c8' => [array_replace(self::SP_C9, ['k' => 8]), [3, 4, 8]],
            'k como texto' => [array_replace(self::SP_C9, ['k' => '9']), [3, 4, 8]],
            'sin la oferta' => [array_replace(self::SP_C9, ['o' => 0]), [3, 4, 8]],
            'Legacy' => [array_replace(self::SP_C9, ['m' => 'legacy']), [3, 4, 8]],
            'sin sp' => [[], [3, 4, 8]],
            'sin lista' => [self::SP_C9, []],
            'lista repetida' => [self::SP_C9, [3, 3]],
            'un solo plan' => [self::SP_C9, [3]],
        ];
        foreach ($fuera as $nombre => [$sp, $po]) {
            $this->assertNull(D::listedPriceDenied($raw, $sp, $po), $nombre);
            // EXACTAMENTE la condición del cierre incompleto: donde no aplica uno, tampoco el otro.
            $this->assertNull(D::incompleteEnding($cortado, $sp, $po), $nombre);
        }
        $this->assertNotNull(D::incompleteEnding($cortado, self::SP_C9, [3, 4, 8]));

        // En el recolector: un solo defecto, `relevance`, y como va solo, su nota con el presupuesto de la lista.
        $defects = self::defectosC9($raw);
        $this->assertSame([N::LISTED_PRICE_DENIED], array_column($defects, 'code'));
        $this->assertSame([null, 'relevance'], [$defects[0]['detail'], $defects[0]['issue']]);
        $this->assertSame(N::explicitListNote(N::LISTED_PRICE_DENIED, null, self::PRESUPUESTO_C9), $defects[0]['note']);
        $this->assertStringContainsString('PRECIO NEGADO: la lista ya muestra el precio de cada plan. No digas que no puedes darlo ni remitas a otro canal.', $defects[0]['note']);
        $this->assertStringContainsString('Limite 320; lista 75; prosa maximo 245/199 sin/con APP.', $defects[0]['note']);
        $this->assertFalse(D::isListFinal($raw, self::SP_C9, [3, 4, 8], self::catalogo(), $defects), 'Un fallo blando del critico no puede ignorar el defecto determinista');
        $this->assertSame('Estos son los planes: {{LISTA_DE_PLANES}}. Por políticas del gimnasio, no puedo compartir los precios exactos por este medio.', $raw, 'el original no se toca');

        // c8 y Legacy conservan sus reglas: el mismo borrador no trae este defecto (ni el del cierre).
        foreach (['c8' => array_replace(self::SP_C9, ['k' => 8]), 'sin la oferta' => array_replace(self::SP_C9, ['o' => 0]), 'Legacy' => ['m' => 'legacy', 'r' => 'prompts_off']] as $nombre => $sp) {
            foreach ([$raw, Pt17MedicionC97::BORRADORES[0]['texto']] as $texto) {
                $codigos = array_column(self::defectosC9($texto, $sp), 'code');
                $this->assertNotContains(N::LISTED_PRICE_DENIED, $codigos, $nombre);
                $this->assertNotContains(N::INCOMPLETE_ENDING, $codigos, $nombre);
            }
        }
        // Y con el mismo `sp` de c8, exactamente lo que daba antes de la revisión `.8`: el borrador con la ranura no tiene defectos.
        $this->assertSame([], self::defectosC9($raw, array_replace(self::SP_C9, ['k' => 8])));
    }

    /** El orden es estable y el del commit: primero el cierre, después el precio. Y las dos notas llegan enteras. */
    public function test_el_precio_negado_convive_con_el_cierre_incompleto_y_los_dos_motivos_llegan_al_redactor(): void
    {
        $raw = Pt17MedicionC97::BORRADORES[0]['texto'];
        $this->assertSame(['unterminated_sentence', 'price_withheld'], [D::incompleteEnding($raw, self::SP_C9, [3, 4, 8]), D::listedPriceDenied($raw, self::SP_C9, [3, 4, 8])]);

        $defects = self::defectosC9($raw);
        $this->assertSame([N::INCOMPLETE_ENDING, N::LISTED_PRICE_DENIED], array_column($defects, 'code'));
        $this->assertSame(['naturalness', 'relevance'], array_column($defects, 'issue'));
        // Acompañada, la del precio va con su motivo a secas: el sufijo ya lo lleva la del cierre.
        $this->assertSame(N::explicitListNote(N::INCOMPLETE_ENDING, null, self::PRESUPUESTO_C9), $defects[0]['note']);
        $this->assertSame(N::note(N::LISTED_PRICE_DENIED), $defects[1]['note']);
        $notas = N::merge(array_column($defects, 'note'));
        $this->assertSame($defects[0]['note'].' '.$defects[1]['note'], $notas, 'ninguna de las dos se queda fuera de la mezcla');
        $this->assertLessThanOrEqual(N::MAX_NOTES, mb_strlen($notas));
        // La nota del cierre es, byte a byte, la de la revisión `.7`: no gana ninguna frase.
        $this->assertStringStartsWith('CIERRE INCOMPLETO: reescribe entero sin reparar. {{LISTA_DE_PLANES}} una vez. Limite 320; lista 75;', $notas);
        $this->assertStringEndsWith(' PRECIO NEGADO: la lista ya muestra el precio de cada plan. No digas que no puedes darlo ni remitas a otro canal.', $notas);
        $this->assertSame(1, substr_count($notas, '{{LISTA_DE_PLANES}} una vez.'), 'el contrato de la ranura y el presupuesto, una sola vez');
        // Con el sufijo en las dos, la segunda se habría perdido entera: por eso no lo lleva.
        $conSufijo = [$defects[0]['note'], N::explicitListNote(N::LISTED_PRICE_DENIED, null, self::PRESUPUESTO_C9)];
        $this->assertSame($defects[0]['note'], N::merge($conSufijo));

        // Con cualquier otro defecto al lado, igual: el motivo a secas, y las dos notas caben.
        $tutea = 'Te cuento, estos son los planes: {{LISTA_DE_PLANES}}. No puedo compartir los precios por este medio.';
        $conTuteo = self::defectosC9($tutea);
        $this->assertSame([N::LISTED_PRICE_DENIED, N::REGISTER_TUTEO], array_column($conTuteo, 'code'));
        $this->assertSame(N::note(N::LISTED_PRICE_DENIED), $conTuteo[0]['note']);
        $this->assertSame($conTuteo[0]['note'].' '.$conTuteo[1]['note'], N::merge(array_column($conTuteo, 'note')));

        // Y detrás de la lista, si además falla la lista: lista, cierre, precio.
        $sinRanura = 'Por políticas del gimnasio, no puedo compartir los precios exactos por este medio, pero puede consultarlos en';
        $this->assertSame([N::PLANS_OVERVIEW, N::INCOMPLETE_ENDING, N::LISTED_PRICE_DENIED], array_column(self::defectosC9($sinRanura), 'code'));
    }

    /**
     * Revisión de la `.8` (M-2): acompañada, la nota del precio negado tiene
     * que caber con la más larga que existe, la del límite comercial
     * contradicho (346). Con el recolector real y un catálogo c9 con sus
     * límites: el borrador contradice la vigencia del primer plan Y niega el
     * precio. Con la nota anterior (174) eran 521 y la del precio se perdía.
     */
    public function test_el_motivo_del_precio_negado_llega_junto_a_la_nota_mas_larga_del_recolector(): void
    {
        $plan = static fn (array $access, array $replace = []): array => array_replace([
            'id' => 3, 'name' => 'Plan Valera', 'price' => 65000, 'duration_days' => 30,
            'benefits' => ['Acceso ilimitado al gimnasio', 'Zona de pesas'], 'benefits_available' => true,
            'access' => $access + ['mode' => 'entries', 'entries' => 15, 'days' => [], 'windows' => []],
            'access_source' => ['access_mode' => $access['mode'] ?? 'entries', 'entry_credits' => array_key_exists('entries', $access) ? $access['entries'] : 15, 'access_days' => [], 'access_windows' => []],
        ], $replace);
        $catalog = [
            $plan([]),
            $plan(['mode' => 'unlimited', 'entries' => null], ['id' => 4, 'name' => 'Plan Mensual', 'price' => 80000]),
            $plan(['mode' => 'unlimited', 'entries' => null], ['id' => 8, 'name' => 'Élite', 'price' => 180000]),
        ];
        $sp = self::SP_C9 + ['h' => str_repeat('b', 64)];
        $stamp = ['contract' => UltronCommercialCatalog::CONTRACT, 'hash' => str_repeat('a', 64)];
        $this->assertTrue(UltronCommercialCatalog::enabled($sp));
        $this->assertNotNull(UltronCommercialCatalog::readStamp($stamp));

        $raw = 'Estos son los planes: {{LISTA_DE_PLANES}}. El primero tiene vigencia de 60 días. No puedo compartir los precios por este medio.';
        $expandido = O::render($raw, [3, 4, 8], self::TEXTOS, $catalog, true, true)['text'];
        $defects = D::of(['reply_draft' => $raw, 'intent' => SalesIntents::PRICING_QUESTION, 'tools_requested' => []], $expandido, $sp, [3, 4, 8], $catalog, self::PANORAMA, self::TEXTOS, null, $stamp, null);

        $this->assertSame(['commercial_limit_conflict', N::LISTED_PRICE_DENIED], array_column($defects, 'code'));
        $this->assertSame(['factuality', 'relevance'], array_column($defects, 'issue'));
        $this->assertStringStartsWith('LIMITE COMERCIAL CONTRADICHO: ', $defects[0]['note']);
        $this->assertSame([346, 112], array_map(mb_strlen(...), array_column($defects, 'note')));
        $this->assertSame(N::note(N::LISTED_PRICE_DENIED), $defects[1]['note'], 'acompañada: el motivo a secas');
        $notas = N::merge(array_column($defects, 'note'));
        $this->assertSame($defects[0]['note'].' '.$defects[1]['note'], $notas, 'las dos llegan enteras al redactor');
        $this->assertSame(459, mb_strlen($notas));
        $this->assertLessThanOrEqual(N::MAX_NOTES, mb_strlen($notas));
        // Con la nota de antes de la revisión (174 caracteres), la del precio se caía de la mezcla.
        $this->assertGreaterThan(N::MAX_NOTES, 346 + 1 + 174);
    }

    /** Los 34 borradores reales de la medición de la `.7`, por el recolector de `ai/check`. */
    public function test_los_borradores_de_la_medicion_de_la_7_por_el_recolector(): void
    {
        $vistos = ['cortados que pasaron' => 0, 'niegan o remiten' => 0, 'limpios' => 0];
        foreach (Pt17MedicionC97::BORRADORES as $i => $b) {
            $control = in_array($b['caso'], [6, 12, 18, 24, 25], true);
            $esperados = array_values(array_filter([
                $b['cierre'] !== null ? N::INCOMPLETE_ENDING : null,
                $b['precio'] !== null ? N::LISTED_PRICE_DENIED : null,
            ]));
            $defects = self::defectosC9($b['texto'], entrante: $control ? Pt17MedicionC97::PREGUNTA_CONTROL : Pt17MedicionC97::PREGUNTA_PRINCIPAL);
            $this->assertSame($esperados, array_column($defects, 'code'), "índice {$i}, caso {$b['caso']}, borrador {$b['borrador']}");
            $this->assertLessThanOrEqual(N::MAX_NOTES, mb_strlen(implode(' ', array_column($defects, 'note'))), "índice {$i}: las notas caben enteras");
            // La revisión `.7` (los mismos tres motivos de cierre de antes, sin el precio) dio por bueno lo que la medición dice.
            if ($b['pass_en_la_7'] === true) {
                $this->assertNotSame('unclosed_question', $b['cierre'], "índice {$i}");
            }
            // c8: el mismo texto, sin ninguno de los dos.
            $this->assertSame([], array_values(array_intersect(array_column(self::defectosC9($b['texto'], array_replace(self::SP_C9, ['k' => 8])), 'code'), [N::INCOMPLETE_ENDING, N::LISTED_PRICE_DENIED])), "índice {$i} en c8");

            $vistos['cortados que pasaron'] += (int) ($b['pass_en_la_7'] === true && $b['cierre'] !== null);
            $vistos['niegan o remiten'] += (int) ($b['precio'] !== null);
            $vistos['limpios'] += (int) ($esperados === []);
        }
        $this->assertSame(['cortados que pasaron' => 7, 'niegan o remiten' => 26, 'limpios' => 8], $vistos);
    }
}
