<?php

namespace Tests\Feature\Trainer;

use App\Models\FaceLookalike;
use App\Models\Member;
use App\Models\MemberTrainerAssignment;
use App\Models\MyClass;
use App\Models\Trainer;
use App\Models\TrainerAuditLog;
use App\Models\TrainerCommissionAgreement;
use App\Models\TrainerFaceReference;
use App\Models\TrainerRole;
use App\Models\User;
use App\Models\ValuationAppointment;
use App\Models\WorkforcePin;
use App\Services\Trainer\TrainerMemberTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Feature\Workforce\Concerns\WorkforceKit;
use Tests\TestCase;

/**
 * Baja laboral de entrenadores, transferencia de socios y desactivación
 * protegida (incidente del 30-11: dos toques en el botón de estado borraron el
 * rostro y el PIN de un entrenador activo).
 */
class TrainerOffboardingTransferTest extends TestCase
{
    use RefreshDatabase;
    use WorkforceKit;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-01 15:00', 'America/Bogota')->utc());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Desactivación protegida ─────────────────────────────────────────────

    /** Entrenador con rostro enrolado por el camino real y PIN vivo. */
    private function enrolledTrainer(string $document = '1075000101'): Trainer
    {
        $trainer = $this->trainerPerson($document, [TrainerRole::FLOOR], 'Randy Prueba');
        $this->enroll($trainer->identity, $document, $this->face(3), $this->tablet())->assertCreated();
        WorkforcePin::create(['identity_id' => $trainer->identity_id, 'pin_hash' => Hash::make('482916'), 'set_at' => now()]);

        return $trainer->fresh();
    }

    private function faceIntact(Trainer $trainer): bool
    {
        $ref = TrainerFaceReference::query()->where('identity_id', $trainer->identity_id)->latest('id')->firstOrFail();

        return $ref->isActive() && $ref->getRawOriginal('template') !== null;
    }

    public function test_desactivar_sin_confirmar_por_el_boton_de_estado_no_toca_nada(): void
    {
        $randy = $this->enrolledTrainer();

        // Lo que mandaba el toggle del CRM: solo {status}.
        $this->adminPatchJson("/api/trainers/{$randy->id}", ['status' => 'inactive'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'deactivation_requires_confirmation')
            ->assertJsonPath('data.credentials.face', 'active')
            ->assertJsonPath('data.credentials.pin', WorkforcePin::STATUS_ACTIVE);

        $this->assertTrue($randy->fresh()->isActive());
        $this->assertTrue($this->faceIntact($randy));
        $this->assertSame(WorkforcePin::STATUS_ACTIVE, WorkforcePin::query()->firstOrFail()->status());
        $this->assertDatabaseMissing('trainer_audit_logs', ['event' => TrainerAuditLog::EVENT_DEACTIVATED]);
    }

    public function test_desactivar_sin_confirmar_por_la_ruta_de_admin_tampoco(): void
    {
        $randy = $this->enrolledTrainer();

        $this->adminPostJson("/api/admin/trainers/{$randy->id}/deactivate")
            ->assertStatus(409)->assertJsonPath('code', 'deactivation_requires_confirmation');

        $this->assertTrue($randy->fresh()->isActive());
        $this->assertTrue($this->faceIntact($randy));
    }

    public function test_guardar_la_ficha_sin_cambiar_el_estado_no_pide_confirmacion(): void
    {
        $randy = $this->enrolledTrainer();

        $this->adminPatchJson("/api/trainers/{$randy->id}", ['status' => 'active', 'bio' => 'Nueva bio'])->assertOk();
        $this->adminPatchJson("/api/trainers/{$randy->id}", ['bio' => 'Otra'])->assertOk();

        $this->assertTrue($this->faceIntact($randy));
    }

    public function test_baja_confirmada_revoca_y_reactivar_no_restaura(): void
    {
        $randy = $this->enrolledTrainer();

        $this->adminPatchJson("/api/trainers/{$randy->id}", [
            'status' => 'inactive', 'confirm_deactivation' => true, 'deactivation_reason' => 'Renuncia',
        ])->assertOk();

        $this->assertFalse($randy->fresh()->isActive());
        $this->assertFalse($this->faceIntact($randy));
        $this->assertSame(WorkforcePin::STATUS_REVOKED, WorkforcePin::query()->firstOrFail()->status());
        $log = TrainerAuditLog::query()->where('event', TrainerAuditLog::EVENT_DEACTIVATED)->firstOrFail();
        $this->assertSame('Renuncia', $log->metadata['reason']);
        $this->assertTrue($log->metadata['confirmed']);
        $this->assertNotNull($log->actor_id);

        // Reactivar no pide confirmación y NO devuelve rostro ni PIN.
        $this->adminPatchJson("/api/trainers/{$randy->id}", ['status' => 'active'])->assertOk();
        $this->assertTrue($randy->fresh()->isActive());
        $this->assertFalse($this->faceIntact($randy));
        $this->assertSame(WorkforcePin::STATUS_REVOKED, WorkforcePin::query()->firstOrFail()->status());
    }

    public function test_resumen_de_baja_cuenta_socios_acuerdos_y_citas(): void
    {
        $juan = $this->enrolledTrainer();
        $vigente = $this->member('Socio Vigente', '2026-12-31');
        $vencido = $this->member('Socio Vencido', '2026-11-15');
        $this->assignTo($juan, $vigente);
        $this->assignTo($juan, $vencido);
        TrainerCommissionAgreement::create(['trainer_id' => $juan->id, 'member_id' => $vigente->id, 'amount' => 50000, 'cycle_days' => 30, 'payer' => 'member', 'blocks_app' => false, 'active' => true]);
        $this->valuation($juan, $vencido, '2026-11-21 10:00');

        $this->adminGetJson("/api/admin/trainers/{$juan->id}/offboarding")
            ->assertOk()
            ->assertJsonPath('data.members.active_assignments', 2)
            ->assertJsonPath('data.members.with_valid_membership', 1)
            ->assertJsonCount(1, 'data.agreements')
            ->assertJsonPath('data.open_valuations.0.overdue', true)
            ->assertJsonPath('data.credentials.face', 'active');
    }

    // ── Transferencia de socios ─────────────────────────────────────────────

    private function member(string $name, ?string $end): Member
    {
        $doc = (string) random_int(10000000, 99999999);
        $user = User::create([
            'name' => $name, 'email' => 'm-'.uniqid().'@ironbody.test', 'password' => 'secret-password',
            'status' => 'active', 'document' => $doc, 'phone' => '300'.random_int(1000000, 9999999),
            'membership_end_date' => $end,
        ]);

        return Member::create([
            'user_id' => $user->id, 'full_name' => $name, 'document_number' => $doc, 'phone' => $user->phone,
            'status' => Member::STATUS_ACTIVE, 'access_hash' => 'tok-'.uniqid(),
        ]);
    }

    private function assignTo(Trainer $trainer, Member $member): MemberTrainerAssignment
    {
        return MemberTrainerAssignment::create([
            'member_id' => $member->id, 'trainer_id' => $trainer->id, 'status' => 'active', 'assigned_at' => now()->subMonth(),
        ]);
    }

    private function valuation(Trainer $trainer, Member $member, string $at, string $status = 'scheduled'): ValuationAppointment
    {
        return ValuationAppointment::create([
            'member_id' => $member->id, 'trainer_id' => $trainer->id, 'type' => 'initial', 'status' => $status,
            'starts_at' => Carbon::parse($at, 'America/Bogota')->utc(),
            'ends_at' => Carbon::parse($at, 'America/Bogota')->addHour()->utc(),
            'duration_minutes' => 60, 'source' => 'crm',
        ]);
    }

    /** @return array{0: Trainer, 1: Trainer, 2: Member, 3: Member, 4: Member} */
    private function scenario(): array
    {
        $juan = Trainer::create(['full_name' => 'Juan Origen', 'status' => 'inactive']);
        $camilo = Trainer::create(['full_name' => 'Camilo Destino', 'status' => 'active']);
        $camilo->syncRoles([TrainerRole::FLOOR, TrainerRole::FUNCTIONAL]);
        $a = $this->member('Ana Vigente', '2026-12-31');
        $b = $this->member('Bruno Vigente', '2027-01-15');
        $c = $this->member('Carla Vencida', '2026-11-01');
        foreach ([$a, $b, $c] as $m) {
            $this->assignTo($juan, $m);
        }

        return [$juan, $camilo, $a, $b, $c];
    }

    private function transfer(Trainer $from, Trainer $to, array $ids, ?string $op = null)
    {
        return $this->adminPostJson("/api/admin/trainers/{$from->id}/transfer", [
            'to_trainer_id' => $to->id, 'member_ids' => $ids, 'reason' => 'Renuncia del entrenador', 'operation_id' => $op ?? (string) Str::uuid(),
        ]);
    }

    public function test_vista_previa_marca_elegibles_y_candidatos(): void
    {
        [$juan, $camilo, $a, , $c] = $this->scenario();
        Trainer::create(['full_name' => 'Solo Funcional', 'status' => 'active'])->syncRoles([TrainerRole::FUNCTIONAL]);
        Trainer::create(['full_name' => 'De Baja', 'status' => 'inactive'])->syncRoles([TrainerRole::FLOOR]);

        $res = $this->adminGetJson("/api/admin/trainers/{$juan->id}/transfer/preview?to_trainer_id={$camilo->id}")
            ->assertOk()
            ->assertJsonPath('data.summary.assigned', 3)
            ->assertJsonPath('data.summary.eligible', 2)
            ->assertJsonPath('data.to.eligible', true);

        $this->assertSame([['id' => $camilo->id, 'full_name' => 'Camilo Destino']], $res->json('data.candidates'));
        $carla = collect($res->json('data.members'))->firstWhere('member_id', $c->id);
        $this->assertFalse($carla['eligible']);
        $this->assertSame('Sin membresía vigente.', $carla['ineligible_reason']);
    }

    public function test_transfiere_solo_lo_pedido_conserva_historial_y_deja_comprobante(): void
    {
        [$juan, $camilo, $a, $b, $c] = $this->scenario();
        $cita = $this->valuation($juan, $a, '2026-11-20 09:00', 'completed');
        $op = (string) Str::uuid();

        $res = $this->transfer($juan, $camilo, [$a->id, $b->id], $op)
            ->assertOk()
            ->assertJsonPath('data.operation_id', $op)
            ->assertJsonPath('data.transferred', 2)
            ->assertJsonPath('data.replayed', false)
            ->assertJsonPath('data.from.id', $juan->id)
            ->assertJsonPath('data.to.id', $camilo->id);
        $this->assertCount(2, $res->json('data.items'));

        foreach ([$a, $b] as $m) {
            $this->assertSame(1, MemberTrainerAssignment::query()->where('member_id', $m->id)->where('status', 'active')->where('trainer_id', $camilo->id)->count());
            $old = MemberTrainerAssignment::query()->where('member_id', $m->id)->where('trainer_id', $juan->id)->firstOrFail();
            $this->assertSame('inactive', $old->status);
            $this->assertNotNull($old->ended_at);
        }
        // Carla (no pedida) sigue con Juan; la valoración pasada sigue siendo de Juan.
        $this->assertSame($juan->id, MemberTrainerAssignment::query()->where('member_id', $c->id)->where('status', 'active')->value('trainer_id'));
        $this->assertSame($juan->id, $cita->fresh()->trainer_id);

        $this->adminGetJson("/api/admin/trainers/{$camilo->id}/transfers")
            ->assertOk()->assertJsonPath('data.0.operation_id', $op)->assertJsonPath('data.0.transferred', 2);
        $this->adminGetJson("/api/admin/trainers/{$juan->id}/transfers")
            ->assertOk()->assertJsonPath('data.0.operation_id', $op);
    }

    public function test_repetir_la_misma_operacion_devuelve_el_comprobante_sin_duplicar(): void
    {
        [$juan, $camilo, $a, $b] = $this->scenario();
        $op = (string) Str::uuid();

        $this->transfer($juan, $camilo, [$a->id, $b->id], $op)->assertOk();
        $this->transfer($juan, $camilo, [$a->id, $b->id], $op)
            ->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.transferred', 2);

        $this->assertSame(2, MemberTrainerAssignment::query()->where('trainer_id', $camilo->id)->count());
        $this->assertSame(1, TrainerAuditLog::query()->where('event', TrainerMemberTransfer::EVENT)->count());
    }

    public function test_el_mismo_socio_dos_veces_es_conflicto_y_no_cambia_nada(): void
    {
        [$juan, $camilo, $a, $b] = $this->scenario();
        $this->transfer($juan, $camilo, [$a->id], null)->assertOk();

        // Otra operación con A (ya no es de Juan) y B: todo o nada.
        $this->transfer($juan, $camilo, [$a->id, $b->id], null)
            ->assertStatus(409)
            ->assertJsonPath('code', 'transfer_conflict')
            ->assertJsonPath('data.items.0.member_id', $a->id);

        $this->assertSame($juan->id, MemberTrainerAssignment::query()->where('member_id', $b->id)->where('status', 'active')->value('trainer_id'));
    }

    public function test_incluir_un_socio_sin_membresia_vigente_rechaza_toda_la_operacion(): void
    {
        [$juan, $camilo, $a, , $c] = $this->scenario();

        $this->transfer($juan, $camilo, [$a->id, $c->id])
            ->assertStatus(409)->assertJsonPath('data.items.0.reason', 'Sin membresía vigente.');

        $this->assertSame(0, MemberTrainerAssignment::query()->where('trainer_id', $camilo->id)->count());
    }

    public function test_cambio_concurrente_tras_la_vista_previa_es_conflicto(): void
    {
        [$juan, $camilo, $a, $b] = $this->scenario();
        $otro = Trainer::create(['full_name' => 'Otro', 'status' => 'active']);
        $otro->syncRoles([TrainerRole::FLOOR]);
        // Mientras se revisaba la vista previa, alguien asignó a A a otro entrenador.
        $this->adminPostJson("/api/admin/trainers/{$otro->id}/members", ['member_ids' => [$a->id]])->assertOk();

        $this->transfer($juan, $camilo, [$a->id, $b->id])->assertStatus(409);
        $this->assertSame($otro->id, MemberTrainerAssignment::query()->where('member_id', $a->id)->where('status', 'active')->value('trainer_id'));
    }

    public function test_destino_invalido(): void
    {
        [$juan, $camilo, $a] = $this->scenario();
        $baja = Trainer::create(['full_name' => 'De Baja', 'status' => 'inactive']);
        $baja->syncRoles([TrainerRole::FLOOR]);
        $funcional = Trainer::create(['full_name' => 'Solo Funcional', 'status' => 'active']);
        $funcional->syncRoles([TrainerRole::FUNCTIONAL]);

        $this->transfer($juan, $baja, [$a->id])->assertStatus(422)->assertJsonPath('code', 'destination_invalid');
        $this->transfer($juan, $funcional, [$a->id])->assertStatus(422)->assertJsonPath('code', 'destination_invalid');
        $this->transfer($juan, $juan, [$a->id])->assertStatus(422)->assertJsonPath('code', 'destination_invalid');
        $this->assertSame($juan->id, MemberTrainerAssignment::query()->where('member_id', $a->id)->where('status', 'active')->value('trainer_id'));
    }

    public function test_transferir_exige_permiso_de_gestion(): void
    {
        [$juan, $camilo, $a] = $this->scenario();

        $this->postJson("/api/admin/trainers/{$juan->id}/transfer", [
            'to_trainer_id' => $camilo->id, 'member_ids' => [$a->id], 'reason' => 'Renuncia', 'operation_id' => (string) Str::uuid(),
        ], $this->adminWithPermissions(['trainers.view']))->assertForbidden();
    }

    // ── Entrenador de baja: sin trabajo nuevo; el borrado no pierde historial ──

    public function test_a_un_entrenador_de_baja_no_se_le_asignan_socios_clases_ni_acuerdos(): void
    {
        [$juan, , $a] = $this->scenario();
        $nuevo = $this->member('Nuevo', '2026-12-31');

        $this->adminPostJson("/api/admin/trainers/{$juan->id}/members", ['member_ids' => [$nuevo->id]])
            ->assertStatus(422)->assertJsonPath('code', 'trainer_inactive');
        $this->adminPostJson("/api/admin/members/{$nuevo->id}/assign-trainer", ['trainer_id' => $juan->id])
            ->assertStatus(422)->assertJsonPath('code', 'trainer_inactive');
        $this->adminPostJson('/api/admin/commissions/agreements', [
            'trainer_id' => $juan->id, 'member_id' => $nuevo->id, 'amount' => 50000, 'payer' => 'member',
        ])->assertStatus(422)->assertJsonValidationErrors('trainer_id');
        $this->adminPostJson('/api/classes', [
            'name' => 'Funcional', 'type' => 'functional', 'day_of_week' => 'Lunes', 'start_time' => '08:00',
            'end_time' => '09:00', 'max_capacity' => 10, 'trainer_id' => $juan->id,
        ])->assertStatus(422)->assertJsonValidationErrors('trainer_id');
    }

    public function test_una_clase_que_ya_era_suya_se_sigue_editando(): void
    {
        $juan = Trainer::create(['full_name' => 'Juan', 'status' => 'active']);
        $clase = MyClass::create([
            'name' => 'Funcional', 'type' => 'functional', 'day_of_week' => 'Lunes', 'start_time' => '08:00',
            'end_time' => '09:00', 'max_capacity' => 10, 'trainer_id' => $juan->id, 'status' => 'active',
        ]);
        $juan->forceFill(['status' => 'inactive'])->saveQuietly();

        $this->adminPutJson("/api/classes/{$clase->id}", ['name' => 'Funcional AM', 'trainer_id' => $juan->id])
            ->assertOk();
    }

    public function test_borrar_un_entrenador_con_socios_o_acuerdos_se_rechaza(): void
    {
        [$juan] = $this->scenario();
        $this->adminDeleteJson("/api/trainers/{$juan->id}")->assertStatus(409)->assertJsonPath('code', 'trainer_has_members');

        $solo = Trainer::create(['full_name' => 'Con acuerdo', 'status' => 'inactive']);
        TrainerCommissionAgreement::create(['trainer_id' => $solo->id, 'member_id' => $this->member('X', null)->id, 'amount' => 1, 'cycle_days' => 30, 'payer' => 'trainer', 'blocks_app' => false, 'active' => false]);
        $this->adminDeleteJson("/api/trainers/{$solo->id}")->assertStatus(409)->assertJsonPath('code', 'trainer_has_agreements');

        $this->assertDatabaseHas('trainers', ['id' => $juan->id]);
        $this->assertDatabaseHas('trainers', ['id' => $solo->id]);
    }

    // ── Panel biométrico: un parecido con un rostro revocado es historia ────

    public function test_parecido_con_rostro_revocado_es_historico_y_con_rostro_activo_bloquea(): void
    {
        $randy = $this->enrolledTrainer('1075000101');
        $camilo = $this->trainerPerson('1075000102', [TrainerRole::FLOOR], 'Camilo Prueba');
        $this->enroll($camilo->identity, '1075000102', $this->face(9), $this->tablet('otra', 'Tablet 2'))->assertCreated();
        $juan = $this->trainerPerson('1075000103', [TrainerRole::FLOOR], 'Juan Prueba');
        $this->enroll($juan->identity, '1075000103', $this->face(11), $this->tablet('tercera', 'Tablet 3'))->assertCreated();
        foreach ([$camilo, $juan] as $other) {
            FaceLookalike::create([
                'identity_low_id' => min($randy->identity_id, $other->identity_id),
                'identity_high_id' => max($randy->identity_id, $other->identity_id),
                'source' => 'enrollment',
            ]);
        }
        $this->adminPatchJson("/api/trainers/{$juan->id}", ['status' => 'inactive', 'confirm_deactivation' => true])->assertOk();

        $pairs = collect($this->getJson("/api/admin/biometrics/identities/{$randy->identity->uuid}", $this->adminWithPermissions(['biometrics.view', 'biometrics.manage']))
            ->assertOk()->json('data.lookalikes'))->keyBy('name');

        $this->assertSame('blocking', $pairs['Camilo Prueba']['state']);
        $this->assertTrue($pairs['Camilo Prueba']['other_verifiable']);
        $this->assertSame('historical', $pairs['Juan Prueba']['state']);
        $this->assertFalse($pairs['Juan Prueba']['other_verifiable']);
    }
}
