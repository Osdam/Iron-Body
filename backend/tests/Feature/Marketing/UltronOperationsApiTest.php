<?php

namespace Tests\Feature\Marketing;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\UltronAbort;
use App\Models\UltronCanarySlot;
use App\Models\UltronOperationEvent;
use App\Services\Marketing\Ultron\Operations\OperationsReadModel;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDOException;
use ReflectionProperty;
use Tests\TestCase;

/**
 * EL CENTRO DE OPERACIONES DE ULTRON, por su API (contrato 01-12-2026, §5 y §6): la forma JSON de cada ruta (la
 * consume el CRM), las llaves por ruta (403), los rangos (422), la versión optimista (409), las plazas (bloqueos,
 * avisos, idempotencia, capacidad sin expulsar) y la regla de Mercadeo (409 `general_requires_operations`).
 *
 * Estado declarado: cada prueba arranca en Canarios sin plazas (`ultronSinAlcance`), salvo las que declaran otro.
 */
class UltronOperationsApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/admin/ultron/operations';

    private Admin $owner;

    private MarketingConversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('marketing.ultron.enabled', true);
        $this->ultronSinAlcance();
        // Los valores con los que nace la fila en producción (migración 100001): sin presupuestos ni umbrales.
        DB::table('marketing_agent_settings')->where('id', 1)->update(['general_budget_turns_per_hour' => null,
            'general_budget_turns_per_day' => null, 'general_recency_minutes' => 15, 'human_cooldown_minutes' => 1440]);
        $this->owner = $this->admin('Propietario', Admin::ROLE_SUPER_ADMIN);
        $this->conversation = $this->conversacion('Prospecto Sintético Uno', '3000000101');
    }

    // ── Andamio ─────────────────────────────────────────────────────────────

    private function admin(string $name, string $role): Admin
    {
        return Admin::create(['name' => $name, 'email' => Str::slug($name).'-'.uniqid().'@ironbody.test',
            'password' => 'secret-password', 'role' => $role, 'status' => 'active']);
    }

    private function as(Admin $admin): array
    {
        return $this->actingAsAdmin($admin);
    }

    private function conversacion(string $nombre, string $telefono, array $extra = []): MarketingConversation
    {
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => $telefono,
            'meta_user_id' => '57'.$telefono, 'name' => $nombre, 'status' => MarketingLead::STATUS_NEW]);

        return MarketingConversation::create(array_merge(['lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open',
            'ai_enabled' => true, 'human_takeover' => false, 'last_inbound_at' => now()], $extra));
    }

    private function asignar(MarketingConversation $c, ?Admin $quien = null, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::BASE.'/slots', array_merge(['conversation_id' => $c->id, 'pinned' => false,
            'reason' => 'Prueba real de WhatsApp', 'client_request_id' => (string) Str::uuid()], $extra), $this->as($quien ?? $this->owner));
    }

    private function version(): int
    {
        return (int) DB::table('marketing_agent_settings')->where('id', 1)->value('operations_version');
    }

    // ── §6: la forma de cada ruta ───────────────────────────────────────────

    public function test_get_operations_tiene_la_forma_del_contrato(): void
    {
        $r = $this->getJson(self::BASE, $this->as($this->owner))->assertOk();

        $this->assertSame(['mode', 'brake', 'versions', 'settings', 'slots', 'counters_24h', 'health', 'can', 'generated_at'], array_keys($r->json('data')));
        $this->assertSame(['effective', 'scope', 'paused', 'ceiling_enabled', 'general_active'], array_keys($r->json('data.mode')));
        $this->assertSame(['engaged', 'reason', 'engaged_at', 'engaged_by', 'pending_release'], array_keys($r->json('data.brake')));
        $this->assertSame(['canary', 'published', 'head_seq', 'compiler_ok', 'unavailable_reason'], array_keys($r->json('data.versions')));
        $this->assertSame(['operations_version', 'canary_capacity', 'canary_auto_assign', 'canary_auto_max_per_hour', 'canary_auto_recent_hours',
            'canary_idle_minutes', 'canary_long_occupancy_minutes', 'human_cooldown_minutes', 'general_recency_minutes',
            'general_budget_turns_per_hour', 'general_budget_turns_per_day', 'general_descent_thresholds'], array_keys($r->json('data.settings')));
        $this->assertSame(['capacity', 'occupied', 'available', 'pinned', 'suspended', 'expiring_soon', 'overdue', 'long_occupancy', 'over_capacity'], array_keys($r->json('data.slots')));
        $this->assertSame(['turns', 'admissions', 'auto_rejections', 'releases', 'handoffs', 'blocked_sends', 'generation_errors', 'delivery_errors', 'suspensions'], array_keys($r->json('data.counters_24h')));
        $this->assertSame(['watchdog_last_run_at', 'orphans_in_window', 'queue_pending', 'failed_jobs_24h', 'unavailable'], array_keys($r->json('data.health')));
        $this->assertSame(['view', 'manage', 'brake_engage', 'brake_release', 'mode_general', 'pause', 'me_admin_id'], array_keys($r->json('data.can')));

        $r->assertJsonPath('data.mode.effective', 'canary')
            ->assertJsonPath('data.mode.scope', 'canary')
            ->assertJsonPath('data.mode.general_active', false)
            ->assertJsonPath('data.brake.engaged', false)
            ->assertJsonPath('data.settings.general_budget_turns_per_hour', null)
            ->assertJsonPath('data.settings.general_descent_thresholds', null)
            ->assertJsonPath('data.slots.capacity', 1)
            ->assertJsonPath('data.slots.occupied', 0)
            ->assertJsonPath('data.can.me_admin_id', $this->owner->id)
            ->assertJsonPath('data.can.mode_general', true);
        // La cola de la suite es síncrona: el indicador no se inventa, se declara no disponible.
        $this->assertContains('queue_pending', $r->json('data.health.unavailable'));
        $this->assertNull($r->json('data.health.queue_pending'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $r->json('data.generated_at'));
    }

    public function test_plazas_candidatas_eventos_aprobaciones_y_lista_previa_tienen_su_forma(): void
    {
        $this->asignar($this->conversation)->assertCreated();
        MarketingAiAction::create(['lead_id' => $this->conversation->lead_id, 'conversation_id' => $this->conversation->id,
            'action_type' => 'reply', 'status' => 'executed', 'source_type' => 'inbound_message', 'source_event_id' => 1,
            'idempotency_key' => 'act:forma', 'metadata' => ['outbound' => ['message_id' => 9], 'studio' => ['state' => 'applied',
                'part' => 'canary', 'version' => 'd11d7485-0000-4000-8000-000000000000']]]);

        $plazas = $this->getJson(self::BASE.'/slots?status=active', $this->as($this->owner))->assertOk();
        $this->assertSame(['current_page', 'per_page', 'total', 'last_page'], array_keys($plazas->json('meta')));
        $plaza = $plazas->json('data.0');
        $this->assertSame(['uuid', 'slot_no', 'status', 'pinned', 'origin', 'conversation', 'assigned_at', 'assigned_by', 'reason',
            'idle_expires_at', 'long_occupancy', 'suspended_at', 'suspend_reason', 'released_at', 'release_reason', 'served', 'last_turn'], array_keys($plaza));
        $this->assertSame(['id', 'lead_name', 'phone_last4', 'status', 'last_inbound_at', 'last_outbound_at', 'human_takeover',
            'assigned_to_human', 'staff_review_pending'], array_keys($plaza['conversation']));
        $this->assertSame('Prospecto S.', $plaza['conversation']['lead_name'], 'nombre de pila e inicial del apellido');
        $this->assertSame('0101', $plaza['conversation']['phone_last4'], 'nunca el teléfono completo');
        $this->assertStringNotContainsString('3000000101', (string) $plazas->getContent());
        $this->assertSame(['version8' => 'd11d7485', 'part' => 'canary', 'mode' => 'studio', 'at' => $plaza['served']['at']], $plaza['served']);
        $this->assertSame('sent', $plaza['last_turn']['outcome']);
        $this->assertSame('Propietario', $plaza['assigned_by']);

        $candidatas = $this->getJson(self::BASE.'/candidates?q=0101', $this->as($this->owner))->assertOk();
        $this->assertSame(['id', 'lead_name', 'phone_last4', 'status', 'last_inbound_at', 'has_slot', 'eligibility'], array_keys($candidatas->json('data.0')));
        $this->assertSame(['eligible', 'blockers', 'warnings'], array_keys($candidatas->json('data.0.eligibility')));
        $candidatas->assertJsonPath('data.0.has_slot', true)->assertJsonPath('data.0.eligibility.blockers', ['already_assigned']);
        $this->getJson(self::BASE.'/candidates?q=Prospecto', $this->as($this->owner))->assertOk()->assertJsonPath('data.0.id', $this->conversation->id);
        $this->getJson(self::BASE.'/candidates?q='.$this->conversation->id, $this->as($this->owner))->assertOk()->assertJsonPath('data.0.id', $this->conversation->id);

        $eventos = $this->getJson(self::BASE.'/events?event=slot.assigned', $this->as($this->owner))->assertOk();
        $this->assertSame(['uuid', 'event', 'mode', 'slot_id', 'conversation_id', 'actor', 'reason', 'data', 'created_at'], array_keys($eventos->json('data.0')));
        $this->assertSame(['type' => 'admin', 'name' => 'Propietario'], $eventos->json('data.0.actor'));
        $this->assertSame(['current_page', 'per_page', 'total', 'last_page'], array_keys($eventos->json('meta')));

        $this->getJson(self::BASE.'/approvals?status=all', $this->as($this->owner))->assertOk()->assertExactJson(['ok' => true, 'data' => []]);

        $lista = $this->getJson(self::BASE.'/general/readiness', $this->as($this->owner))->assertOk();
        $this->assertSame(['ready', 'hash', 'items'], array_keys($lista->json('data')));
        $this->assertSame(['brake_released', 'no_orphans', 'published_version', 'catalog_benefits', 'budgets_configured',
            'descent_thresholds_configured', 'security_declarations', 'forbidden_phrases_evaluated', 'no_serious_incidents',
            'human_rules_active', 'operations_code'], array_column($lista->json('data.items'), 'key'));
        foreach ($lista->json('data.items') as $item) {
            $this->assertSame(['key', 'status', 'label', 'detail'], array_keys($item));
            $this->assertContains($item['status'], ['ok', 'fail', 'unknown']);
        }
        $this->assertFalse($lista->json('data.ready'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $lista->json('data.hash'));
    }

    /** Ajuste del lead (01-12): `to` con una FECHA sola incluye ese día entero; con hora, corta en esa hora. */
    public function test_el_filtro_to_con_solo_fecha_incluye_el_dia_entero(): void
    {
        foreach (['2026-11-30 23:10:00', '2026-12-01 10:00:00', '2026-12-01 23:59:30', '2026-12-02 00:30:00'] as $i => $cuando) {
            UltronOperationEvent::query()->create(['uuid' => (string) Str::uuid(), 'event' => 'settings.changed', 'actor_type' => 'system',
                'actor_name' => 'prueba', 'reason' => 'evento '.$i, 'created_at' => \Illuminate\Support\Carbon::parse($cuando)]);
        }
        $motivos = fn (string $query) => array_column($this->getJson(self::BASE.'/events?'.$query, $this->as($this->owner))->assertOk()->json('data'), 'reason');

        $this->assertEqualsCanonicalizing(['evento 0', 'evento 1', 'evento 2'], $motivos('to=2026-12-01'), 'el 1 de diciembre entero, hasta su último segundo');
        $this->assertEqualsCanonicalizing(['evento 1', 'evento 2'], $motivos('from=2026-12-01&to=2026-12-01'));
        $this->assertEqualsCanonicalizing(['evento 0'], $motivos('to=2026-12-01T09:00:00'), 'con hora, corta en esa hora');
        $this->assertEqualsCanonicalizing(['evento 3'], $motivos('from=2026-12-02'));
    }

    /**
     * Ajuste del lead (01-12): el bloque A deja un saliente de la IA retenido por el alcance en `dead`, con el código en
     * `last_error_message` y en `metadata.failure.code`. Eso cuenta como envío bloqueado, no como error de entrega.
     */
    public function test_los_contadores_separan_los_bloqueados_del_alcance_de_los_errores_de_entrega(): void
    {
        $saliente = function (string $status, ?string $codigo, int $haceHoras = 0): void {
            $m = MarketingMessage::create(['conversation_id' => $this->conversation->id, 'direction' => 'outbound', 'sender_type' => 'ai',
                'body' => 'respuesta', 'status' => $status, 'last_error_message' => $codigo,
                'metadata' => $codigo === null ? null : ['failure' => ['code' => $codigo]]]);
            if ($haceHoras > 0) {
                DB::table('marketing_messages')->where('id', $m->id)->update(['updated_at' => now()->subHours($haceHoras)]);
            }
        };
        foreach (['ultron_disabled', 'ultron_aborted', 'agent_paused', 'not_canary_conversation', 'canary_slot_suspended', 'scope_unavailable', 'not_canary'] as $codigo) {
            $saliente('dead', $codigo);
        }
        $saliente('dead', 'ultron_aborted', 30);         // fuera de las 24 horas
        $saliente('dead', 'delivery_outcome_unknown');   // un error de entrega de verdad
        $saliente('failed', null);                       // y otro, a la espera de reintento
        MarketingMessage::create(['conversation_id' => $this->conversation->id, 'direction' => 'outbound', 'sender_type' => 'human',
            'body' => 'una persona', 'status' => 'dead', 'last_error_message' => 'agent_paused']);  // no es de la IA

        $this->getJson(self::BASE, $this->as($this->owner))->assertOk()
            ->assertJsonPath('data.counters_24h.blocked_sends', 7)
            ->assertJsonPath('data.counters_24h.delivery_errors', 2);
    }

    /**
     * 02-12-2026 (simulación de los límites del General con 30 días reales): un turno `superseded` NO es un envío
     * bloqueado. La persona volvió a escribir antes de la respuesta; ese turno no sale y contesta el de su mensaje más
     * reciente. Los demás motivos con que el commit bloquea un turno siguen contando.
     */
    public function test_un_turno_sustituido_por_un_mensaje_mas_reciente_no_cuenta_como_envio_bloqueado(): void
    {
        $turno = function (string $clave, ?string $motivo): void {
            MarketingAiAction::create(['lead_id' => $this->conversation->lead_id, 'conversation_id' => $this->conversation->id,
                'action_type' => 'reply', 'status' => $motivo === null ? 'executed' : 'skipped', 'source_type' => 'inbound_message',
                'source_event_id' => 1, 'idempotency_key' => 'act:'.$clave,
                'metadata' => $motivo === null ? ['outbound' => ['message_id' => 9]] : ['blocked_reason' => $motivo]]);
        };
        foreach (range(1, 3) as $i) {
            $turno('sustituido'.$i, 'superseded');
        }
        $turno('guarda', 'guardrail_blocked');
        $turno('alcance', 'not_canary_conversation');
        $turno('enviado', null);
        // G-1: una persona contestó después del entrante; tampoco es un envío bloqueado.
        $turno('persona', 'human_replied');

        $this->getJson(self::BASE, $this->as($this->owner))->assertOk()
            ->assertJsonPath('data.counters_24h.blocked_sends', 2);
    }

    /**
     * 02-12-2026 (G-1): un envío diferido cancelado porque la persona volvió a escribir (`superseded`) o porque una
     * persona del equipo contestó (`human_replied`) queda en `dead` con ese motivo; no es ni un bloqueo ni un error de
     * entrega. Un `dead` de verdad sí cuenta como error de entrega.
     */
    public function test_un_envio_diferido_cancelado_por_sustitucion_o_respuesta_humana_no_es_error_de_entrega(): void
    {
        foreach (['superseded', 'human_replied', 'delivery_outcome_unknown'] as $codigo) {
            MarketingMessage::create(['conversation_id' => $this->conversation->id, 'direction' => 'outbound', 'sender_type' => 'ai',
                'body' => 'respuesta', 'status' => 'dead', 'last_error_message' => $codigo]);
        }

        $this->getJson(self::BASE, $this->as($this->owner))->assertOk()
            ->assertJsonPath('data.counters_24h.delivery_errors', 1)
            ->assertJsonPath('data.counters_24h.blocked_sends', 0);
    }

    /**
     * Ronda F1 (B5): `candidates` solo admite un id, EXACTAMENTE 4 cifras o un nombre de 3 letras o más (lo demás, 422
     * con la forma del contrato); cada búsqueda deja un rastro con la persona, el TIPO y cuántas salieron (nunca el
     * texto buscado), y tiene su propio limitador: 30 por minuto y credencial.
     */
    public function test_buscar_candidatas_valida_el_texto_deja_rastro_sin_el_y_tiene_su_limitador(): void
    {
        $log = Log::spy();
        Log::shouldReceive('channel')->andReturn($log);
        Log::shouldReceive('getFacadeRoot')->andReturn($log);
        $cabeceras = $this->as($this->owner);   // UNA credencial: el limitador cuenta por credencial
        $peticiones = 0;
        $buscar = function (string $q) use ($cabeceras, &$peticiones): \Illuminate\Testing\TestResponse {
            $peticiones++;

            return $this->getJson(self::BASE.'/candidates?q='.rawurlencode($q), $cabeceras);
        };

        foreach (['Pr', 'a1b2', '+573000000101', '300-000', '%%%', 'Ale%', 'Ana_', '123456789012345678901'] as $malo) {
            $buscar($malo)->assertStatus(422)->assertJsonPath('code', 'validation_failed')
                ->assertJsonStructure(['message', 'code', 'details' => ['errors' => ['q']]]);
        }
        $this->getJson(self::BASE.'/candidates', $cabeceras)->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        $peticiones++;

        $buscar('Prospecto')->assertOk()->assertJsonPath('data.0.id', $this->conversation->id);
        $buscar('0101')->assertOk()->assertJsonPath('data.0.id', $this->conversation->id);
        $buscar((string) $this->conversation->id)->assertOk()->assertJsonCount(1, 'data');
        $buscar('Zoe')->assertOk()->assertJsonCount(0, 'data');

        foreach ([['name', 1], ['last4', 1], ['id', 1], ['name', 0]] as [$tipo, $cuantas]) {
            $log->shouldHaveReceived('info')->withArgs(fn (string $evento, array $c = []): bool => $evento === 'ultron.operations.candidates_searched'
                && $c['admin_id'] === $this->owner->id && $c['search_type'] === $tipo && $c['results'] === $cuantas);
        }
        $log->shouldHaveReceived('info')->withArgs(fn (string $evento): bool => $evento === 'ultron.operations.candidates_searched')->times(4);
        $sobre = array_flip(['event', 'service', 'environment', 'release', 'host', 'correlation_id', 'conversation_id', 'agent_run_id']);
        $log->shouldNotHaveReceived('info', [\Mockery::any(), \Mockery::on(fn ($c): bool => is_array($c)
            && preg_match('/Prospecto|Zoe|0101/', (string) json_encode(array_diff_key($c, $sobre))) === 1)]);

        // El limitador propio: 30 por minuto y credencial (también cuentan las rechazadas); otra credencial sigue.
        while ($peticiones < 30) {
            $buscar('Prospecto')->assertOk();
        }
        $buscar('Prospecto')->assertStatus(429)->assertJsonPath('code', 'too_many_searches');
        $this->getJson(self::BASE.'/candidates?q=Prospecto', $this->as($this->owner))->assertOk();
        // Y el resto de lecturas no gasta ese cupo ni lo comparte.
        $this->getJson(self::BASE, $cabeceras)->assertOk();
    }

    /**
     * Ronda F1 (R6): si el freno no se puede leer, el panel no lo enseña «suelto»: `engaged: null` y `brake` en
     * `health.unavailable` (las puertas, con el mismo fallo, lo dan por echado: H6).
     */
    public function test_si_el_freno_no_se_puede_leer_no_se_ensena_suelto(): void
    {
        $cabeceras = $this->as($this->owner);
        DB::connection()->beforeExecuting(static function (string $sql, array $bindings, $conexion): void {
            if (str_contains($sql, 'ultron_aborts')) {
                $pdo = new PDOException('SQLSTATE[08006]: could not connect to server');
                (new ReflectionProperty(Exception::class, 'code'))->setValue($pdo, '08006');

                throw new QueryException($conexion->getName(), $sql, $bindings, $pdo);
            }
        });

        $r = $this->getJson(self::BASE, $cabeceras)->assertOk();

        $this->assertNull($r->json('data.brake.engaged'), 'ni echado ni suelto: no se sabe');
        $this->assertNull($r->json('data.brake.pending_release'));
        $this->assertContains('brake', $r->json('data.health.unavailable'));
    }

    /**
     * Ronda F1 (R8): un nombre de perfil con 5 cifras o más (el teléfono, también escrito con espacios o guiones) no se
     * enseña: `lead_name` null, y esas cifras no salen en la respuesta.
     */
    public function test_un_nombre_de_perfil_con_cifras_no_se_ensena(): void
    {
        foreach (['3000000101', 'Juan 3000000101', '+57 300 000 0101', '(300) 000-0101', 'Ana 12345', '57300.000.01'] as $nombre) {
            $this->assertNull(OperationsReadModel::leadName($nombre), $nombre);
        }
        $this->assertSame('Prospecto S.', OperationsReadModel::leadName('Prospecto Sintético Uno'));
        $this->assertSame('María', OperationsReadModel::leadName('María'));

        $telefono = $this->conversacion('3157778899', '3157778899');
        $this->asignar($telefono)->assertCreated()->assertJsonPath('data.conversation.lead_name', null);
        $r = $this->getJson(self::BASE.'/candidates?q=8899', $this->as($this->owner))->assertOk()
            ->assertJsonPath('data.0.id', $telefono->id)->assertJsonPath('data.0.lead_name', null)->assertJsonPath('data.0.phone_last4', '8899');
        $this->assertStringNotContainsString('315777', (string) $r->getContent());
        $this->assertStringNotContainsString('315777', (string) $this->getJson(self::BASE.'/slots', $this->as($this->owner))->assertOk()->getContent());
    }

    // ── §5.4: las llaves por ruta ───────────────────────────────────────────

    /** @return list<array{0:string,1:string,2:array<string,mixed>}> */
    private function rutas(string $uuid): array
    {
        $cid = (string) Str::uuid();

        return [
            ['GET', self::BASE, []],
            ['GET', self::BASE.'/slots', []],
            ['GET', self::BASE.'/candidates?q=12', []],
            ['GET', self::BASE.'/approvals', []],
            ['GET', self::BASE.'/general/readiness', []],
            ['GET', self::BASE.'/events', []],
            ['POST', self::BASE.'/slots', ['conversation_id' => $this->conversation->id, 'reason' => 'x', 'client_request_id' => $cid]],
            ['POST', self::BASE."/slots/{$uuid}/release", ['reason' => 'motivo', 'client_request_id' => $cid]],
            ['POST', self::BASE."/slots/{$uuid}/pin", ['reason' => 'motivo', 'client_request_id' => $cid]],
            ['POST', self::BASE."/slots/{$uuid}/unpin", ['reason' => 'motivo', 'client_request_id' => $cid]],
            ['POST', self::BASE."/slots/{$uuid}/suspend", ['reason' => 'motivo', 'client_request_id' => $cid]],
            ['POST', self::BASE."/slots/{$uuid}/resume", ['reason' => 'motivo', 'client_request_id' => $cid]],
            ['POST', self::BASE."/slots/{$uuid}/handoff", ['reason' => 'motivo', 'client_request_id' => $cid]],
            ['PUT', self::BASE.'/settings', ['operations_version' => 0, 'reason' => 'motivo']],
            ['POST', self::BASE.'/mode', ['mode' => 'canary', 'reason' => 'motivo', 'client_request_id' => $cid]],
            ['POST', self::BASE.'/brake/engage', ['reason' => 'motivo', 'client_request_id' => $cid]],
            ['POST', self::BASE.'/approvals', ['kind' => 'brake_release', 'reason' => 'motivo', 'client_request_id' => $cid]],
            ['POST', self::BASE."/approvals/{$uuid}/decide", ['decision' => 'approve', 'note' => 'nota']],
            ['POST', self::BASE."/approvals/{$uuid}/cancel", []],
            ['POST', self::BASE.'/general/declarations', ['key' => 'openai_key_rotated', 'note' => 'nota', 'evidence_ref' => 'ref']],
        ];
    }

    public function test_cada_ruta_exige_su_llave_una_persona_y_el_token_compartido_no_entra(): void
    {
        $uuid = (string) Str::uuid();
        $sinLlaves = $this->adminWithPermissions(['marketing.view']);
        $administrador = $this->as($this->admin('Administración', Admin::ROLE_ADMINISTRADOR));
        $token = $this->sharedTokenHeaders();
        $vistas = 0;

        foreach ($this->rutas($uuid) as [$metodo, $ruta, $cuerpo]) {
            $this->json($metodo, $ruta, $cuerpo, $sinLlaves)->assertForbidden();
            $this->json($metodo, $ruta, $cuerpo, $administrador)->assertForbidden();
            $this->json($metodo, $ruta, $cuerpo, $token)->assertForbidden();
            $vistas++;
        }
        $this->assertSame(20, $vistas, 'las 20 rutas del contrato §6');
        $this->assertSame(0, UltronOperationEvent::count(), 'ninguna escritura denegada deja historial');
    }

    public function test_ver_no_basta_para_escribir_y_cada_escritura_pide_su_llave(): void
    {
        $solaVista = $this->adminWithPermissions(['ultron.operations_view']);
        $this->getJson(self::BASE, $solaVista)->assertOk()->assertJsonPath('data.can.manage', false)->assertJsonPath('data.can.brake_engage', false);
        foreach ($this->rutas((string) Str::uuid()) as [$metodo, $ruta, $cuerpo]) {
            if ($metodo !== 'GET') {
                $this->json($metodo, $ruta, $cuerpo, $solaVista)->assertForbidden();
            }
        }

        // Echar el freno: su llave basta (más ver).
        $freno = $this->adminWithPermissions(['ultron.operations_view', 'ultron.brake_engage']);
        $this->postJson(self::BASE.'/brake/engage', ['reason' => 'Prueba de freno', 'client_request_id' => (string) Str::uuid()], $freno)->assertOk();
        $this->assertSame(1, UltronAbort::open()->count());
        // Gestionar no da el General.
        $gestor = $this->adminWithPermissions(['ultron.operations_view', 'ultron.operations_manage']);
        $this->postJson(self::BASE.'/approvals', ['kind' => 'mode_general', 'reason' => 'motivo', 'confirmation_text' => 'ACTIVAR MODO GENERAL',
            'client_request_id' => (string) Str::uuid()], $gestor)->assertForbidden()->assertJsonPath('code', 'forbidden');
    }

    public function test_desactivar_lo_abre_tambien_la_llave_de_mercadeo_pero_solo_para_off(): void
    {
        $mercadeo = $this->adminWithPermissions(['marketing.agent.manage']);
        $this->postJson(self::BASE.'/mode', ['mode' => 'off', 'reason' => 'Pausa desde operación', 'client_request_id' => (string) Str::uuid()], $mercadeo)
            ->assertOk()->assertJsonPath('changed', true);
        $this->assertTrue((bool) DB::table('marketing_agent_settings')->where('id', 1)->value('paused'));
        $this->postJson(self::BASE.'/mode', ['mode' => 'canary', 'reason' => 'Reanudar', 'client_request_id' => (string) Str::uuid()], $mercadeo)->assertForbidden();
    }

    // ── §6.5: rangos y versión optimista ────────────────────────────────────

    public function test_los_rangos_del_servidor_dan_422_con_la_forma_del_contrato(): void
    {
        $malos = [
            ['canary_capacity' => 0], ['canary_capacity' => 16], ['canary_auto_max_per_hour' => 61], ['canary_auto_recent_hours' => 169],
            ['canary_idle_minutes' => 29], ['canary_idle_minutes' => 10081], ['canary_long_occupancy_minutes' => 59],
            ['human_cooldown_minutes' => -1], ['general_recency_minutes' => 241], ['general_budget_turns_per_hour' => 0],
            ['general_budget_turns_per_day' => 100001], ['general_descent_thresholds' => ['max_silent_turns_per_hour' => 1]],
            ['general_descent_thresholds' => ['max_silent_turns_per_hour' => 1, 'max_blocked_sends_per_hour' => 1, 'max_delivery_errors_per_hour' => 1,
                'max_generation_errors_per_hour' => 1, 'max_handoffs_per_hour' => 10001]],
            ['general_descent_thresholds' => ['max_silent_turns_per_hour' => 1, 'max_blocked_sends_per_hour' => 1, 'max_delivery_errors_per_hour' => 1,
                'max_generation_errors_per_hour' => 1, 'max_handoffs_per_hour' => 1, 'otro' => 1]],
        ];
        foreach ($malos as $campo) {
            $this->putJson(self::BASE.'/settings', ['operations_version' => 0, 'reason' => 'Ajuste fuera de rango'] + $campo, $this->as($this->owner))
                ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['message', 'code', 'details' => ['errors']]);
        }
        $this->assertSame(0, $this->version(), 'nada fuera de rango se guarda');

        $umbrales = ['max_silent_turns_per_hour' => 0, 'max_blocked_sends_per_hour' => 3, 'max_delivery_errors_per_hour' => 10000,
            'max_generation_errors_per_hour' => 5, 'max_handoffs_per_hour' => 20];
        $this->putJson(self::BASE.'/settings', ['operations_version' => 0, 'reason' => 'Ajustes válidos', 'canary_capacity' => 15,
            'canary_idle_minutes' => 30, 'general_budget_turns_per_hour' => 100000, 'general_budget_turns_per_day' => null,
            'general_descent_thresholds' => $umbrales], $this->as($this->owner))
            ->assertOk()->assertJsonPath('changed', true)
            ->assertJsonPath('data.settings.canary_capacity', 15)
            ->assertJsonPath('data.settings.general_descent_thresholds', $umbrales)
            ->assertJsonPath('data.settings.operations_version', 1);
        $this->assertSame(1, UltronOperationEvent::where('event', 'settings.changed')->count());
        $this->assertSame(1, AuditLog::where('module', 'ULTRON Operación')->count(), 'la acción humana deja auditoría');
    }

    public function test_los_ajustes_con_una_version_vieja_dan_409_y_no_se_guardan(): void
    {
        $this->putJson(self::BASE.'/settings', ['operations_version' => 0, 'reason' => 'Primero', 'canary_capacity' => 3], $this->as($this->owner))->assertOk();
        $this->putJson(self::BASE.'/settings', ['operations_version' => 0, 'reason' => 'Segundo, con la versión vieja', 'canary_capacity' => 5], $this->as($this->owner))
            ->assertStatus(409)->assertJsonPath('code', 'version_conflict')->assertJsonPath('details.current_version', 1);
        $this->assertSame(3, (int) DB::table('marketing_agent_settings')->where('id', 1)->value('canary_capacity'));
        // Lo mismo dos veces: sin cambio, sin versión nueva.
        $this->putJson(self::BASE.'/settings', ['operations_version' => 1, 'reason' => 'Igual', 'canary_capacity' => 3], $this->as($this->owner))
            ->assertOk()->assertJsonPath('changed', false);
        $this->assertSame(1, $this->version());
    }

    // ── §5.1: plazas ────────────────────────────────────────────────────────

    public function test_asignar_respeta_bloqueos_avisos_capacidad_y_es_idempotente(): void
    {
        $this->putJson(self::BASE.'/settings', ['operations_version' => 0, 'reason' => 'Dos plazas', 'canary_capacity' => 2], $this->as($this->owner))->assertOk();

        $cerrada = $this->conversacion('Cerrada Uno', '3000000001', ['status' => 'closed']);
        $relevo = $this->conversacion('Relevo Dos', '3000000002', ['human_takeover' => true]);
        $asignada = $this->conversacion('Asignada Tres', '3000000003', ['assigned_to_admin_id' => $this->owner->id]);
        $noContactar = $this->conversacion('Baja Cuatro', '3000000004');
        $noContactar->lead->forceFill(['do_not_contact' => true])->save();
        foreach ([[$cerrada, 'closed'], [$relevo, 'human_takeover'], [$asignada, 'assigned_to_human'], [$noContactar, 'do_not_contact']] as [$c, $bloqueo]) {
            $this->asignar($c)->assertStatus(409)->assertJsonPath('code', 'slot_not_eligible')->assertJsonPath('details.blockers', [$bloqueo]);
        }

        $revision = $this->conversacion('Revision Cinco', '3000000005', ['staff_review_pending' => true]);
        $cid = (string) Str::uuid();
        $primera = $this->asignar($revision, null, ['client_request_id' => $cid, 'pinned' => true])->assertCreated()
            ->assertJsonPath('replayed', false)->assertJsonPath('data.slot_no', 1)->assertJsonPath('data.pinned', true)->assertJsonPath('data.origin', 'manual');
        $this->assertSame(['staff_review_pending'], UltronOperationEvent::where('event', 'slot.assigned')->first()->data['warnings'], 'el aviso queda en el historial');
        // El mismo client_request_id: la misma plaza, sin otra fila ni otro evento.
        $this->asignar($revision, null, ['client_request_id' => $cid])->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('data.uuid', $primera->json('data.uuid'));
        // Otra petición para la misma conversación: ya tiene plaza.
        $this->asignar($revision)->assertStatus(409)->assertJsonPath('details.blockers', ['already_assigned']);
        // Reutilizar el identificador para otra conversación: 409.
        $this->asignar($this->conversation, null, ['client_request_id' => $cid])->assertStatus(409)->assertJsonPath('code', 'client_request_reused');

        $this->asignar($this->conversation)->assertCreated()->assertJsonPath('data.slot_no', 2);
        $this->asignar($this->conversacion('Sexta Persona', '3000000006'))->assertStatus(409)->assertJsonPath('details.blockers', ['capacity_full']);
        $this->assertSame(2, UltronCanarySlot::query()->active()->count());
        $this->assertSame(2, UltronOperationEvent::where('event', 'slot.assigned')->count());
    }

    public function test_bajar_la_capacidad_no_expulsa_a_nadie_y_bloquea_las_nuevas(): void
    {
        $this->putJson(self::BASE.'/settings', ['operations_version' => 0, 'reason' => 'Tres plazas', 'canary_capacity' => 3], $this->as($this->owner))->assertOk();
        $this->asignar($this->conversation)->assertCreated();
        $this->asignar($this->conversacion('Otra Persona', '3000000011'))->assertCreated();
        $this->asignar($this->conversacion('Tercera Persona', '3000000012'))->assertCreated();

        $this->putJson(self::BASE.'/settings', ['operations_version' => 1, 'reason' => 'Bajamos a una', 'canary_capacity' => 1], $this->as($this->owner))->assertOk();

        $this->assertSame(3, UltronCanarySlot::query()->active()->count(), 'nadie pierde su plaza');
        $this->getJson(self::BASE, $this->as($this->owner))->assertOk()
            ->assertJsonPath('data.slots.capacity', 1)->assertJsonPath('data.slots.occupied', 3)
            ->assertJsonPath('data.slots.available', 0)->assertJsonPath('data.slots.over_capacity', true);
        $this->asignar($this->conversacion('Cuarta Persona', '3000000013'))->assertStatus(409)->assertJsonPath('details.blockers', ['over_capacity']);
    }

    public function test_las_acciones_sobre_una_plaza_dejan_evento_y_auditoria_y_derivar_usa_el_relevo(): void
    {
        $uuid = $this->asignar($this->conversation)->assertCreated()->json('data.uuid');
        $cuerpo = fn (string $motivo) => ['reason' => $motivo, 'client_request_id' => (string) Str::uuid()];

        $this->postJson(self::BASE."/slots/{$uuid}/pin", $cuerpo('Fijar para la prueba'), $this->as($this->owner))->assertOk()->assertJsonPath('data.pinned', true)->assertJsonPath('changed', true);
        $this->postJson(self::BASE."/slots/{$uuid}/pin", $cuerpo('Otra vez'), $this->as($this->owner))->assertOk()->assertJsonPath('changed', false);
        $this->postJson(self::BASE."/slots/{$uuid}/unpin", $cuerpo('Quitar fijación'), $this->as($this->owner))->assertOk()->assertJsonPath('data.pinned', false);
        $this->postJson(self::BASE."/slots/{$uuid}/suspend", $cuerpo('Revisar un turno'), $this->as($this->owner))->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->postJson(self::BASE."/slots/{$uuid}/resume", $cuerpo('Revisado'), $this->as($this->owner))->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson(self::BASE."/slots/{$uuid}/handoff", $cuerpo('Pide hablar con una persona'), $this->as($this->owner))->assertOk()
            ->assertJsonPath('data.status', 'suspended')->assertJsonPath('data.suspend_reason', 'human_handoff')
            ->assertJsonPath('data.conversation.human_takeover', true);
        $this->assertTrue((bool) $this->conversation->fresh()->human_takeover, 'el relevo existente');
        $this->assertSame(1, MarketingAiAction::where('conversation_id', $this->conversation->id)->where('action_type', 'human_takeover')->count());

        $this->postJson(self::BASE."/slots/{$uuid}/release", $cuerpo('Terminó la prueba'), $this->as($this->owner))->assertOk()
            ->assertJsonPath('data.status', 'released')->assertJsonPath('data.release_reason', 'manual');
        $this->postJson(self::BASE."/slots/{$uuid}/suspend", $cuerpo('Tarde'), $this->as($this->owner))->assertStatus(409)->assertJsonPath('code', 'slot_released');
        $this->postJson(self::BASE.'/slots/'.Str::uuid().'/release', $cuerpo('No existe'), $this->as($this->owner))->assertNotFound()->assertJsonPath('code', 'not_found');

        $this->assertSame(
            ['slot.assigned', 'slot.pinned', 'slot.unpinned', 'slot.suspended', 'slot.resumed', 'slot.handoff', 'slot.released'],
            UltronOperationEvent::orderBy('id')->pluck('event')->all(),
        );
        $this->assertSame(7, AuditLog::where('module', 'ULTRON Operación')->count());
    }

    // ── §5.4: Mercadeo ──────────────────────────────────────────────────────

    public function test_mercadeo_ve_la_operacion_y_no_reactiva_un_general(): void
    {
        $this->asignar($this->conversation)->assertCreated();
        $r = $this->getJson('/api/admin/marketing/agent', $this->as($this->owner))->assertOk();
        $this->assertSame(['effective_mode', 'scope', 'capacity', 'occupied', 'brake_engaged', 'general_active'], array_keys($r->json('data.operations')));
        $r->assertJsonPath('data.operations.effective_mode', 'canary')->assertJsonPath('data.operations.occupied', 1)
            ->assertJsonPath('data.operations.capacity', 1)->assertJsonPath('data.ultron.scope', 'canary');

        // En Canarios, pausar y reactivar desde Mercadeo siguen igual.
        $this->putJson('/api/admin/marketing/agent', ['paused' => true], $this->as($this->owner))->assertOk()->assertJsonPath('data.paused', true);
        $this->putJson('/api/admin/marketing/agent', ['paused' => false], $this->as($this->owner))->assertOk()->assertJsonPath('data.paused', false);
        $this->assertSame(2, UltronOperationEvent::where('event', 'mode.changed')->count(), 'Mercadeo deja constancia en el historial');

        // En General: pausar sí; reactivar, 409.
        DB::table('marketing_agent_settings')->where('id', 1)->update(['scope' => 'general', 'general_activated_at' => now()]);
        $this->putJson('/api/admin/marketing/agent', ['paused' => true], $this->as($this->owner))->assertOk();
        $this->putJson('/api/admin/marketing/agent', ['paused' => false], $this->as($this->owner))
            ->assertStatus(409)->assertJsonPath('code', 'general_requires_operations');
        $this->assertTrue((bool) DB::table('marketing_agent_settings')->where('id', 1)->value('paused'), 'sigue en pausa');
    }

    // ── Modos y freno ───────────────────────────────────────────────────────

    public function test_los_modos_off_y_canary_y_el_general_solo_se_reanuda(): void
    {
        $cid = (string) Str::uuid();
        $this->postJson(self::BASE.'/mode', ['mode' => 'off', 'reason' => 'Paramos un rato', 'client_request_id' => $cid], $this->as($this->owner))
            ->assertOk()->assertJsonPath('data.mode.effective', 'off')->assertJsonPath('data.mode.paused', true);
        $this->postJson(self::BASE.'/mode', ['mode' => 'off', 'reason' => 'Reintento', 'client_request_id' => $cid], $this->as($this->owner))
            ->assertOk()->assertJsonPath('changed', false);
        $this->postJson(self::BASE.'/mode', ['mode' => 'canary', 'reason' => 'Seguimos', 'client_request_id' => (string) Str::uuid()], $this->as($this->owner))
            ->assertOk()->assertJsonPath('data.mode.effective', 'canary')->assertJsonPath('data.mode.paused', false);
        // `general` no activa: solo reanuda un General ya aprobado.
        $this->postJson(self::BASE.'/mode', ['mode' => 'general', 'reason' => 'Sin aprobación', 'client_request_id' => (string) Str::uuid()], $this->as($this->owner))
            ->assertStatus(409)->assertJsonPath('code', 'general_requires_approval');
        $this->assertSame('canary', DB::table('marketing_agent_settings')->where('id', 1)->value('scope'));
        $this->assertSame(2, UltronOperationEvent::where('event', 'mode.changed')->count());
        $this->postJson(self::BASE.'/mode', ['mode' => 'turbo', 'reason' => 'x', 'client_request_id' => (string) Str::uuid()], $this->as($this->owner))->assertStatus(422);
    }

    public function test_echar_el_freno_es_inmediato_e_idempotente(): void
    {
        $this->postJson(self::BASE.'/brake/engage', ['reason' => 'Algo raro', 'client_request_id' => (string) Str::uuid()], $this->as($this->owner))
            ->assertOk()->assertJsonPath('changed', true)->assertJsonPath('data.brake.engaged', true)
            ->assertJsonPath('data.mode.effective', 'brake')->assertJsonPath('data.brake.engaged_by', 'Propietario');
        $this->postJson(self::BASE.'/brake/engage', ['reason' => 'Otra vez', 'client_request_id' => (string) Str::uuid()], $this->as($this->owner))
            ->assertOk()->assertJsonPath('changed', false);
        $this->assertSame(1, UltronAbort::count());
        $this->assertSame(1, UltronOperationEvent::where('event', 'brake.engaged')->count());
        $this->postJson(self::BASE.'/brake/engage', ['client_request_id' => (string) Str::uuid()], $this->as($this->owner))->assertStatus(422);
    }

    public function test_liberar_no_toca_la_memoria_los_mensajes_ni_las_acciones(): void
    {
        $this->conversation->forceFill(['memory' => ['plan' => 'mensual', 'objetivo' => 'bajar de peso'], 'summary' => 'Resumen'])->save();
        MarketingMessage::create(['conversation_id' => $this->conversation->id, 'direction' => 'inbound', 'sender_type' => 'lead',
            'body' => 'hola', 'meta_message_id' => 'wamid.mem', 'status' => 'received']);
        MarketingAiAction::create(['lead_id' => $this->conversation->lead_id, 'conversation_id' => $this->conversation->id, 'action_type' => 'reply',
            'status' => 'executed', 'source_type' => 'inbound_message', 'source_event_id' => 1, 'idempotency_key' => 'act:mem', 'metadata' => ['studio' => ['part' => 'canary']]]);
        $huella = fn () => hash('sha256', json_encode([
            DB::table('marketing_conversations')->where('id', $this->conversation->id)->first(['memory', 'summary']),
            DB::table('marketing_messages')->where('conversation_id', $this->conversation->id)->orderBy('id')->get(),
            DB::table('marketing_ai_actions')->where('conversation_id', $this->conversation->id)->orderBy('id')->get(),
        ]));
        $antes = $huella();

        $uuid = $this->asignar($this->conversation)->assertCreated()->json('data.uuid');
        $this->postJson(self::BASE."/slots/{$uuid}/release", ['reason' => 'Fin', 'client_request_id' => (string) Str::uuid()], $this->as($this->owner))->assertOk();

        $this->assertSame($antes, $huella(), 'liberar solo cierra la fila de la plaza');
    }
}
