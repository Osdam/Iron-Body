<?php

namespace Tests\Feature\Marketing;

use App\Models\Admin;
use App\Models\Incident;
use App\Models\MarketingAiAction;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Models\UltronAbort;
use App\Models\UltronCanarySlot;
use App\Models\UltronStudio\StudioPublication;
use App\Models\UltronStudio\StudioVersion;
use App\Services\Marketing\CommercialPhaseMachine as P;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\Operations\GeneralReadiness;
use App\Services\Marketing\Ultron\Operations\OperationsMetrics;
use App\Services\Marketing\Ultron\Operations\OperationsState;
use App\Services\Marketing\Ultron\UltronScope;
use App\Services\Marketing\WhatsappOutboxService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\UltronStudio\PublicationFixtures;
use Tests\Feature\UltronStudio\StudioFixtures;
use Tests\TestCase;

/**
 * EL MODO GENERAL DEL CENTRO DE OPERACIONES, DE PUNTA A PUNTA (huecos H1, H2 y H4 del diagnóstico del bloque E,
 * `_checkpoints/general-20261202/bloque-e/DIAGNOSTICO_BLOQUE_E.md` §2-§3).
 *
 * Parte del estado de PRODUCCIÓN, no del de la batería (`TestCase` pone el General por defecto): Canarios, la plaza 1
 * con la conversación A, capacidad 1, General inactivo, sin presupuesto, sin umbrales y sin declaraciones (los valores
 * por defecto de la migración). La versión del resto se publica y se promueve POR HTTP con el gobierno real del Studio
 * (cuatro ojos, vista previa, evidencia del canario de 24 h y 3 turnos, llave de prompts en `canary` → entrada `/2`
 * firmada): es el mismo andamio que `UltronStudioPublicationLifecycleTest`. La lista previa se pone en verde por la API
 * del Centro de Operaciones y con las órdenes reales del vigía y de la guarda; nada se siembra a mano en la fila de
 * ajustes salvo el estado de partida.
 *
 * TIPO: INTEGRACIÓN SIMULADA, EN PROCESO (como `UltronRecorridoWhatsappSimuladoTest`). Las rutas y las clases son las
 * reales; en la frontera HTTP, Meta (Graph) y n8n son `Http::fake` y n8n lo hace la prueba llamando a `decide` y
 * `commit` con el secreto interno, como el flujo S3. No hay modelo: el borrador es un literal.
 *
 * El reloj va fijado en UTC (memoria «Relojes de prueba en UTC»); los saltos son explícitos.
 */
class UltronGeneralModeEndToEndTest extends TestCase
{
    use PublicationFixtures;
    use RefreshDatabase;
    use StudioFixtures;

    private const OPS = '/api/admin/ultron/operations';

    private const SECRET = 'general-e2e-internal-secret';

    private const N8N_SECRET = 'general-e2e-n8n-secret';

    private const META_SECRET = 'general-e2e-webhook-secret';

    private const PHONE_ID = '109999000177';

    private const CONTRATO_DE_LISTA = 'ultron-list-turn/1';

    /** Los cinco umbrales de bajada (los de `UltronOperationsApprovalsTest`). */
    private const UMBRALES = [
        'max_silent_turns_per_hour' => 1, 'max_blocked_sends_per_hour' => 5, 'max_delivery_errors_per_hour' => 3,
        'max_generation_errors_per_hour' => 3, 'max_handoffs_per_hour' => 10,
    ];

    private Admin $ana;

    private Admin $beto;

    private Admin $pablo;

    private Admin $paula;

    /** A: la conversación con la plaza 1 (la canaria de producción). */
    private MarketingConversation $a;

    /** B: una conversación cualquiera, SIN plaza. */
    private MarketingConversation $b;

    /** V1: la versión PUBLISHED (parte `rest`). V2: la versión en CANARY (parte `canary`, la de A). */
    private StudioVersion $v1;

    private StudioVersion $v2;

    private bool $graphSaturado = false;

    private int $salidas = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Martes 01-12-2026, 10:00 en Bogotá.
        self::at('2026-12-01T15:00:00Z');

        // Meta ENCENDIDO: el envío llega de verdad a la frontera (Graph, simulado). ULTRON por n8n; el cerebro local, apagado.
        config()->set('meta.enabled', true);
        config()->set('meta.access_token', 'general-e2e-token');
        config()->set('meta.app_secret', 'general-e2e-app-secret');
        config()->set('meta.webhook_secret', self::META_SECRET);
        config()->set('meta.whatsapp_phone_number_id', self::PHONE_ID);
        config()->set('marketing.ai.enabled', true);
        config()->set('marketing.ai.driver', 'fake');
        config()->set('marketing.inbound.auto_analyze', false);
        config()->set('marketing.ultron.webhook_url', 'https://n8n.example.test/webhook/iron-body-ultron');
        config()->set('automation.webhook_secret', self::N8N_SECRET);
        config()->set('automation.internal_secret', self::SECRET);
        config()->set('automation.rate_limits.marketing_ai', 100000);
        config()->set('marketing.outbox.max_attempts', 3);

        Http::preventStrayRequests();
        Http::fake([
            'n8n.example.test/*' => Http::response(['ok' => true], 200),
            'graph.facebook.com/*' => fn () => $this->graphSaturado
                ? Http::response(['error' => ['message' => 'too many', 'type' => 'OAuthException', 'code' => 130429]], 429)
                : Http::response(['messages' => [['id' => 'wamid.GEN.OUT.'.(++$this->salidas)]]], 200),
        ]);

        // El catálogo: un plan vendible con beneficios legibles.
        (new Plan)->forceFill(['name' => 'Plan Mensual', 'price' => 80000, 'duration_days' => 30, 'active' => true,
            'sellable' => true, 'sort_order' => 1, 'benefits' => json_encode(['Acceso total al gimnasio'])])->save();

        $this->ana = $this->person(Admin::ROLE_SUPER_ADMIN, 'Ana Operaciones');
        $this->beto = $this->person(Admin::ROLE_SUPER_ADMIN, 'Beto Operaciones');
        $this->pablo = $this->personWith(['ultron.view', 'ultron.publish'], 'Pablo Publica');
        $this->paula = $this->personWith(['ultron.view', 'ultron.publish'], 'Paula Promueve');

        // El Studio, con su gobierno real. La llave del motor en `all` (promover la exige) y la de prompts en `canary`
        // (el Studio firma `/2` con el paquete compilado). `openKeys` deja Canarios con la plaza 1 para A.
        $this->importBaseline();
        $this->openKeys(['marketing.ultron.studio_config' => 'all', 'marketing.ultron.studio_prompts' => 'canary']);
        $autora = $this->person(Admin::ROLE_ADMINISTRADOR, 'Autora de versiones');
        $revisora = $this->person(Admin::ROLE_SUPER_ADMIN, 'Revisora de versiones');

        // Día 1: V1 en canario. Día 2: V1 promovida (PUBLISHED, la parte `rest`) y V2 en canario (la parte de A).
        $this->v1 = $this->approvedVersion($autora, $revisora, 'Resto del General');
        $this->publishAs($this->pablo, $this->v1->uuid)->assertCreated();
        $this->stampTurns(3, $this->v1->uuid, now()->addHour());
        self::at('2026-12-02T16:00:00Z');
        $this->freshSessions();
        $this->promoteAs($this->paula, $this->v1->uuid)->assertCreated();
        $this->v2 = $this->approvedVersion($autora, $revisora, 'Siguiente en canario');
        $this->publishAs($this->pablo, $this->v2->uuid)->assertCreated();
        $this->stampTurns(3, $this->v2->uuid, now()->addHour());
        $this->assertSame(['PUBLISHED', 'CANARY'], [$this->v1->fresh()->status, $this->v2->fresh()->status]);
        $this->assertSame(['canary' => $this->v2->uuid, 'rest' => $this->v1->uuid], $this->headVersions());
        $this->assertSame('ultron-engine-config/2', $this->chainHead()->engine_contract, 'la cabeza lleva prompts firmados');

        // Día 3, jueves 03-12-2026 12:00 en Bogotá: el Centro de Operaciones como está en producción.
        self::at('2026-12-03T17:00:00Z');
        $this->freshSessions();
        DB::table('marketing_agent_settings')->where('id', 1)->update([
            'paused' => false, 'scope' => 'canary', 'canary_capacity' => 1, 'canary_auto_assign' => false,
            'general_activated_at' => null, 'general_activated_by' => null, 'general_approved_by' => null,
            'general_budget_turns_per_hour' => null, 'general_budget_turns_per_day' => null, 'general_descent_thresholds' => null,
            'general_recency_minutes' => 15, 'human_cooldown_minutes' => 1440, 'general_declarations' => null,
        ]);

        // A: la canaria (la de las fixtures de publicación, con la plaza 1), con su número de WhatsApp. B: sin plaza.
        $this->a = $this->canary();
        $this->a->lead->forceFill(['meta_user_id' => '573009998877', 'status' => MarketingLead::STATUS_NEW])->save();
        $this->a->forceFill(['ai_enabled' => true, 'human_takeover' => false])->save();
        $this->b = $this->conversacion('3000000177', 'Prospecto B');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ── 1-2 · El estado de partida y la lista previa ────────────────────────

    public function test_parte_del_estado_de_produccion_y_la_lista_previa_se_pone_en_verde_de_verdad(): void
    {
        $fila = DB::table('marketing_agent_settings')->where('id', 1)->first();
        $this->assertSame(['canary', null, 1, false], [$fila->scope, $fila->general_activated_at, (int) $fila->canary_capacity, (bool) $fila->paused]);
        $plaza = UltronCanarySlot::query()->active()->sole();
        $this->assertSame([1, $this->a->id], [(int) $plaza->slot_no, (int) $plaza->conversation_id]);
        $this->ops('GET', '', $this->ana)->assertOk()->assertJsonPath('data.mode.effective', 'canary')->assertJsonPath('data.mode.general_active', false);

        // En Canarios, B no tiene turno: el webhook guarda su mensaje y no nace nada.
        $this->webhook($this->b, 'Hola, quiero información', 'wamid.GEN.B.0')->assertOk();
        $this->assertSame(0, $this->eventosDe('wamid.GEN.B.0'));
        $this->assertSame(0, $this->llamadasAN8n('wamid.GEN.B.0'));

        // Lo que falta en producción y nada más: el Studio y el catálogo ya están en verde.
        $faltan = $this->listaPrevia()->json('data.items');
        $this->assertSame(['budgets_configured', 'descent_thresholds_configured', 'security_declarations', 'forbidden_phrases_evaluated', 'operations_code'],
            array_keys(array_filter(array_column($faltan, 'status', 'key'), fn (string $e) => $e !== 'ok')));

        $this->listaPreviaEnVerde();

        $fila = DB::table('marketing_agent_settings')->where('id', 1)->first();
        $this->assertSame([50, 400], [(int) $fila->general_budget_turns_per_hour, (int) $fila->general_budget_turns_per_day]);
        $this->assertSame(self::UMBRALES, OperationsState::normalizeThresholds(json_decode($fila->general_descent_thresholds, true)));
        $this->assertSame(OperationsState::DECLARATION_KEYS, array_keys(json_decode($fila->general_declarations, true)));
        $this->assertSame('canary', $fila->scope, 'la lista en verde no activa nada');
    }

    // ── 3 · H4 · El Studio con el General activo ────────────────────────────

    /**
     * Publicar responde `engine_value_mismatch` (`governance.canaryOnly` es must_match y el motor lee `false`,
     * StudioEngineReadings.php:199-204). PROMOVER también queda bloqueado, pero NO con ese código: promover no pasa por
     * esa puerta (StudioPublications.php:313-336) y lo para la evidencia del canario, que con el General activo ve la
     * misma deriva (`failing: ['drift']`) y responde `canary_evidence_insufficient` (StudioPublications.php:1222-1225).
     * El diagnóstico del bloque E (§1) esperaba `engine_value_mismatch` en los dos; se fija aquí lo que hace el código.
     */
    public function test_h4_con_el_general_activo_publicar_da_engine_value_mismatch_promover_se_para_por_deriva_y_en_canarios_no(): void
    {
        $this->listaPreviaEnVerde();
        $autora = $this->person(Admin::ROLE_ADMINISTRADOR, 'Otra autora');
        $revisora = $this->person(Admin::ROLE_SUPER_ADMIN, 'Otra revisora');
        $v3 = $this->approvedVersion($autora, $revisora, 'Corrección durante el General');
        $this->assertSame([true, []], [$this->evidenceOf($this->paula, $this->v2->uuid)['passes'], $this->evidenceOf($this->paula, $this->v2->uuid)['failing']], 'en Canarios, la evidencia de V2 basta');
        $this->activarGeneral();
        $entradas = StudioPublication::query()->count();

        // Con el General activo.
        $this->assertSame([false, ['drift']], [$this->evidenceOf($this->paula, $this->v2->uuid)['passes'], $this->evidenceOf($this->paula, $this->v2->uuid)['failing']], 'la única diferencia es la deriva del motor');
        $this->promoteAs($this->paula, $this->v2->uuid)->assertStatus(409)->assertJsonPath('code', 'canary_evidence_insufficient');
        $this->publishAs($this->pablo, $v3->uuid)->assertStatus(409)->assertJsonPath('code', 'engine_value_mismatch')
            ->assertJsonPath('mismatches', [['param' => 'governance.canaryOnly', 'versionValue' => true, 'engineValue' => false]]);
        $this->assertSame($entradas, StudioPublication::query()->count(), 'con el General activo no se escribe ninguna entrada');
        $this->assertSame(['PUBLISHED', 'CANARY', 'APPROVED'], [$this->v1->fresh()->status, $this->v2->fresh()->status, $v3->fresh()->status]);

        // Bajar a Canarios y repetir: promover y publicar pasan.
        $this->modo($this->ana, 'canary')->assertOk()->assertJsonPath('data.mode.effective', 'canary');
        $this->promoteAs($this->paula, $this->v2->uuid)->assertCreated()->assertJsonPath('data.action', 'promote');
        $this->publishAs($this->pablo, $v3->uuid)->assertCreated()->assertJsonPath('data.action', 'publish');
        $this->assertSame(['RETIRED', 'PUBLISHED', 'CANARY'], [$this->v1->fresh()->status, $this->v2->fresh()->status, $v3->fresh()->status]);
    }

    // ── 4 · Activar a cuatro ojos ───────────────────────────────────────────

    public function test_el_general_lo_pide_una_persona_no_se_lo_aprueba_ella_misma_y_lo_aprueba_otra(): void
    {
        $this->listaPreviaEnVerde();

        $this->activarGeneral();

        $this->assertSame(1, DB::table('ultron_operation_events')->where('event', 'general.requested')->count());
        $this->assertSame(1, DB::table('ultron_operation_events')->where('event', 'general.activated')->count());
        $this->assertSame(1, UltronCanarySlot::query()->active()->count(), 'activar no toca las plazas');
    }

    // ── 5 · H1 · Un turno entero de una conversación SIN plaza ──────────────

    public function test_h1_en_general_una_conversacion_sin_plaza_recorre_el_turno_entero_con_la_parte_rest_y_a_sigue_por_su_plaza(): void
    {
        $this->listaPreviaEnVerde();
        $this->activarGeneral();
        self::at(now()->addMinute()->toIso8601String());

        // B: webhook → evento y job → n8n.
        $this->webhook($this->b, 'Hola, quiero información', 'wamid.GEN.B.1')->assertOk();
        $entrante = MarketingMessage::query()->where('meta_message_id', 'wamid.GEN.B.1')->sole();
        $this->assertSame($this->b->id, (int) $entrante->conversation_id);
        $evento = MarketingAutomationEvent::query()->where('idempotency_key', 'wamid.GEN.B.1')->sole();
        $this->assertSame([$this->b->id, $entrante->id, MarketingAutomationEvent::STATUS_SENT], [(int) $evento->conversation_id, (int) $evento->message_id, $evento->status]);
        $haciaN8n = $this->eventoHaciaN8n('wamid.GEN.B.1');
        $this->assertSame([$this->b->id, $entrante->id], [(int) $haciaN8n['conversation_id'], (int) $haciaN8n['message_id']]);
        $this->assertSame('rest', app(UltronScope::class)->membership($this->b), 'B entra por el General, sin plaza');

        // decide: la versión PUBLISHED (parte `rest`), firmada en el token.
        $decide = $this->decide($entrante)->assertOk()->json();
        $this->assertSame(['studio', $this->v1->uuid], [$decide['studio_prompts']['mode'], $decide['studio_prompts']['version']]);
        $this->assertSame(['studio', $this->v1->uuid], [self::sp($decide['decide_token'])['m'] ?? null, self::sp($decide['decide_token'])['v'] ?? null]);

        // commit → saliente en el outbox → Graph.
        $r = $this->commit($decide, $entrante, 'Claro, te cuento. ¿Qué te gustaría lograr?')->assertOk()->json();
        $this->assertSame('sent', $r['outcome']);
        $saliente = $this->salientesDeLaIa($this->b)->sole();
        $this->assertSame([WhatsappOutboxService::STATUS_SENT, $r['reply_final']], [$saliente->status, $saliente->body]);
        $this->assertStringStartsWith('wamid.GEN.OUT.', (string) $saliente->meta_message_id);
        $this->assertSame([$r['reply_final']], $this->textosAMeta('573000000177'), 'a Graph sale el texto final, una vez');
        $sello = MarketingAiAction::query()->findOrFail($r['ai_action_id'])->metadata['studio'] ?? [];
        $this->assertSame(['applied', 'rest', $this->v1->uuid], [$sello['state'] ?? null, $sello['part'] ?? null, $sello['version'] ?? null]);

        // A sigue por su plaza, con la parte `canary` (V2).
        $turnoA = $this->turno($this->a, 'Hola, sigo interesado', 'wamid.GEN.A.1', 'Perfecto, sigamos. ¿Qué horario te queda mejor?');
        $this->assertSame(['studio', $this->v2->uuid], [$turnoA['decide']['studio_prompts']['mode'], $turnoA['decide']['studio_prompts']['version']]);
        $this->assertSame('sent', $turnoA['commit']['outcome']);
        $selloA = MarketingAiAction::query()->findOrFail($turnoA['commit']['ai_action_id'])->metadata['studio'] ?? [];
        $this->assertSame(['canary', $this->v2->uuid], [$selloA['part'] ?? null, $selloA['version'] ?? null]);
        $this->assertSame([$this->a->id], UltronCanarySlot::query()->active()->pluck('conversation_id')->map(fn ($id) => (int) $id)->all(), 'B no ocupa plaza');
    }

    // ── 6 · H2 · Bajar a Canarios con una respuesta de B encolada ───────────

    public function test_h2_al_bajar_a_canarios_la_respuesta_encolada_de_b_no_sale_y_cuenta_b_no_tiene_turnos_nuevos_y_a_sigue(): void
    {
        $this->listaPreviaEnVerde();
        $this->activarGeneral();
        self::at(now()->addMinute()->toIso8601String());
        $this->turno($this->b, 'Hola, quiero información', 'wamid.GEN.B.1', 'Claro, te cuento. ¿Qué te gustaría lograr?');
        $plazaAntes = UltronCanarySlot::query()->active()->sole();
        $sesionDeBeto = $this->actingAsAdmin($this->beto);

        // La respuesta de B queda en el outbox SIN salir: Graph devuelve 429 y queda su reintento.
        $this->graphSaturado = true;
        $enCola = $this->turno($this->b, 'Quiero bajar de peso', 'wamid.GEN.B.2', 'Perfecto. ¿Entrenas ahora o empezarías desde cero?');
        $this->assertNotSame('sent', $enCola['commit']['outcome']);
        $pendiente = $this->salientesDeLaIa($this->b)->whereNull('meta_message_id')->sole();
        $this->assertNotNull($pendiente->next_attempt_at, 'con su reintento programado');
        $this->assertContains($pendiente->status, [WhatsappOutboxService::STATUS_QUEUED, WhatsappOutboxService::STATUS_FAILED]);
        $bloqueadosAntes = app(OperationsMetrics::class)->blockedSends(now()->subHour());

        // Se baja a Canarios.
        $this->modo($this->ana, 'canary')->assertOk()->assertJsonPath('data.mode.effective', 'canary')->assertJsonPath('data.mode.general_active', false);

        // El reintento pregunta otra vez (A.2) y no sale: queda muerto con el código del alcance y cuenta como bloqueado.
        $this->graphSaturado = false;
        $textosAntes = count($this->textosAMeta('573000000177'));
        self::at(now()->addMinutes(5)->toIso8601String());
        $this->assertSame(0, Artisan::call('marketing:retry-outbox'));
        $pendiente->refresh();
        // Este turno sale por el envío directo (no diferido): su código es el de `scopeRefusal()`, `not_canary_conversation`.
        $this->assertNotTrue(data_get($pendiente->metadata, 'outbox_deferred'));
        $this->assertSame([WhatsappOutboxService::STATUS_DEAD, UltronScope::REASON_NOT_IN_SCOPE, null, null, UltronScope::REASON_NOT_IN_SCOPE],
            [$pendiente->status, $pendiente->last_error_message, $pendiente->next_attempt_at, $pendiente->meta_message_id, data_get($pendiente->metadata, 'failure.code')]);
        $this->assertSame($textosAntes, count($this->textosAMeta('573000000177')), 'nada de B llega a Graph');
        $this->assertSame($bloqueadosAntes + 1, app(OperationsMetrics::class)->blockedSends(now()->subHour()));
        $this->ops('GET', '', $this->beto)->assertOk()->assertJsonPath('data.counters_24h.blocked_sends', $bloqueadosAntes + 1);

        // Un mensaje nuevo de B se guarda y no crea evento.
        $this->webhook($this->b, 'Hola? sigues ahí?', 'wamid.GEN.B.3')->assertOk();
        $nuevo = MarketingMessage::query()->where('meta_message_id', 'wamid.GEN.B.3')->sole();
        $this->assertSame([0, 0], [$this->eventosDe('wamid.GEN.B.3'), $this->llamadasAN8n('wamid.GEN.B.3')]);
        $this->assertSame(UltronScope::REASON_NOT_IN_SCOPE, app(UltronScope::class)->admitsTurn($this->b->fresh(), $nuevo)->reason);

        // A sigue funcionando.
        $turnoA = $this->turno($this->a, 'Hola, sigo interesado', 'wamid.GEN.A.2', 'Perfecto, sigamos. ¿Qué horario te queda mejor?');
        $this->assertSame('sent', $turnoA['commit']['outcome']);

        // Plazas y sesiones conservadas.
        $plaza = UltronCanarySlot::query()->active()->sole();
        $this->assertSame([$plazaAntes->id, $plazaAntes->uuid, $this->a->id], [$plaza->id, $plaza->uuid, (int) $plaza->conversation_id]);
        $this->assertFalse($plaza->isSuspended());
        $this->getJson(self::OPS, $sesionDeBeto)->assertOk()->assertJsonPath('data.mode.effective', 'canary');
        $b = $this->b->fresh();
        $this->assertSame(['open', true, false], [$b->status, (bool) $b->ai_enabled, (bool) $b->human_takeover], 'la conversación de B sigue como estaba');
        $this->assertSame([3, 2], [
            MarketingMessage::query()->where('conversation_id', $this->b->id)->where('direction', MarketingMessage::DIRECTION_INBOUND)->count(),
            $this->salientesDeLaIa($this->b)->count(),
        ], 'sus tres entrantes y sus dos respuestas (una enviada, una bloqueada), intactos');
    }

    // ── 7 · El freno ────────────────────────────────────────────────────────

    public function test_con_el_freno_echado_ni_a_ni_b_crean_evento_ni_envian_y_soltarlo_exige_cuatro_ojos(): void
    {
        $this->listaPreviaEnVerde();
        $this->activarGeneral();
        self::at(now()->addMinute()->toIso8601String());
        $this->graphSaturado = true;
        $this->turno($this->b, 'Hola, quiero información', 'wamid.GEN.B.1', 'Claro, te cuento. ¿Qué te gustaría lograr?');
        $pendiente = $this->salientesDeLaIa($this->b)->whereNull('meta_message_id')->sole();
        $this->graphSaturado = false;

        $this->ops('POST', 'brake/engage', $this->ana, ['reason' => 'Freno de la prueba', 'client_request_id' => (string) Str::uuid()])->assertOk();
        $this->assertSame(1, UltronAbort::open()->count());

        $this->webhook($this->a, 'Hola, sigo interesado', 'wamid.GEN.A.F')->assertOk();
        $this->webhook($this->b, 'Hola? sigues ahí?', 'wamid.GEN.B.F')->assertOk();
        $this->assertSame([0, 0, 0, 0], [$this->eventosDe('wamid.GEN.A.F'), $this->eventosDe('wamid.GEN.B.F'), $this->llamadasAN8n('wamid.GEN.A.F'), $this->llamadasAN8n('wamid.GEN.B.F')]);
        $deA = MarketingMessage::query()->where('meta_message_id', 'wamid.GEN.A.F')->sole();
        $this->decide($deA)->assertStatus(423)->assertJsonPath('code', 'ultron_aborted');

        $textos = count(Http::recorded(fn (Request $q) => str_contains($q->url(), 'graph.facebook.com') && ($q->data()['type'] ?? null) === 'text'));
        self::at(now()->addMinutes(5)->toIso8601String());
        $this->assertSame(0, Artisan::call('marketing:retry-outbox'));
        $this->assertSame([WhatsappOutboxService::STATUS_DEAD, 'ultron_aborted'], [$pendiente->fresh()->status, $pendiente->fresh()->last_error_message]);
        $this->assertSame($textos, count(Http::recorded(fn (Request $q) => str_contains($q->url(), 'graph.facebook.com') && ($q->data()['type'] ?? null) === 'text')), 'ni A ni B envían');

        // Soltarlo: lo pide una persona, no se lo aprueba ella misma, lo aprueba otra.
        $uuid = $this->ops('POST', 'approvals', $this->ana, ['kind' => 'brake_release', 'reason' => 'Revisado', 'client_request_id' => (string) Str::uuid()])
            ->assertCreated()->json('data.uuid');
        $this->ops('POST', "approvals/{$uuid}/decide", $this->ana, ['decision' => 'approve', 'note' => 'Me lo apruebo yo'])
            ->assertForbidden()->assertJsonPath('code', 'four_eyes_required');
        $this->assertSame(1, UltronAbort::open()->count(), 'sigue echado');
        $this->ops('POST', "approvals/{$uuid}/decide", $this->beto, ['decision' => 'approve', 'note' => 'Comprobado por la segunda persona'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(0, UltronAbort::open()->count());

        // Suelto: A y B vuelven a tener turno (el General sigue activo).
        $this->webhook($this->a, 'Ya estoy de vuelta', 'wamid.GEN.A.S')->assertOk();
        $this->webhook($this->b, 'Ya estoy de vuelta', 'wamid.GEN.B.S')->assertOk();
        $this->assertSame([1, 1], [$this->eventosDe('wamid.GEN.A.S'), $this->eventosDe('wamid.GEN.B.S')]);
    }

    // ── 8 · Los controles del General ───────────────────────────────────────

    public function test_en_general_la_atencion_humana_excluye_a_una_conversacion_sin_plaza(): void
    {
        $this->listaPreviaEnVerde();
        $this->activarGeneral();
        self::at(now()->addMinute()->toIso8601String());

        $casos = [
            'human_takeover' => ['human_takeover' => true, 'human_takeover_source' => 'system'],
            'assigned_to_human' => ['assigned_to_admin_id' => $this->beto->id],
            'staff_review_pending' => ['staff_review_pending' => true],
            'recent_human_intervention' => [],
        ];
        $n = 0;
        foreach ($casos as $motivo => $estado) {
            $c = $this->conversacion('30099902'.str_pad((string) ++$n, 2, '0', STR_PAD_LEFT), 'Prospecto '.$motivo);
            $c->forceFill($estado)->save();
            if ($motivo === 'recent_human_intervention') {
                MarketingMessage::create(['conversation_id' => $c->id, 'direction' => MarketingMessage::DIRECTION_OUTBOUND,
                    'sender_type' => MarketingMessage::SENDER_HUMAN, 'body' => 'Hola, te atiende una persona', 'status' => 'sent']);
            }
            $wamid = 'wamid.GEN.H.'.$n;
            $this->webhook($c, 'Hola, quiero información', $wamid)->assertOk();
            $m = MarketingMessage::query()->where('meta_message_id', $wamid)->sole();
            $this->assertSame([0, 0], [$this->eventosDe($wamid), $this->llamadasAN8n($wamid)], $motivo.': no entra');
            $this->assertSame($motivo, app(UltronScope::class)->admitsTurn($c->fresh(), $m)->reason);
        }

        // La misma entrada en una conversación sin atención humana, sí entra.
        $this->webhook($this->b, 'Hola, quiero información', 'wamid.GEN.B.OK')->assertOk();
        $this->assertSame([1, 1], [$this->eventosDe('wamid.GEN.B.OK'), $this->llamadasAN8n('wamid.GEN.B.OK')]);
    }

    public function test_en_general_no_entra_un_mensaje_escrito_antes_de_activar_ni_uno_de_mas_de_15_minutos(): void
    {
        $this->listaPreviaEnVerde();
        $antesDeActivar = now()->subMinute()->timestamp;
        $this->activarGeneral();
        self::at(now()->addMinutes(20)->toIso8601String());

        // Escrito antes de la activación, entregado ahora (la cola de Meta lo trae tarde).
        $this->webhook($this->b, 'Hola, quiero información', 'wamid.GEN.T.1', $antesDeActivar)->assertOk();
        $m = MarketingMessage::query()->where('meta_message_id', 'wamid.GEN.T.1')->sole();
        $this->assertSame([0, 0], [$this->eventosDe('wamid.GEN.T.1'), $this->llamadasAN8n('wamid.GEN.T.1')]);
        $this->assertSame('before_general_activation', app(UltronScope::class)->admitsTurn($this->b->fresh(), $m)->reason);

        // Escrito después de activar pero hace 16 minutos (ventana de 15).
        $this->webhook($this->b, 'Hola, sigo esperando', 'wamid.GEN.T.2', now()->subMinutes(16)->timestamp)->assertOk();
        $m = MarketingMessage::query()->where('meta_message_id', 'wamid.GEN.T.2')->sole();
        $this->assertSame([0, 0], [$this->eventosDe('wamid.GEN.T.2'), $this->llamadasAN8n('wamid.GEN.T.2')]);
        $this->assertSame('stale_inbound', app(UltronScope::class)->admitsTurn($this->b->fresh(), $m)->reason);

        // Escrito hace 14 minutos, sí entra.
        $this->webhook($this->b, 'Hola, ¿me ayudas?', 'wamid.GEN.T.3', now()->subMinutes(14)->timestamp)->assertOk();
        $this->assertSame(1, $this->eventosDe('wamid.GEN.T.3'));
    }

    public function test_en_general_agotado_el_presupuesto_no_entra_y_la_plaza_de_a_no_lo_consume(): void
    {
        $this->listaPreviaEnVerde();
        $this->activarGeneral();
        self::at(now()->addMinute()->toIso8601String());
        $this->webhook($this->b, 'Hola, quiero información', 'wamid.GEN.P.1')->assertOk();
        $this->assertSame(1, $this->eventosDe('wamid.GEN.P.1'));

        // Apretar el presupuesto con el General activo se puede (aflojarlo, no): por hora, lo ya admitido.
        $admitidos = app(UltronScope::class)->admittedTurnsSince(now()->subHour());
        $version = (int) DB::table('marketing_agent_settings')->where('id', 1)->value('operations_version');
        $this->ops('PUT', 'settings', $this->ana, ['operations_version' => $version, 'reason' => 'Apretar el presupuesto',
            'general_budget_turns_per_hour' => $admitidos])->assertOk()->assertJsonPath('changed', true);

        $otra = $this->conversacion('3000000199', 'Prospecto C');
        $this->webhook($otra, 'Hola, quiero información', 'wamid.GEN.P.2')->assertOk();
        $m = MarketingMessage::query()->where('meta_message_id', 'wamid.GEN.P.2')->sole();
        $this->assertSame([0, 0], [$this->eventosDe('wamid.GEN.P.2'), $this->llamadasAN8n('wamid.GEN.P.2')]);
        $this->assertSame('general_budget_exhausted', app(UltronScope::class)->admitsTurn($otra->fresh(), $m)->reason);

        // La plaza de A no pasa por el presupuesto del General.
        $this->webhook($this->a, 'Hola, sigo interesado', 'wamid.GEN.P.A')->assertOk();
        $this->assertSame(1, $this->eventosDe('wamid.GEN.P.A'));
    }

    // ── Andamio ─────────────────────────────────────────────────────────────

    private static function at(string $iso): void
    {
        Carbon::setTestNow(Carbon::parse($iso)->utc());
        CarbonImmutable::setTestNow(CarbonImmutable::parse($iso)->utc());
    }

    private function conversacion(string $telefono, string $nombre): MarketingConversation
    {
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => $telefono,
            'meta_user_id' => '57'.$telefono, 'name' => $nombre, 'status' => MarketingLead::STATUS_NEW]);

        return MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open',
            'ai_enabled' => true, 'human_takeover' => false]);
    }

    /** @param  array<string,mixed>  $cuerpo */
    private function ops(string $metodo, string $ruta, Admin $quien, array $cuerpo = []): TestResponse
    {
        return $this->json($metodo, self::OPS.($ruta === '' ? '' : '/'.$ruta), $cuerpo, $this->actingAsAdmin($quien));
    }

    private function modo(Admin $quien, string $modo): TestResponse
    {
        return $this->ops('POST', 'mode', $quien, ['mode' => $modo, 'reason' => 'Prueba de punta a punta', 'client_request_id' => (string) Str::uuid()]);
    }

    private function listaPrevia(): TestResponse
    {
        return $this->ops('GET', 'general/readiness', $this->ana)->assertOk();
    }

    /** Lo que falta en producción, por la API y con las órdenes reales del vigía y de la guarda. */
    private function listaPreviaEnVerde(): void
    {
        $version = (int) DB::table('marketing_agent_settings')->where('id', 1)->value('operations_version');
        $this->ops('PUT', 'settings', $this->ana, ['operations_version' => $version, 'reason' => 'Límites del General',
            'general_budget_turns_per_hour' => 50, 'general_budget_turns_per_day' => 400, 'general_descent_thresholds' => self::UMBRALES])
            ->assertOk()->assertJsonPath('changed', true);
        foreach (OperationsState::DECLARATION_KEYS as $clave) {
            $this->ops('POST', 'general/declarations', $this->ana, ['key' => $clave, 'note' => 'Hecho y comprobado', 'evidence_ref' => 'ops/evidencia/'.$clave])->assertOk();
        }
        $this->assertSame(0, Artisan::call('ultron:turn-watchdog'));
        $this->assertSame(0, Artisan::call('ultron:operations-guard'));
        $this->assertSame(0, Incident::query()->count(), 'sin incidentes');

        $lista = $this->listaPrevia();
        $this->assertTrue($lista->json('data.ready'), (string) json_encode($lista->json('data.items'), JSON_UNESCAPED_UNICODE));
        $this->assertSame(array_fill_keys(GeneralReadiness::KEYS, 'ok'), array_column($lista->json('data.items'), 'status', 'key'));
    }

    /** Pide Ana; Ana no se lo aprueba (403); aprueba Beto. */
    private function activarGeneral(): void
    {
        $uuid = $this->ops('POST', 'approvals', $this->ana, ['kind' => 'mode_general', 'reason' => 'Lista previa en verde',
            'confirmation_text' => OperationsState::CONFIRMATION_GENERAL, 'client_request_id' => (string) Str::uuid()])->assertCreated()->json('data.uuid');
        $this->ops('POST', "approvals/{$uuid}/decide", $this->ana, ['decision' => 'approve', 'note' => 'Me lo apruebo yo'])
            ->assertForbidden()->assertJsonPath('code', 'four_eyes_required');
        $this->assertSame('canary', DB::table('marketing_agent_settings')->where('id', 1)->value('scope'), 'sin la segunda persona no cambia nada');

        $this->ops('POST', "approvals/{$uuid}/decide", $this->beto, ['decision' => 'approve', 'note' => 'Comprobado por la segunda persona'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $fila = DB::table('marketing_agent_settings')->where('id', 1)->first();
        $this->assertSame(['general', $this->ana->id, $this->beto->id], [$fila->scope, (int) $fila->general_activated_by, (int) $fila->general_approved_by]);
        $this->assertNotNull($fila->general_activated_at);
        $this->ops('GET', '', $this->beto)->assertOk()->assertJsonPath('data.mode.effective', 'general')->assertJsonPath('data.mode.general_active', true);
    }

    /** Un entrante real, firmado como lo firma Meta; `$escritoEn` es la marca de Meta (segundos Unix). */
    private function webhook(MarketingConversation $c, string $texto, string $wamid, ?int $escritoEn = null): TestResponse
    {
        $wa = (string) $c->lead->meta_user_id;
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'metadata' => ['phone_number_id' => self::PHONE_ID],
            'contacts' => [['profile' => ['name' => 'Prospecto sintético'], 'wa_id' => $wa]],
            'messages' => [['from' => $wa, 'timestamp' => (string) ($escritoEn ?? now()->timestamp), 'id' => $wamid, 'type' => 'text', 'text' => ['body' => $texto]]],
        ]]]]]];
        $raw = (string) json_encode($payload);

        return $this->call('POST', '/api/webhooks/meta', [], [], [], [
            'HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $raw, self::META_SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $raw);
    }

    /**
     * Un turno entero como lo hace n8n: webhook → evento → decide → commit.
     *
     * @return array{decide:array<string,mixed>, commit:array<string,mixed>}
     */
    private function turno(MarketingConversation $c, string $texto, string $wamid, string $borrador): array
    {
        $this->webhook($c, $texto, $wamid)->assertOk();
        $entrante = MarketingMessage::query()->where('meta_message_id', $wamid)->sole();
        $this->assertSame($c->id, (int) $entrante->conversation_id);
        $this->eventoHaciaN8n($wamid);
        $decide = $this->decide($entrante)->assertOk()->json();

        return ['decide' => $decide, 'commit' => $this->commit($decide, $entrante, $borrador)->assertOk()->json()];
    }

    private function eventosDe(string $wamid): int
    {
        return MarketingAutomationEvent::query()->where('idempotency_key', $wamid)->count();
    }

    private function llamadasAN8n(string $wamid): int
    {
        return Http::recorded(fn (Request $q) => str_contains($q->url(), 'n8n.example.test') && $q->hasHeader('X-Idempotency-Key', $wamid))->count();
    }

    /** @return array<string,mixed> el cuerpo que n8n recibió para ese mensaje, con la firma comprobada */
    private function eventoHaciaN8n(string $wamid): array
    {
        $peticiones = Http::recorded(fn (Request $q) => str_contains($q->url(), 'n8n.example.test') && $q->hasHeader('X-Idempotency-Key', $wamid));
        $this->assertCount(1, $peticiones, 'un evento, y solo uno, hacia n8n');
        [$peticion] = $peticiones->first();
        $this->assertTrue($peticion->hasHeader('X-IronBody-Signature', hash_hmac('sha256', $peticion->body(), self::N8N_SECRET)), 'firmado con el secreto compartido');
        $cuerpo = $peticion->data();

        return is_array($cuerpo['payload'] ?? null) ? $cuerpo['payload'] : $cuerpo;
    }

    /** Como lo pide S3: negocia los prompts y el contrato de generación del turno de lista. */
    private function decide(MarketingMessage $m): TestResponse
    {
        return $this->postJson('/api/internal/marketing/ai/decide', [
            'conversation_id' => $m->conversation_id, 'message_id' => $m->id,
            'prompt_contract' => 'ultron-prompts/1', 'generation_contract' => self::CONTRATO_DE_LISTA,
        ], ['Authorization' => 'Bearer '.self::SECRET]);
    }

    /** @param  array<string,mixed>  $decide */
    private function commit(array $decide, MarketingMessage $m, string $borrador): TestResponse
    {
        return $this->postJson('/api/internal/marketing/ai/commit', [
            'source_type' => 'inbound_message',
            'source_event_id' => $m->id,
            'idempotency_key' => $m->meta_message_id,
            'conversation_id' => $m->conversation_id,
            'decide_token' => $decide['decide_token'],
            'proposal' => [
                'strategy_goal' => 'collect_data',
                'next_state' => P::GOAL_DISCOVERY,
                'intent' => SalesIntents::GENERAL_INFO,
                'reply_draft' => $borrador,
                'recommended_plan_id' => null,
                'main_barrier' => null,
                'next_best_action' => 'ask_discovery',
                'confidence' => 0.82,
                'tools_requested' => [],
            ],
            'critic' => ['verdict' => 'pass', 'attempt' => 1, 'score' => 0.9],
            'prompts' => ['mode' => $decide['studio_prompts']['mode'] ?? 'legacy', 'bundle_hash' => $decide['studio_prompts']['bundle_hash'] ?? null,
                'reason' => $decide['studio_prompts']['reason'] ?? null, 'flow_rev' => 'S3', 'execution_id' => 'general-e2e'],
        ], ['Authorization' => 'Bearer '.self::SECRET]);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<MarketingMessage> */
    private function salientesDeLaIa(MarketingConversation $c)
    {
        return MarketingMessage::query()->where('conversation_id', $c->id)
            ->where('direction', MarketingMessage::DIRECTION_OUTBOUND)->where('sender_type', MarketingMessage::SENDER_AI);
    }

    /** @return list<string> los textos que salieron hacia Graph para ese número (sin el visto ni el «escribiendo…») */
    private function textosAMeta(string $destino): array
    {
        return Http::recorded(fn (Request $q) => str_contains($q->url(), 'graph.facebook.com') && ($q->data()['type'] ?? null) === 'text'
            && ($q->data()['to'] ?? null) === $destino)
            ->map(fn (array $par) => (string) ($par[0]->data()['text']['body'] ?? ''))
            ->values()->all();
    }

    /** @return array<string,mixed> la oferta firmada (`x.sp`) de un `decide_token` */
    private static function sp(string $token): array
    {
        [$cuerpo] = explode('.', $token);
        $carga = json_decode((string) base64_decode(strtr($cuerpo, '-_', '+/')), true, 32, JSON_THROW_ON_ERROR);

        return (array) ($carga['x']['sp'] ?? []);
    }
}
