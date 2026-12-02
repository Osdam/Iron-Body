<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingKnowledgeItem;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\CommercialPhaseMachine as P;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\UltronCommitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\HistoricalListTurn;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;

/**
 * IM-OC-1 (b) · CÓMO EMPEZAR, DICHO DE OTRA FORMA Y CON EL BORRADOR POR ENCIMA DEL TOPE (02-12-2026).
 *
 * Producción, canaria #991, turno 3 (acción #9350, 13:17 UTC; versión c9.8 `5c6acd6c`, paquete `863bc1f6`,
 * «profesional · 200»): «¿Cómo puedo inscribirme si es mi primera vez en Iron Body?». El revisor aprobó (0,95, tercer
 * intento), pero el borrador medía 237 con los enlaces de la app y no cupo en 200 tras dos reescrituras del servidor: la
 * política lo descartó (`policy_length_exceeded`) y salió la FICHA del gimnasio en lugar de cómo inscribirse.
 *
 * Por el `POST ai/commit` real, con la versión publicada en la canaria, en las DOS ramas que sustituyen un borrador de
 * `general_info`: la de la política (borrador por encima del tope, revisor a favor) y el respaldo (revisor en contra):
 *  1. la reproducción del turno 3: sale el proceso escrito y aprobado (`paymentPendingReply()`), de usted, dentro del tope,
 *     sin enlaces ni nada que no esté en ese texto;
 *  2. las formas de pedir inscribirse o empezar, con y sin tildes, signos y mayúsculas;
 *  3. lo que NO es pedir empezar —precios, horarios, pagos, planes, negaciones, «iniciar sesión»— no recibe ese texto;
 *  4. el camino normal no cambia (el borrador que cabe sale tal cual) y Legacy tampoco.
 */
class ImOc1InscripcionRespaldoTest extends TestCase
{
    use HistoricalListTurn;
    use PromptPublications;
    use RefreshDatabase;

    private const SECRET = 'test-internal-secret';

    private const VERSION = 'c0000000-0000-4000-8000-0000000000f6';

    private const CATALOGO = [
        [25, 'PLAN DÍA', 10000, 1], [2, 'Plan Semana', 45000, 7], [3, 'Plan Valera', 65000, 30], [4, 'Plan Mensual', 80000, 30],
        [5, 'Trimestre', 210000, 90], [8, 'Élite', 180000, 30],
    ];

    /** El entrante real del turno 3. */
    private const TURNO_3 = '¿Cómo puedo inscribirme si es mi primera vez en Iron Body?';

    /** El borrador real del turno 3 (`policy_discarded_draft`), con el marcador de la app que Laravel expande. */
    private const BORRADOR_TURNO_3 = 'Le explico: para inscribirse siendo principiante, descargue la app Iron Body Workout, cree su cuenta y firme el contrato digital. Puede pagar desde la app o en el gimnasio. ¿Le envío los enlaces para la app? {{APP_LINKS}}';

    /** El veredicto del revisor del turno 3: a favor, al tercer intento. */
    private const REVISOR_A_FAVOR = ['verdict' => 'pass', 'attempt' => 3, 'score' => 0.95, 'issues' => [], 'hard_fail' => null];

    /** Un rechazo que no es solo de estilo: va al respaldo (`safeFallback()`). */
    private const REVISOR_EN_CONTRA = ['verdict' => 'fail', 'attempt' => 3, 'score' => 0.4, 'issues' => ['factuality'], 'notes' => 'Dato no comprobado.', 'hard_fail' => null];

    /** Un borrador que no cabe en 200 ni quitando la pregunta final. */
    private const BORRADOR_LARGO = 'Con gusto le explico todo el proceso para que pueda empezar con total tranquilidad y sin ninguna complicación en nuestras instalaciones de Iron Body Neiva, donde le acompañamos desde el primer día de entrenamiento con el equipo. ¿Le cuento más?';

    /** El proceso escrito y aprobado (`paymentPendingReply()`), de usted y ajustado al tope de 200. */
    private const PROCESO = 'El pago lo hace usted mismo desde la app Iron Body Workout: crea su cuenta con su documento y ahí paga con Nequi, PSE, tarjeta o Daviplata. ¿Quiere que le pase la app para descargarla?';

    /** La ficha del gimnasio que salió en el turno 3. */
    private const FICHA = 'Con gusto le cuento. Iron Body Neiva es un centro de acondicionamiento físico en Neiva. ¿Qué le cuento más a fondo: los planes, las clases o cómo empezar?';

    /** Las consultas del encargo (02-12-2026) y la del turno 3. */
    private const INSCRIPCION = [
        '¿Cómo puedo inscribirme?',
        '¿Cómo me inscribo?',
        '¿Cómo puedo empezar?',
        '¿Cómo hago para iniciar?',
        'Quiero registrarme.',
        'Quiero comenzar a entrenar.',
        '¿Cuáles son los pasos para inscribirme?',
        self::TURNO_3,
    ];

    /** Las mismas, con tildes, signos, mayúsculas y espacios distintos, y otras formas de decirlo. */
    private const VARIANTES = [
        'como puedo inscribirme',
        'COMO PUEDO EMPEZAR??',
        '¿¿Cómo puedo inscribirme??',
        'cómo me inscribo',
        'CÓMO HAGO PARA INICIAR',
        'quiero registrarme!!!',
        'Quiero   comenzar   a entrenar',
        'cuales son los pasos para inscribirme',
        'Hola, ¿cómo puedo empezar a entrenar con ustedes?',
        '¿Cómo hago para registrarme?',
        'Me gustaría inscribirme.',
        'Quisiera empezar el lunes.',
        '¿Cómo podría inscribirme?',
        'Necesito inscribirme',
        '¿Cómo me registro?',
        '¿Cómo me afilio?',
        '¿Qué necesito para inscribirme?',
        '¿Cuál es el proceso de inscripción?',
        '¿Dónde me inscribo?',
        '¿Puedo inscribirme hoy?',
        'Quisiera saber cómo inscribirme',
        'Quiero hacer la inscripción',
        '¿Cómo hago para ser socio?',
        'Hola buenas, para inscribirme qué hago?',
        'Quiero inscribirme en uno de sus planes',
        'No tengo experiencia, ¿cómo puedo empezar?',
    ];

    /** Lo que no es pedir empezar, aunque nombre la inscripción o empezar. */
    private const NO_ES_INSCRIPCION = [
        // precios
        '¿Cuánto cuesta inscribirme?',
        '¿Cuánto vale la inscripción?',
        'Quiero inscribirme, ¿cuánto vale?',
        '¿Tiene costo la inscripción?',
        'Quiero empezar, ¿cuál es el valor?',
        'Quiero empezar, ¿cuál es la mensualidad?',
        'Quiero inscribirme, ¿hay promoción?',
        // horarios
        '¿A qué hora puedo empezar a entrenar?',
        '¿Qué horarios tienen?',
        'Quiero empezar, ¿qué horario tienen?',
        '¿Hasta qué hora abren?',
        'Quiero empezar, ¿atienden los festivos?',
        'Quiero arrancar a las 6 am',
        // pagos
        '¿Cómo puedo pagar?',
        '¿Puedo pagar con Nequi?',
        '¿Cómo hago para registrar mi pago?',
        '¿Ya quedó registrado mi pago?',
        'Quiero pagar la mensualidad.',
        '¿Cómo puedo empezar a pagar en cuotas?',
        '¿Qué tengo que hacer? Me registré y la app no me deja pagar',
        // planes
        '¿Qué planes tienen?',
        '¿Cuál plan me recomienda para empezar?',
        'Quiero empezar, ¿qué plan me recomienda?',
        // negaciones, otros trámites, la app, una lesión, una clase, una persona
        'No quiero inscribirme todavía.',
        'Ya no quiero empezar.',
        'Quiero cancelar mi inscripción.',
        'Quiero iniciar el proceso de cancelación',
        'Quiero iniciar un reclamo',
        '¿Cómo puedo iniciar sesión en la app?',
        'Quiero iniciar mi sesión',
        'Quiero empezar a entrenar pero tengo una lesión en la rodilla',
        'Quiero unirme al grupo de WhatsApp',
        '¿Qué rutina me recomiendan para empezar?',
        'Quiero inscribirme, pásame con un asesor',
        'Quiero inscribirme, ¿me comunica con un asesor?',
    ];

    /**
     * La regla estricta (`HOW_TO_START`) con otra cosa en el mensaje. En la rama de la política, donde hasta ahora salía
     * siempre la ficha, no reciben el proceso. En el respaldo quedan como en producción (ver `test_4c`).
     */
    private const REGLA_ESTRICTA_CON_OTRA_COSA = [
        '¿Cómo hago para cancelar mi inscripción?',
        '¿Cómo hago para iniciar sesión en la app?',
        '¿Cómo hago para empezar? ¿Qué horario tienen?',
        'Ya me inscribí, ¿cómo hago para entrar?',
        '¿Cómo me inscribo a la clase de spinning?',
        '¿Cómo hago para cambiar la fecha de inicio de mi plan?',
    ];

    /**
     * Inscripciones legítimas por la regla estricta que producción (`fb653e44`) ya contesta con el proceso cuando el
     * revisor rechaza el borrador, aunque nombren WhatsApp, un grupo, clases, una hora, un día, una promoción, un código
     * o algo que ya se hizo (cierre de la revisión, B-1). No pueden cambiar.
     */
    private const REGLA_ESTRICTA_COMO_HOY = [
        '¿Cómo me inscribo por WhatsApp?',
        '¿Cómo hago para inscribirme por aquí por WhatsApp?',
        '¿Cuáles son los pasos para inscribirme? Ya me registré en la app',
        '¿Qué tengo que hacer para inscribirme? Ya me inscribí en la app y no sé cómo pagar',
        '¿Cómo me inscribo? Somos un grupo de amigos',
        '¿Cómo hago para inscribirme? Me interesan las clases de rumba',
        '¿Cómo empiezo? Puedo ir a las 6 am',
        '¿Cómo hago para empezar el sábado?',
        '¿Cómo me inscribo? Vi la promoción en Instagram',
        '¿Cómo me inscribo? Tengo un código de referido',
        '¿Qué debo hacer para inscribirme? Trabajo hasta las 6 pm',
        '¿Cómo hago para iniciar? Me retiré de otro gimnasio',
    ];

    private MarketingConversation $conversation;

    private int $mundo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-02 13:17:00', 'UTC'));
        config()->set('marketing.ultron.enabled', true);
        config()->set('automation.internal_secret', self::SECRET);
        config()->set('meta.enabled', false);
        config()->set('marketing.ai.enabled', true);
        config()->set('marketing.ai.driver', 'fake');
        config()->set('marketing.inbound.auto_analyze', false);
        config()->set('marketing.ultron.payment_links_enabled', false);
        config()->set('marketing.ultron.studio_config', 'canary');
        config()->set('marketing.ultron.studio_prompts', 'canary');
        config()->set('automation.rate_limits.marketing_ai', 100000);
        Http::fake();
        foreach (self::CATALOGO as $i => [$id, $nombre, $precio, $dias]) {
            (new Plan)->forceFill([
                'id' => $id, 'name' => $nombre, 'price' => $precio, 'duration_days' => $dias,
                'active' => true, 'sellable' => true, 'sort_order' => $i + 1, 'is_recommended' => false,
                'benefits' => json_encode(['Acceso total al gimnasio']),
            ])->save();
        }
        MarketingKnowledgeItem::create([
            'category' => 'business_identity', 'key' => 'business.identity', 'title' => 'Quiénes somos',
            'content' => 'Iron Body Neiva es un centro de acondicionamiento físico en Neiva.',
            'is_active' => true, 'origin' => MarketingKnowledgeItem::ORIGIN_HUMAN_PANEL, 'review_status' => MarketingKnowledgeItem::REVIEW_APPROVED,
        ]);
        $this->nuevaConversacion();
        $this->publicaEntrada('ultron-engine-config/2', self::parteV2(self::VERSION, ['persona.tone' => 'profesional', 'persona.maxChars' => 200]), null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── 1 · El turno 3 de la canaria #991 ─────────────────────────────────────

    public function test_1_reproduccion_del_turno_3_sale_el_proceso_escrito_no_la_ficha(): void
    {
        [$m, $token] = $this->turno(self::TURNO_3, true);
        $this->commit($m, $token, self::BORRADOR_TURNO_3, self::REVISOR_A_FAVOR, tools: ['app_links_send'])->assertOk();

        $fila = $this->ultimaAccion();
        $sale = (string) $this->ultimoSaliente()?->body;
        $traza = json_encode(['sale' => $sale, 'policy_violations' => $fila->metadata['policy_violations'] ?? null, 'length' => $fila->metadata['length'] ?? null], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        // Como en producción: el revisor a favor, el borrador por encima del tope con los enlaces, la política lo descarta.
        $this->assertContains(UltronCommitService::VIOLACION_LONGITUD, (array) ($fila->metadata['policy_violations'] ?? []), $traza);
        $this->assertGreaterThan(200, (int) ($fila->metadata['length']['from'] ?? 0), $traza);
        $this->assertSame('replaced', $fila->metadata['length']['action'] ?? null, $traza);
        // Y lo que sale es cómo inscribirse, no la ficha.
        $this->assertSame(self::PROCESO, $sale, $traza);
        $this->assertProcesoLimpio($sale, 'turno 3');
    }

    // ── 2 · Las formas de pedir inscribirse o empezar ─────────────────────────

    public function test_2_las_consultas_de_inscripcion_con_el_borrador_por_encima_del_tope(): void
    {
        $this->assertCadaUnaRecibeElProceso(self::INSCRIPCION, self::BORRADOR_LARGO, self::REVISOR_A_FAVOR, 'política');
    }

    public function test_2b_las_consultas_de_inscripcion_con_el_revisor_en_contra(): void
    {
        $this->assertCadaUnaRecibeElProceso(self::INSCRIPCION, 'Para empezar solo tiene que venir al gimnasio. ¿Le cuento más?', self::REVISOR_EN_CONTRA, 'respaldo');
    }

    public function test_2c_tildes_signos_mayusculas_y_otras_formas_en_las_dos_ramas(): void
    {
        $this->assertCadaUnaRecibeElProceso(self::VARIANTES, self::BORRADOR_LARGO, self::REVISOR_A_FAVOR, 'política');
        $this->assertCadaUnaRecibeElProceso(self::VARIANTES, 'Para empezar solo tiene que venir al gimnasio. ¿Le cuento más?', self::REVISOR_EN_CONTRA, 'respaldo');
    }

    // ── 3 · Lo que no es pedir empezar ────────────────────────────────────────

    public function test_3_precios_horarios_pagos_planes_y_negaciones_no_reciben_el_proceso(): void
    {
        foreach (['política' => [self::BORRADOR_LARGO, self::REVISOR_A_FAVOR], 'respaldo' => ['Con gusto le cuento de todo. ¿Quiere saber algo más?', self::REVISOR_EN_CONTRA]] as $rama => [$borrador, $revisor]) {
            foreach (self::NO_ES_INSCRIPCION as $entrante) {
                $this->nuevaConversacion();
                [$m, $token] = $this->turno($entrante, true);
                $this->commit($m, $token, $borrador, $revisor)->assertOk();

                $sale = (string) $this->ultimoSaliente()?->body;
                $this->assertStringNotContainsString('El pago lo hace', $sale, "{$rama} · «{$entrante}»: no es pedir empezar\n{$sale}");
                $this->assertLessThanOrEqual(200, mb_strlen($sale), "{$rama} · «{$entrante}»: dentro del tope");
            }
        }
    }

    /**
     * Quien nombra un plan vendible tiene su respaldo (IM-OC-1 (a)): el dato de ese plan con el revisor en contra; la
     * ficha en la rama de la política, que no lo usa. Como hoy: la forma nueva no le quita el turno.
     */
    public function test_3b_un_plan_nombrado_sigue_como_hoy(): void
    {
        foreach (['Quiero inscribirme en el Élite', 'Me gustaría inscribirme en el Trimestre'] as $entrante) {
            $this->nuevaConversacion();
            [$m, $token] = $this->turno($entrante, true);
            $this->commit($m, $token, 'Con gusto le cuento de todo. ¿Quiere saber algo más?', self::REVISOR_EN_CONTRA)->assertOk();
            $sale = (string) $this->ultimoSaliente()?->body;
            $this->assertStringNotContainsString('El pago lo hace', $sale, "respaldo · «{$entrante}»\n{$sale}");
            $this->assertMatchesRegularExpression('/\$(180|210)\.000/', $sale, "respaldo · «{$entrante}»: el dato del plan, como hoy\n{$sale}");

            $this->nuevaConversacion();
            [$m, $token] = $this->turno($entrante, true);
            $this->commit($m, $token, self::BORRADOR_LARGO, self::REVISOR_A_FAVOR)->assertOk();
            $this->assertSame(self::FICHA, $this->ultimoSaliente()?->body, "política · «{$entrante}»: la ficha, como hoy");
        }
    }

    /**
     * Quien pide INFORMACIÓN para inscribirse: con el revisor en contra, el proceso. En la rama de la política, la regla
     * de «pidió información y no recibió un hecho» (`policy_answer_without_fact`) sigue pisando cualquier sustituto con
     * la ficha, que lleva los hechos del CRM, como hoy: esta corrección no cambia el orden de esa rama.
     */
    public function test_3c_pedir_informacion_para_inscribirse_y_la_regla_del_hecho(): void
    {
        $entrante = 'Necesito información para inscribirme';
        [$m, $token] = $this->turno($entrante, true);
        $this->commit($m, $token, 'Para empezar solo tiene que venir al gimnasio. ¿Le cuento más?', self::REVISOR_EN_CONTRA)->assertOk();
        $this->assertSame(self::PROCESO, $this->ultimoSaliente()?->body, 'respaldo: el proceso');

        $this->nuevaConversacion();
        [$m, $token] = $this->turno($entrante, true);
        $this->commit($m, $token, self::BORRADOR_LARGO, self::REVISOR_A_FAVOR)->assertOk();
        $this->assertContains('policy_answer_without_fact', (array) ($this->ultimaAccion()->metadata['policy_violations'] ?? []));
        $this->assertSame(self::FICHA, $this->ultimoSaliente()?->body, 'política: la regla del hecho manda, como hoy');
    }

    // ── 4 · Lo que no cambia ──────────────────────────────────────────────────

    public function test_4_el_borrador_que_cabe_sale_tal_cual_el_respaldo_no_le_quita_el_turno_al_modelo(): void
    {
        $borrador = 'Para inscribirse descargue la app Iron Body Workout, cree su cuenta y pague desde ahí o en el gimnasio. ¿Le envío los enlaces?';
        foreach (['¿Cómo puedo inscribirme?', 'Quiero registrarme.'] as $entrante) {
            $this->nuevaConversacion();
            [$m, $token] = $this->turno($entrante, true);
            $this->commit($m, $token, $borrador, ['verdict' => 'pass', 'attempt' => 1, 'score' => 0.9, 'issues' => [], 'hard_fail' => null])->assertOk();

            $this->assertSame($borrador, $this->ultimoSaliente()?->body, "«{$entrante}»: sale el borrador del modelo");
            $this->assertArrayNotHasKey('policy_violations', $this->ultimaAccion()->metadata, $entrante);
        }
    }

    public function test_3d_la_regla_estricta_con_otra_cosa_no_recibe_el_proceso_en_la_rama_de_la_politica(): void
    {
        foreach (self::REGLA_ESTRICTA_CON_OTRA_COSA as $entrante) {
            $this->nuevaConversacion();
            [$m, $token] = $this->turno($entrante, true);
            $this->commit($m, $token, self::BORRADOR_LARGO, self::REVISOR_A_FAVOR)->assertOk();

            $sale = (string) $this->ultimoSaliente()?->body;
            $this->assertStringNotContainsString('El pago lo hace', $sale, "política · «{$entrante}»\n{$sale}");
            $this->assertLessThanOrEqual(200, mb_strlen($sale), "política · «{$entrante}»: dentro del tope");
        }
    }

    public function test_4c_la_regla_estricta_en_el_respaldo_contesta_como_hoy(): void
    {
        $this->assertCadaUnaRecibeElProceso(self::REGLA_ESTRICTA_COMO_HOY, 'Para empezar solo tiene que venir al gimnasio. ¿Le cuento más?', self::REVISOR_EN_CONTRA, 'respaldo');
    }

    public function test_4b_en_legacy_sigue_la_ficha_como_hoy(): void
    {
        foreach (['¿Cómo puedo inscribirme?', 'Quiero registrarme.', '¿Cómo me inscribo?'] as $entrante) {
            $this->nuevaConversacion();
            [$m, $token] = $this->turno($entrante, false);
            $this->commit($m, $token, 'Con gusto te cuento de todo. ¿Quieres saber algo más?', self::REVISOR_EN_CONTRA)->assertOk();

            $sale = (string) $this->ultimoSaliente()?->body;
            $this->assertStringStartsWith('Con gusto te cuento.', $sale, "«{$entrante}» en Legacy: la ficha, como hoy");
            $this->assertStringNotContainsString('El pago lo hace', $sale, $entrante);
        }
    }

    // ── Andamio ─────────────────────────────────────────────────────────────

    /**
     * Cada entrante, en su conversación: sale el proceso. Se recorren TODOS antes de fallar, para que el rojo diga
     * cuáles no lo recibieron (y qué salió en su lugar), no solo el primero.
     *
     * @param  list<string>  $entrantes
     */
    private function assertCadaUnaRecibeElProceso(array $entrantes, string $borrador, array $revisor, string $rama): void
    {
        $fallan = [];
        foreach ($entrantes as $entrante) {
            $this->nuevaConversacion();
            [$m, $token] = $this->turno($entrante, true);
            $this->commit($m, $token, $borrador, $revisor)->assertOk();

            $sale = (string) $this->ultimoSaliente()?->body;
            if ($sale !== self::PROCESO) {
                $fallan[$entrante] = mb_substr($sale, 0, 60);

                continue;
            }
            $this->assertProcesoLimpio($sale, "{$rama} · «{$entrante}»");
        }
        $this->assertSame([], $fallan, "{$rama}: ".count($fallan).' de '.count($entrantes)." no recibieron cómo inscribirse\n"
            .json_encode($fallan, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    /** Lo que sale explica cómo empezar, cabe en el tope, es de usted y no añade enlaces ni marcadores. */
    private function assertProcesoLimpio(string $sale, string $caso): void
    {
        $this->assertLessThanOrEqual(200, mb_strlen($sale), "{$caso}: dentro del tope de 200");
        $this->assertStringContainsString('app Iron Body Workout', $sale, "{$caso}: dice dónde empezar");
        $this->assertStringContainsString('crea su cuenta', $sale, "{$caso}: el paso de la cuenta");
        $this->assertStringContainsString('paga con', $sale, "{$caso}: el paso del pago");
        $this->assertDoesNotMatchRegularExpression('#https?://|www\.|\{\{|\}\}#i', $sale, "{$caso}: sin enlaces ni marcadores");
        $this->assertStringNotContainsString('centro de acondicionamiento', $sale, "{$caso}: no la ficha");
        $this->assertDoesNotMatchRegularExpression('/\b(tú|te|tu|puedes|quieres|haces)\b/u', $sale, "{$caso}: de usted");
    }

    /** @return array{0:MarketingMessage,1:string} el mensaje y el token de su `decide` real */
    private function turno(string $texto, bool $negocia): array
    {
        $m = MarketingMessage::create([
            'conversation_id' => $this->conversation->id, 'direction' => MarketingMessage::DIRECTION_INBOUND, 'sender_type' => MarketingMessage::SENDER_LEAD,
            'body' => $texto, 'meta_message_id' => 'wamid.imoc1b.'.$this->mundo.'.'.uniqid(), 'status' => 'received',
        ]);
        $decide = $this->postJson('/api/internal/marketing/ai/decide', ['conversation_id' => $this->conversation->id, 'message_id' => $m->id] + ($negocia ? ['prompt_contract' => 'ultron-prompts/1', 'generation_contract' => 'ultron-list-turn/1'] : []),
            $this->headers())->assertOk()->json();
        $decide = $this->historicalListTurn($decide, $m);

        return [$m, (string) $decide['decide_token']];
    }

    /** @param list<string> $tools */
    private function commit(MarketingMessage $m, string $token, string $borrador, array $revisor, string $intent = SalesIntents::GENERAL_INFO, array $tools = []): TestResponse
    {
        return $this->postJson('/api/internal/marketing/ai/commit', [
            'source_type' => 'inbound_message', 'source_event_id' => $m->id, 'idempotency_key' => $m->meta_message_id,
            'conversation_id' => $this->conversation->id, 'decide_token' => $token,
            'proposal' => [
                'strategy_goal' => 'resolve_objection', 'next_state' => P::GOAL_DISCOVERY, 'intent' => $intent, 'reply_draft' => $borrador,
                'recommended_plan_id' => null, 'main_barrier' => null, 'next_best_action' => 'answer', 'confidence' => 0.9, 'tools_requested' => $tools,
            ],
            'critic' => $revisor,
        ], $this->headers());
    }

    private function nuevaConversacion(): void
    {
        $n = str_pad((string) ++$this->mundo, 3, '0', STR_PAD_LEFT);
        $lead = MarketingLead::create([
            'channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3150655'.$n, 'meta_user_id' => '573150655'.$n, 'name' => 'Prospecto', 'status' => MarketingLead::STATUS_NEW,
        ]);
        $this->conversation = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false]);
        $this->ultronSoloCanaria($this->conversation->id);
    }

    /** @return array<string,string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.self::SECRET];
    }

    private function ultimaAccion(): MarketingAiAction
    {
        return MarketingAiAction::query()->where('conversation_id', $this->conversation->id)->latest('id')->firstOrFail();
    }

    private function ultimoSaliente(): ?MarketingMessage
    {
        return MarketingMessage::query()->where('conversation_id', $this->conversation->id)
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)->latest('id')->first();
    }
}
