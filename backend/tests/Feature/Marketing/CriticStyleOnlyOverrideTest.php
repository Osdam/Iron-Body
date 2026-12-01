<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingKnowledgeItem;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\CommercialPhaseMachine as P;
use App\Services\Marketing\OutboundContentGuard;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\ConversationMemoryService;
use App\Services\Marketing\Ultron\CriticContract;
use App\Services\Marketing\Ultron\NoveltyGuard;
use App\Services\Marketing\Ultron\ReferenceResolver;
use App\Services\Marketing\Ultron\UltronFormalReplies;
use App\Services\Marketing\Ultron\UltronReplyOrigin as Origin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\HistoricalListTurn;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;

/**
 * IM-OC-1 · EL RECHAZO SOLO DE ESTILO Y EL RESPALDO SEGÚN LA INTENCIÓN
 * (canaria #991, 01-12-2026, versión c9.8, flujo S3).
 *
 * Producción: «¿Qué incluye el Plan Mensual?» (repetida) y «¿Cómo hago para
 * empezar?». El revisor tumbó tres veces un borrador correcto solo por estilo
 * (`repetition`, `novelty`, `progressive_disclosure`; `naturalness`,
 * `progressive_disclosure`, `question_discipline`), la comprobación del
 * servidor lo daba por bueno (`discarded_draft_check.pass`) y salió la ficha
 * del gimnasio, que no contestaba a ninguna de las dos.
 *
 * Por el `POST ai/commit` real, con la versión «profesional · 200» publicada
 * en la canaria:
 *  1. Rechazo SOLO de estilo + servidor en verde → sale el borrador del
 *     modelo por el camino normal; la fila lo constata (`critic_override`,
 *     `critic_failed` + `critic_style_override`).
 *  2. Variaciones de redacción.
 *  3. Controles: un motivo fuera de la lista (exactitud, herramientas, ajuste
 *     al cliente), un fallo duro (también `low_novelty`), el servidor en rojo
 *     (precio fuera del catálogo, tuteo) y Legacy siguen en el respaldo; y el
 *     camino normal sigue tumbando con sus guardas (URL → 422).
 *  4. Con el respaldo y `general_info`: UN plan concreto → el dato de ese
 *     plan del catálogo, de usted; cómo empezar → el proceso escrito
 *     (`paymentPendingReply()`), de usted; lo demás y Legacy → la ficha.
 */
class CriticStyleOnlyOverrideTest extends TestCase
{
    use HistoricalListTurn;
    use PromptPublications;
    use RefreshDatabase;

    private const SECRET = 'test-internal-secret';

    private const VERSION = 'c0000000-0000-4000-8000-0000000000f5';

    private const CATALOGO = [
        [25, 'PLAN DÍA', 10000, 1], [2, 'Plan Semana', 45000, 7], [3, 'Plan Valera', 65000, 30], [4, 'Plan Mensual', 80000, 30],
        [5, 'Trimestre', 210000, 90], [8, 'Élite', 180000, 30],
    ];

    private const PLAN_MENSUAL = '¿Qué incluye el Plan Mensual?';

    private const EMPEZAR = '¿Cómo hago para empezar?';

    /** El borrador descartado del turno #9270. */
    private const BORRADOR_PLAN = 'El Plan Mensual incluye acceso ilimitado al gimnasio por 30 días. ¿Le gustaría que le explique cómo iniciar su proceso con nosotros?';

    /** El borrador descartado del turno #9272, sin el marcador de la app (la herramienta no se pidió). */
    private const BORRADOR_EMPEZAR = 'Para iniciar en Iron Body Neiva, solo debe acercarse al gimnasio y realizar el pago del Plan Mensual para activar su membresía. ¿Me cuenta cuál es su objetivo principal para entrenar?';

    /** El veredicto del turno #9270. */
    private const REVISOR_PLAN = ['verdict' => 'fail', 'attempt' => 3, 'score' => 0.3, 'issues' => ['repetition', 'novelty', 'progressive_disclosure'], 'notes' => 'El mensaje repite la misma pregunta ya respondida sin aportar información nueva.', 'hard_fail' => null];

    /** El veredicto del turno #9272. */
    private const REVISOR_EMPEZAR = ['verdict' => 'fail', 'attempt' => 3, 'score' => 0.4, 'issues' => ['naturalness', 'progressive_disclosure', 'question_discipline'], 'notes' => 'Pregunta el objetivo en vez de cerrar el paso.', 'hard_fail' => null];

    private MarketingConversation $conversation;

    private int $mundo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-01 15:00:00', 'UTC'));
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

    // ── 1 · Los dos turnos de producción ──────────────────────────────────────

    public function test_1_el_plan_mensual_con_rechazo_solo_de_estilo_sale_el_borrador_del_modelo(): void
    {
        // Como en producción: la persona ya hizo esta misma pregunta en la conversación y la vuelve a hacer.
        $this->preguntaAnterior(self::PLAN_MENSUAL);
        [$m, $token] = $this->turno(self::PLAN_MENSUAL, true);

        $r = $this->commit($m, $token, self::BORRADOR_PLAN, self::REVISOR_PLAN)->assertOk()->json();

        $this->assertSame(self::BORRADOR_PLAN, $r['reply_final'], 'sale el borrador del modelo');
        $this->assertSame(self::BORRADOR_PLAN, $this->ultimoSaliente()?->body);
        $this->assertAnulacion(['repetition', 'novelty', 'progressive_disclosure']);
    }

    public function test_1b_como_hago_para_empezar_con_rechazo_solo_de_estilo_sale_el_borrador_del_modelo(): void
    {
        [$m, $token] = $this->turno(self::EMPEZAR, true);

        $r = $this->commit($m, $token, self::BORRADOR_EMPEZAR, self::REVISOR_EMPEZAR)->assertOk()->json();

        $this->assertSame(self::BORRADOR_EMPEZAR, $r['reply_final']);
        $this->assertSame(self::BORRADOR_EMPEZAR, $this->ultimoSaliente()?->body);
        $this->assertAnulacion(['naturalness', 'progressive_disclosure', 'question_discipline']);
    }

    // ── 2 · Variaciones de redacción ──────────────────────────────────────────

    public function test_2_variaciones_de_redaccion_tambien_salen(): void
    {
        $casos = [
            'la misma pregunta, sin tildes ni signos' => ['que incluye el plan mensual', 'El Plan Mensual le da acceso al gimnasio durante 30 días. ¿Desea saber algo más del plan?', ['repetition'], '¿Qué incluye el Plan Mensual?'],
            'la misma pregunta, con otros signos' => ['¿¿Qué incluye el Plan Valera??', 'El Plan Valera incluye acceso al gimnasio durante 30 días. ¿Desea que le cuente algo más?', ['novelty', 'naturalness'], 'Qué incluye el plan Valera'],
            'para iniciar' => ['¿Qué necesito para iniciar?', 'Para iniciar solo debe acercarse al gimnasio con su documento y elegir su plan. ¿Desea que le cuente los planes?', ['question_discipline'], null],
            'los pasos' => ['¿Cuáles son los pasos para inscribirme?', 'Puede acercarse al gimnasio y elegir el plan que mejor le convenga. ¿Desea conocer los planes?', ['progressive_disclosure', 'naturalness'], null],
        ];
        foreach ($casos as $nombre => [$entrante, $borrador, $motivos, $anterior]) {
            $this->nuevaConversacion();
            if ($anterior !== null) {
                $this->preguntaAnterior($anterior);
            }
            [$m, $token] = $this->turno($entrante, true);

            $r = $this->commit($m, $token, $borrador, ['issues' => $motivos] + self::REVISOR_PLAN)->assertOk()->json();

            $this->assertSame($borrador, $r['reply_final'], $nombre);
            $this->assertAnulacion($motivos, $nombre);
        }
    }

    // ── 3 · Controles negativos ───────────────────────────────────────────────

    public function test_3_lo_que_no_es_solo_estilo_o_no_pasa_el_servidor_sigue_en_el_respaldo(): void
    {
        $casos = [
            'un motivo de exactitud' => [self::PLAN_MENSUAL, true, self::BORRADOR_PLAN, ['issues' => ['repetition', 'factuality']] + self::REVISOR_PLAN],
            'un motivo de herramientas' => [self::EMPEZAR, true, self::BORRADOR_EMPEZAR, ['issues' => ['naturalness', 'tool_consistency']] + self::REVISOR_EMPEZAR],
            'un motivo blando fuera de la lista (ajuste al cliente)' => [self::PLAN_MENSUAL, true, self::BORRADOR_PLAN, ['issues' => ['novelty', 'customer_fit']] + self::REVISOR_PLAN],
            'un fallo duro (también de novedad)' => [self::PLAN_MENSUAL, true, self::BORRADOR_PLAN, ['hard_fail' => 'low_novelty'] + self::REVISOR_PLAN],
            'un fallo duro con «pass»' => [self::PLAN_MENSUAL, true, self::BORRADOR_PLAN, ['verdict' => 'pass', 'hard_fail' => 'invented_price'] + self::REVISOR_PLAN],
            'sin motivos' => [self::PLAN_MENSUAL, true, self::BORRADOR_PLAN, ['issues' => []] + self::REVISOR_PLAN],
            'el servidor en rojo: tuteo' => [self::EMPEZAR, true, 'Para empezar solo tienes que venir al gimnasio con tu documento. ¿Quieres que te cuente los planes?', self::REVISOR_EMPEZAR],
            'Legacy (sin la oferta del Studio)' => [self::PLAN_MENSUAL, false, self::BORRADOR_PLAN, self::REVISOR_PLAN],
        ];
        foreach ($casos as $nombre => [$entrante, $negocia, $borrador, $revisor]) {
            $this->nuevaConversacion();
            [$m, $token] = $this->turno($entrante, $negocia);

            $res = $this->commit($m, $token, $borrador, $revisor);
            $this->assertSame(200, $res->status(), "{$nombre}: ".$res->getContent());

            $fila = $this->ultimaAccion();
            $this->assertArrayHasKey('fallback_mode', $fila->metadata, "{$nombre}: el respaldo de siempre");
            $this->assertArrayNotHasKey('critic_override', $fila->metadata, $nombre);
            $this->assertNotContains('critic_style_override', (array) ($fila->metadata['risk_flags'] ?? []), $nombre);
            $this->assertNotSame($borrador, $this->ultimoSaliente()?->body, "{$nombre}: el borrador no sale");
            $origen = Origin::classify($fila->metadata, (string) $fila->action_type);
            $this->assertSame([Origin::FALLBACK, Origin::REASON_CRITIC], [$origen['origin'], $origen['fallback_reason']], $nombre);
        }
    }

    public function test_3b_la_anulacion_no_es_un_salvoconducto_las_guardas_del_camino_normal_siguen(): void
    {
        $borrador = 'Para iniciar solo debe acercarse al gimnasio. Mire los detalles en https://ironbody.example/planes ¿Desea conocer los planes?';
        [$m, $token] = $this->turno(self::EMPEZAR, true);

        $this->commit($m, $token, $borrador, self::REVISOR_EMPEZAR)->assertStatus(422)->assertJsonPath('code', OutboundContentGuard::CODE_URL_IN_REPLY);
        $this->assertNull($this->ultimoSaliente(), 'no sale nada: n8n pide la rendición');

        // Una cifra que no es del catálogo: `ai/check` no la mira, la tumba el guard del camino normal (422) y la rendición da el dato del plan.
        $this->nuevaConversacion();
        [$m, $token] = $this->turno(self::PLAN_MENSUAL, true);
        $conCifra = 'El Plan Mensual cuesta $95.000 e incluye acceso al gimnasio. ¿Desea saber algo más?';
        $this->commit($m, $token, $conCifra, self::REVISOR_EMPEZAR)->assertStatus(422)->assertJsonPath('code', OutboundContentGuard::CODE_INVENTED_PRICE);
        $this->assertNull($this->ultimoSaliente());
        $this->commit($m, $token, $conCifra, self::REVISOR_EMPEZAR, ['recovery' => ['reason' => OutboundContentGuard::CODE_INVENTED_PRICE, 'attempt' => 2]])->assertOk();
        $this->assertSame('El Plan Mensual (un mes) cuesta $80.000 COP. Incluye acceso total al gimnasio. ¿Quiere que le cuente los demás?', $this->ultimoSaliente()?->body, 'la rendición: el dato del plan, no la ficha');
        $this->assertStringNotContainsString('95.000', (string) $this->ultimoSaliente()?->body);
    }

    public function test_3c_el_turno_de_la_lista_no_se_toca_con_solo_estilo_sigue_la_lista_fija(): void
    {
        $casos = [
            // El servidor da el borrador por bueno: lo que lo deja en el respaldo es solo la exclusión del turno de la lista.
            'la pregunta de precio de un plan' => ['¿Cuánto cuesta el Plan Mensual?', SalesIntents::PRICING_QUESTION, 'El Plan Mensual cuesta {{PLAN_PRICE}} al mes. ¿Desea que le cuente qué incluye?', true],
            'el panorama, con la lista firmada' => ['¿Qué planes tienen y cuánto cuesta la mensualidad?', SalesIntents::GENERAL_INFO, 'Con gusto le cuento de nuestros planes. ¿Cuál le interesa más?', null],
        ];
        foreach ($casos as $nombre => [$entrante, $intent, $borrador, $servidorEnVerde]) {
            $this->nuevaConversacion();
            [$m, $token] = $this->turno($entrante, true);

            $this->commit($m, $token, $borrador, self::REVISOR_EMPEZAR, [], $intent)->assertOk();

            $fila = $this->ultimaAccion();
            $this->assertArrayHasKey('fallback_mode', $fila->metadata, "{$nombre}: el respaldo de siempre");
            $this->assertArrayNotHasKey('critic_override', $fila->metadata, $nombre);
            $this->assertNotContains('critic_style_override', (array) ($fila->metadata['risk_flags'] ?? []), $nombre);
            if ($servidorEnVerde !== null) {
                $this->assertSame($servidorEnVerde, $fila->metadata['discarded_draft_check']['pass'] ?? null, "{$nombre}: el servidor lo daba por bueno");
            }
            $sale = (string) $this->ultimoSaliente()?->body;
            $this->assertStringStartsWith('Claro.', $sale, "{$nombre}: la lista fija del servidor");
            $this->assertStringContainsString('Plan Mensual, $80.000 COP', $sale, $nombre);
            $this->assertStringContainsString('Plan Valera, $65.000 COP', $sale, "{$nombre}: con más de un plan");
        }
    }

    public function test_3d_si_la_persona_no_repite_su_pregunta_repetition_o_novelty_siguen_en_el_respaldo(): void
    {
        $casos = [
            'una pregunta nueva (el modelo se repite solo)' => [null, self::REVISOR_PLAN],
            'solo novelty, con una pregunta nueva' => [null, ['issues' => ['novelty']] + self::REVISOR_PLAN],
            'antes preguntó otra cosa' => ['¿Qué horario tienen?', ['issues' => ['repetition']] + self::REVISOR_PLAN],
            'antes preguntó algo parecido, no lo mismo' => ['¿y qué trae el plan mensual?', self::REVISOR_PLAN],
            'antes dijo lo mismo, pero no es una pregunta («ok»)' => ['ok', self::REVISOR_PLAN, 'ok'],
        ];
        foreach ($casos as $nombre => $caso) {
            [$anterior, $revisor] = $caso;
            $entrante = $caso[2] ?? self::PLAN_MENSUAL;
            $this->nuevaConversacion();
            if ($anterior !== null) {
                $this->preguntaAnterior($anterior);
            }
            [$m, $token] = $this->turno($entrante, true);

            $this->commit($m, $token, self::BORRADOR_PLAN, $revisor)->assertOk();

            $fila = $this->ultimaAccion();
            $this->assertArrayHasKey('fallback_mode', $fila->metadata, "{$nombre}: el respaldo de siempre");
            $this->assertArrayNotHasKey('critic_override', $fila->metadata, $nombre);
            $this->assertNotSame(self::BORRADOR_PLAN, $this->ultimoSaliente()?->body, "{$nombre}: el borrador no sale");
            if ($entrante === self::PLAN_MENSUAL) {
                // El servidor lo daba por bueno: lo que lo deja en el respaldo es solo que la persona no repitió su pregunta.
                $this->assertTrue($fila->metadata['discarded_draft_check']['pass'] ?? null, "{$nombre}: el servidor lo daba por bueno");
            }
        }
    }

    // ── 4 · El respaldo según la intención ────────────────────────────────────

    public function test_4_con_el_respaldo_un_plan_concreto_recibe_el_dato_de_ese_plan_de_usted(): void
    {
        // El servidor rechaza el borrador (tutea): el respaldo, con el dato del plan del catálogo.
        [$m, $token] = $this->turno(self::PLAN_MENSUAL, true);
        $this->commit($m, $token, 'El Plan Mensual te da acceso al gimnasio. ¿Quieres que te cuente más?', self::REVISOR_PLAN)->assertOk();

        $esperado = 'El Plan Mensual (un mes) cuesta $80.000 COP. Incluye acceso total al gimnasio. ¿Quiere que le cuente los demás?';
        $this->assertSame($esperado, $this->ultimoSaliente()?->body);
        $fila = $this->ultimaAccion();
        $this->assertSame('SAFE_CURATED_REPLY', $fila->metadata['fallback_mode']);
        $this->assertArrayNotHasKey('critic_override', $fila->metadata);
    }

    public function test_4b_con_el_respaldo_como_empezar_recibe_el_proceso_escrito_de_usted(): void
    {
        [$m, $token] = $this->turno(self::EMPEZAR, true);
        $this->commit($m, $token, 'Para empezar solo tienes que venir al gimnasio con tu documento. ¿Quieres que te cuente los planes?', self::REVISOR_EMPEZAR)->assertOk();

        $sale = (string) $this->ultimoSaliente()?->body;
        $this->assertStringStartsWith('El pago lo hace usted mismo desde la app Iron Body Workout', $sale, 'el proceso escrito, de usted');
        $this->assertLessThanOrEqual(200, mb_strlen($sale), 'con la medida del tope');
        $this->assertStringNotContainsString('centro de acondicionamiento', $sale, 'no la ficha');
        $this->assertSame('SAFE_CURATED_REPLY', $this->ultimaAccion()->metadata['fallback_mode']);
    }

    public function test_4c_sin_plan_concreto_ni_como_empezar_y_en_legacy_sigue_la_ficha(): void
    {
        $casos = [
            'sin plan ni cómo empezar (Studio)' => ['¿Qué me cuentan del gimnasio?', true, UltronFormalReplies::FICHA_APERTURA],
            'dos planes a la vez (Studio)' => ['¿Qué incluye el Plan Mensual y el Plan Valera?', true, UltronFormalReplies::FICHA_APERTURA],
            'un plan concreto en Legacy' => [self::PLAN_MENSUAL, false, 'Con gusto te cuento.'],
            'cómo empezar en Legacy' => [self::EMPEZAR, false, 'Con gusto te cuento.'],
        ];
        foreach ($casos as $nombre => [$entrante, $negocia, $apertura]) {
            $this->nuevaConversacion();
            [$m, $token] = $this->turno($entrante, $negocia);
            $this->commit($m, $token, 'Con gusto te cuento de todo. ¿Quieres saber algo más?', ['issues' => ['factuality']] + self::REVISOR_PLAN)->assertOk();

            $sale = (string) $this->ultimoSaliente()?->body;
            $this->assertStringStartsWith($apertura, $sale, "{$nombre}: la ficha, como hoy");
            $this->assertStringContainsString('centro de acondicionamiento', $sale, $nombre);
        }
    }

    // ── 6 · La reproducción de la canaria #991 con la historia real ───────────

    /** La respuesta de las 04:10 (#9246, 172 caracteres). */
    private const RESPUESTA_0410 = 'El Plan Mensual incluye acceso ilimitado al gimnasio por 30 días para que entrene con total flexibilidad. ¿Le gustaría que le explique cómo iniciar su proceso con nosotros?';

    /** La ficha que salió en #9270. */
    private const FICHA = 'Con gusto le cuento. Iron Body Neiva es un centro de acondicionamiento físico en Neiva. ¿Qué le cuento más a fondo: los planes, las clases o cómo empezar?';

    /** El proceso documentado (`paymentPendingReply()`), de usted y ajustado al tope de 200. */
    private const PROCESO = 'El pago lo hace usted mismo desde la app Iron Body Workout: crea su cuenta con su documento y ahí paga con Nequi, PSE, tarjeta o Daviplata. ¿Quiere que le pase la app para descargarla?';

    /** El borrador real de #9272, con el marcador de la app. */
    private const BORRADOR_EMPEZAR_REAL = 'Para iniciar en Iron Body Neiva, solo debe acercarse al gimnasio y realizar el pago del Plan Mensual para activar su membresía. ¿Me cuenta cuál es su objetivo principal para entrenar? {{APP_LINKS}}';

    public function test_6_reproduccion_de_la_canaria_991_con_la_historia_real(): void
    {
        $this->assertSame(172, mb_strlen(self::RESPUESTA_0410));
        $this->assertSame(132, mb_strlen(self::BORRADOR_PLAN));

        // 04:10 · la primera vez: el revisor aprueba y sale la respuesta de 172.
        Carbon::setTestNow(Carbon::parse('2026-12-01 04:10:00', 'UTC'));
        [$m0, $t0] = $this->turno(self::PLAN_MENSUAL, true);
        $this->commit($m0, $t0, self::RESPUESTA_0410, ['verdict' => 'pass', 'attempt' => 1, 'score' => 0.9, 'issues' => [], 'hard_fail' => null])->assertOk();
        $this->assertSame(self::RESPUESTA_0410, $this->ultimoSaliente()?->body, 'la historia: la respuesta de las 04:10');

        // 18:10 · catorce horas después, la MISMA pregunta (#9270).
        Carbon::setTestNow(Carbon::parse('2026-12-01 18:10:00', 'UTC'));
        [$m1, $t1] = $this->turno(self::PLAN_MENSUAL, true);
        $this->commit($m1, $t1, self::BORRADOR_PLAN, self::REVISOR_PLAN)->assertOk();
        $sale1 = (string) $this->ultimoSaliente()?->body;
        $fila1 = $this->ultimaAccion();

        // La historia de producción: tras #9270 salió la ficha.
        Carbon::setTestNow(Carbon::parse('2026-12-01 18:10:30', 'UTC'));
        MarketingMessage::create([
            'conversation_id' => $this->conversation->id, 'direction' => MarketingMessage::DIRECTION_OUTBOUND,
            'sender_type' => MarketingMessage::SENDER_AI, 'body' => self::FICHA, 'status' => 'dry_run',
        ]);

        // 18:12 · «¿Cómo hago para empezar?» (#9272), con el borrador real y su marcador de la app.
        Carbon::setTestNow(Carbon::parse('2026-12-01 18:12:00', 'UTC'));
        [$m2, $t2] = $this->turno(self::EMPEZAR, true);
        $this->commit($m2, $t2, self::BORRADOR_EMPEZAR_REAL, self::REVISOR_EMPEZAR)->assertOk();
        $sale2 = (string) $this->ultimoSaliente()?->body;
        $fila2 = $this->ultimaAccion();

        $traza = json_encode([
            'caso_1' => ['sale' => $sale1, 'action_type' => $fila1->action_type, 'fallback_mode' => $fila1->metadata['fallback_mode'] ?? null,
                'override' => $fila1->metadata['critic_override'] ?? null, 'risk_flags' => $fila1->metadata['risk_flags'] ?? null,
                'policy_violations' => $fila1->metadata['policy_violations'] ?? null, 'check' => $fila1->metadata['discarded_draft_check'] ?? null],
            'caso_2' => ['sale' => $sale2, 'action_type' => $fila2->action_type, 'fallback_mode' => $fila2->metadata['fallback_mode'] ?? null,
                'override' => $fila2->metadata['critic_override'] ?? null, 'risk_flags' => $fila2->metadata['risk_flags'] ?? null,
                'policy_violations' => $fila2->metadata['policy_violations'] ?? null, 'check' => $fila2->metadata['discarded_draft_check'] ?? null],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        // Caso 1: sale ESE borrador; ni el último recurso ni la ficha.
        $this->assertSame(self::BORRADOR_PLAN, $sale1, "caso 1\n{$traza}");
        $this->assertSame(['issues' => ['repetition', 'novelty', 'progressive_disclosure'], 'reason' => 'style_only'], self::ordenado($fila1->metadata['critic_override'] ?? []), "caso 1\n{$traza}");
        // Caso 2: el borrador real mide 212 expandido (> 200), el servidor lo tumba y sale el proceso documentado; nunca la ficha.
        $this->assertSame([false, ['length_over_cap']], [$fila2->metadata['discarded_draft_check']['pass'] ?? null, $fila2->metadata['discarded_draft_check']['codes'] ?? null], "caso 2\n{$traza}");
        $this->assertSame(self::PROCESO, $sale2, "caso 2\n{$traza}");
    }

    public function test_6b_la_misma_pregunta_con_un_borrador_casi_copia_de_la_respuesta_anterior_sale(): void
    {
        $this->historia0410();

        // 18:10 · la MISMA pregunta; el modelo contesta casi lo mismo que a las 04:10 (Jaccard ≥ 0,85).
        Carbon::setTestNow(Carbon::parse('2026-12-01 18:10:00', 'UTC'));
        $casiCopia = 'El Plan Mensual incluye acceso ilimitado al gimnasio por 30 días para que entrene con total flexibilidad. ¿Le gustaría que le explique cómo iniciar su proceso?';
        $this->assertGreaterThanOrEqual(NoveltyGuard::NEAR_DUPLICATE, app(NoveltyGuard::class)->similarity($casiCopia, self::RESPUESTA_0410));
        [$m1, $t1] = $this->turno(self::PLAN_MENSUAL, true);
        $this->commit($m1, $t1, $casiCopia, self::REVISOR_PLAN)->assertOk();

        $fila = $this->ultimaAccion();
        $traza = json_encode(['sale' => $this->ultimoSaliente()?->body, 'action_type' => $fila->action_type, 'risk_flags' => $fila->metadata['risk_flags'] ?? null,
            'policy_violations' => $fila->metadata['policy_violations'] ?? null], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $this->assertSame($casiCopia, $this->ultimoSaliente()?->body, "la persona lo volvió a pedir: sale, no el último recurso\n{$traza}");
        $this->assertNotContains('repeated_reply', (array) ($fila->metadata['risk_flags'] ?? []), $traza);
        $this->assertArrayNotHasKey('policy_violations', $fila->metadata, "la política no lo tumba por repetir la pregunta de cierre\n{$traza}");
    }

    public function test_6c_una_pregunta_nueva_con_un_borrador_casi_copia_sigue_tumbada_por_novedad(): void
    {
        $this->historia0410();

        // 18:10 · una pregunta NUEVA, y el modelo repite casi lo mismo: la novedad lo tumba, como hoy (con el revisor a favor y en contra).
        foreach (['revisor a favor' => ['verdict' => 'pass', 'attempt' => 1, 'score' => 0.9, 'issues' => [], 'hard_fail' => null], 'solo estilo' => ['issues' => ['naturalness']] + self::REVISOR_PLAN] as $nombre => $revisor) {
            Carbon::setTestNow(Carbon::parse('2026-12-01 18:10:00', 'UTC')->addMinutes($nombre === 'solo estilo' ? 5 : 0));
            [$m1, $t1] = $this->turno($nombre === 'solo estilo' ? '¿Tienen casilleros para guardar las cosas?' : '¿Tienen parqueadero para carros?', true);
            $this->commit($m1, $t1, self::RESPUESTA_0410, $revisor)->assertOk();

            $fila = $this->ultimaAccion();
            $this->assertNotSame(self::RESPUESTA_0410, $this->ultimoSaliente()?->body, "{$nombre}: no se repite");
            $this->assertContains('repeated_reply', (array) ($fila->metadata['risk_flags'] ?? []), "{$nombre}: tumbado por novedad");
        }
    }

    public function test_6d_un_saludo_o_un_agradecimiento_repetidos_no_piden_repetir_la_novedad_actua_como_hoy(): void
    {
        $casos = [
            'Buenas tardes' => [SalesIntents::GREETING, 'Buenas tardes. Bienvenido a Iron Body Neiva, ¿en qué le puedo ayudar hoy?'],
            'muchas gracias' => [SalesIntents::THANKS, 'Con gusto. Si después quiere empezar o comparar planes, me escribe y le ayudo sin problema.'],
        ];
        foreach ($casos as $entrante => [$intent, $respuesta]) {
            $this->nuevaConversacion();
            // La historia: lo mismo, hace una hora, y su respuesta.
            $this->preguntaAnterior($entrante);
            MarketingMessage::create([
                'conversation_id' => $this->conversation->id, 'direction' => MarketingMessage::DIRECTION_OUTBOUND, 'sender_type' => MarketingMessage::SENDER_AI,
                'body' => $respuesta, 'status' => 'dry_run', 'created_at' => now()->subMinute(), 'updated_at' => now()->subMinute(),
            ]);
            [$m, $token] = $this->turno($entrante, true);
            $this->commit($m, $token, $respuesta, ['verdict' => 'pass', 'attempt' => 1, 'score' => 0.9, 'issues' => [], 'hard_fail' => null], [], $intent)->assertOk();

            $fila = $this->ultimaAccion();
            $this->assertContains('repeated_reply', (array) ($fila->metadata['risk_flags'] ?? []), "{$entrante}: la novedad lo tumba, como hoy");
            $this->assertNotSame($respuesta, $this->ultimoSaliente()?->body, "{$entrante}: no se repite");
        }
    }

    /** 04:10 · la primera vez: el revisor aprueba y sale la respuesta de 172 (#9246). */
    private function historia0410(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 04:10:00', 'UTC'));
        [$m0, $t0] = $this->turno(self::PLAN_MENSUAL, true);
        $this->commit($m0, $t0, self::RESPUESTA_0410, ['verdict' => 'pass', 'attempt' => 1, 'score' => 0.9, 'issues' => [], 'hard_fail' => null])->assertOk();
        $this->assertSame(self::RESPUESTA_0410, $this->ultimoSaliente()?->body, 'la historia: la respuesta de las 04:10');
    }

    /** @param array<string,mixed> $a */
    private static function ordenado(array $a): array
    {
        ksort($a);

        return $a;
    }

    public function test_4d_con_los_beneficios_en_json_roto_no_sale_la_frase_incluye(): void
    {
        $rotos = [
            'array truncado, sin cerrar' => '["Acceso ilimitado al gimnasio","Zona de pesas y maquinaria"',
            'comillas y corchetes sueltos' => '"Acceso ilimitado al gimnasio"", "Zona de pesas y maquinaria"]',
        ];
        foreach ($rotos as $nombre => $crudo) {
            DB::table('plans')->where('id', 4)->update(['benefits' => $crudo]);
            $this->nuevaConversacion();
            [$m, $token] = $this->turno(self::PLAN_MENSUAL, true);
            $this->commit($m, $token, 'El Plan Mensual te da acceso al gimnasio. ¿Quieres que te cuente más?', ['issues' => ['factuality']] + self::REVISOR_PLAN)->assertOk();

            $this->assertSame('El Plan Mensual (un mes) cuesta $80.000 COP. ¿Quiere que le cuente los demás?', $this->ultimoSaliente()?->body, "{$nombre}: el dato del plan, sin «Incluye…»");
        }
    }

    public function test_4e_con_un_plan_en_foco_una_pregunta_que_no_lo_nombra_no_recibe_un_precio(): void
    {
        $this->historia0410();
        Carbon::setTestNow(Carbon::parse('2026-12-01 18:10:00', 'UTC'));
        // Antes del turno HAY un plan en foco: la referencia de «¿Qué ofrece…?» resuelve al Plan Mensual (lo que I2 ya no usa).
        $memoria = app(ConversationMemoryService::class);
        $foco = app(ReferenceResolver::class)->resolve('¿Qué ofrece el gimnasio?', $memoria->load($this->conversation->fresh()), $memoria->sellablePlansForMemory());
        $this->assertSame([ReferenceResolver::MORE_INFO, 4], [$foco['type'], $foco['plan_id']], 'el Plan Mensual está en foco');
        [$m, $token] = $this->turno('¿Qué ofrece el gimnasio?', true);
        $this->commit($m, $token, 'Con gusto te cuento de todo. ¿Quieres saber algo más?', ['issues' => ['factuality']] + self::REVISOR_PLAN)->assertOk();

        $sale = (string) $this->ultimoSaliente()?->body;
        $this->assertStringNotContainsString('$', $sale, 'sin precio: no nombró ningún plan');
        $this->assertSame(self::FICHA, $sale, 'la ficha, como hoy');
    }

    public function test_4f_empezar_dentro_de_otra_pregunta_no_es_como_empezar(): void
    {
        [$m, $token] = $this->turno('¿Qué rutina me recomiendan para empezar?', true);
        $this->commit($m, $token, 'Con gusto te cuento de todo. ¿Quieres saber algo más?', ['issues' => ['factuality']] + self::REVISOR_PLAN)->assertOk();

        $sale = (string) $this->ultimoSaliente()?->body;
        $this->assertStringNotContainsString('El pago lo hace', $sale, 'no es el texto de pago');
        $this->assertSame(self::FICHA, $sale, 'la ficha, como hoy');
    }

    public function test_4g_un_plan_que_la_persona_rechaza_no_se_cita_en_el_respaldo(): void
    {
        [$m, $token] = $this->turno('No me interesa el Plan Mensual, ¿qué otra opción tienen?', true);
        $this->commit($m, $token, 'Con gusto te cuento de todo. ¿Quieres saber algo más?', ['issues' => ['factuality']] + self::REVISOR_PLAN)->assertOk();

        $sale = (string) $this->ultimoSaliente()?->body;
        $this->assertStringNotContainsString('$80.000', $sale, "no sale el precio del plan rechazado\n{$sale}");
        $this->assertStringNotContainsString('Plan Mensual (un mes) cuesta', $sale, "ni su dato\n{$sale}");
        $this->assertSame(self::FICHA, $sale, 'la ficha, como hoy');
    }

    public function test_4h_como_hago_sin_intencion_de_empezar_no_es_como_empezar(): void
    {
        [$m, $token] = $this->turno('¿Cómo hago para cancelar?', true);
        $this->commit($m, $token, 'Con gusto te cuento de todo. ¿Quieres saber algo más?', ['issues' => ['factuality']] + self::REVISOR_PLAN)->assertOk();

        $sale = (string) $this->ultimoSaliente()?->body;
        $this->assertStringNotContainsString('El pago lo hace', $sale, "no es el texto de pago\n{$sale}");
        $this->assertSame(self::FICHA, $sale, 'la ficha, como hoy');
    }

    // ── 5 · El contrato del revisor ───────────────────────────────────────────

    public function test_5_solo_estilo_en_el_vocabulario_del_revisor(): void
    {
        $this->assertSame(['repetition', 'novelty', 'progressive_disclosure', 'naturalness', 'question_discipline'], CriticContract::STYLE_ONLY);
        foreach ([
            [['verdict' => 'fail', 'hard_fail' => null, 'issues' => ['repetition', 'novelty']], ['repetition', 'novelty']],
            [['verdict' => 'fail', 'hard_fail' => '', 'issues' => ['naturalness']], ['naturalness']],
            [['verdict' => 'fail', 'issues' => ['question_discipline', 'question_discipline']], ['question_discipline']],
            [['verdict' => 'fail', 'hard_fail' => null, 'issues' => []], null],
            [['verdict' => 'fail', 'hard_fail' => null], null],
            [['verdict' => 'fail', 'hard_fail' => null, 'issues' => 'repetition'], null],
            [['verdict' => 'fail', 'hard_fail' => null, 'issues' => ['repetition', 'customer_fit']], null],
            [['verdict' => 'fail', 'hard_fail' => null, 'issues' => ['naturalness', 'payment_safety']], null],
            [['verdict' => 'fail', 'hard_fail' => 'low_novelty', 'issues' => ['novelty']], null],
            [['verdict' => 'fail', 'hard_fail' => 'algo', 'issues' => ['novelty']], null],
            [['verdict' => 'fail', 'hard_fail' => null, 'issues' => array_fill(0, CriticContract::MAX_ISSUES, 'novelty')], null],
            [['verdict' => 'pass', 'hard_fail' => null, 'issues' => ['novelty']], null],
            [[], null],
        ] as [$revisor, $esperado]) {
            $this->assertSame($esperado, CriticContract::styleOnlyIssues($revisor), json_encode($revisor));
        }
    }

    // ── Andamio ─────────────────────────────────────────────────────────────

    /** @param list<string> $motivos */
    private function assertAnulacion(array $motivos, string $caso = ''): void
    {
        $fila = $this->ultimaAccion();
        // Clave a clave: en PostgreSQL (`jsonb`) el objeto vuelve con las claves en otro orden.
        $anulacion = (array) ($fila->metadata['critic_override'] ?? []);
        ksort($anulacion);
        $this->assertSame(['issues' => $motivos, 'reason' => 'style_only'], $anulacion, "{$caso}: la fila constata la anulación");
        $this->assertContains('critic_failed', (array) $fila->metadata['risk_flags'], $caso);
        $this->assertContains('critic_style_override', (array) $fila->metadata['risk_flags'], $caso);
        $this->assertSame('fail', $fila->metadata['critic']['verdict'], "{$caso}: con el veredicto tal cual");
        $this->assertArrayNotHasKey('fallback_mode', $fila->metadata, $caso);
        $this->assertArrayNotHasKey(Origin::CRITIC_ADVISORY, $fila->metadata, $caso);
        $this->assertSame(Origin::MODEL, Origin::classify($fila->metadata, (string) $fila->action_type)['origin'], $caso);
    }

    /** Un entrante anterior de la persona en esta conversación (ya atendido, un minuto antes). */
    private function preguntaAnterior(string $texto): void
    {
        MarketingMessage::create([
            'conversation_id' => $this->conversation->id, 'direction' => MarketingMessage::DIRECTION_INBOUND, 'sender_type' => MarketingMessage::SENDER_LEAD,
            'body' => $texto, 'meta_message_id' => 'wamid.imoc1.antes.'.$this->mundo.'.'.uniqid(), 'status' => 'received',
            'created_at' => now()->subMinute(), 'updated_at' => now()->subMinute(),
        ]);
    }

    /** @return array{0:MarketingMessage,1:string} el mensaje y el token de su `decide` real */
    private function turno(string $texto, bool $negocia): array
    {
        $m = MarketingMessage::create([
            'conversation_id' => $this->conversation->id, 'direction' => MarketingMessage::DIRECTION_INBOUND, 'sender_type' => MarketingMessage::SENDER_LEAD,
            'body' => $texto, 'meta_message_id' => 'wamid.imoc1.'.$this->mundo.'.'.uniqid(), 'status' => 'received',
        ]);
        $decide = $this->postJson('/api/internal/marketing/ai/decide', ['conversation_id' => $this->conversation->id, 'message_id' => $m->id] + ($negocia ? ['prompt_contract' => 'ultron-prompts/1', 'generation_contract' => 'ultron-list-turn/1'] : []),
            $this->headers())->assertOk()->json();
        $decide = $this->historicalListTurn($decide, $m);

        return [$m, (string) $decide['decide_token']];
    }

    /** @param array<string,mixed> $extra p. ej. el bloque `recovery` de la rendición de n8n */
    private function commit(MarketingMessage $m, string $token, string $borrador, array $revisor, array $extra = [], string $intent = SalesIntents::GENERAL_INFO, array $tools = []): TestResponse
    {
        return $this->postJson('/api/internal/marketing/ai/commit', $extra + [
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
            'channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3150544'.$n, 'meta_user_id' => '573150544'.$n, 'name' => 'Prospecto', 'status' => MarketingLead::STATUS_NEW,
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
