<?php

namespace Tests\Feature\Marketing;

use App\Models\Admin;
use App\Models\MarketingAgentSetting;
use App\Models\MarketingAiAction;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\Member;
use App\Models\UltronAbort;
use App\Models\UltronCanarySlot;
use App\Models\UltronOperationEvent;
use App\Models\User;
use App\Services\Marketing\Ultron\CanaryAutoAdmission;
use App\Services\Marketing\Ultron\UltronScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LO QUE HACE EL SISTEMA SOLO con las plazas (contrato 01-12-2026, §5.1–§5.3): liberar por inactividad (nunca una
 * fijada ni con un turno en vuelo, sin tocar la memoria), avisar de la ocupación prolongada, la admisión automática
 * (apagada por defecto, tope por hora, exclusiones, no retroactiva, idempotente) y el vigía por plaza (un turno mudo
 * suspende SU plaza; dos fallos independientes en 30 minutos frenan; un reintento del mismo turno no suma).
 */
class UltronCanarySlotsSystemTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('marketing.ultron.enabled', true);
        config()->set('meta.enabled', false);
        Http::fake();
        $this->ultronSinAlcance();
        DB::table('marketing_agent_settings')->where('id', 1)->update(['general_budget_turns_per_hour' => null,
            'general_budget_turns_per_day' => null, 'general_recency_minutes' => 15, 'human_cooldown_minutes' => 1440, 'canary_capacity' => 5]);
    }

    // ── Andamio ─────────────────────────────────────────────────────────────

    private function conversacion(string $telefono, array $extra = []): MarketingConversation
    {
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => $telefono,
            'meta_user_id' => '57'.$telefono, 'name' => 'Prospecto '.$telefono, 'status' => MarketingLead::STATUS_NEW]);

        return MarketingConversation::create(array_merge(['lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open',
            'ai_enabled' => true, 'human_takeover' => false], $extra));
    }

    private function plaza(MarketingConversation $c, int $no, bool $fijada = false, int $haceMinutos = 0): UltronCanarySlot
    {
        return UltronCanarySlot::query()->create(['uuid' => (string) Str::uuid(), 'slot_no' => $no, 'conversation_id' => $c->id,
            'lead_id' => $c->lead_id, 'origin' => 'manual', 'pinned' => $fijada, 'assigned_by_type' => 'system',
            'assigned_at' => now()->subMinutes($haceMinutos), 'reason' => 'prueba']);
    }

    private function entrante(MarketingConversation $c, string $body = 'hola', int $haceMinutos = 0): MarketingMessage
    {
        $m = MarketingMessage::create(['conversation_id' => $c->id, 'direction' => 'inbound', 'sender_type' => 'lead',
            'body' => $body, 'meta_message_id' => 'wamid.'.uniqid('', true), 'status' => 'received']);
        if ($haceMinutos > 0) {
            $m->forceFill(['created_at' => now()->subMinutes($haceMinutos)])->save();
        }

        return $m;
    }

    private function evento(MarketingConversation $c, MarketingMessage $m, string $status = MarketingAutomationEvent::STATUS_SENT, int $haceMinutos = 60): MarketingAutomationEvent
    {
        $e = MarketingAutomationEvent::create(['event_type' => MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED, 'lead_id' => $c->lead_id,
            'conversation_id' => $c->id, 'message_id' => $m->id, 'payload_json' => ['message_id' => $m->id],
            'status' => $status, 'idempotency_key' => 'evt:'.$m->id]);
        $e->forceFill(['created_at' => now()->subMinutes($haceMinutos)])->save();

        return $e;
    }

    private function ajustes(array $valores): MarketingAgentSetting
    {
        DB::table('marketing_agent_settings')->where('id', 1)->update($valores);

        return MarketingAgentSetting::query()->findOrFail(1);
    }

    private function considerar(MarketingConversation $c, MarketingMessage $m): ?UltronCanarySlot
    {
        return app(CanaryAutoAdmission::class)->consider($c->fresh(['lead']), $m->fresh(), MarketingAgentSetting::query()->findOrFail(1));
    }

    // ── §5.2: inactividad ───────────────────────────────────────────────────

    public function test_libera_por_inactividad_salvo_fijadas_y_turnos_en_vuelo_sin_tocar_la_memoria(): void
    {
        $this->ajustes(['canary_idle_minutes' => 60]);
        $inactiva = $this->conversacion('3000000101', ['last_inbound_at' => now()->subMinutes(90), 'memory' => ['plan' => 'mensual'], 'summary' => 'Quiere bajar de peso']);
        $fijada = $this->conversacion('3000000102', ['last_inbound_at' => now()->subDays(3)]);
        $enVuelo = $this->conversacion('3000000103', ['last_inbound_at' => now()->subMinutes(90)]);
        $enCola = $this->conversacion('3000000104', ['last_inbound_at' => now()->subMinutes(90)]);
        $activa = $this->conversacion('3000000105', ['last_inbound_at' => now()->subMinutes(10)]);
        $p1 = $this->plaza($inactiva, 1, false, 120);
        $p2 = $this->plaza($fijada, 2, true, 5000);
        $p3 = $this->plaza($enVuelo, 3, false, 120);
        $p4 = $this->plaza($enCola, 4, false, 120);
        $p5 = $this->plaza($activa, 5, false, 120);
        // Un saliente reciente NO mantiene viva la plaza: cuenta la última ENTRANTE.
        $inactiva->forceFill(['last_outbound_at' => now()->subMinute()])->save();
        // En vuelo: un evento enviado a n8n hace 5 minutos y sin desenlace.
        $this->evento($enVuelo, $this->entrante($enVuelo), MarketingAutomationEvent::STATUS_SENT, 5);
        // En cola: un saliente de la IA esperando su envío.
        MarketingMessage::create(['conversation_id' => $enCola->id, 'direction' => 'outbound', 'sender_type' => 'ai', 'body' => 'respuesta', 'status' => 'queued']);

        $m = $this->entrante($inactiva, 'mensaje de antes', 200);
        MarketingAiAction::create(['lead_id' => $inactiva->lead_id, 'conversation_id' => $inactiva->id, 'action_type' => 'reply', 'status' => 'executed',
            'source_type' => 'inbound_message', 'source_event_id' => $m->id, 'idempotency_key' => 'act:'.$m->id, 'metadata' => ['studio' => ['part' => 'canary']]]);
        $huella = fn () => hash('sha256', json_encode([
            DB::table('marketing_conversations')->where('id', $inactiva->id)->first(['memory', 'summary', 'status', 'ai_enabled']),
            DB::table('marketing_messages')->where('conversation_id', $inactiva->id)->orderBy('id')->get(),
            DB::table('marketing_ai_actions')->where('conversation_id', $inactiva->id)->orderBy('id')->get(),
        ]));
        $antes = $huella();

        $this->artisan('ultron:release-idle-slots')->assertExitCode(0);

        $this->assertNotNull($p1->fresh()->released_at, 'la inactiva se libera');
        $this->assertSame('idle_timeout', $p1->fresh()->release_reason);
        $this->assertNull($p2->fresh()->released_at, 'la fijada no caduca');
        $this->assertNull($p3->fresh()->released_at, 'con un turno en vuelo no se libera');
        $this->assertNull($p4->fresh()->released_at, 'con un saliente de la IA en cola no se libera');
        $this->assertNull($p5->fresh()->released_at, 'la que habló hace poco sigue');
        $this->assertSame($antes, $huella(), 'memoria, mensajes y acciones intactos');
        $evento = UltronOperationEvent::where('event', 'slot.released')->first();
        $this->assertSame('idle_timeout', $evento->reason);
        $this->assertSame('system', $evento->actor_type);
        $this->assertSame(1, UltronOperationEvent::where('event', 'slot.released')->count());

        // Y la conversación puede volver a recibir plaza.
        $this->assertSame(1, $this->plaza($inactiva, 1)->slot_no);
    }

    public function test_la_ocupacion_prolongada_se_avisa_una_sola_vez(): void
    {
        $this->ajustes(['canary_long_occupancy_minutes' => 60, 'canary_idle_minutes' => 10080]);
        $c = $this->conversacion('3000000111', ['last_inbound_at' => now()]);
        $plaza = $this->plaza($c, 1, true, 120);

        $this->artisan('ultron:release-idle-slots')->assertExitCode(0);
        $this->artisan('ultron:release-idle-slots')->assertExitCode(0);

        $this->assertNotNull($plaza->fresh()->long_occupancy_warned_at);
        $this->assertSame(1, UltronOperationEvent::where('event', 'slot.long_occupancy')->count());
        $this->assertNull($plaza->fresh()->released_at);
    }

    // ── §5.1: admisión automática ───────────────────────────────────────────

    public function test_la_admision_automatica_esta_apagada_por_defecto_y_no_escribe_nada(): void
    {
        $c = $this->conversacion('3000000121', ['last_inbound_at' => now()]);
        $m = $this->entrante($c);

        $this->assertFalse((bool) MarketingAgentSetting::query()->findOrFail(1)->canary_auto_assign);
        $this->assertNull($this->considerar($c, $m));
        $this->assertSame(0, UltronCanarySlot::count());
        $this->assertSame(0, UltronOperationEvent::count());
        // Y por el criterio único: sin plaza, fuera de alcance.
        $this->assertSame('not_canary_conversation', app(UltronScope::class)->admitsTurn($c->fresh(), $m->fresh())->reason);
    }

    public function test_la_admision_automatica_admite_un_prospecto_nuevo_y_es_idempotente(): void
    {
        $this->ajustes(['canary_auto_assign' => true]);
        $c = $this->conversacion('3000000131', ['last_inbound_at' => now()]);
        $m = $this->entrante($c);

        $decision = app(UltronScope::class)->admitsTurn($c->fresh(['lead']), $m->fresh());
        $this->assertTrue($decision->allowed);
        $this->assertSame('canary', $decision->part);
        $plaza = UltronCanarySlot::query()->active()->where('conversation_id', $c->id)->firstOrFail();
        $this->assertSame('auto', $plaza->origin);
        $this->assertFalse($plaza->pinned);
        $this->assertSame($decision->slotId, (int) $plaza->id);

        // El mismo entrante otra vez: la misma plaza, sin otra fila ni otro evento.
        $this->assertSame($plaza->id, $this->considerar($c, $m)?->id);
        $this->assertSame(1, UltronCanarySlot::count());
        $this->assertSame(1, UltronOperationEvent::where('event', 'slot.auto_admitted')->count());
        $this->assertSame((string) $m->id, UltronOperationEvent::where('event', 'slot.auto_admitted')->first()->data['message_id']);
    }

    public function test_la_admision_automatica_respeta_las_exclusiones_y_lo_deja_dicho_una_vez(): void
    {
        $this->ajustes(['canary_auto_assign' => true]);
        $socio = $this->conversacion('3000000148', ['last_inbound_at' => now()]);
        $usuario = User::create(['name' => 'Socio', 'email' => 'socio-'.uniqid().'@ironbody.test', 'password' => bcrypt('x'), 'document' => '10'.random_int(100000, 999999),
            'status' => 'active', 'plan' => 'Plan Mensual', 'membership_end_date' => now()->addMonth()->toDateString()]);
        $miembro = Member::query()->forceCreate(['user_id' => $usuario->id, 'full_name' => 'Socio Vigente', 'document_number' => '9'.random_int(1000000, 9999999)]);
        $socio->lead->forceFill(['member_id' => $miembro->id])->save();
        $cobro = $this->conversacion('3000000149', ['last_inbound_at' => now()]);
        config()->set('marketing.ultron.payment_canary_conversation_id', $cobro->id);
        $vieja = $this->conversacion('3000000150', ['last_inbound_at' => now()]);
        $this->entrante($vieja, 'hace mucho', 60 * 24 * 5);

        $casos = [
            ['closed', $this->conversacion('3000000141', ['status' => 'closed'])],
            ['human_takeover', $this->conversacion('3000000142', ['human_takeover' => true])],
            ['assigned_to_human', $this->conversacion('3000000143', ['assigned_to_admin_id' => Admin::create(['name' => 'Asesora',
                'email' => 'asesora-'.uniqid().'@ironbody.test', 'password' => 'secret-password', 'role' => Admin::ROLE_RECEPCION, 'status' => 'active'])->id])],
            ['staff_review_pending', $this->conversacion('3000000144', ['staff_review_pending' => true])],
            ['ai_disabled', $this->conversacion('3000000145', ['ai_enabled' => false])],
            ['payment_canary', $cobro],
            ['not_prospect', $socio],
            ['not_recent_activity', $vieja],
        ];
        $noContactar = $this->conversacion('3000000146');
        $noContactar->lead->forceFill(['do_not_contact' => true])->save();
        $casos[] = ['do_not_contact', $noContactar];
        $humana = $this->conversacion('3000000147');
        MarketingMessage::create(['conversation_id' => $humana->id, 'direction' => 'outbound', 'sender_type' => 'human', 'body' => 'Te atiendo yo', 'status' => 'sent']);
        $casos[] = ['recent_human_intervention', $humana];

        foreach ($casos as [$motivo, $c]) {
            $m = $this->entrante($c, 'hola');
            $this->assertNull($this->considerar($c, $m), $motivo);
            $this->assertNull($this->considerar($c, $m), $motivo.' (otra vez)');
            $rechazo = UltronOperationEvent::where('event', 'slot.auto_rejected')->where('conversation_id', $c->id)->get();
            $this->assertCount(1, $rechazo, "{$motivo}: un evento, sin duplicar");
            $this->assertSame($motivo, $rechazo->first()->reason);
        }

        // No retroactiva: un entrante de hace más de 15 minutos no abre plaza.
        $tarde = $this->conversacion('3000000151');
        $this->entrante($tarde, 'primero', 40);
        $this->assertNull($this->considerar($tarde, $this->entrante($tarde, 'reproducido', 20)));
        $this->assertSame('stale_inbound', UltronOperationEvent::where('conversation_id', $tarde->id)->value('reason'));
        $this->assertSame(0, UltronCanarySlot::count());
    }

    /**
     * Ajuste del lead (01-12): `admitsTurn()` corre en el emisor ANTES de sus comprobaciones de forma. Una reacción, un
     * tipo no soportado o un entrante sin texto no abren turno, así que tampoco gastan plaza ni dejan evento.
     */
    public function test_una_reaccion_o_un_entrante_sin_texto_no_gastan_plaza_ni_dejan_evento(): void
    {
        $this->ajustes(['canary_auto_assign' => true]);
        $c = $this->conversacion('3000000135', ['last_inbound_at' => now()]);
        $reaccion = MarketingMessage::create(['conversation_id' => $c->id, 'direction' => 'inbound', 'sender_type' => 'lead', 'body' => '👍',
            'meta_message_id' => 'wamid.reaccion', 'status' => 'received', 'metadata' => ['message_type' => 'reaction', 'reaction' => ['emoji' => '👍']]]);
        $vacio = MarketingMessage::create(['conversation_id' => $c->id, 'direction' => 'inbound', 'sender_type' => 'lead', 'body' => '   ',
            'meta_message_id' => 'wamid.vacio', 'status' => 'received', 'metadata' => ['message_type' => 'image']]);
        $raro = MarketingMessage::create(['conversation_id' => $c->id, 'direction' => 'inbound', 'sender_type' => 'lead', 'body' => 'algo',
            'meta_message_id' => 'wamid.raro', 'status' => 'received', 'metadata' => ['message_type' => 'unknown', 'unsupported_message' => true]]);

        foreach ([$reaccion, $vacio, $raro] as $m) {
            $this->assertNull($this->considerar($c, $m));
            $this->assertSame('not_canary_conversation', app(UltronScope::class)->admitsTurn($c->fresh(['lead']), $m->fresh())->reason);
        }
        $this->assertSame(0, UltronCanarySlot::count());
        $this->assertSame(0, UltronOperationEvent::count(), 'no es un rechazo de admisión: no deja evento');

        // El mismo prospecto con un texto sí entra.
        $this->assertNotNull($this->considerar($c, $this->entrante($c, 'hola, ¿cuánto vale?')));
    }

    public function test_la_admision_automatica_respeta_el_tope_por_hora_y_la_capacidad(): void
    {
        $this->ajustes(['canary_auto_assign' => true, 'canary_auto_max_per_hour' => 2, 'canary_capacity' => 3]);
        $admitidas = 0;
        foreach (['3000000161', '3000000162', '3000000163'] as $tel) {
            $c = $this->conversacion($tel, ['last_inbound_at' => now()]);
            $admitidas += $this->considerar($c, $this->entrante($c)) !== null ? 1 : 0;
        }
        $this->assertSame(2, $admitidas);
        $this->assertSame('hourly_cap_reached', UltronOperationEvent::where('event', 'slot.auto_rejected')->value('reason'));

        $this->travel(61)->minutes();
        $this->ajustes(['canary_capacity' => 2]);
        $c = $this->conversacion('3000000164', ['last_inbound_at' => now()]);
        $this->assertNull($this->considerar($c, $this->entrante($c)));
        $this->assertSame('capacity_full', UltronOperationEvent::where('event', 'slot.auto_rejected')->where('conversation_id', $c->id)->value('reason'));
        $this->assertSame(2, UltronCanarySlot::query()->active()->count());
    }

    // ── §5.3: el vigía por plaza ────────────────────────────────────────────

    public function test_el_vigia_suspende_solo_la_plaza_del_turno_mudo_y_un_reintento_no_suma(): void
    {
        $muda = $this->conversacion('3000000171');
        $sana = $this->conversacion('3000000172');
        $pMuda = $this->plaza($muda, 1);
        $pSana = $this->plaza($sana, 2);
        $m = $this->entrante($muda, 'hola', 60);
        $this->evento($muda, $m);

        $this->artisan('ultron:turn-watchdog')->run();
        $this->artisan('ultron:turn-watchdog')->run();   // otra pasada sobre el mismo turno (el mismo mensaje)

        $this->assertSame('silent_turn', $pMuda->fresh()->suspend_reason);
        $this->assertNull($pSana->fresh()->suspended_at, 'las demás plazas siguen');
        $this->assertSame(0, UltronAbort::open()->count(), 'un turno visto dos veces es UN fallo: no frena');
        $this->assertSame(1, UltronOperationEvent::where('event', 'slot.suspended')->count(), 'se suspende una vez');
        $this->assertSame('canary_slot_suspended', app(UltronScope::class)->authorizes($muda->id)->reason);
        $this->assertTrue(app(UltronScope::class)->authorizes($sana->id)->allowed);
    }

    /**
     * Ronda F1 (R3): una plaza que suspendió el vigía no se reanuda mientras él siga viendo huérfanos de ESA
     * conversación en su ventana (409 `orphans_in_window`): en su pasada siguiente la volvería a suspender. Contestado
     * el turno por una persona, sí. Una suspensión manual no depende del vigía.
     */
    public function test_una_plaza_suspendida_por_el_vigia_no_se_reanuda_con_huerfanos_de_su_conversacion(): void
    {
        $muda = $this->conversacion('3000000181');
        $otra = $this->conversacion('3000000182');
        $plaza = $this->plaza($muda, 1);
        $manual = $this->plaza($otra, 2);
        $m = $this->entrante($muda, 'hola', 60);
        $this->evento($muda, $m);
        $this->artisan('ultron:turn-watchdog')->run();
        $this->assertSame('silent_turn', $plaza->fresh()->suspend_reason);

        $persona = Admin::create(['name' => 'Operadora', 'email' => 'operadora-'.uniqid().'@ironbody.test', 'password' => 'secret-password',
            'role' => Admin::ROLE_SUPER_ADMIN, 'status' => 'active']);
        $cabeceras = $this->actingAsAdmin($persona);
        $accion = fn (UltronCanarySlot $p, string $que) => $this->postJson('/api/admin/ultron/operations/slots/'.$p->uuid.'/'.$que,
            ['reason' => 'Revisado por operación', 'client_request_id' => (string) Str::uuid()], $cabeceras);

        $accion($plaza, 'resume')->assertStatus(409)->assertJsonPath('code', 'orphans_in_window')
            ->assertJsonPath('details.orphans', 1)->assertJsonPath('details.message_ids', [$m->id]);
        $this->assertSame('silent_turn', $plaza->fresh()->suspend_reason, 'sigue suspendida');
        $this->assertSame(0, UltronOperationEvent::where('event', 'slot.resumed')->count());

        // El huérfano es de OTRA conversación: la suspensión manual de esta se reanuda sin mirar al vigía.
        $accion($manual, 'suspend')->assertOk()->assertJsonPath('data.suspend_reason', 'manual');
        $accion($manual, 'resume')->assertOk()->assertJsonPath('data.status', 'active');

        // Una persona contesta el turno: ya no es huérfano y la plaza se reanuda.
        MarketingMessage::create(['conversation_id' => $muda->id, 'direction' => 'outbound', 'sender_type' => 'human',
            'body' => 'Hola, te ayudo yo', 'status' => 'sent']);
        $accion($plaza, 'resume')->assertOk()->assertJsonPath('changed', true)->assertJsonPath('data.status', 'active');
        $this->assertNull($plaza->fresh()->suspended_at);
    }

    public function test_dos_fallos_independientes_en_30_minutos_frenan_y_separados_no(): void
    {
        $a = $this->conversacion('3000000181');
        $b = $this->conversacion('3000000182');
        $this->plaza($a, 1);
        $this->plaza($b, 2);
        $this->evento($a, $this->entrante($a, 'uno', 120), MarketingAutomationEvent::STATUS_SENT, 120);
        $this->evento($b, $this->entrante($b, 'dos', 60), MarketingAutomationEvent::STATUS_FAILED, 60);

        $this->artisan('ultron:turn-watchdog')->run();
        $this->assertSame(0, UltronAbort::open()->count(), 'separados por una hora no son dos fallos en 30 minutos');
        $this->assertSame(2, UltronCanarySlot::query()->active()->whereNotNull('suspended_at')->count());

        $c = $this->conversacion('3000000183');
        $this->plaza($c, 3);
        $this->evento($c, $this->entrante($c, 'tres', 45), MarketingAutomationEvent::STATUS_SENT, 45);

        $this->artisan('ultron:turn-watchdog')->run();
        $freno = UltronAbort::open()->first();
        $this->assertNotNull($freno, 'dos entrantes distintos a 15 minutos: freno global');
        $this->assertSame('ultron:turn-watchdog', $freno->engaged_by);
        $this->assertCount(2, $freno->evidence['message_ids']);
    }

    /**
     * Ajuste del lead (01-12): con el bloque A, `decide` y el commit responden 423/403 con el freno echado SIN dejar
     * `decide_outcome`. Un turno que el freno cortó mientras podía estar en vuelo no es un turno mudo: ni suspende su
     * plaza ni cuenta para el freno global. Uno que ya estaba mudo cuando llegó el freno, sí.
     */
    public function test_un_turno_cortado_por_el_freno_no_es_un_turno_mudo(): void
    {
        $cortada = $this->conversacion('3000000193');
        $muda = $this->conversacion('3000000194');
        $pCortada = $this->plaza($cortada, 1);
        $pMuda = $this->plaza($muda, 2);
        // El turno cortado nace hace 30 minutos; el freno se echa 2 minutos después (dentro de la gracia del vigía).
        $this->evento($cortada, $this->entrante($cortada, 'me interesa', 30), MarketingAutomationEvent::STATUS_SENT, 30);
        // El otro ya estaba mudo: nació hace 60 minutos y ningún freno lo alcanzó en vuelo.
        $this->evento($muda, $this->entrante($muda, 'hola', 60), MarketingAutomationEvent::STATUS_SENT, 60);
        UltronAbort::create(['reason' => UltronAbort::REASON_MANUAL, 'engaged_by' => 'Propietario', 'engaged_at' => now()->subMinutes(28)]);

        $this->artisan('ultron:turn-watchdog')->run();

        $this->assertNull($pCortada->fresh()->suspended_at, 'lo cortó el freno: no es un turno mudo');
        $this->assertSame('silent_turn', $pMuda->fresh()->suspend_reason, 'el que ya estaba mudo se sigue acusando');
        $this->assertSame(1, UltronAbort::count(), 'un solo fallo independiente: no hay otro freno');
        // Y no bloquea soltar el freno: en la ventana del vigía solo queda el mudo de verdad.
        $this->assertSame([(int) $muda->id], app(\App\Services\Marketing\Ultron\Operations\SilentTurns::class)->inWatchdogWindow()->pluck('conversation_id')->all());
    }

    public function test_el_vigia_no_toca_conversaciones_fuera_de_alcance_ni_atascos_de_cola(): void
    {
        $fuera = $this->conversacion('3000000191');
        $this->evento($fuera, $this->entrante($fuera, 'uno', 60), MarketingAutomationEvent::STATUS_SENT, 60);
        $this->evento($fuera, $this->entrante($fuera, 'dos', 50), MarketingAutomationEvent::STATUS_SENT, 50);
        $atascada = $this->conversacion('3000000192');
        $p = $this->plaza($atascada, 1);
        $this->evento($atascada, $this->entrante($atascada, 'en cola', 60), MarketingAutomationEvent::STATUS_PENDING, 60);

        $this->artisan('ultron:turn-watchdog')->run();

        $this->assertSame(0, UltronAbort::open()->count(), 'sin plaza y en Canarios, ULTRON no la atiende: no frena');
        $this->assertNull($p->fresh()->suspended_at, 'un evento en cola no es un turno mudo');
    }
}
