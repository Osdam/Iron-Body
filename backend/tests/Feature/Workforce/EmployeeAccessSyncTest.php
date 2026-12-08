<?php

namespace Tests\Feature\Workforce;

use App\Models\EmployeeAccess;
use App\Models\Identity;
use App\Models\StaffProfile;
use App\Models\Trainer;
use App\Models\User;
use App\Services\Identity\IdentityLinkService;
use App\Services\Workforce\EmployeeAccessSync;
use App\Support\Workforce\Positions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Workforce\Concerns\WorkforceKit;
use Tests\TestCase;

/**
 * LA PUERTA VINCULADA SIGUE A SU PERFIL LABORAL (contrato §7.6.7).
 *
 * A nivel de modelo, que es por donde pasa TODO cambio de un perfil (los
 * caminos HTTP los cubren EmployeeRegistrationTest y EmployeeOffboardingTest):
 *   · la baja en Personal la apaga y la firma; reactivar se la devuelve;
 *   · cambiar los cargos reescribe el cargo de la puerta, en orden de catálogo;
 *   · con otro perfil laboral activo, la baja de uno no la apaga;
 *   · borrar el perfil o el entrenador la apaga si ya no trabaja aquí;
 *   · las heredadas y las de comisiones no las toca nadie;
 *   · crear un perfil no crea ni reabre puertas, y en silencio no hace nada.
 */
class EmployeeAccessSyncTest extends TestCase
{
    use RefreshDatabase;
    use WorkforceKit;

    private function usuario(string $name = 'ana maría rojas'): User
    {
        return User::create([
            'name' => $name,
            'email' => 'sync-'.uniqid().'@ironbody.test',
            'password' => 'secret-password',
            'status' => 'active',
        ]);
    }

    private function puertaVinculada(Identity|int $identity, array $attrs = []): EmployeeAccess
    {
        return EmployeeAccess::create(array_merge([
            'user_id' => $this->usuario()->id,
            'identity_id' => $identity instanceof Identity ? $identity->id : $identity,
            'position' => 'Recepción',
            'source' => 'manual',
            'active' => true,
            'granted_by_name' => 'Dueño Iron Body',
        ], $attrs));
    }

    private function perfil(Identity|int $identity): StaffProfile
    {
        $id = $identity instanceof Identity ? $identity->id : $identity;

        return StaffProfile::query()->where('identity_id', $id)->firstOrFail();
    }

    public function test_la_baja_en_personal_apaga_la_puerta_y_reactivar_se_la_devuelve(): void
    {
        $ana = $this->receptionist('1075000001');
        $puerta = $this->puertaVinculada($ana);

        $this->perfil($ana)->update(['status' => StaffProfile::STATUS_INACTIVE]);
        $puerta->refresh();
        $this->assertFalse($puerta->active);
        $this->assertNotNull($puerta->revoked_at);
        // Sin nadie del CRM detrás (un proceso), la firma es la baja laboral.
        $this->assertSame(EmployeeAccessSync::REVOKED_BY_DEFAULT, $puerta->revoked_by_name);

        $this->perfil($ana)->update(['status' => StaffProfile::STATUS_ACTIVE]);
        $puerta->refresh();
        $this->assertTrue($puerta->active);
        $this->assertNull($puerta->revoked_at);
        $this->assertNull($puerta->revoked_by_name);
        $this->assertSame('Recepción', $puerta->position);
    }

    public function test_cambiar_los_cargos_reescribe_el_cargo_en_el_orden_del_catalogo(): void
    {
        $ana = $this->receptionist('1075000001');
        $puerta = $this->puertaVinculada($ana);

        $this->perfil($ana)->update(['positions' => ['maintenance', 'receptionist']]);

        $this->assertSame('Recepción · Aseo y mantenimiento', $puerta->fresh()->position);
        $this->assertTrue($puerta->fresh()->active);

        // Nunca más de lo que cabe en la columna.
        $todos = EmployeeAccessSync::labelFor(array_keys(Positions::catalog()));
        $this->assertSame(EmployeeAccessSync::POSITION_MAX, mb_strlen($todos));
        $this->assertStringStartsWith('Entrenador de planta · Entrenador funcional · Recepción', $todos);
    }

    public function test_con_otro_perfil_laboral_activo_la_baja_de_uno_no_apaga_la_puerta(): void
    {
        $coach = $this->floorTrainer('1075000002');
        StaffProfile::create([
            'identity_id' => $coach->identity_id,
            'full_name' => 'Coach Carlos Pérez',
            'positions' => ['administrative'],
            'status' => StaffProfile::STATUS_ACTIVE,
        ]);
        $puerta = $this->puertaVinculada($coach->identity_id, ['position' => 'Entrenador de planta']);

        $this->perfil($coach->identity_id)->update(['status' => StaffProfile::STATUS_INACTIVE]);
        $this->assertTrue($puerta->fresh()->active, 'Sigue trabajando aquí como entrenador.');

        // Cuando ya no le queda ninguno, sí.
        $coach->update(['status' => 'inactive']);
        $this->assertFalse($puerta->fresh()->active);
    }

    public function test_borrar_el_perfil_o_el_entrenador_apaga_la_puerta_si_ya_no_trabaja_aqui(): void
    {
        $ana = $this->receptionist('1075000001');
        $suya = $this->puertaVinculada($ana);
        $this->perfil($ana)->delete();
        $this->assertFalse($suya->fresh()->active);

        $identity = app(IdentityLinkService::class)->ensureIdentity('1075000002');
        $coach = Trainer::create(['full_name' => 'Coach Carlos Pérez', 'document' => '1075000002', 'status' => 'active', 'identity_id' => $identity->id]);
        $delCoach = $this->puertaVinculada($identity, ['position' => 'Entrenador de planta']);
        $coach->delete();
        $this->assertFalse($delCoach->fresh()->active);
    }

    public function test_las_puertas_heredadas_y_las_de_comisiones_no_las_toca_nadie(): void
    {
        $ana = $this->receptionist('1075000001');
        // Heredada: sin vincular, aunque sea de la misma persona.
        $heredada = EmployeeAccess::create([
            'user_id' => $this->usuario()->id, 'position' => 'Asesor', 'source' => 'manual', 'active' => true,
        ]);
        // De comisiones con una identidad (no debería pasar; si pasa, tampoco se toca).
        $beto = $this->receptionist('1075000003', 'Beto Pérez');
        $comision = EmployeeAccess::create([
            'user_id' => $this->usuario('beto pérez')->id, 'identity_id' => $beto->id, 'position' => 'Entrenador',
            'source' => 'commission', 'active' => true, 'ends_on' => now()->addDays(10)->toDateString(),
        ]);
        $antes = [$heredada->fresh()->toArray(), $comision->fresh()->toArray()];

        $this->perfil($ana)->update(['status' => StaffProfile::STATUS_INACTIVE, 'positions' => ['maintenance']]);
        $this->perfil($beto)->update(['status' => StaffProfile::STATUS_INACTIVE, 'positions' => ['maintenance']]);
        $this->perfil($beto)->delete();

        $this->assertSame($antes, [$heredada->fresh()->toArray(), $comision->fresh()->toArray()]);
    }

    public function test_crear_un_perfil_no_crea_ni_reabre_ninguna_puerta(): void
    {
        $identity = app(IdentityLinkService::class)->ensureIdentity('1075000001');
        $cortada = $this->puertaVinculada($identity, [
            'active' => false, 'revoked_at' => now()->subDay(), 'revoked_by_name' => 'Baja laboral',
        ]);

        StaffProfile::create([
            'identity_id' => $identity->id,
            'full_name' => 'Ana María Rojas',
            'positions' => ['receptionist'],
            'status' => StaffProfile::STATUS_ACTIVE,
        ]);
        $this->receptionist('1075000003', 'Beto Pérez');

        $this->assertFalse($cortada->fresh()->active, 'Solo el registro o Miembros la vuelven a abrir.');
        $this->assertSame(1, EmployeeAccess::query()->count(), 'Darse de alta no da puerta.');
    }

    public function test_en_silencio_no_hace_nada_y_el_silencio_se_levanta_aunque_falle(): void
    {
        $ana = $this->receptionist('1075000001');
        $puerta = $this->puertaVinculada($ana);
        $sync = app(EmployeeAccessSync::class);
        $this->assertSame($sync, app(EmployeeAccessSync::class), 'La misma instancia para el observer y los servicios.');

        $sync->muted(fn () => $this->perfil($ana)->update(['status' => StaffProfile::STATUS_INACTIVE]));
        $this->assertTrue($puerta->fresh()->active, 'Quien silencia (registro, baja) escribe la puerta él mismo.');

        try {
            $sync->muted(function (): void {
                throw new \RuntimeException('falla a mitad');
            });
        } catch (\RuntimeException) {
            // Esperada: lo que se comprueba es que el silencio no se queda puesto.
        }

        $this->perfil($ana)->update(['positions' => ['administrative']]);
        $this->assertSame('Administrativo', $puerta->fresh()->position);
    }
}
