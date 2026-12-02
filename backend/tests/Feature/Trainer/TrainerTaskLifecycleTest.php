<?php

namespace Tests\Feature\Trainer;

use App\Models\AutomationEvent;
use App\Models\Member;
use App\Models\MemberTrainerAssignment;
use App\Models\RoutineCompletion;
use App\Models\Trainer;
use App\Models\TrainerAuditLog;
use App\Models\TrainerRole;
use App\Models\TrainerTask;
use App\Models\User;
use App\Services\Trainer\TrainerTaskHandover;
use App\Services\TrainerTaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Tareas de seguimiento y ciclo de vida del entrenador (caso Juan, 02-12):
 * un retirado acumulaba tareas nuevas de los socios que seguían a su nombre, y
 * las de los socios ya transferidos se quedaban con él —una «evaluación
 * pendiente» suya impedía que el nuevo entrenador recibiera la suya—.
 */
class TrainerTaskLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-02 10:00', 'America/Bogota')->utc());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function trainer(string $name, string $status = 'active'): Trainer
    {
        $t = Trainer::create(['full_name' => $name, 'status' => $status]);
        $t->syncRoles([TrainerRole::FLOOR]);

        return $t;
    }

    private function member(string $name): Member
    {
        $doc = (string) random_int(10000000, 99999999);
        $user = User::create([
            'name' => $name, 'email' => 'm-'.uniqid().'@ironbody.test', 'password' => 'secret-password',
            'status' => 'active', 'document' => $doc, 'phone' => '300'.random_int(1000000, 9999999),
            'membership_end_date' => '2026-12-31',
        ]);

        return Member::create([
            'user_id' => $user->id, 'full_name' => $name, 'document_number' => $doc, 'phone' => $user->phone,
            'status' => Member::STATUS_ACTIVE, 'access_hash' => 'tok-'.uniqid(),
        ]);
    }

    private function assign(Trainer $t, Member $m, string $status = 'active'): void
    {
        MemberTrainerAssignment::create(['member_id' => $m->id, 'trainer_id' => $t->id, 'status' => $status, 'assigned_at' => now()->subMonth()]);
    }

    private function event(Member $m, string $type = 'workout.missed'): ?TrainerTask
    {
        $e = AutomationEvent::create([
            'event_type' => $type, 'member_id' => $m->id, 'payload_json' => ['member_name' => $m->full_name],
            'status' => 'pending', 'idempotency_key' => 'ev-'.uniqid(),
        ]);

        return app(TrainerTaskService::class)->createFromEvent($e) ?? TrainerTask::query()->where('automation_event_id', $e->id)->first();
    }

    private function task(Trainer $t, Member $m, string $type, string $createdAt, string $status = 'pending'): TrainerTask
    {
        $task = TrainerTask::create([
            'trainer_id' => $t->id, 'member_id' => $m->id, 'type' => $type, 'title' => 'T', 'body' => 'B',
            'priority' => 'normal', 'status' => $status, 'metadata' => ['origin' => 'automation_event'],
            'idempotency_key' => 'k-'.uniqid(),
        ]);
        $task->forceFill(['created_at' => Carbon::parse($createdAt)])->saveQuietly();

        return $task;
    }

    // ── Generación ───────────────────────────────────────────────────────────

    public function test_entrenador_activo_recibe_su_tarea_y_un_retirado_no(): void
    {
        $camilo = $this->trainer('Camilo');
        $juan = $this->trainer('Juan', 'inactive');
        $ana = $this->member('Ana');
        $beto = $this->member('Beto');
        $this->assign($camilo, $ana);
        $this->assign($juan, $beto); // socio vencido que sigue a nombre del retirado

        $this->assertNotNull($this->event($ana));
        $this->assertSame(1, TrainerTask::query()->where('trainer_id', $camilo->id)->count());

        $this->assertNull($this->event($beto));
        $this->assertSame(0, TrainerTask::query()->where('trainer_id', $juan->id)->count());

        // La vía de n8n (notify-trainer → createForTrainer) tampoco: no es un
        // error de quien llama, es «no hacía falta».
        $r = app(TrainerTaskService::class)->createForTrainer($juan->id, $beto->id, 'coach.follow_up', 'Seguimiento', 'Llamar');
        $this->assertSame('skipped_trainer_inactive', $r['status']);
        $this->assertSame(0, TrainerTask::query()->where('trainer_id', $juan->id)->count());
    }

    public function test_el_mismo_evento_no_duplica(): void
    {
        $camilo = $this->trainer('Camilo');
        $ana = $this->member('Ana');
        $this->assign($camilo, $ana);
        $e = AutomationEvent::create(['event_type' => 'workout.missed', 'member_id' => $ana->id, 'payload_json' => [], 'status' => 'pending', 'idempotency_key' => 'ev-1']);

        app(TrainerTaskService::class)->createFromEvent($e);
        app(TrainerTaskService::class)->createFromEvent($e);
        $this->assertSame(1, TrainerTask::query()->count());
    }

    // ── Completar, descartar, visto ──────────────────────────────────────────

    public function test_completar_y_descartar_son_finales_y_no_se_pisan(): void
    {
        $camilo = $this->trainer('Camilo');
        $ana = $this->member('Ana');
        $hecha = $this->task($camilo, $ana, 'workout.missed', '2026-12-01 10:00');
        $descartada = $this->task($camilo, $ana, 'nutrition.missing', '2026-12-01 10:00');

        $this->adminPostJson("/api/admin/trainer-tasks/{$hecha->id}/complete")->assertOk()->assertJsonPath('data.status', 'done');
        $this->adminPostJson("/api/admin/trainer-tasks/{$hecha->id}/dismiss", ['reason' => 'x'])->assertOk()->assertJsonPath('data.status', 'done');

        $this->adminPostJson("/api/admin/trainer-tasks/{$descartada->id}/dismiss", ['reason' => 'El socio se lesionó'])
            ->assertOk()->assertJsonPath('data.status', 'dismissed')
            ->assertJsonPath('data.metadata.dismiss_reason', 'El socio se lesionó');
        $this->adminPostJson("/api/admin/trainer-tasks/{$descartada->id}/complete")->assertOk()->assertJsonPath('data.status', 'dismissed');
        $this->adminPostJson("/api/admin/trainer-tasks/{$descartada->id}/seen")->assertOk()->assertJsonPath('data.status', 'dismissed');
        $this->assertNull($descartada->fresh()->completed_at);
    }

    public function test_cambiar_el_estado_de_una_tarea_exige_gestionar_entrenadores(): void
    {
        $camilo = $this->trainer('Camilo');
        $task = $this->task($camilo, $this->member('Ana'), 'workout.missed', '2026-12-01 10:00');

        $this->postJson("/api/admin/trainer-tasks/{$task->id}/complete", [], $this->adminWithPermissions(['trainers.view']))->assertForbidden();
        $this->postJson("/api/admin/trainers/{$camilo->id}/tasks/handover", ['reason' => 'Entrega', 'operation_id' => (string) Str::uuid()], $this->adminWithPermissions(['trainers.view']))->assertForbidden();
        $this->assertSame('pending', $task->fresh()->status);
    }

    // ── Entrega tras transferir y dar de baja ────────────────────────────────

    /** Juan (retirado): Ana transferida a Camilo; Beto vencido, sigue con Juan. */
    private function escenario(): array
    {
        $juan = $this->trainer('Juan', 'inactive');
        $camilo = $this->trainer('Camilo');
        $ana = $this->member('Ana');
        $beto = $this->member('Beto');
        $this->assign($juan, $ana, 'inactive');
        $this->assign($camilo, $ana);
        $this->assign($juan, $beto);
        $t = [
            'ana_wm_vieja' => $this->task($juan, $ana, 'workout.missed', '2026-11-29 19:00'),
            'ana_wm_nueva' => $this->task($juan, $ana, 'workout.missed', '2026-12-01 19:00'),
            'ana_eval' => $this->task($juan, $ana, 'evaluation.outdated', '2026-10-05 09:00', 'seen'),
            'beto_wm' => $this->task($juan, $beto, 'workout.missed', '2026-12-01 19:00'),
            'hecha' => $this->task($juan, $ana, 'progress.stalled', '2026-11-01 18:00', 'done'),
            'deuda' => $this->task($juan, $beto, 'receivable_due', '2026-11-20 09:00'),
        ];

        return [$juan, $camilo, $ana, $beto, $t];
    }

    public function test_vista_previa_no_cambia_nada_y_explica_el_impacto(): void
    {
        [$juan, $camilo, , , $t] = $this->escenario();

        $this->adminGetJson("/api/admin/trainers/{$juan->id}/tasks/handover")
            ->assertOk()
            ->assertJsonPath('data.open_tasks', 4)
            ->assertJsonPath('data.reassign.count', 2)
            ->assertJsonPath('data.reassign.to.0.full_name', 'Camilo')
            ->assertJsonPath('data.superseded.count', 1)
            ->assertJsonPath('data.retired.count', 1);

        $this->assertSame(0, TrainerTask::query()->where('trainer_id', $camilo->id)->count());
        $this->assertSame('pending', $t['beto_wm']->fresh()->status);
    }

    public function test_la_entrega_pasa_lo_vigente_cierra_con_motivo_y_conserva_el_historial(): void
    {
        [$juan, $camilo, $ana, , $t] = $this->escenario();
        $op = (string) Str::uuid();

        $this->adminPostJson("/api/admin/trainers/{$juan->id}/tasks/handover", ['reason' => 'Baja de Juan', 'operation_id' => $op])
            ->assertOk()
            ->assertJsonPath('data.reassigned', 2)
            ->assertJsonPath('data.superseded', 1)
            ->assertJsonPath('data.retired', 1)
            ->assertJsonPath('data.replayed', false);

        // Lo vigente del socio transferido (lo más reciente de cada tipo) es de Camilo, pendiente.
        foreach (['ana_wm_nueva', 'ana_eval'] as $k) {
            $task = $t[$k]->fresh();
            $this->assertSame($camilo->id, $task->trainer_id, $k);
            $this->assertSame('pending', $task->status, $k);
            $this->assertSame($juan->id, $task->metadata['reassigned_from']);
            $this->assertSame($op, $task->metadata['handover_operation']);
        }
        // Lo superado y lo del socio que sigue con el retirado: descartado con motivo, nunca «hecho».
        foreach (['ana_wm_vieja' => 'superseded', 'beto_wm' => 'retired'] as $k => $kind) {
            $task = $t[$k]->fresh();
            $this->assertSame('dismissed', $task->status, $k);
            $this->assertNull($task->completed_at);
            $this->assertSame($kind, $task->metadata['handover_kind']);
            $this->assertStringContainsString('Baja de Juan', $task->metadata['dismiss_reason']);
            $this->assertSame($juan->id, $task->trainer_id, 'el histórico sigue a nombre de quien lo tuvo');
        }
        // Lo cerrado y lo financiero no se tocan.
        $this->assertSame('done', $t['hecha']->fresh()->status);
        $this->assertSame('pending', $t['deuda']->fresh()->status);

        // Camilo ya no queda bloqueado por la «evaluación pendiente» de Juan:
        // es suya, y no se crea otra.
        $this->event($ana, 'evaluation.outdated');
        $this->assertSame(1, TrainerTask::query()->where('member_id', $ana->id)->where('type', 'evaluation.outdated')->whereIn('status', TrainerTask::OPEN_STATUSES)->count());

        // Comprobante en la bitácora de Juan; el timeline del socio lo conserva todo.
        $this->assertSame(1, TrainerAuditLog::query()->where('event', TrainerTaskHandover::EVENT)->where('trainer_id', $juan->id)->count());
        $this->adminGetJson("/api/admin/members/{$ana->id}/coach-timeline")->assertOk()->assertJsonCount(4, 'data');
    }

    public function test_repetir_la_entrega_no_hace_nada_dos_veces(): void
    {
        [$juan, $camilo] = $this->escenario();
        $op = (string) Str::uuid();

        $this->adminPostJson("/api/admin/trainers/{$juan->id}/tasks/handover", ['reason' => 'Baja de Juan', 'operation_id' => $op])->assertOk();
        $this->adminPostJson("/api/admin/trainers/{$juan->id}/tasks/handover", ['reason' => 'Baja de Juan', 'operation_id' => $op])
            ->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.reassigned', 2);
        // Una segunda operación distinta ya no encuentra nada abierto que entregar.
        $this->adminPostJson("/api/admin/trainers/{$juan->id}/tasks/handover", ['reason' => 'Otra vez', 'operation_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.reassigned', 0)->assertJsonPath('data.retired', 0);
        $this->assertSame(2, TrainerTask::query()->where('trainer_id', $camilo->id)->count());
    }

    public function test_si_el_nuevo_entrenador_ya_tiene_una_igual_abierta_no_se_duplica(): void
    {
        [$juan, $camilo, $ana, , $t] = $this->escenario();
        $propia = $this->task($camilo, $ana, 'workout.missed', '2026-12-02 08:00');

        $this->adminPostJson("/api/admin/trainers/{$juan->id}/tasks/handover", ['reason' => 'Baja de Juan', 'operation_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.reassigned', 1);

        $this->assertSame(1, TrainerTask::query()->where('trainer_id', $camilo->id)->where('member_id', $ana->id)->where('type', 'workout.missed')->count());
        $this->assertSame('pending', $propia->fresh()->status);
        $this->assertSame('dismissed', $t['ana_wm_nueva']->fresh()->status);
    }

    public function test_un_entrenador_activo_solo_entrega_lo_de_socios_que_ya_no_son_suyos(): void
    {
        $origen = $this->trainer('Origen');
        $destino = $this->trainer('Destino');
        $ana = $this->member('Ana');
        $beto = $this->member('Beto');
        $this->assign($origen, $ana, 'inactive');
        $this->assign($destino, $ana);
        $this->assign($origen, $beto);
        $deAna = $this->task($origen, $ana, 'workout.missed', '2026-12-01 19:00');
        $deBeto = $this->task($origen, $beto, 'workout.missed', '2026-12-01 19:00');

        $this->adminPostJson("/api/admin/trainers/{$origen->id}/tasks/handover", ['reason' => 'Reparto de socios', 'operation_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.reassigned', 1)->assertJsonPath('data.retired', 0)->assertJsonPath('data.untouched', 1);

        $this->assertSame($destino->id, $deAna->fresh()->trainer_id);
        $this->assertSame('pending', $deBeto->fresh()->status);
        $this->assertSame($origen->id, $deBeto->fresh()->trainer_id);
    }

    public function test_el_resumen_de_baja_cuenta_las_tareas_abiertas(): void
    {
        [$juan] = $this->escenario();

        $this->adminGetJson("/api/admin/trainers/{$juan->id}/offboarding")->assertOk()->assertJsonPath('data.open_tasks', 4);
    }

    // ── Claridad en el CRM: procedencia y última actividad (sin inventar) ────

    public function test_la_lista_distingue_generadas_y_transferidas_con_su_procedencia(): void
    {
        [$juan, $camilo, $ana] = $this->escenario();
        $propia = $this->task($camilo, $this->member('Carla'), 'nutrition.missing', '2026-12-02 08:00');
        $this->adminPostJson("/api/admin/trainers/{$juan->id}/tasks/handover", ['reason' => 'Baja de Juan', 'operation_id' => (string) Str::uuid()])->assertOk();

        $todas = collect($this->adminGetJson("/api/admin/trainers/{$camilo->id}/tasks")->assertOk()->json('data'));
        $this->assertCount(3, $todas);
        $transferida = $todas->firstWhere('origin', 'transferred');
        $this->assertSame(['id' => $juan->id, 'name' => 'Juan'], $transferida['transfer']['from']);
        $this->assertSame(['id' => $camilo->id, 'name' => 'Camilo'], $transferida['transfer']['to']);
        $this->assertSame('Baja de Juan', $transferida['transfer']['reason']);
        $this->assertNotNull($transferida['transfer']['at']);

        // Sin procedencia guardada no hay «entrenador anterior»: generada, sin transfer.
        $generada = $todas->firstWhere('id', $propia->id);
        $this->assertSame('generated', $generada['origin']);
        $this->assertNull($generada['transfer']);

        $this->assertCount(2, $this->adminGetJson("/api/admin/trainers/{$camilo->id}/tasks?origin=transferred")->json('data'));
        $this->assertSame([$propia->id], collect($this->adminGetJson("/api/admin/trainers/{$camilo->id}/tasks?origin=generated")->json('data'))->pluck('id')->all());
    }

    public function test_sin_entrenamientos_muestra_el_ultimo_registrado_en_la_app_o_nada(): void
    {
        $camilo = $this->trainer('Camilo');
        $ana = $this->member('Ana');
        $beto = $this->member('Beto');
        $this->assign($camilo, $ana);
        $this->assign($camilo, $beto);
        RoutineCompletion::create(['member_id' => $ana->id, 'routine_id' => 1, 'completed_at' => Carbon::parse('2026-11-27 18:30', 'America/Bogota')->utc(), 'source' => 'app']);
        RoutineCompletion::create(['member_id' => $ana->id, 'routine_id' => 1, 'completed_at' => Carbon::parse('2026-11-20 07:00', 'America/Bogota')->utc(), 'source' => 'app']);
        $deAna = $this->task($camilo, $ana, 'workout.missed', '2026-12-01 19:00');
        $deBeto = $this->task($camilo, $beto, 'workout.missed', '2026-12-01 19:00');
        $deAna->forceFill(['title' => 'Alumno sin entrenar'])->saveQuietly();

        $data = collect($this->adminGetJson("/api/admin/trainers/{$camilo->id}/tasks")->assertOk()->json('data'))->keyBy('id');

        $this->assertTrue(Carbon::parse($data[$deAna->id]['last_workout_at'])->equalTo(Carbon::parse('2026-11-27 18:30', 'America/Bogota')));
        $this->assertNull($data[$deBeto->id]['last_workout_at'], 'sin registros no se inventa una fecha');
        // El título guardado no se reescribe; se muestra con el texto que dice lo que es.
        $this->assertSame('Alumno sin entrenar', $deAna->fresh()->title);
        $this->assertSame('Sin entrenamientos registrados en la app', $data[$deAna->id]['display_title']);
    }
}
