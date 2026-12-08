<?php

namespace Tests\Feature\UltronStudio;

use App\Models\Admin;
use App\Services\UltronStudio\StudioPublicationDeclaration as D;
use App\Services\UltronStudio\StudioPublications;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * El Editor del Studio y la deriva ESPERADA del modo General (07-12-2026).
 *
 * Con el General aprobado (`scope = general` y `general_activated_at`), el motor lee `governance.canaryOnly = false`
 * y toda versión aprobable declara `true`: la deriva del servicio es exactamente
 * {@see StudioPublications::GENERAL_DRIFT}. Es la consecuencia documentada del General (RUNBOOK_MODO_GENERAL §1), y
 * desde A4-28 el monitor del H7 ya no la trata como indebida. El bloque `engine.publication` de `GET status`, que es lo
 * que pinta la barra de publicación del Editor, la seguía mandando sin clasificar: el CRM la enseñaba en rojo
 * («Deriva en 1 parámetro»), también con el General en pausa.
 *
 * Lo que fijan estas pruebas:
 *  - `engine.publication.expectedDrift` = `['governance.canaryOnly']` SOLO si la deriva es exactamente esa entrada,
 *    sola (con el General en marcha o en pausa); en cualquier otro caso, `[]`;
 *  - la deriva NO se esconde: `engine.publication.drift` sigue llevándola entera;
 *  - `StudioPublications::state()` (lo que leen las puertas de publicar y promover, `publication-check` y la evidencia)
 *    no cambia, y publicar otra versión con el General sigue dando 409 `engine_value_mismatch`.
 */
class UltronStudioStatusExpectedDriftTest extends TestCase
{
    use PublicationFixtures;
    use RefreshDatabase;
    use StudioFixtures;

    private const DERIVA_DEL_GENERAL = ['param' => 'governance.canaryOnly', 'declared' => true, 'engine' => false];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_en_canarios_no_hay_deriva_ni_deriva_esperada(): void
    {
        [, $root] = $this->publicada();

        $p = $this->publicacion($root);
        $this->assertSame([[], []], [$p['drift'], $p['expectedDrift']]);
        $this->assertSame('applied', $p['state']);
    }

    public function test_con_el_general_en_vigor_la_deriva_de_canary_only_va_marcada_como_esperada_y_no_se_esconde(): void
    {
        [$ana, $root] = $this->publicada();
        $this->conElGeneral($ana, $root);

        $p = $this->publicacion($root);
        $this->assertSame([self::DERIVA_DEL_GENERAL], $p['drift'], 'la deriva sigue en el bloque, entera');
        $this->assertSame(['governance.canaryOnly'], $p['expectedDrift']);
        $this->assertSame('applied', $p['state']);

        // Lo que leen las puertas no cambia: sin clasificación y con la deriva; publicar otra versión sigue dando 409.
        $estado = app(StudioPublications::class)->state();
        $this->assertArrayNotHasKey('expectedDrift', $estado);
        $this->assertSame([self::DERIVA_DEL_GENERAL], $estado['drift']);
        $otra = $this->approvedVersion($ana, $root, 'Otra versión durante el General');
        $this->publishAs($root, $otra->uuid)->assertStatus(409)->assertJsonPath('code', 'engine_value_mismatch');
    }

    public function test_con_el_general_en_pausa_sigue_siendo_la_esperada_y_al_bajar_a_canarios_desaparece(): void
    {
        [$ana, $root] = $this->publicada();
        $this->conElGeneral($ana, $root);

        // `mode off` por el Centro de Operaciones (como en producción desde el 03-12 a las 21:11 UTC).
        $this->modo($root, 'off');
        $fila = DB::table('marketing_agent_settings')->where('id', 1)->first();
        $this->assertSame([true, 'general'], [(bool) $fila->paused, $fila->scope]);
        $p = $this->publicacion($root);
        $this->assertSame([[self::DERIVA_DEL_GENERAL], ['governance.canaryOnly']], [$p['drift'], $p['expectedDrift']]);

        // Bajar a Canarios retira la aprobación: el motor vuelve a leer lo declarado; ni deriva ni esperada.
        $this->modo($root, 'canary');
        $p = $this->publicacion($root);
        $this->assertSame([[], []], [$p['drift'], $p['expectedDrift']]);
    }

    /** Otro parámetro junto al de `canaryOnly`: la deriva ya no es SOLO la del General y nada se da por esperado. */
    public function test_otro_parametro_junto_a_canary_only_no_es_esperado(): void
    {
        [$ana, $root] = $this->publicada();
        $this->conElGeneral($ana, $root);
        config(['marketing.ultron.payment_links_enabled' => true]);

        $p = $this->publicacion($root);
        $this->assertSame(['rules.paymentLinksEnabled', 'governance.canaryOnly'], array_column($p['drift'], 'param'));
        $this->assertSame([], $p['expectedDrift']);
    }

    /** Una lectura caída (`engine: null`) nunca es la deriva del General, aunque la versión declare `true`. */
    public function test_una_lectura_caida_no_es_esperada(): void
    {
        [$ana, $root] = $this->publicada();
        $this->conElGeneral($ana, $root);
        DB::table('marketing_agent_settings')->where('id', 1)->delete();

        $p = $this->publicacion($root);
        $this->assertSame([['param' => 'governance.canaryOnly', 'declared' => true, 'engine' => null]], $p['drift']);
        $this->assertSame([], $p['expectedDrift']);
    }

    /** La deriva de `canaryOnly` en el otro sentido (una versión que declara `false` con el motor en Canarios) es real. */
    public function test_canary_only_sin_el_general_en_vigor_no_es_esperada(): void
    {
        $this->importBaseline();
        Carbon::setTestNow(Carbon::parse('2026-12-07T16:00:00Z'));
        $this->openKeys();
        $ana = $this->person(Admin::ROLE_ADMINISTRADOR, 'Ana');
        $root = $this->person(Admin::ROLE_SUPER_ADMIN, 'Root');
        // La API no deja aprobarla (bloqueo «Tráfico general»): sembrada, con su entrada firmada por la firma del motor.
        $v = $this->seededVersion($ana, $root, $this->contentWith(['governance' => ['canaryOnly' => false]]), 'CANARY');
        $this->seedEntry(D::ACTION_PUBLISH, $v, $this->partOf($v, $root->id, $root->id), null);

        $p = $this->publicacion($root);
        $this->assertSame([['param' => 'governance.canaryOnly', 'declared' => false, 'engine' => true]], $p['drift']);
        $this->assertSame([], $p['expectedDrift']);
    }

    /** La función pura: solo la entrada exacta, sola; ni un subconjunto, ni otro tipo, ni otro orden de claves. */
    public function test_la_clasificacion_es_estricta(): void
    {
        $this->assertSame(['governance.canaryOnly'], StudioPublications::expectedDrift([self::DERIVA_DEL_GENERAL]));
        $this->assertSame([], StudioPublications::expectedDrift([]));
        $this->assertSame([], StudioPublications::expectedDrift([self::DERIVA_DEL_GENERAL, ['param' => 'intent.driver', 'declared' => 'entorno', 'engine' => null]]));
        $this->assertSame([], StudioPublications::expectedDrift([['param' => 'governance.canaryOnly', 'declared' => true, 'engine' => null]]));
        $this->assertSame([], StudioPublications::expectedDrift([['param' => 'governance.canaryOnly', 'declared' => 1, 'engine' => 0]]));
        $this->assertSame([], StudioPublications::expectedDrift([['engine' => false, 'declared' => true, 'param' => 'governance.canaryOnly']]));
    }

    /** @return array{0:Admin,1:Admin} la autora y la Super Admin que publicó una versión que rige en todas */
    private function publicada(): array
    {
        $this->importBaseline();
        Carbon::setTestNow(Carbon::parse('2026-12-07T16:00:00Z'));
        $this->openKeys();
        $ana = $this->person(Admin::ROLE_ADMINISTRADOR, 'Ana');
        $root = $this->person(Admin::ROLE_SUPER_ADMIN, 'Root');
        $v = $this->approvedVersion($ana, $root, 'Versión vigente');
        $this->publishAs($root, $v->uuid)->assertCreated();

        return [$ana, $root];
    }

    /** El General aprobado, como deja la fila `OperationsState::decide()`: `scope = general` y `general_activated_at`. */
    private function conElGeneral(Admin $quienPide, Admin $quienAprueba): void
    {
        DB::table('marketing_agent_settings')->where('id', 1)->update([
            'scope' => 'general', 'general_activated_at' => now(), 'general_activated_by' => $quienPide->id, 'general_approved_by' => $quienAprueba->id,
        ]);
    }

    /** @return array<string,mixed> `data.engine.publication` de `GET status`, lo que pinta la barra del Editor */
    private function publicacion(Admin $quien): array
    {
        $p = $this->json('GET', '/api/admin/ultron-studio/status', [], $this->actingAsAdmin($quien))->assertOk()->json('data.engine.publication');
        $this->assertIsArray($p);
        $this->assertArrayHasKey('expectedDrift', $p, 'el bloque lleva la clasificación');

        return $p;
    }

    /** `mode` del Centro de Operaciones, por su ruta real, como una Super Admin. */
    private function modo(Admin $quien, string $modo): void
    {
        $this->json('POST', '/api/admin/ultron/operations/mode', ['mode' => $modo, 'reason' => 'Prueba del Editor con el General', 'client_request_id' => (string) Str::uuid()],
            $this->actingAsAdmin($quien))->assertOk();
    }
}
