<?php

namespace Tests\Feature\Members;

use App\Models\EmployeeAccess;
use App\Models\Identity;
use App\Models\User;
use App\Services\Membership\MembershipAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * EL LISTADO DEL TERMINAL NO PAGA LA VINCULACIÓN (contrato §7.6.2, PLAN §11).
 *
 * `GET api/users` resuelve la puerta de una página de socios con
 * `MembershipAccess::statesFor`, que carga los accesos de empleado de toda la
 * página en UNA consulta. `source` y `linked` salen de esa misma fila: ni una
 * consulta más por tener puerta, por estar vinculada ni por ser 50 en vez de 1.
 */
class EmployeeAccessQueryCountTest extends TestCase
{
    use RefreshDatabase;

    private bool $contando = false;

    private int $consultas = 0;

    protected function setUp(): void
    {
        parent::setUp();

        DB::listen(function (): void {
            if ($this->contando) {
                $this->consultas++;
            }
        });
    }

    /** @param list<int> $ids */
    private function consultasDe(array $ids): int
    {
        $users = User::query()->whereIn('id', $ids)->orderBy('id')->get();
        $this->consultas = 0;
        $this->contando = true;
        try {
            $estados = app(MembershipAccess::class)->statesFor($users);
        } finally {
            $this->contando = false;
        }
        $this->assertCount(count($ids), $estados);

        return $this->consultas;
    }

    /** @return list<int> */
    private function socios(int $n, string $prefijo): array
    {
        return collect(range(1, $n))->map(fn (int $i): int => User::create([
            'name' => "{$prefijo} {$i}",
            'email' => "{$prefijo}-{$i}-".uniqid().'@ironbody.test',
            'password' => 'secret-password',
            'status' => 'active',
        ])->id)->all();
    }

    public function test_cincuenta_socios_con_puertas_heredadas_y_vinculadas_cuestan_lo_mismo_que_sin_puerta(): void
    {
        $sinPuerta = $this->socios(50, 'sin');
        $conPuerta = $this->socios(50, 'con');
        foreach ($conPuerta as $i => $userId) {
            EmployeeAccess::create([
                'user_id' => $userId,
                // La mitad vinculadas a su persona; la otra mitad, heredadas.
                'identity_id' => $i % 2 === 0
                    ? Identity::create(['document_normalized' => (string) (1075100000 + $i)])->id
                    : null,
                'position' => 'Recepción',
                'source' => 'manual',
                'active' => true,
            ]);
        }

        $base = $this->consultasDe($sinPuerta);
        $this->assertSame($base, $this->consultasDe($conPuerta), 'Con 50 puertas, ni una consulta más.');
        $this->assertSame($base, $this->consultasDe([$conPuerta[0]]), 'Ni una por socio: 1 cuesta lo mismo que 50.');

        // Y el estado sí dice de dónde sale y si está vinculada.
        $estados = app(MembershipAccess::class)->statesFor(
            User::query()->whereIn('id', [$conPuerta[0], $conPuerta[1]])->orderBy('id')->get(),
        );
        $this->assertSame('manual', $estados[$conPuerta[0]]['employee']['source']);
        $this->assertTrue($estados[$conPuerta[0]]['employee']['linked']);
        $this->assertFalse($estados[$conPuerta[1]]['employee']['linked']);
        $this->assertNull($estados[$sinPuerta[0]] ?? null, 'Fuera de la página no se resuelve nada.');
    }
}
