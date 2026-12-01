<?php

namespace Tests\Feature\Marketing;

use App\Jobs\SendUltronEventToN8n;
use App\Models\Admin;
use App\Models\Incident;
use App\Models\MarketingAgentSetting;
use App\Models\MarketingAiAction;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Models\UltronAbort;
use App\Services\Marketing\CommercialPhaseMachine as P;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\MarketingManualTakeoverService;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\Prompts\UltronPromptOffer;
use App\Services\Marketing\Ultron\UltronAbortLatch;
use App\Services\Marketing\Ultron\UltronEventEmitter;
use App\Services\Marketing\Ultron\UltronPublishedConfig as Lector;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;

/**
 * El cableado de `UltronScope` en las rutas de ULTRON (Centro de Operaciones, bloque A.1).
 *
 * PARIDAD: con UNA plaza (la antigua canaria de la configuración), cada punto que antes comparaba
 * `canary_conversation_id` con la conversación decide exactamente lo mismo que decidía. La implementación anterior se
 * conserva SOLO aquí, como funciones puras sobre los mismos hechos (techo, freno, pausa e id de la canaria), y se
 * compara con lo que hace hoy el código en una matriz de estados.
 *
 * HUECOS: con el freno echado nada avanza por el job hacia n8n (H3), `decide` (H4) ni `send-message` (H5); el freno
 * falla cerrado con la base caída (H6); el relevo se escribe bajo el cerrojo de la conversación (H7); y con el alcance
 * vacío no nace ningún evento.
 */
class UltronScopeWiringTest extends TestCase
{
    use PromptPublications;
    use RefreshDatabase;

    private const SECRET = 'test-internal-secret';

    private const VERSION_A = 'a0000000-0000-4000-8000-00000000000a';

    private const VERSION_B = 'b0000000-0000-4000-8000-00000000000b';

    private MarketingConversation $canaria;

    private MarketingConversation $otra;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('marketing.ultron.enabled', true);
        config()->set('automation.internal_secret', self::SECRET);
        config()->set('meta.enabled', false);
        config()->set('marketing.ai.enabled', true);
        config()->set('marketing.ai.driver', 'fake');
        config()->set('marketing.ultron.payment_links_enabled', false);
        config()->set('marketing.ultron.webhook_url', 'https://n8n.ejemplo.test/webhook/ultron');
        config()->set('automation.webhook_secret', 'secreto-de-n8n-de-prueba');

        Plan::create(['name' => 'Mensual', 'price' => 80000, 'duration_days' => 30, 'active' => true]);
        $this->canaria = $this->conversacion('3150536026');
        $this->otra = $this->conversacion('3150536027');
        $this->ultronSoloCanaria($this->canaria);
    }

    // ── La implementación anterior, conservada solo aquí ───────────────────────

    /** El prefijo de puertas del emisor de antes (`UltronEventEmitter.php:47-87` en `db838555`). */
    private static function emisorAnterior(bool $techo, bool $freno, bool $pausadoDesdeElEntrante, ?int $canaria, int $conversacion): ?string
    {
        return match (true) {
            ! $techo => 'ultron_disabled',
            $freno => 'ultron_aborted',
            $pausadoDesdeElEntrante => 'agent_paused',
            $canaria !== null && $canaria !== $conversacion => 'not_canary_conversation',
            default => null,
        };
    }

    /**
     * Las puertas del commit de antes (`UltronCommitService.php:397-462`), y lo que venía después con la pausa
     * (`ineligibleReason()` → fila `blocked`). Devuelve [estado HTTP, código o desenlace].
     *
     * @return array{0:int,1:string}
     */
    private static function commitAnterior(bool $techo, bool $freno, bool $pausado, ?int $canaria, int $conversacion): array
    {
        return match (true) {
            ! $techo => [403, 'ultron_disabled'],
            $freno => [403, 'ultron_aborted'],
            $canaria !== null && $canaria !== $conversacion => [403, 'not_canary_conversation'],
            $pausado => [200, 'blocked'],
            default => [200, 'dry_run'],
        };
    }

    /** La parte que elegía `resolve()` antes (`UltronPublishedConfig.php:504-519`): `canary`, `rest` o null (fuera). */
    private static function parteAnterior(string $llave, bool $hayParteCanaria, ?int $canaria, int $conversacion): ?string
    {
        if ($canaria !== null && $canaria === $conversacion) {
            return $hayParteCanaria ? 'canary' : 'rest';
        }

        return $llave === 'all' ? 'rest' : null;
    }

    // ── Paridad ─────────────────────────────────────────────────────────────

    /** @return array<string, array{bool, bool, bool, string}> */
    public static function estados(): array
    {
        $casos = [];
        foreach ([true, false] as $techo) {
            foreach ([false, true] as $freno) {
                foreach ([false, true] as $pausa) {
                    foreach (['canaria', 'otra'] as $quien) {
                        $casos[sprintf('techo=%s · freno=%s · pausa=%s · %s', $techo ? 'sí' : 'no', $freno ? 'sí' : 'no', $pausa ? 'sí' : 'no', $quien)] = [$techo, $freno, $pausa, $quien];
                    }
                }
            }
        }

        return $casos;
    }

    #[DataProvider('estados')]
    public function test_paridad_del_emisor_con_una_plaza(bool $techo, bool $freno, bool $pausa, string $quien): void
    {
        $conversacion = $quien === 'canaria' ? $this->canaria : $this->otra;
        $m = $this->entrante($conversacion, 'hola, cuánto vale?');
        $this->aplica($techo, $freno, $pausa);

        $antes = self::emisorAnterior($techo, $freno, $pausa, (int) $this->canaria->id, (int) $conversacion->id);
        $ahora = (new UltronEventEmitter)->ineligibleReason($conversacion->fresh(), $m, ['message_type' => 'text']);

        $this->assertSame($antes, $ahora);
    }

    #[DataProvider('estados')]
    public function test_paridad_del_commit_con_una_plaza(bool $techo, bool $freno, bool $pausa, string $quien): void
    {
        Http::fake();
        $conversacion = $quien === 'canaria' ? $this->canaria : $this->otra;
        $m = $this->entrante($conversacion, 'hola, quiero información');
        // El token se pide con todo abierto y la conversación en alcance; después se pone el estado de la celda.
        $this->prepararOperacionesUltronPorDefecto();
        $payload = $this->payload($m, $this->decideOk($m));
        $this->ultronSoloCanaria($this->canaria);
        $this->aplica($techo, $freno, $pausa);

        [$estado, $esperado] = self::commitAnterior($techo, $freno, $pausa, (int) $this->canaria->id, (int) $conversacion->id);
        $r = $this->commit($payload)->assertStatus($estado);

        if ($estado === 403) {
            $r->assertJsonPath('code', $esperado);
            $this->assertSame(0, MarketingAiAction::query()->count(), 'un «no» de operación no deja fila');
        } else {
            $r->assertJsonPath('outcome', $esperado);
            if ($esperado === 'blocked') {
                $r->assertJsonPath('blocked_reason', MarketingAgentSwitch::REASON);
            }
        }
        $this->assertSame($esperado === 'dry_run' ? 1 : 0, MarketingMessage::query()->where('direction', 'outbound')->count());
    }

    /** @return array<string, array{string, string, string}> */
    public static function partes(): array
    {
        $casos = [];
        foreach (['canary', 'all'] as $llave) {
            foreach (['B·A', '—·A', 'B·—'] as $forma) {
                $casos["llave={$llave} · {$forma} · canaria"] = [$llave, $forma, 'canaria'];
            }
            $casos["llave={$llave} · B·A · otra"] = [$llave, 'B·A', 'otra'];
        }

        return $casos;
    }

    /**
     * El sello y la parte, con una plaza. La única celda que cambia es la de una conversación SIN plaza con la llave en
     * `all`: antes `resolve()` le daba `rest`, pero ni el commit (403 antes del sello) ni `decide` (fuera de alcance
     * antes de leer la parte) llegaban nunca a pedírselo. Ahora el lector usa el mismo criterio que esas puertas y
     * dice `out_of_scope`; lo observable no cambia, y se fija aquí a la vista.
     */
    #[DataProvider('partes')]
    public function test_paridad_del_sello_con_una_plaza(string $llave, string $forma, string $quien): void
    {
        config()->set('marketing.ultron.studio_config', $llave);
        [$canaria, $resto] = match ($forma) {
            'B·A' => [self::parteV1(self::VERSION_B), self::parteV1(self::VERSION_A)],
            '—·A' => [null, self::parteV1(self::VERSION_A)],
            'B·—' => [self::parteV1(self::VERSION_B), null],
        };
        $this->publicaEntrada(Lector::CONTRACT, $canaria, $resto);
        $conversacion = $quien === 'canaria' ? $this->canaria : $this->otra;

        $antes = self::parteAnterior($llave, $canaria !== null, (int) $this->canaria->id, (int) $conversacion->id);
        if ($quien === 'otra' && $llave === 'all') {
            $this->assertSame('rest', $antes, 'la celda que no era observable');
            $antes = null;
        }
        $sello = (new Lector)->forConversation((int) $conversacion->id);

        $esperado = match (true) {
            $antes === null => [Lector::OUT_OF_SCOPE, null],
            ($antes === 'canary' ? $canaria : $resto) === null => [Lector::LEGACY, null],
            default => [Lector::APPLIED, $antes],
        };
        $this->assertSame($esperado, [$sello['state'], $sello['part']]);
    }

    /** La oferta de prompts (`UltronPromptOffer:142-145`): fuera de la canaria, Legacy `out_of_scope`; dentro, sigue. */
    public function test_paridad_de_la_oferta_de_prompts_con_una_plaza(): void
    {
        config()->set('marketing.ultron.studio_prompts', 'canary');
        config()->set('marketing.ultron.studio_config', 'canary');

        $this->assertSame(['legacy', 'no_publication'], $this->oferta($this->canaria), 'antes, la canaria llegaba al paso 4');
        $this->assertSame(['legacy', 'out_of_scope'], $this->oferta($this->otra), 'antes, otra conversación paraba en el paso 3');

        config()->set('marketing.ultron.studio_prompts', 'off');
        $this->assertSame(['legacy', 'prompts_off'], $this->oferta($this->otra), 'y las llaves siguen antes que el alcance');
    }

    // ── Los huecos, con el freno echado ─────────────────────────────────────

    public function test_con_el_freno_echado_no_nace_ningun_evento(): void
    {
        Http::fake();
        $this->frena();

        $this->assertNull((new UltronEventEmitter)->emit($this->canaria->fresh(), $this->entrante($this->canaria, 'hola'), ['message_type' => 'text']));
        $this->assertSame(0, MarketingAutomationEvent::query()->count());
        Http::assertNothingSent();
    }

    /** H3: un evento nacido antes del freno no llega a n8n. Queda `skipped` con su motivo y el vigía no lo cuenta. */
    public function test_h3_el_job_hacia_n8n_no_sale_con_el_freno_echado(): void
    {
        Http::fake();
        $evento = $this->evento($this->entrante($this->canaria, 'hola'));
        $this->frena();

        SendUltronEventToN8n::dispatchSync($evento->id);

        $this->assertSame([MarketingAutomationEvent::STATUS_SKIPPED, 'ultron_aborted', 0], [$evento->fresh()->status, $evento->fresh()->last_error, (int) $evento->fresh()->attempts]);
        Http::assertNothingSent();
    }

    /** H3: y si la plaza se liberó, tampoco: el modelo no se gasta en un turno que el commit iba a rechazar. */
    public function test_h3_el_job_hacia_n8n_no_sale_si_la_conversacion_salio_del_alcance(): void
    {
        Http::fake();
        $evento = $this->evento($this->entrante($this->canaria, 'hola'));
        $this->ultronSinAlcance();

        SendUltronEventToN8n::dispatchSync($evento->id);

        $this->assertSame([MarketingAutomationEvent::STATUS_SKIPPED, 'not_canary_conversation'], [$evento->fresh()->status, $evento->fresh()->last_error]);
        Http::assertNothingSent();

        // Con la plaza, sale como siempre.
        $this->ultronSoloCanaria($this->canaria);
        $otro = $this->evento($this->entrante($this->canaria, 'sigo aquí'));
        Http::fake(['n8n.ejemplo.test/*' => Http::response(['ok' => true], 200)]);
        SendUltronEventToN8n::dispatchSync($otro->id);
        $this->assertSame(MarketingAutomationEvent::STATUS_SENT, $otro->fresh()->status);
        Http::assertSentCount(1);
    }

    /** H4: `decide` no ofrece nada (ni prompts ni token) con el freno, el techo apagado o fuera de alcance. */
    public function test_h4_decide_responde_423_o_403_antes_de_ofrecer(): void
    {
        $m = $this->entrante($this->canaria, 'hola');
        $evento = $this->evento($m);

        $this->frena();
        $r = $this->decide($m)->assertStatus(423)->assertJsonPath('code', 'ultron_aborted');
        $this->assertNull($r->json('decide_token'));
        app(UltronAbortLatch::class)->release('Prueba', 'fin');

        config()->set('marketing.ultron.enabled', false);
        $this->decide($m)->assertStatus(403)->assertJsonPath('code', 'ultron_disabled');
        config()->set('marketing.ultron.enabled', true);

        $fuera = $this->entrante($this->otra, 'hola');
        $this->decide($fuera)->assertStatus(403)->assertJsonPath('code', 'not_canary_conversation');

        $this->assertNull($evento->fresh()->decide_outcome, 'no es una constancia del vigía: ni pausa ni relevo');
        $this->assertNotNull($this->decideOk($m), 'y con todo en regla, decide ofrece como siempre');
    }

    /** H5: `send-message` escribe como `ai`: el freno, el techo y el alcance le aplican igual que al commit. */
    public function test_h5_send_message_mira_el_freno_el_techo_y_el_alcance(): void
    {
        $enviar = fn (MarketingConversation $c): TestResponse => $this->postJson('/api/internal/marketing/send-message', [
            'conversation_id' => $c->id, 'body' => 'Hola, te escribo del gimnasio.',
        ], $this->cabeceras());

        $this->frena();
        $enviar($this->canaria)->assertStatus(423)->assertJsonPath('code', 'ultron_aborted')->assertJsonPath('sent', false);
        app(UltronAbortLatch::class)->release('Prueba', 'fin');

        $enviar($this->otra)->assertStatus(403)->assertJsonPath('code', 'not_canary_conversation');
        config()->set('marketing.ultron.enabled', false);
        $enviar($this->canaria)->assertStatus(403)->assertJsonPath('code', 'ultron_disabled');
        $this->assertSame(0, MarketingMessage::query()->where('direction', 'outbound')->count(), 'ningún «no» deja mensaje');

        config()->set('marketing.ultron.enabled', true);
        $enviar($this->canaria)->assertOk()->assertJsonPath('dry_run', true);
        $this->assertSame(1, MarketingMessage::query()->where('direction', 'outbound')->count());
    }

    /** H5: la pausa sigue siendo del despachador, como siempre (200, `agent_paused`, sin mensaje). */
    public function test_h5_la_pausa_en_send_message_no_cambia(): void
    {
        $this->pausa();

        $this->postJson('/api/internal/marketing/send-message', ['conversation_id' => $this->canaria->id, 'body' => 'Hola.'], $this->cabeceras())
            ->assertOk()->assertJsonPath('reason', MarketingAgentSwitch::REASON)->assertJsonPath('sent', false);
        $this->postJson('/api/internal/marketing/send-message', ['conversation_id' => $this->otra->id, 'body' => 'Hola.'], $this->cabeceras())
            ->assertStatus(403)->assertJsonPath('code', 'not_canary_conversation');
        $this->assertSame(0, MarketingMessage::query()->where('direction', 'outbound')->count());
    }

    // ── M2 · `send-message` en General sin plaza ────────────────────────────

    /** General activo con la canaria conservando su plaza; la otra, sin plaza (parte `rest`). */
    private function general(int $recencia = 30, int $cortesia = 60): void
    {
        $this->prepararOperacionesUltronPorDefecto();
        MarketingAgentSetting::query()->whereKey(MarketingAgentSwitch::ROW_ID)->update([
            'general_activated_at' => now()->subHour(), 'general_recency_minutes' => $recencia, 'human_cooldown_minutes' => $cortesia,
        ]);
    }

    /** Un turno de ULTRON de la conversación, nacido hace `$hace` minutos. */
    private function turno(MarketingConversation $c, string $estado, int $hace): void
    {
        $m = $this->entrante($c, 'hola');
        $this->evento($m)->forceFill(['status' => $estado, 'created_at' => now()->subMinutes($hace)])->save();
    }

    private function enviaComoIa(MarketingConversation $c): TestResponse
    {
        return $this->postJson('/api/internal/marketing/send-message', ['conversation_id' => $c->id, 'body' => 'Hola, te escribo del gimnasio.'], $this->cabeceras());
    }

    private function salientes(): int
    {
        return MarketingMessage::query()->where('direction', 'outbound')->count();
    }

    public function test_m2_en_general_sin_un_turno_admitido_reciente_no_sale(): void
    {
        $this->general();
        $this->enviaComoIa($this->otra)->assertStatus(403)->assertJsonPath('code', 'no_admitted_ultron_turn')->assertJsonPath('sent', false);

        $this->turno($this->otra, MarketingAutomationEvent::STATUS_SKIPPED, 5);
        $this->enviaComoIa($this->otra)->assertStatus(403)->assertJsonPath('code', 'no_admitted_ultron_turn');
        $this->turno($this->otra, MarketingAutomationEvent::STATUS_SENT, 90);
        $this->enviaComoIa($this->otra)->assertStatus(403)->assertJsonPath('code', 'no_admitted_ultron_turn');
        $this->general(recencia: 15);
        $this->turno($this->otra, MarketingAutomationEvent::STATUS_SENT, 20);
        $this->enviaComoIa($this->otra)->assertStatus(403)->assertJsonPath('code', 'no_admitted_ultron_turn');

        $this->assertSame(0, $this->salientes(), 'saltado, anterior a la activación o fuera de la recencia: ninguno respalda el envío');
    }

    public function test_m2_en_general_con_un_turno_admitido_reciente_sale(): void
    {
        $this->general();
        $this->turno($this->otra, MarketingAutomationEvent::STATUS_SENT, 5);

        $this->enviaComoIa($this->otra)->assertOk()->assertJsonPath('dry_run', true);
        $this->assertSame(1, $this->salientes());
    }

    public function test_m2_en_general_no_sale_donde_atiende_una_persona(): void
    {
        $admin = Admin::create(['name' => 'Asesor', 'email' => 'asesor-'.uniqid().'@ironbody.test', 'password' => 'secret-password', 'role' => Admin::ROLE_SUPER_ADMIN, 'status' => 'active']);
        $this->general();
        $this->turno($this->otra, MarketingAutomationEvent::STATUS_SENT, 5);

        $casos = [
            'assigned_to_human' => ['assigned_to_admin_id' => $admin->id],
            'human_takeover' => ['human_takeover' => true, 'human_takeover_source' => 'system'],
            'staff_review_pending' => ['staff_review_pending' => true],
        ];
        foreach ($casos as $motivo => $estado) {
            $this->otra->forceFill($estado)->save();
            $this->enviaComoIa($this->otra)->assertStatus(403)->assertJsonPath('code', $motivo);
            $this->otra->forceFill(['assigned_to_admin_id' => null, 'human_takeover' => false, 'human_takeover_source' => null, 'staff_review_pending' => false])->save();
        }
        MarketingMessage::create([
            'conversation_id' => $this->otra->id, 'direction' => MarketingMessage::DIRECTION_OUTBOUND,
            'sender_type' => MarketingMessage::SENDER_HUMAN, 'body' => 'le atiende una persona', 'status' => 'sent',
        ]);
        $this->enviaComoIa($this->otra)->assertStatus(403)->assertJsonPath('code', 'recent_human_intervention');

        $this->assertSame(1, $this->salientes(), 'solo el de la persona: ningún mensaje de la máquina');
    }

    public function test_m2_en_general_sin_conversacion_no_sale_ni_la_crea(): void
    {
        $this->general();
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3150536099', 'meta_user_id' => '573150536099', 'name' => 'Nuevo', 'status' => MarketingLead::STATUS_NEW]);

        $this->postJson('/api/internal/marketing/send-message', ['marketing_lead_id' => $lead->id, 'body' => 'Hola.'], $this->cabeceras())
            ->assertStatus(403)->assertJsonPath('code', 'no_conversation');
        $this->assertSame(0, MarketingConversation::query()->where('lead_id', $lead->id)->count());
        $this->assertSame(0, $this->salientes());
    }

    /** Con plaza, `send-message` decide igual que antes, también en General: no le hace falta un turno admitido. */
    public function test_m2_con_plaza_igual_que_antes(): void
    {
        $this->general();

        $this->enviaComoIa($this->canaria)->assertOk()->assertJsonPath('dry_run', true);
        $this->assertSame(1, $this->salientes());
    }

    /** H6: con la base caída, el freno se da por echado, deja un ERROR y UN incidente que suma ocurrencias. */
    public function test_h6_el_freno_falla_cerrado_con_la_base_caida(): void
    {
        Log::spy();
        $caida = true;
        DB::connection()->beforeExecuting(static function (string $sql, array $bindings, $conexion) use (&$caida): void {
            if ($caida && str_contains($sql, 'ultron_aborts')) {
                $pdo = new PDOException('SQLSTATE[08006]: could not connect to server');
                (new ReflectionProperty(Exception::class, 'code'))->setValue($pdo, '08006');

                throw new QueryException($conexion->getName(), $sql, $bindings, $pdo);
            }
        });

        $latch = app(UltronAbortLatch::class);
        $this->assertTrue($latch->engaged(), 'un freno que no se puede leer está echado');
        $this->assertTrue($latch->engaged());
        $this->assertSame('ultron_aborted', (new UltronEventEmitter)->ineligibleReason($this->canaria->fresh(), $this->entrante($this->canaria, 'hola'), ['message_type' => 'text']));

        $incidente = Incident::query()->sole();
        $this->assertSame(['ultron', UltronAbortLatch::INCIDENT_KIND, Incident::SEVERITY_HIGH], [$incidente->source, $incidente->kind, $incidente->severity]);
        $this->assertSame(3, (int) $incidente->occurrences, 'deduplicado: una clase, tres ocurrencias');
        $this->assertSame(['error_class' => 'QueryException'], $incidente->evidence, 'sin el mensaje del error');
        Log::shouldHaveReceived('error')->withArgs(fn (string $evento, array $contexto = []): bool => $evento === 'ultron.abort.unreadable' && ($contexto['error_class'] ?? null) === 'QueryException');

        $caida = false;
        $this->assertFalse($latch->engaged(), 'con la base de vuelta, se lee lo que hay');
    }

    /** H7: el relevo se escribe con el cerrojo de la conversación tomado (el de la ingesta y el commit). */
    public function test_h7_el_relevo_se_escribe_bajo_el_cerrojo_de_la_conversacion(): void
    {
        $clave = 'marketing:conversation:'.$this->canaria->id;
        $libreAlGuardar = null;
        MarketingConversation::saving(function (MarketingConversation $c) use ($clave, &$libreAlGuardar): void {
            if ($c->human_takeover && $libreAlGuardar === null) {
                $intento = Cache::lock($clave, 5);
                $libreAlGuardar = $intento->get();
                if ($libreAlGuardar) {
                    $intento->release();
                }
            }
        });

        app(MarketingManualTakeoverService::class)->takeover($this->canaria, null, 'prueba');

        $this->assertFalse($libreAlGuardar, 'el relevo se guardó con el cerrojo de la conversación tomado');
        $this->assertTrue((bool) $this->canaria->fresh()->human_takeover);
        $this->assertTrue(Cache::lock($clave, 5)->get(), 'y lo suelta al terminar');
    }

    // ── El alcance vacío ────────────────────────────────────────────────────

    public function test_con_el_alcance_vacio_no_nace_ningun_evento(): void
    {
        Http::fake();
        $this->ultronSinAlcance();

        $m = $this->entrante($this->canaria, 'hola');
        $this->assertSame('not_canary_conversation', (new UltronEventEmitter)->ineligibleReason($this->canaria->fresh(), $m, ['message_type' => 'text']));
        $this->assertNull((new UltronEventEmitter)->emit($this->canaria->fresh(), $m, ['message_type' => 'text']));
        $this->assertSame(0, MarketingAutomationEvent::query()->count());
        Http::assertNothingSent();
    }

    // ── Ayudantes ───────────────────────────────────────────────────────────

    private function conversacion(string $telefono): MarketingConversation
    {
        $lead = MarketingLead::create([
            'channel' => 'whatsapp', 'source' => 'inbound', 'phone' => $telefono, 'meta_user_id' => '57'.$telefono,
            'name' => 'Prospecto', 'status' => MarketingLead::STATUS_NEW,
        ]);

        return MarketingConversation::create([
            'lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false,
        ]);
    }

    private function entrante(MarketingConversation $c, string $texto): MarketingMessage
    {
        return MarketingMessage::create([
            'conversation_id' => $c->id, 'direction' => MarketingMessage::DIRECTION_INBOUND,
            'sender_type' => MarketingMessage::SENDER_LEAD, 'body' => $texto, 'meta_message_id' => 'wamid.'.uniqid(), 'status' => 'received',
        ]);
    }

    private function evento(MarketingMessage $m): MarketingAutomationEvent
    {
        return MarketingAutomationEvent::create([
            'event_type' => MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED, 'lead_id' => $m->conversation->lead_id,
            'conversation_id' => $m->conversation_id, 'message_id' => $m->id, 'payload_json' => ['message_id' => $m->id],
            'status' => MarketingAutomationEvent::STATUS_PENDING, 'idempotency_key' => 'evt:'.$m->id,
        ]);
    }

    /** El estado de una celda: el techo, el freno y la pausa (puesta ahora, después del entrante). */
    private function aplica(bool $techo, bool $freno, bool $pausa): void
    {
        config()->set('marketing.ultron.enabled', $techo);
        if ($freno) {
            $this->frena();
        }
        if ($pausa) {
            $this->pausa();
        }
    }

    private function frena(): void
    {
        UltronAbort::query()->create(['reason' => UltronAbort::REASON_MANUAL, 'engaged_by' => 'Prueba', 'engaged_at' => now()]);
    }

    private function pausa(): void
    {
        MarketingAgentSetting::query()->whereKey(MarketingAgentSwitch::ROW_ID)->update(['paused' => true, 'paused_at' => now()->addSecond()]);
    }

    /** @return array{0:string,1:?string} */
    private function oferta(MarketingConversation $c): array
    {
        $r = (new UltronPromptOffer)->forConversation((int) $c->id)['response'];

        return [$r['mode'], $r['reason']];
    }

    private function cabeceras(): array
    {
        return ['Authorization' => 'Bearer '.self::SECRET];
    }

    private function decide(MarketingMessage $m): TestResponse
    {
        return $this->postJson('/api/internal/marketing/ai/decide', ['conversation_id' => $m->conversation_id, 'message_id' => $m->id], $this->cabeceras());
    }

    private function decideOk(MarketingMessage $m): string
    {
        return (string) $this->decide($m)->assertOk()->json('decide_token');
    }

    private function payload(MarketingMessage $m, string $token): array
    {
        return [
            'source_type' => 'inbound_message',
            'source_event_id' => $m->id,
            'idempotency_key' => $m->meta_message_id,
            'conversation_id' => $m->conversation_id,
            'decide_token' => $token,
            'proposal' => [
                'strategy_goal' => 'collect_data',
                'next_state' => P::GOAL_DISCOVERY,
                'intent' => SalesIntents::GENERAL_INFO,
                'reply_draft' => 'Claro, te cuento. ¿Qué te gustaría lograr?',
                'recommended_plan_id' => null,
                'main_barrier' => null,
                'next_best_action' => 'ask_discovery',
                'confidence' => 0.82,
                'tools_requested' => [],
            ],
            'critic' => ['verdict' => 'pass', 'attempt' => 1, 'score' => 0.9],
        ];
    }

    private function commit(array $payload): TestResponse
    {
        return $this->postJson('/api/internal/marketing/ai/commit', $payload, $this->cabeceras());
    }
}
