<?php

namespace Tests\Feature\Members;

use App\Models\Member;
use App\Models\User;
use App\Services\Members\MemberRecordResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * QUÉ FICHA DE SOCIO ES LA DE UN DOCUMENTO (contrato §7.6.1).
 *
 * El registro unificado encuentra a la persona en Miembros por su documento,
 * aunque el CRM lo tenga escrito con puntos o en minúsculas y aunque no tenga
 * ficha de la app. Lo que no hace nunca es ELEGIR: con dos candidatos, o con un
 * usuario y una ficha que dicen documentos distintos, no resuelve a nadie,
 * porque adivinar aquí es darle la puerta de una persona a otra. Y solo lee.
 */
class MemberRecordResolverTest extends TestCase
{
    use RefreshDatabase;

    private function resolver(): MemberRecordResolver
    {
        return app(MemberRecordResolver::class);
    }

    private function usuario(?string $document, string $name = 'angie celis'): User
    {
        return User::create([
            'name' => $name,
            'email' => 'resolver-'.uniqid().'@ironbody.test',
            'password' => 'secret-password',
            'document' => $document,
            'status' => 'active',
        ]);
    }

    private function ficha(?User $user, string $document, string $name = 'Angie Celis'): Member
    {
        return Member::create([
            'user_id' => $user?->id,
            'full_name' => $name,
            'email' => $user?->email,
            'document_number' => $document,
            'status' => Member::STATUS_ACTIVE,
        ]);
    }

    public function test_el_documento_exacto_resuelve_su_usuario_y_su_ficha_como_lo_escriban(): void
    {
        $user = $this->usuario('1075000701');
        $member = $this->ficha($user, '1075000701');

        foreach (['1075000701', '1.075.000.701', ' 1075-000-701 '] as $escrito) {
            $found = $this->resolver()->forDocument($escrito);
            $this->assertSame($user->id, $found['user']?->id, $escrito);
            $this->assertSame($member->id, $found['member']?->id, $escrito);
            $this->assertNull($found['conflict'], $escrito);
        }
        $this->assertSame(['document' => '1075000701', 'conflict' => null], $this->resolver()->documentOf($user));
    }

    public function test_sin_distinguir_mayusculas(): void
    {
        $user = $this->usuario('pa12345');

        $found = $this->resolver()->forDocument('PA12345');
        $this->assertSame($user->id, $found['user']?->id);
        $this->assertNull($found['member']);
        $this->assertSame(['document' => 'PA12345', 'conflict' => null], $this->resolver()->documentOf($user));
    }

    public function test_el_crm_lo_tiene_escrito_con_puntos_guiones_o_espacios(): void
    {
        $puntos = $this->usuario('1.075.000.702', 'con puntos');
        $guiones = $this->usuario('1075-000-703', 'con guiones');
        $espacios = $this->usuario('1075 000 704', 'con espacios');

        $this->assertSame($puntos->id, $this->resolver()->forDocument('1075000702')['user']?->id);
        $this->assertSame($guiones->id, $this->resolver()->forDocument('1075000703')['user']?->id);
        $this->assertSame($espacios->id, $this->resolver()->forDocument('1075000704')['user']?->id);

        // Mismo documento escrito distinto en el usuario y en la ficha NO es discrepancia.
        $this->ficha($puntos, '1075000702', 'Con Puntos');
        $this->assertSame(['document' => '1075000702', 'conflict' => null], $this->resolver()->documentOf($puntos));
    }

    public function test_un_usuario_sin_ficha_de_la_app_tambien_cuenta(): void
    {
        $user = $this->usuario('1075000705');

        $this->assertSame(
            ['user' => $user->id, 'member' => null, 'conflict' => null],
            $this->plano($this->resolver()->forDocument('1075000705')),
        );
        $this->assertSame(['document' => '1075000705', 'conflict' => null], $this->resolver()->documentOf($user));
    }

    public function test_con_dos_candidatos_no_elige_ninguno(): void
    {
        $duplicado = ['user' => null, 'member' => null, 'conflict' => MemberRecordResolver::DOCUMENT_DUPLICATE];

        // Dos usuarios del CRM con el mismo documento escrito distinto.
        $uno = $this->usuario('1075000706', 'uno');
        $this->usuario('1.075.000.706', 'otro');
        $this->assertSame($duplicado, $this->resolver()->forDocument('1075000706'));
        $this->assertSame(['document' => null, 'conflict' => MemberRecordResolver::DOCUMENT_DUPLICATE], $this->resolver()->documentOf($uno));

        // La ficha de la app de un usuario y OTRO usuario con ese documento.
        $this->ficha($this->usuario(null, 'de la ficha'), '1075000707');
        $this->usuario('1075000707', 'otro usuario');
        $this->assertSame($duplicado, $this->resolver()->forDocument('1075000707'));

        // Una ficha de la app sin usuario: no puede llevar puerta, y crearle
        // otro usuario sería duplicar a la persona.
        $this->ficha(null, '1075000708');
        $this->assertSame($duplicado, $this->resolver()->forDocument('1075000708'));
    }

    public function test_usuario_y_ficha_con_documentos_distintos_o_sin_documento(): void
    {
        $distintos = $this->usuario('1075000709');
        $this->ficha($distintos, '1075000799');
        $this->assertSame(['document' => null, 'conflict' => MemberRecordResolver::DOCUMENT_MISMATCH], $this->resolver()->documentOf($distintos));

        $sinDocumento = $this->usuario(null);
        $this->assertSame(['document' => null, 'conflict' => MemberRecordResolver::DOCUMENT_MISSING], $this->resolver()->documentOf($sinDocumento));
    }

    public function test_lo_que_no_es_un_documento_no_resuelve_a_nadie_y_nada_se_escribe(): void
    {
        $user = $this->usuario('1075000711');
        $this->ficha($user, '1075000711');
        $escrituras = [];
        DB::listen(function ($q) use (&$escrituras): void {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $q->sql) === 1) {
                $escrituras[] = $q->sql;
            }
        });

        $this->assertSame(['user' => null, 'member' => null, 'conflict' => null], $this->resolver()->forDocument(' .-- '));
        $this->assertSame(['user' => null, 'member' => null, 'conflict' => null], $this->resolver()->forDocument('1075009999'));
        $this->resolver()->forDocument('1075000711');
        $this->resolver()->documentOf($user);

        $this->assertSame([], $escrituras, 'Resolver solo lee.');
    }

    /** @param array{user: ?User, member: ?Member, conflict: ?string} $found */
    private function plano(array $found): array
    {
        return ['user' => $found['user']?->id, 'member' => $found['member']?->id, 'conflict' => $found['conflict']];
    }
}
