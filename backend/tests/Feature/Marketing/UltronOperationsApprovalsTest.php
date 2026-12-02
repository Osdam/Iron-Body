<?php

namespace Tests\Feature\Marketing;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\MarketingAiAction;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Models\UltronAbort;
use App\Models\UltronOperationApproval;
use App\Models\UltronOperationEvent;
use App\Models\Voice\VoiceBrakeEntry;
use App\Services\Marketing\Ultron\Operations\GeneralReadiness;
use App\Services\Marketing\Ultron\UltronAbortLatch;
use App\Services\Telephony\VoiceBrake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Unit\Marketing\Ultron\Prompts\PromptPublications;

/**
 * LOS CUATRO OJOS del Centro de Operaciones (contrato 01-12-2026, §5.1 y §6.6): soltar el freno y activar el modo
 * General los pide una persona y los decide OTRA, con nota; el General exige la lista previa en verde al pedir Y al
 * aprobar; las peticiones caducan a las 24 horas; soltar el freno se niega con huérfanos en la ventana del vigía. Y la
 * guarda: con el General activo, superar un umbral baja sola a Canarios.
 *
 * La lista previa se evalúa de VERDAD (sin dobles): la cadena del Studio con una entrada `/2` firmada y su versión
 * PUBLISHED, el catálogo con beneficios legibles, presupuesto, umbrales, declaraciones y las pasadas del vigía y de la
 * guarda.
 */
class UltronOperationsApprovalsTest extends TestCase
{
    use PromptPublications;
    use RefreshDatabase;

    private const BASE = '/api/admin/ultron/operations';

    private Admin $ana;

    private Admin $beto;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('marketing.ultron.enabled', true);
        $this->ultronSinAlcance();
        DB::table('marketing_agent_settings')->where('id', 1)->update(['general_budget_turns_per_hour' => null,
            'general_budget_turns_per_day' => null, 'general_recency_minutes' => 15, 'human_cooldown_minutes' => 1440]);
        $this->ana = $this->persona('Ana');
        $this->beto = $this->persona('Beto');
    }

    private function persona(string $nombre): Admin
    {
        return Admin::create(['name' => $nombre, 'email' => strtolower($nombre).'-'.uniqid().'@ironbody.test',
            'password' => 'secret-password', 'role' => Admin::ROLE_SUPER_ADMIN, 'status' => 'active']);
    }

    private function pedir(Admin $quien, string $kind, array $extra = []): TestResponse
    {
        return $this->postJson(self::BASE.'/approvals', array_merge(['kind' => $kind, 'reason' => 'Lo revisamos y está bien',
            'client_request_id' => (string) Str::uuid()], $extra), $this->actingAsAdmin($quien));
    }

    private function decidir(Admin $quien, string $uuid, string $decision = 'approve'): TestResponse
    {
        return $this->postJson(self::BASE."/approvals/{$uuid}/decide", ['decision' => $decision, 'note' => 'Comprobado por la segunda persona'], $this->actingAsAdmin($quien));
    }

    private function echarFreno(): void
    {
        app(UltronAbortLatch::class)->engage(UltronAbort::REASON_MANUAL, 'prueba');
    }

    /** Un turno mudo en la ventana del vigía. */
    private function huerfano(): void
    {
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3150000099',
            'meta_user_id' => '573150000099', 'name' => 'Mudo', 'status' => MarketingLead::STATUS_NEW]);
        $c = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false]);
        $m = MarketingMessage::create(['conversation_id' => $c->id, 'direction' => 'inbound', 'sender_type' => 'lead',
            'body' => 'hola', 'meta_message_id' => 'wamid.'.uniqid(), 'status' => 'received']);
        MarketingAutomationEvent::create(['event_type' => MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED, 'lead_id' => $lead->id,
            'conversation_id' => $c->id, 'message_id' => $m->id, 'payload_json' => ['message_id' => $m->id],
            'status' => MarketingAutomationEvent::STATUS_SENT, 'idempotency_key' => 'evt:'.$m->id])
            ->forceFill(['created_at' => now()->subMinutes(30)])->save();
    }

    /** Todo lo que la lista previa exige, en verde y de verdad. */
    private function listaEnVerde(): void
    {
        // El Studio: una entrada `/2` firmada con la parte `rest` y su versión PUBLISHED.
        $parte = self::parteV2('c98-publicada');
        DB::table('ultron_studio_versions')->insert([
            'uuid' => (string) Str::uuid(), 'client_request_id' => (string) Str::uuid(), 'label' => 'c9.8', 'status' => 'PUBLISHED',
            'content' => json_encode(['catalogVersion' => '2026-10-19.1']), 'content_hash' => $parte['contentHash'],
            'catalog_version' => '2026-10-19.1', 'catalog_hash' => str_repeat('a', 64), 'source_draft_revision' => 1,
            'created_by_admin_id' => 7, 'created_by_name' => 'Persona de pruebas', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->publicaEntrada('ultron-engine-config/2', null, $parte);
        // El catálogo: beneficios legibles en todos los planes vendibles.
        Plan::create(['name' => 'Plan Mensual', 'price' => 80000, 'duration_days' => 30, 'active' => true, 'sellable' => true, 'benefits' => json_encode(['Acceso ilimitado'])]);
        // Presupuesto, umbrales y declaraciones.
        DB::table('marketing_agent_settings')->where('id', 1)->update([
            'general_budget_turns_per_hour' => 50, 'general_budget_turns_per_day' => 400,
            'general_descent_thresholds' => json_encode(['max_silent_turns_per_hour' => 1, 'max_blocked_sends_per_hour' => 5,
                'max_delivery_errors_per_hour' => 3, 'max_generation_errors_per_hour' => 3, 'max_handoffs_per_hour' => 10]),
        ]);
        foreach (['openai_key_rotated', 'iron_guard_reviewed', 'forbidden_phrases_evaluated'] as $clave) {
            $this->postJson(self::BASE.'/general/declarations', ['key' => $clave, 'note' => 'Hecho y comprobado', 'evidence_ref' => 'ops/evidencia/'.$clave],
                $this->actingAsAdmin($this->ana))->assertOk();
        }
        // El vigía y la guarda acaban de pasar.
        Cache::put(GeneralReadiness::WATCHDOG_LAST_RUN_KEY, now()->toIso8601String(), now()->addDay());
        Cache::put(GeneralReadiness::GUARD_LAST_RUN_KEY, now()->toIso8601String(), now()->addDay());
    }

    // ── El freno ────────────────────────────────────────────────────────────

    public function test_soltar_el_freno_lo_pide_una_persona_y_lo_decide_otra_con_nota(): void
    {
        $this->pedir($this->ana, 'brake_release')->assertStatus(409)->assertJsonPath('code', 'brake_not_engaged');
        $this->echarFreno();

        $uuid = $this->pedir($this->ana, 'brake_release')->assertCreated()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.can_cancel', true)->assertJsonPath('data.can_decide', false)
            ->json('data.uuid');
        $this->assertSame(['uuid', 'kind', 'status', 'reason', 'requested_by', 'requested_at', 'expires_at', 'decided_by', 'decided_at',
            'decision_note', 'evidence_hash', 'can_decide', 'can_cancel'], array_keys($this->getJson(self::BASE.'/approvals', $this->actingAsAdmin($this->beto))->json('data.0')));
        $this->getJson(self::BASE, $this->actingAsAdmin($this->beto))->assertJsonPath('data.brake.pending_release.uuid', $uuid);
        $this->pedir($this->beto, 'brake_release')->assertStatus(409)->assertJsonPath('code', 'approval_already_pending');

        // Quien pidió no decide.
        $this->decidir($this->ana, $uuid)->assertForbidden()->assertJsonPath('code', 'four_eyes_required');
        // Sin nota, no.
        $this->postJson(self::BASE."/approvals/{$uuid}/decide", ['decision' => 'approve'], $this->actingAsAdmin($this->beto))->assertStatus(422);
        $this->assertSame(1, UltronAbort::open()->count());

        $this->decidir($this->beto, $uuid)->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.decided_by.name', 'Beto');
        $this->assertSame(0, UltronAbort::open()->count(), 'suelto');
        $this->assertSame('Beto', UltronAbort::first()->released_by);
        $this->decidir($this->beto, $uuid)->assertStatus(409)->assertJsonPath('code', 'approval_not_pending');
        $this->assertSame(['brake.release_requested', 'brake.released'], UltronOperationEvent::orderBy('id')->pluck('event')->all());
    }

    /**
     * Contrato con el CRM (ajuste del lead, 01-12): `brake.pending_release` tiene EXACTAMENTE la forma y los valores
     * de su elemento en `GET approvals` para la misma persona; el CRM decide con él (clase, estado, quién pidió).
     */
    public function test_la_peticion_pendiente_del_freno_tiene_la_forma_de_get_approvals(): void
    {
        $this->echarFreno();
        $uuid = $this->pedir($this->ana, 'brake_release')->assertCreated()->json('data.uuid');

        $deLaLista = $this->getJson(self::BASE.'/approvals', $this->actingAsAdmin($this->beto))->assertOk()->json('data.0');
        $pendiente = $this->getJson(self::BASE, $this->actingAsAdmin($this->beto))->assertOk()->json('data.brake.pending_release');
        $this->assertSame($deLaLista, $pendiente);
        $this->assertSame(['uuid', 'kind', 'status', 'reason', 'requested_by', 'requested_at', 'expires_at', 'decided_by', 'decided_at',
            'decision_note', 'evidence_hash', 'can_decide', 'can_cancel'], array_keys($pendiente));
        $this->assertSame($uuid, $pendiente['uuid']);
        $this->assertSame('brake_release', $pendiente['kind']);
        $this->assertSame('pending', $pendiente['status']);
        $this->assertSame(['admin_id' => $this->ana->id, 'name' => 'Ana'], $pendiente['requested_by']);
        $this->assertTrue($pendiente['can_decide'], 'Beto puede decidir');
        $this->assertFalse($pendiente['can_cancel']);

        $deAna = $this->getJson(self::BASE, $this->actingAsAdmin($this->ana))->assertOk()->json('data.brake.pending_release');
        $this->assertFalse($deAna['can_decide'], 'quien pidió no decide');
        $this->assertTrue($deAna['can_cancel']);
    }

    public function test_soltar_el_freno_se_niega_con_huerfanos_en_la_ventana_del_vigia(): void
    {
        $this->echarFreno();
        $uuid = $this->pedir($this->ana, 'brake_release')->assertCreated()->json('data.uuid');
        $this->huerfano();

        $this->decidir($this->beto, $uuid)->assertStatus(409)->assertJsonPath('code', 'orphans_in_window')->assertJsonPath('details.orphans', 1);
        $this->assertSame(1, UltronAbort::open()->count(), 'el freno sigue echado');
        $this->assertSame('pending', UltronOperationApproval::first()->status, 'la petición sigue pendiente');

        // Rechazar sí se puede.
        $this->decidir($this->beto, $uuid, 'reject')->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame(1, UltronOperationEvent::where('event', 'brake.release_rejected')->count());
    }

    public function test_las_peticiones_caducan_a_las_24_horas_y_solo_cancela_quien_pidio(): void
    {
        $this->echarFreno();
        $uuid = $this->pedir($this->ana, 'brake_release')->assertCreated()->json('data.uuid');
        $this->postJson(self::BASE."/approvals/{$uuid}/cancel", [], $this->actingAsAdmin($this->beto))->assertForbidden()->assertJsonPath('code', 'not_requester');

        $this->travel(25)->hours();
        $this->decidir($this->beto, $uuid)->assertStatus(409)->assertJsonPath('code', 'approval_expired');
        $this->assertSame('expired', UltronOperationApproval::first()->status);
        $this->assertSame(1, UltronOperationEvent::where('event', 'approval.expired')->count());
        $this->getJson(self::BASE.'/approvals?status=pending', $this->actingAsAdmin($this->ana))->assertOk()->assertJsonCount(0, 'data');

        $otra = $this->pedir($this->ana, 'brake_release')->assertCreated()->json('data.uuid');
        $this->postJson(self::BASE."/approvals/{$otra}/cancel", [], $this->actingAsAdmin($this->ana))->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(1, UltronOperationEvent::where('event', 'approval.cancelled')->count());
    }

    /**
     * Revisión de seguridad (01-12): una petición para soltar el freno X no puede soltar OTRO freno Y que nadie
     * revisó (X se soltó por consola y el vigía echó Y). Queda caducada con su motivo y hay que pedirla otra vez.
     */
    public function test_una_peticion_de_soltar_otro_freno_no_suelta_el_actual(): void
    {
        $this->echarFreno();
        $uuid = $this->pedir($this->ana, 'brake_release')->assertCreated()->json('data.uuid');
        app(UltronAbortLatch::class)->release('consola');
        app(UltronAbortLatch::class)->engage(UltronAbort::REASON_ORPHANED_TURN, 'ultron:turn-watchdog');

        $this->getJson(self::BASE, $this->actingAsAdmin($this->beto))->assertOk()->assertJsonPath('data.brake.pending_release', null);
        $this->decidir($this->beto, $uuid)->assertStatus(409)->assertJsonPath('code', 'approval_expired')->assertJsonPath('details.reason', 'stale_brake');

        $this->assertSame(1, UltronAbort::open()->count(), 'el freno nuevo sigue echado');
        $this->assertSame('expired', UltronOperationApproval::first()->status);
        $this->assertSame('stale_brake', UltronOperationEvent::where('event', 'approval.expired')->value('reason'));
        // Y se puede pedir otra vez, ahora para el freno echado.
        $this->pedir($this->ana, 'brake_release')->assertCreated();
    }

    /** Revisión de seguridad (01-12): la aprobación del General vale para los parámetros que se pidieron. */
    public function test_si_cambian_los_parametros_del_general_la_peticion_queda_obsoleta(): void
    {
        $this->listaEnVerde();
        $uuid = $this->pedir($this->ana, 'mode_general', ['confirmation_text' => 'ACTIVAR MODO GENERAL'])->assertCreated()->json('data.uuid');
        $version = (int) DB::table('marketing_agent_settings')->where('id', 1)->value('operations_version');
        $this->putJson(self::BASE.'/settings', ['operations_version' => $version, 'reason' => 'Más presupuesto', 'general_budget_turns_per_day' => 5000],
            $this->actingAsAdmin($this->ana))->assertOk();

        $this->decidir($this->beto, $uuid)->assertStatus(409)->assertJsonPath('code', 'approval_expired')->assertJsonPath('details.reason', 'stale_params');
        $this->assertSame('canary', DB::table('marketing_agent_settings')->where('id', 1)->value('scope'));
        $this->assertSame('expired', UltronOperationApproval::first()->status);
    }

    /**
     * Ronda F1 (M1, 01-12): con el General activo, AFLOJAR cualquiera de sus cinco límites (más presupuesto por hora o
     * por día, más antigüedad, menos cortesía humana, umbrales más altos) se rechaza SIEMPRE, tenga la llave que tenga
     * (Ana tiene la del General): el General se aprobó a cuatro ojos con esos límites. Nada cambia, ni la versión.
     * Apretarlos basta con gestionar.
     */
    public function test_con_el_general_activo_sus_limites_solo_se_aprietan_tenga_la_llave_que_tenga(): void
    {
        $umbrales = ['max_silent_turns_per_hour' => 1, 'max_blocked_sends_per_hour' => 5, 'max_delivery_errors_per_hour' => 3,
            'max_generation_errors_per_hour' => 3, 'max_handoffs_per_hour' => 10];
        DB::table('marketing_agent_settings')->where('id', 1)->update(['scope' => 'general', 'general_activated_at' => now(),
            'general_budget_turns_per_hour' => 50, 'general_budget_turns_per_day' => 400, 'general_descent_thresholds' => json_encode($umbrales)]);
        $gestor = $this->adminWithPermissions(['ultron.operations_view', 'ultron.operations_manage']);
        $conLlaveDelGeneral = $this->actingAsAdmin($this->ana);
        $fila = fn (): array => (array) DB::table('marketing_agent_settings')->where('id', 1)->first();
        $put = function (array $campos, array $cabeceras): TestResponse {
            $version = (int) DB::table('marketing_agent_settings')->where('id', 1)->value('operations_version');

            return $this->putJson(self::BASE.'/settings', ['operations_version' => $version, 'reason' => 'Ajuste con el General activo'] + $campos, $cabeceras);
        };
        $antes = $fila();

        foreach ([['general_budget_turns_per_hour' => 51], ['general_budget_turns_per_day' => 401], ['general_recency_minutes' => 30],
            ['human_cooldown_minutes' => 60], ['general_descent_thresholds' => ['max_handoffs_per_hour' => 11] + $umbrales]] as $aflojar) {
            foreach (['gestor' => $gestor, 'llave del General' => $conLlaveDelGeneral] as $quien => $cabeceras) {
                $put($aflojar, $cabeceras)->assertStatus(409)->assertJsonPath('code', 'general_limits_require_approval')
                    ->assertJsonPath('message', 'Con el modo General activo, sus límites solo se pueden apretar. Para aflojarlos, baja a Canarios y pide de nuevo el General.')
                    ->assertJsonPath('details.loosened', array_keys($aflojar));
                $this->assertSame($antes, $fila(), key($aflojar).' ('.$quien.'): nada cambia, ni la versión');
            }
        }
        $this->assertSame(0, UltronOperationEvent::where('event', 'settings.changed')->count());

        // Apretar sí, con la llave de gestionar.
        $put(['general_budget_turns_per_hour' => 40, 'general_budget_turns_per_day' => 300, 'human_cooldown_minutes' => 2880,
            'general_recency_minutes' => 10, 'general_descent_thresholds' => ['max_handoffs_per_hour' => 5] + $umbrales], $gestor)
            ->assertOk()->assertJsonPath('changed', true)
            ->assertJsonPath('data.settings.general_budget_turns_per_day', 300)
            ->assertJsonPath('data.settings.general_descent_thresholds.max_handoffs_per_hour', 5);
        $this->assertSame((int) $antes['operations_version'] + 1, (int) $fila()['operations_version']);
    }

    /**
     * Ronda F1 (B1): aprobar el General NUNCA quita una pausa. Queda activado y en pausa (modo efectivo `off`), con la
     * pausa dicha en su evento y su auditoría; se reanuda con `mode=general` (su llave y la lista en verde).
     */
    public function test_aprobar_el_general_no_quita_la_pausa(): void
    {
        $this->listaEnVerde();
        $uuid = $this->pedir($this->ana, 'mode_general', ['confirmation_text' => 'ACTIVAR MODO GENERAL'])->assertCreated()->json('data.uuid');
        $this->postJson(self::BASE.'/mode', ['mode' => 'off', 'reason' => 'Pausa por una revisión', 'client_request_id' => (string) Str::uuid()],
            $this->actingAsAdmin($this->ana))->assertOk()->assertJsonPath('data.mode.paused', true);

        $this->decidir($this->beto, $uuid)->assertOk()->assertJsonPath('data.status', 'approved');

        $fila = DB::table('marketing_agent_settings')->where('id', 1)->first();
        $this->assertSame('general', $fila->scope);
        $this->assertNotNull($fila->general_activated_at, 'el General queda activado');
        $this->assertTrue((bool) $fila->paused, 'y sigue en pausa: aprobar no la quita');
        $this->getJson(self::BASE, $this->actingAsAdmin($this->beto))->assertOk()
            ->assertJsonPath('data.mode.effective', 'off')->assertJsonPath('data.mode.paused', true)
            ->assertJsonPath('data.mode.scope', 'general')->assertJsonPath('data.mode.general_active', true);
        $this->assertTrue(UltronOperationEvent::where('event', 'general.activated')->sole()->data['paused']);
        $auditoria = AuditLog::query()->where('module', 'ULTRON Operación')->where('entity_id', $uuid)->latest('id')->firstOrFail();
        $this->assertSame('Aprobó y activó el modo General de ULTRON (sigue en pausa)', $auditoria->summary);
        $this->assertTrue($auditoria->metadata['paused']);

        // Se reanuda con su llave y la lista en verde.
        $this->postJson(self::BASE.'/mode', ['mode' => 'general', 'reason' => 'Revisado: reanudamos', 'client_request_id' => (string) Str::uuid()],
            $this->actingAsAdmin($this->ana))->assertOk()->assertJsonPath('data.mode.effective', 'general')->assertJsonPath('data.mode.paused', false);
    }

    /**
     * Ronda F1 (B2): los cuatro ojos son DOS personas con la llave también al decidir. Si quien pidió ya no está activa
     * o perdió la llave de su clase, la petición caduca como `stale_requester` y no se puede aprobar.
     */
    public function test_la_peticion_caduca_si_quien_la_pidio_ya_no_esta_activo_o_perdio_la_llave(): void
    {
        $this->echarFreno();
        foreach (['cuenta desactivada' => ['status' => 'disabled'], 'llave retirada' => ['role' => Admin::ROLE_ADMINISTRADOR]] as $caso => $cambio) {
            $carla = $this->persona('Carla'.count(UltronOperationApproval::all()));
            $uuid = $this->pedir($carla, 'brake_release')->assertCreated()->json('data.uuid');
            $carla->forceFill($cambio)->save();

            $this->decidir($this->beto, $uuid)->assertStatus(409)->assertJsonPath('code', 'approval_expired')
                ->assertJsonPath('details.reason', 'stale_requester');
            $this->assertSame('expired', UltronOperationApproval::where('uuid', $uuid)->value('status'), $caso);
            $this->assertSame(1, UltronAbort::open()->count(), $caso.': el freno sigue echado');
        }
        $this->assertSame(['stale_requester', 'stale_requester'], UltronOperationEvent::where('event', 'approval.expired')->orderBy('id')->pluck('reason')->all());
        $this->assertSame(0, UltronOperationEvent::where('event', 'brake.released')->count());
    }

    /**
     * Ronda F1 (B3): la caducidad se mira otra vez con la petición BLOQUEADA. Entre la limpieza previa y el cerrojo pasa
     * tiempo (aquí, la búsqueda de huérfanos, durante la que el reloj salta 25 horas): la petición queda `expired`, con
     * su evento confirmado, la respuesta es 409 `approval_expired` y el freno NO se suelta.
     */
    public function test_la_caducidad_se_comprueba_con_la_peticion_bloqueada(): void
    {
        $this->echarFreno();
        $uuid = $this->pedir($this->ana, 'brake_release')->assertCreated()->json('data.uuid');
        $saltoElReloj = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$saltoElReloj): void {
            // La primera consulta de huérfanos de `decide` va DESPUÉS de `expireStale()` y ANTES del cerrojo.
            if (! $saltoElReloj && str_contains($sql, 'marketing_automation_events')) {
                $saltoElReloj = true;
                $this->travel(25)->hours();
            }
        });

        $this->decidir($this->beto, $uuid)->assertStatus(409)->assertJsonPath('code', 'approval_expired')
            ->assertJsonPath('details.reason', 'expired_ttl');

        $this->assertTrue($saltoElReloj, 'el reloj saltó entre la limpieza previa y el cerrojo');
        $this->assertSame(1, UltronAbort::open()->count(), 'el freno sigue echado');
        $peticion = UltronOperationApproval::query()->sole();
        $this->assertSame('expired', $peticion->status);
        $this->assertSame('expired_ttl', $peticion->decision_note);
        $this->assertNull($peticion->decided_by_admin_id, 'nadie la decidió');
        $this->assertSame(['brake.release_requested', 'approval.expired'], UltronOperationEvent::orderBy('id')->pluck('event')->all());
    }

    /**
     * Ronda F1 (B4): las negativas del dominio dejan rastro (`ultron.operations.denied`) con la persona, el código y la
     * acción, y NADA más: ni el motivo de la petición ni la nota de quien decide.
     */
    public function test_las_negativas_dejan_rastro_sin_motivos_ni_datos_personales(): void
    {
        $this->echarFreno();
        $uuid = $this->pedir($this->ana, 'brake_release')->assertCreated()->json('data.uuid');
        $soloFreno = $this->adminWithPermissions(['ultron.operations_view', 'ultron.brake_release']);
        $idSoloFreno = (int) Admin::query()->latest('id')->value('id');
        $log = Log::spy();
        Log::shouldReceive('channel')->andReturn($log);
        Log::shouldReceive('getFacadeRoot')->andReturn($log);

        $this->decidir($this->ana, $uuid)->assertForbidden()->assertJsonPath('code', 'four_eyes_required');
        $this->postJson(self::BASE."/approvals/{$uuid}/cancel", [], $this->actingAsAdmin($this->beto))->assertForbidden()->assertJsonPath('code', 'not_requester');
        $this->postJson(self::BASE.'/approvals', ['kind' => 'mode_general', 'reason' => 'Lo revisamos y está bien', 'confirmation_text' => 'ACTIVAR MODO GENERAL',
            'client_request_id' => (string) Str::uuid()], $soloFreno)->assertForbidden()->assertJsonPath('code', 'forbidden');

        $sobre = ['event', 'service', 'environment', 'release', 'host', 'correlation_id', 'conversation_id', 'agent_run_id'];
        foreach ([
            ['four_eyes_required', 'decide', $this->ana->id, null],
            ['not_requester', 'cancel', $this->beto->id, null],
            ['forbidden', 'requestApproval', $idSoloFreno, 'ultron.mode_general'],
        ] as [$codigo, $accion, $quien, $llave]) {
            $log->shouldHaveReceived('warning')->withArgs(fn (string $evento, array $c = []): bool => $evento === 'ultron.operations.denied'
                && array_values(array_diff(array_keys($c), $sobre)) === ['admin_id', 'code', 'action', 'required_permission']
                && $c['admin_id'] === $quien && $c['code'] === $codigo && $c['action'] === $accion && $c['required_permission'] === $llave)->once();
        }
        $this->assertSame('pending', UltronOperationApproval::query()->sole()->status, 'las negativas no cambian nada');
    }

    // ── El modo General ─────────────────────────────────────────────────────

    public function test_el_general_esta_bloqueado_sin_lista_presupuestos_ni_umbrales(): void
    {
        $this->pedir($this->ana, 'mode_general', ['confirmation_text' => 'activar modo general'])->assertStatus(422);
        $r = $this->pedir($this->ana, 'mode_general', ['confirmation_text' => 'ACTIVAR MODO GENERAL'])
            ->assertStatus(409)->assertJsonPath('code', 'general_not_ready');
        $estados = array_column($r->json('details.readiness.items'), 'status', 'key');
        $this->assertSame('fail', $estados['budgets_configured']);
        $this->assertSame('fail', $estados['descent_thresholds_configured']);
        $this->assertSame('fail', $estados['published_version']);
        $this->assertSame('fail', $estados['catalog_benefits']);
        $this->assertSame('fail', $estados['security_declarations']);
        $this->assertSame('fail', $estados['operations_code']);
        $this->assertSame(0, UltronOperationApproval::count());

        // Con la lista en verde salvo el catálogo (O-U7-1: un plan con beneficios ilegibles), tampoco.
        $this->listaEnVerde();
        DB::table('plans')->insert(['name' => 'Plan 4', 'price' => 90000, 'duration_days' => 30, 'active' => true, 'sellable' => true,
            'benefits' => '["Acceso', 'created_at' => now(), 'updated_at' => now()]);
        $r = $this->pedir($this->ana, 'mode_general', ['confirmation_text' => 'ACTIVAR MODO GENERAL'])->assertStatus(409);
        $estados = array_column($r->json('details.readiness.items'), 'status', 'key');
        $this->assertSame('fail', $estados['catalog_benefits']);
        $this->assertSame(1, count(array_filter($estados, fn ($e) => $e !== 'ok')), 'solo falla el catálogo');
    }

    /** El ítem de incidentes de la lista previa, leído por la API (estado y detalle). */
    private function itemIncidentes(): array
    {
        $lista = $this->getJson(self::BASE.'/general/readiness', $this->actingAsAdmin($this->ana))->assertOk();
        $item = collect($lista->json('data.items'))->firstWhere('key', 'no_serious_incidents');

        return [$item['status'], $item['detail'], $lista->json('data.ready')];
    }

    /**
     * 02-12-2026 (#9 de Sofía): el freno de voz ECHADO (la voz parada a propósito) es el estado seguro de un canal que el
     * agente de texto no usa; su incidente no bloquea el General de WhatsApp mientras siga echado, y la lista lo dice. Si
     * se suelta con el incidente abierto, vuelve a contar; ningún otro incidente (ni otro de la voz) se descuenta.
     */
    public function test_el_freno_de_voz_echado_no_bloquea_el_general_de_texto_y_se_dice(): void
    {
        $this->listaEnVerde();
        $apertura = VoiceBrake::open('cost_cap', 'cost_cap:2026-11-24', ['day' => '2026-11-24']);
        $this->assertNotNull($apertura);
        $this->assertTrue(VoiceBrake::isOpen());
        $this->assertSame(1, Incident::where('source', 'voice')->where('kind', 'voice_brake')->where('status', 'open')->count());

        [$estado, $detalle, $lista] = $this->itemIncidentes();
        $this->assertSame('ok', $estado, $detalle);
        $this->assertStringContainsString('Aparte: #'.Incident::where('kind', 'voice_brake')->value('id').', del freno de la voz por coste', $detalle,
            'se dice cuál queda aparte; no se oculta');
        $this->assertTrue($lista);

        // Otro incidente alto de la voz (no el del freno) sí bloquea.
        $otro = Incident::create(['source' => 'voice', 'kind' => 'voice.unknown_provider_call', 'fingerprint' => str_repeat('b', 64),
            'title' => 'Llamada desconocida', 'severity' => 'high', 'status' => 'open', 'occurrences' => 1,
            'first_seen_at' => now(), 'last_seen_at' => now()]);
        [$estado] = $this->itemIncidentes();
        $this->assertSame('fail', $estado);
        $otro->forceFill(['status' => 'resolved', 'resolved_at' => now()])->save();

        // Un freno de voz echado por OTRO motivo (el número es el de WhatsApp) bloquea aunque siga echado: solo el coste se
        // descuenta (revisión de seguridad del 02-12).
        $deriva = VoiceBrake::open('number_is_messaging', 'number_is_messaging:2026-12-02', ['check' => 'prueba']);
        $this->assertNotNull($deriva);
        $this->assertSame(2, Incident::where('source', 'voice')->where('kind', 'voice_brake')->where('status', 'open')->count());
        [$estado, $detalle] = $this->itemIncidentes();
        $this->assertSame('fail', $estado, $detalle);
        $this->assertStringContainsString('1 incidente', $detalle);
        Incident::where('source', 'voice')->where('kind', 'voice_brake')->get()
            ->filter(fn (Incident $i) => ($i->evidence['reason'] ?? null) === 'agent_drift')
            ->each(fn (Incident $i) => $i->forceFill(['status' => 'resolved', 'resolved_at' => now()])->save());
        VoiceBrake::release($this->beto, (string) $deriva->uuid, 'Comprobado: el número no cambió', (string) Str::uuid());
        [$estado] = $this->itemIncidentes();
        $this->assertSame('ok', $estado);

        // Y uno alto de otra fuente, también.
        $ultron = Incident::create(['source' => 'ultron', 'kind' => 'ultron.turn.orphaned', 'fingerprint' => str_repeat('c', 64),
            'title' => 'Turno mudo', 'severity' => 'high', 'status' => 'acknowledged', 'occurrences' => 1,
            'first_seen_at' => now(), 'last_seen_at' => now()]);
        [$estado] = $this->itemIncidentes();
        $this->assertSame('fail', $estado);
        $ultron->forceFill(['status' => 'resolved', 'resolved_at' => now()])->save();
        [$estado] = $this->itemIncidentes();
        $this->assertSame('ok', $estado);

        // Soltado el freno, su incidente abierto vuelve a contar.
        VoiceBrake::release($this->beto, (string) $apertura->uuid, 'Comprobado: la voz sigue apagada', (string) Str::uuid());
        $this->assertFalse(VoiceBrake::isOpen());
        [$estado, $detalle, $lista] = $this->itemIncidentes();
        $this->assertSame('fail', $estado, $detalle);
        $this->assertFalse($lista);
    }

    /**
     * 02-12-2026 (revisión independiente del #9): lo que queda aparte falla CERRADO. Una evidencia rota o un `brake_uuid`
     * que apunta a una apertura por otro motivo cuentan; y en un rearme (`:r2`) la evidencia sigue a la apertura viva.
     */
    public function test_el_freno_de_voz_aparte_falla_cerrado_y_sigue_al_rearme(): void
    {
        $this->listaEnVerde();
        $incidente = Incident::create(['source' => 'voice', 'kind' => 'voice_brake', 'fingerprint' => str_repeat('d', 64),
            'title' => 'Freno de voz echado: cost_cap', 'severity' => 'high', 'status' => 'open', 'occurrences' => 1,
            'first_seen_at' => now(), 'last_seen_at' => now(), 'evidence' => ['reason' => 'cost_cap', 'brake_uuid' => 'no-es-un-uuid']]);
        [$estado, $detalle] = $this->itemIncidentes();
        $this->assertSame('fail', $estado, 'evidencia rota: cuenta ('.$detalle.')');

        // Un uuid válido de una apertura echada por OTRO motivo (deriva del número), aunque la evidencia diga coste: cuenta.
        $otra = (new VoiceBrakeEntry)->forceFill(['kind' => 'open', 'reason' => 'agent_drift', 'open_key' => 'number_drift:prueba',
            'actor_type' => 'system', 'actor_admin_id' => null, 'actor_name' => 'Sistema (freno automático)']);
        $otra->save();
        $incidente->forceFill(['evidence' => ['reason' => 'cost_cap', 'brake_uuid' => (string) $otra->uuid]])->save();
        [$estado] = $this->itemIncidentes();
        $this->assertSame('fail', $estado, 'la apertura a la que apunta no es por coste');
        $incidente->forceFill(['status' => 'resolved', 'resolved_at' => now()])->save();
        VoiceBrake::release($this->beto, (string) $otra->uuid, 'Comprobado en la prueba', (string) Str::uuid());

        // Rearme: la primera apertura por coste, soltada; la segunda (`:r2`) lleva la evidencia y deja el incidente aparte.
        $a = VoiceBrake::open('cost_cap', 'cost_cap:2026-12-01');
        [$estado] = $this->itemIncidentes();
        $this->assertSame('ok', $estado);
        VoiceBrake::release($this->beto, (string) $a->uuid, 'Primera suelta de la prueba', (string) Str::uuid());
        [$estado] = $this->itemIncidentes();
        $this->assertSame('fail', $estado, 'soltada su apertura, cuenta');
        $b = VoiceBrake::open('cost_cap', 'cost_cap:2026-12-01:r2');
        $this->assertNotNull($b);
        $this->assertSame(1, Incident::where('source', 'voice')->where('kind', 'voice_brake')->where('status', 'open')->count(), 'el mismo incidente, reaparecido');
        [$estado, $detalle] = $this->itemIncidentes();
        $this->assertSame('ok', $estado, 'la evidencia sigue a la apertura viva ('.$detalle.')');
        VoiceBrake::release($this->beto, (string) $b->uuid, 'Segunda suelta de la prueba', (string) Str::uuid());
        [$estado] = $this->itemIncidentes();
        $this->assertSame('fail', $estado);
    }

    public function test_el_general_lo_pide_una_persona_y_lo_aprueba_otra_con_la_lista_en_verde(): void
    {
        $this->listaEnVerde();
        $lista = $this->getJson(self::BASE.'/general/readiness', $this->actingAsAdmin($this->ana))->assertOk();
        $this->assertTrue($lista->json('data.ready'), json_encode($lista->json('data.items'), JSON_UNESCAPED_UNICODE));

        $peticion = $this->pedir($this->ana, 'mode_general', ['confirmation_text' => 'ACTIVAR MODO GENERAL'])->assertCreated();
        $this->assertSame($lista->json('data.hash'), $peticion->json('data.evidence_hash'), 'la evidencia es la lista con su huella');
        $uuid = $peticion->json('data.uuid');
        $this->decidir($this->ana, $uuid)->assertForbidden()->assertJsonPath('code', 'four_eyes_required');
        $this->assertSame('canary', DB::table('marketing_agent_settings')->where('id', 1)->value('scope'));

        $this->decidir($this->beto, $uuid)->assertOk()->assertJsonPath('data.status', 'approved');
        $fila = DB::table('marketing_agent_settings')->where('id', 1)->first();
        $this->assertSame('general', $fila->scope);
        $this->assertNotNull($fila->general_activated_at);
        $this->assertSame($this->ana->id, (int) $fila->general_activated_by);
        $this->assertSame($this->beto->id, (int) $fila->general_approved_by);
        $this->getJson(self::BASE, $this->actingAsAdmin($this->ana))->assertJsonPath('data.mode.effective', 'general')->assertJsonPath('data.mode.general_active', true);
        foreach (['general.requested', 'general.approved', 'general.activated'] as $evento) {
            $this->assertSame(1, UltronOperationEvent::where('event', $evento)->count(), $evento);
        }

        // Con el General activo no se vacían los límites, y una segunda petición no tiene sentido.
        $version = (int) $fila->operations_version;
        $this->putJson(self::BASE.'/settings', ['operations_version' => $version, 'reason' => 'Quitar presupuesto', 'general_budget_turns_per_hour' => null],
            $this->actingAsAdmin($this->ana))->assertStatus(409)->assertJsonPath('code', 'general_requires_limits');
        $this->pedir($this->ana, 'mode_general', ['confirmation_text' => 'ACTIVAR MODO GENERAL'])->assertStatus(409)->assertJsonPath('code', 'general_already_active');

        // Pausar y reanudar: reanudar el General exige su llave y la lista en verde, no otra aprobación.
        $this->postJson(self::BASE.'/mode', ['mode' => 'off', 'reason' => 'Pausa', 'client_request_id' => (string) Str::uuid()], $this->actingAsAdmin($this->ana))->assertOk();
        $this->putJson('/api/admin/marketing/agent', ['paused' => false], $this->actingAsAdmin($this->ana))->assertStatus(409)->assertJsonPath('code', 'general_requires_operations');
        $this->echarFreno();
        $this->postJson(self::BASE.'/mode', ['mode' => 'general', 'reason' => 'Reanudar', 'client_request_id' => (string) Str::uuid()], $this->actingAsAdmin($this->ana))
            ->assertStatus(409)->assertJsonPath('code', 'general_not_ready');
        app(UltronAbortLatch::class)->release('prueba');
        $this->postJson(self::BASE.'/mode', ['mode' => 'general', 'reason' => 'Reanudar', 'client_request_id' => (string) Str::uuid()], $this->actingAsAdmin($this->ana))
            ->assertOk()->assertJsonPath('data.mode.effective', 'general');

        // Bajar a Canarios siempre se puede, al instante.
        $this->postJson(self::BASE.'/mode', ['mode' => 'canary', 'reason' => 'Volvemos a canarios', 'client_request_id' => (string) Str::uuid()], $this->actingAsAdmin($this->ana))
            ->assertOk()->assertJsonPath('data.mode.effective', 'canary')->assertJsonPath('data.mode.general_active', false);
    }

    public function test_la_lista_se_vuelve_a_exigir_al_aprobar(): void
    {
        $this->listaEnVerde();
        $uuid = $this->pedir($this->ana, 'mode_general', ['confirmation_text' => 'ACTIVAR MODO GENERAL'])->assertCreated()->json('data.uuid');
        $this->echarFreno();

        $this->decidir($this->beto, $uuid)->assertStatus(409)->assertJsonPath('code', 'general_not_ready');
        $this->assertSame('canary', DB::table('marketing_agent_settings')->where('id', 1)->value('scope'));
        $this->assertSame('pending', UltronOperationApproval::first()->status);
    }

    // ── La guarda ───────────────────────────────────────────────────────────

    public function test_la_guarda_baja_sola_a_canarios_si_se_supera_un_umbral(): void
    {
        $this->listaEnVerde();
        DB::table('marketing_agent_settings')->where('id', 1)->update(['scope' => 'general', 'general_activated_at' => now()->subHour()]);
        $this->artisan('ultron:operations-guard')->assertExitCode(0);
        $this->assertSame('general', DB::table('marketing_agent_settings')->where('id', 1)->value('scope'), 'dentro de los umbrales no baja');

        // Cuatro errores de entrega de la IA en la última hora (umbral 3).
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3150000088', 'name' => 'Lead', 'status' => 'new']);
        $c = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open', 'ai_enabled' => true]);
        foreach (range(1, 4) as $i) {
            MarketingMessage::create(['conversation_id' => $c->id, 'direction' => 'outbound', 'sender_type' => 'ai', 'body' => 'x'.$i, 'status' => 'dead']);
        }

        $this->artisan('ultron:operations-guard')->assertExitCode(1);
        $fila = DB::table('marketing_agent_settings')->where('id', 1)->first();
        $this->assertSame('canary', $fila->scope);
        $this->assertNull($fila->general_activated_at);
        $evento = UltronOperationEvent::where('event', 'general.auto_descent')->first();
        $this->assertNotNull($evento);
        $this->assertSame('max_delivery_errors_per_hour', $evento->data['threshold']);
        $this->assertSame(4, $evento->data['value']);
        $this->assertSame(1, Incident::where('kind', 'ultron.operations.auto_descent')->count());
    }

    /**
     * 02-12-2026 (simulación de los límites del General con 30 días reales): una ráfaga normal de mensajes deja turnos
     * `superseded` (la persona volvió a escribir antes de la respuesta y contesta el turno más reciente). Eso no es un
     * envío bloqueado y no baja el General; seis bloqueos de verdad en la hora (umbral 5), sí.
     */
    public function test_la_guarda_no_baja_por_turnos_sustituidos_y_si_por_bloqueos_de_verdad(): void
    {
        $this->listaEnVerde();
        DB::table('marketing_agent_settings')->where('id', 1)->update(['scope' => 'general', 'general_activated_at' => now()->subHour()]);
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3150000089', 'name' => 'Lead', 'status' => 'new']);
        $c = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open', 'ai_enabled' => true]);
        $turnos = function (string $motivo) use ($lead, $c): void {
            foreach (range(1, 6) as $i) {
                MarketingAiAction::create(['lead_id' => $lead->id, 'conversation_id' => $c->id, 'action_type' => 'reply', 'status' => 'skipped',
                    'source_type' => 'inbound_message', 'source_event_id' => ($motivo === 'superseded' ? 100 : 200) + $i, 'idempotency_key' => "act:{$motivo}:{$i}",
                    'metadata' => ['blocked_reason' => $motivo]]);
            }
        };

        $turnos('superseded');
        $this->artisan('ultron:operations-guard')->assertExitCode(0);
        $this->assertSame('general', DB::table('marketing_agent_settings')->where('id', 1)->value('scope'), 'seis turnos sustituidos no bajan el General');
        $this->assertSame(0, Incident::where('kind', 'ultron.operations.auto_descent')->count());

        $turnos('guardrail_blocked');
        $this->artisan('ultron:operations-guard')->assertExitCode(1);
        $this->assertSame('canary', DB::table('marketing_agent_settings')->where('id', 1)->value('scope'));
        $evento = UltronOperationEvent::where('event', 'general.auto_descent')->first();
        $this->assertSame('max_blocked_sends_per_hour', $evento->data['threshold']);
        $this->assertSame(6, $evento->data['value']);
    }

    public function test_la_guarda_baja_un_general_que_se_quedo_sin_umbrales_y_caduca_peticiones(): void
    {
        DB::table('marketing_agent_settings')->where('id', 1)->update(['scope' => 'general', 'general_activated_at' => now(), 'general_descent_thresholds' => null]);
        $this->echarFreno();
        $this->pedir($this->ana, 'brake_release')->assertCreated();
        $this->travel(25)->hours();

        $this->artisan('ultron:operations-guard')->assertExitCode(1);

        $this->assertSame('canary', DB::table('marketing_agent_settings')->where('id', 1)->value('scope'));
        $this->assertSame('thresholds_unset', UltronOperationEvent::where('event', 'general.auto_descent')->value('reason'));
        $this->assertSame('expired', UltronOperationApproval::first()->status);
        $this->assertNotNull(Cache::get(GeneralReadiness::GUARD_LAST_RUN_KEY), 'la guarda deja constancia de su pasada');
    }
}
