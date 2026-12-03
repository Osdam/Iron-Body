<?php

namespace Tests\Feature\UltronStudio;

use App\Console\Commands\UltronStudio\MonitorCommand;
use App\Models\Admin;
use App\Models\Incident;
use App\Models\UltronStudio\StudioVersion;
use App\Services\IronGuard\IncidentRecorder;
use App\Services\UltronStudio\StudioPublicationDeclaration as D;
use App\Services\UltronStudio\StudioPublications;
use ArrayObject;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * TEST7 (Hito 7): los caminos del monitor del Studio que la prueba de OPS7
 * (`UltronStudioMonitorTest`) no ejercita y que las mutaciones dejaron vivos:
 *
 *  - la DERIVA de la publicación (lo que declara la cabeza no es lo que lee el
 *    motor), distinta de la cabeza que no verifica: MON-07;
 *  - la deriva de la CONFIGURACIÓN AUTORIZADA de una integración (H6 §I5.3):
 *    MON-14;
 *  - una comprobación que REVIENTA no tumba a las demás ni deja su mensaje
 *    (puede llevar SQL o una cadena de conexión) en la salida ni en el
 *    incidente: MON-10 y MON-11;
 *  - un incidente que NO SE PUEDE ANOTAR se dice en la salida y el código de
 *    salida sigue siendo 1: MON-15;
 *  - la deriva ESPERADA del General (03-12-2026): con el General en vigor el
 *    motor lee `governance.canaryOnly = false` y la versión declara `true`.
 *    Esa deriva, sola y con el General confirmado al decidir, cuadra con su
 *    nota; otro parámetro a su lado, la de `canaryOnly` sin el General o una
 *    lectura caída siguen abriendo `publication_drift`.
 *
 * Mismas piezas que la prueba de OPS7 (fixtures del Studio y la expectativa
 * de integraciones leída del doctor, no supuesta).
 */
class UltronStudioMonitorDriftAndFailuresH7Test extends TestCase
{
    use PublicationFixtures;
    use RefreshDatabase;
    use StudioFixtures;

    /** Un mensaje de error con forma de fuga: no puede salir de la excepción. */
    private const CENTINELA = 'SQLSTATE[08006] host=10.20.30.40 user=iron password=centinela-h7-monitor';

    /** Las llaves de quien reconoce la configuración de una integración (las del Super Admin del H6, I7.1). */
    private const SUPER_KEYS = ['ultron.view', 'ultron.campaigns_manage', 'ultron.canary_manage', 'ultron.canary_authorize', 'ultron.integrations_manage'];

    /** Un token de Twilio reconocible, para comprobar que no llega a la salida ni al incidente. */
    private const TWILIO_TOKEN = 'h7pruebaTWILIOTOKENcentinela00007';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** Lo que afirma el doctor ahora mismo sobre la voz (como el setUp de la prueba de OPS7). */
    private function expectativaDelDoctor(): string
    {
        Artisan::call('ultron-studio:integrations-doctor', ['--json' => true]);
        $pares = [];
        foreach (json_decode(Artisan::output(), true)['providers'] ?? [] as $p) {
            if (in_array($p['id'] ?? null, ['twilio_voice', 'elevenlabs'], true) && ($p['available'] ?? false) === true) {
                $pares[] = $p['id'].':'.($p['id'] === 'elevenlabs' ? ($p['code'] ?? $p['classification']) : $p['classification']);
            }
        }
        $this->assertNotSame([], $pares, 'el doctor tiene que clasificar la voz en la suite');

        return implode(',', $pares);
    }

    /** @return array{0:int,1:array<string,mixed>,2:string} el código, el JSON y la salida en bruto */
    private function monitor(array $opciones = []): array
    {
        $codigo = Artisan::call('ultron-studio:monitor', $opciones + ['--json' => true]);
        $salida = Artisan::output();
        $json = json_decode($salida, true);
        $this->assertIsArray($json, 'el monitor tiene que devolver JSON: '.$salida);

        return [$codigo, $json, $salida];
    }

    public function test_la_deriva_entre_lo_declarado_y_lo_que_lee_el_motor_abre_publication_drift_con_solo_el_nombre_del_parametro(): void
    {
        config(['ultron_studio.monitor.expect' => $this->expectativaDelDoctor()]);
        $this->importBaseline();
        Carbon::setTestNow(Carbon::parse('2026-11-03T15:00:00Z'));
        $this->openKeys();
        $ana = $this->person(Admin::ROLE_ADMINISTRADOR, 'Ana');
        $root = $this->person(Admin::ROLE_SUPER_ADMIN, 'Root');
        $v = $this->approvedVersion($ana, $root, 'Versión para la deriva');
        $this->publishAs($root, $v->uuid)->assertCreated();

        // Publicada y leída igual por el motor: cuadra.
        [$codigo, $r] = $this->monitor(['--check' => ['publication']]);
        $this->assertSame([0, []], [$codigo, $r['checks']['publication']['problems']]);
        $this->assertTrue($r['checks']['publication']['head']['signatureOk']);

        // El entorno cambia el cobro que la versión declara apagado: el motor ya no lee lo declarado.
        config(['marketing.ultron.payment_links_enabled' => true]);
        [$codigo, $r, $salida] = $this->monitor(['--check' => ['publication']]);

        $this->assertSame(1, $codigo);
        $p = $r['checks']['publication'];
        $this->assertSame(['drift'], $p['problems'], 'la cabeza verifica: es deriva, no head_invalid');
        $this->assertTrue($p['head']['signatureOk']);
        $this->assertSame(['rules.paymentLinksEnabled'], $p['driftParams']);
        // Paridad con el comando que agrupa.
        Artisan::call('ultron-studio:publication-check', ['--json' => true]);
        $this->assertSame(json_decode(Artisan::output(), true)['problems'], $p['problems']);

        $incidente = Incident::query()->sole();
        $this->assertSame([MonitorCommand::SOURCE, MonitorCommand::KIND_PUBLICATION, Incident::SEVERITY_HIGH, Incident::STATUS_OPEN],
            [$incidente->source, $incidente->kind, $incidente->severity, $incidente->status]);
        $this->assertSame('Lo que declara la publicación vigente de ULTRON STUDIO no es lo que lee el motor', $incidente->title);
        $this->assertSame(['drift'], $incidente->evidence['problems']);
        $this->assertSame(['rules.paymentLinksEnabled'], $incidente->evidence['drift_params']);

        // Solo el NOMBRE del parámetro: ni lo declarado ni lo leído, ni la conversación canaria, ni el texto firmado.
        $todo = $salida.json_encode($incidente->evidence).$incidente->title;
        $this->assertStringNotContainsString('"declared"', $todo);
        $this->assertStringNotContainsString('"engine"', $todo);
        $this->assertStringNotContainsString((string) self::CANARY_ID, $todo);
        $cabeza = $this->chainHead();
        $this->assertNotNull($cabeza);
        $this->assertStringNotContainsString((string) $cabeza->effective_hash, $todo);
        $this->assertStringNotContainsString((string) $cabeza->uuid, $todo);
    }

    public function test_la_deriva_de_la_configuracion_autorizada_de_una_integracion_abre_integrations_drift_sin_secretos(): void
    {
        config([
            'otp.driver' => 'twilio',
            'otp.twilio.sid' => 'AC'.str_repeat('0', 28).'7777',
            'otp.twilio.token' => self::TWILIO_TOKEN,
            'otp.twilio.verify_service_sid' => 'VA'.str_repeat('0', 28).'9f0e',
            'ultron_studio.integrations.twilio_aliases' => ['sid_source' => 'TWILIO_SID', 'token_source' => 'TWILIO_TOKEN', 'sid_consistent' => true, 'token_consistent' => true],
            'ultron_studio.integrations.writes_enabled' => false,
        ]);
        config(['ultron_studio.monitor.expect' => $this->expectativaDelDoctor()]);

        // Sin reconocimiento previo no hay deriva posible: cuadra.
        [$codigo, $r] = $this->monitor(['--check' => ['integrations']]);
        $this->assertSame(0, $codigo, json_encode($r['checks']['integrations']['problems']));
        $this->assertSame('never_authorized', $r['checks']['integrations']['configStates']['twilio']);

        // Una persona reconoce la configuración de Twilio.
        $root = $this->personWith(self::SUPER_KEYS, 'Root');
        $huella = $this->studio('GET', 'integrations/config', $root)->assertOk()->json('data.providers.1.effectiveFingerprint');
        $this->studio('POST', 'integrations/config/acknowledge', $root, ['clientRequestId' => (string) Str::uuid(), 'provider' => 'twilio', 'fingerprint' => $huella])->assertCreated();
        [$codigo, $r] = $this->monitor(['--check' => ['integrations']]);
        $this->assertSame([0, 'authorized'], [$codigo, $r['checks']['integrations']['configStates']['twilio']]);
        $this->assertSame(0, Incident::query()->count());

        // Cambia el servicio de Verify sin que nadie lo reconozca: deriva de la configuración autorizada.
        config(['otp.twilio.verify_service_sid' => 'VA'.str_repeat('0', 28).'1a2b']);
        [$codigo, $r, $salida] = $this->monitor(['--check' => ['integrations']]);

        $this->assertSame(1, $codigo);
        $i = $r['checks']['integrations'];
        $this->assertSame(['config_drift:twilio'], $i['problems'], 'la expectativa del doctor sigue cuadrando: solo la deriva');
        $this->assertSame([], $i['mismatches']);
        $this->assertSame('drift', $i['configStates']['twilio']);

        $incidente = Incident::query()->sole();
        $this->assertSame([MonitorCommand::SOURCE, MonitorCommand::KIND_INTEGRATIONS, Incident::SEVERITY_HIGH],
            [$incidente->source, $incidente->kind, $incidente->severity]);
        $this->assertSame(['config_drift:twilio'], $incidente->evidence['problems']);
        $this->assertSame('drift', $incidente->evidence['config_states']['twilio']);

        // Ni el token, ni los SID, ni sus colas de cuatro cifras.
        $todo = $salida.json_encode($incidente->evidence).$incidente->title;
        foreach ([self::TWILIO_TOKEN, 'AC'.str_repeat('0', 28).'7777', '1a2b', '9f0e', '7777'] as $secreto) {
            $this->assertStringNotContainsString($secreto, $todo);
        }
    }

    public function test_una_comprobacion_que_revienta_no_tumba_a_las_demas_ni_deja_su_mensaje(): void
    {
        config(['ultron_studio.monitor.expect' => $this->expectativaDelDoctor()]);
        // La lectura de la cadena revienta (como una base caída a mitad): el contenedor no puede dar el servicio.
        $this->app->bind(StudioPublications::class, static function (): never {
            throw new RuntimeException(self::CENTINELA);
        });

        // En seco: lo dice y no anota nada.
        [$codigo, $r, $salida] = $this->monitor(['--dry-run' => true]);
        $this->assertSame(1, $codigo);
        $this->assertSame(['publication', 'integrations', 'queues', 'prompts'], array_keys($r['checks']), 'las cuatro se comprobaron');
        $this->assertSame([false, 'error', ['check_failed'], 'RuntimeException'],
            [$r['checks']['publication']['ok'], $r['checks']['publication']['status'], $r['checks']['publication']['problems'], $r['checks']['publication']['error']]);
        $this->assertTrue($r['checks']['integrations']['ok']);
        $this->assertTrue($r['checks']['queues']['ok']);
        $this->assertTrue($r['checks']['prompts']['ok']);
        $this->assertSame(0, Incident::query()->count());
        $this->assertStringNotContainsString('centinela-h7', $salida);

        // De verdad: un incidente «no se pudo comprobar» (medio), con la clase y sin el mensaje.
        [$codigo, $r, $salida] = $this->monitor();
        $this->assertSame(1, $codigo);
        $incidente = Incident::query()->sole();
        $this->assertSame([MonitorCommand::SOURCE, MonitorCommand::KIND_CHECK_FAILED, Incident::SEVERITY_MEDIUM, ['check_failed'], 'RuntimeException'],
            [$incidente->source, $incidente->kind, $incidente->severity, $incidente->evidence['problems'], $incidente->evidence['error_class']]);
        $this->assertSame([['check' => 'publication', 'id' => $incidente->id, 'kind' => MonitorCommand::KIND_CHECK_FAILED, 'severity' => Incident::SEVERITY_MEDIUM, 'occurrences' => 1]], $r['incidents']);
        $todo = $salida.json_encode($incidente->evidence).$incidente->title;
        foreach (['centinela-h7', 'SQLSTATE', '10.20.30.40', 'password='] as $fuga) {
            $this->assertStringNotContainsString($fuga, $todo);
        }

        // En texto, también sin el mensaje.
        $this->artisan('ultron-studio:monitor', ['--dry-run' => true])
            ->expectsOutputToContain('publication: NO CUADRA (check_failed)')
            ->doesntExpectOutputToContain('centinela-h7')
            ->assertFailed();
    }

    public function test_si_el_incidente_no_se_puede_anotar_lo_dice_y_sale_con_1(): void
    {
        config(['ultron_studio.monitor.expect' => $this->expectativaDelDoctor()]);
        $this->openKeys();
        // Una cabeza que no verifica: hay que anotar un incidente…
        $this->seedEntry(D::ACTION_LEGACY, null, null, null, ['signature' => str_repeat('d', 64)]);
        // …y IRON GUARD no puede anotarlo (base de incidentes caída).
        $this->mock(IncidentRecorder::class, function ($m): void {
            $m->shouldReceive('record')->once()->andThrow(new RuntimeException(self::CENTINELA));
        });

        [$codigo, $r, $salida] = $this->monitor(['--check' => ['publication']]);

        $this->assertSame(1, $codigo);
        $this->assertSame(['head_invalid'], $r['checks']['publication']['problems']);
        $this->assertSame(['not_recorded', 'RuntimeException'], [$r['checks']['publication']['incident'] ?? null, $r['checks']['publication']['incidentError'] ?? null]);
        $this->assertSame([], $r['incidents']);
        $this->assertStringNotContainsString('centinela-h7', $salida);
        $this->assertSame(0, Incident::query()->count());
    }

    // ── La deriva esperada del General (03-12-2026) ─────────────────────────

    /** La única deriva que el monitor da por esperada, tal como la devuelve `StudioPublications::state()`. */
    private const DERIVA_DEL_GENERAL = ['param' => 'governance.canaryOnly', 'declared' => true, 'engine' => false];

    /** La línea de texto con la nota. */
    private const NOTA_DEL_GENERAL = 'publication: OK · deriva esperada del General: governance.canaryOnly';

    public function test_con_el_general_activo_la_deriva_de_canary_only_es_la_esperada_cuadra_y_lo_dice(): void
    {
        [$ana, $root, $vigente] = $this->publicadaConElGeneralAprobado();
        $registro = $this->registroDelMonitor();

        [$codigo, $r, $salida] = $this->monitor(['--check' => ['publication']]);

        $this->assertSame(0, $codigo, $salida);
        $this->assertTrue($r['ok']);
        $p = $r['checks']['publication'];
        $this->assertSame([true, 'ok', []], [$p['ok'], $p['status'], $p['problems']]);
        $this->assertTrue($p['head']['signatureOk']);
        $this->assertSame(['governance.canaryOnly'], $p['driftParams'], 'la deriva no se esconde: se clasifica');
        $this->assertSame(['governance.canaryOnly'], $p['expectedDrift']);
        $this->assertSame([], $r['incidents']);
        $this->assertSame(0, Incident::query()->count(), 'ni abre ni suma a publication_drift');
        // El registro (lo único que deja la pasada programada) también lo dice; el resumen de siempre no cambia de forma.
        $this->assertSame([['info', ['publication' => 'ok'], ['governance.canaryOnly']]], array_map(
            static fn (array $l): array => [$l['level'], $l['context']['checks'], $l['context']['expected_drift'] ?? null],
            $registro->getArrayCopy(),
        ));

        // Solo el monitor la da por esperada: publication-check y las puertas de publicar y promover siguen viéndola.
        $this->assertSame(1, Artisan::call('ultron-studio:publication-check', ['--json' => true]));
        $this->assertSame(['drift'], json_decode(Artisan::output(), true)['problems']);
        $otra = $this->approvedVersion($ana, $root, 'Otra versión durante el General');
        $this->publishAs($root, $otra->uuid)->assertStatus(409)->assertJsonPath('code', 'engine_value_mismatch')
            ->assertJsonPath('mismatches', [['param' => 'governance.canaryOnly', 'versionValue' => true, 'engineValue' => false]]);
        $this->assertContains('drift', $this->evidenceOf($root, $vigente->uuid)['failing']);

        // En texto, la nota, y sale con 0: el programador no deja ERROR.
        $this->artisan('ultron-studio:monitor', ['--check' => ['publication']])
            ->expectsOutputToContain(self::NOTA_DEL_GENERAL)
            ->expectsOutputToContain('El Studio cuadra.')
            ->assertSuccessful();
        $this->assertSame(0, Incident::query()->count());
    }

    public function test_con_el_general_aprobado_y_en_pausa_sigue_siendo_la_esperada_y_al_bajar_a_canarios_desaparece(): void
    {
        [, $root] = $this->publicadaConElGeneralAprobado();

        // `mode off` por el Centro de Operaciones (como en producción desde el 03-12): la pausa conserva la aprobación.
        $this->modo($root, 'off');
        $fila = DB::table('marketing_agent_settings')->where('id', 1)->first();
        $this->assertSame([true, 'general', true], [(bool) $fila->paused, $fila->scope, $fila->general_activated_at !== null]);
        $this->assertSame([self::DERIVA_DEL_GENERAL], app(StudioPublications::class)->state()['drift'], 'la pausa no cambia lo que lee el motor');

        [$codigo, $r] = $this->monitor(['--check' => ['publication']]);
        $this->assertSame(0, $codigo);
        $this->assertSame([[], ['governance.canaryOnly']], [$r['checks']['publication']['problems'], $r['checks']['publication']['expectedDrift']]);
        $this->artisan('ultron-studio:monitor', ['--check' => ['publication']])->expectsOutputToContain(self::NOTA_DEL_GENERAL)->assertSuccessful();
        $this->assertSame(0, Incident::query()->count());

        // Bajar a Canarios retira la aprobación: el motor vuelve a leer lo declarado; ni deriva ni nota.
        $this->modo($root, 'canary');
        $this->assertSame([], app(StudioPublications::class)->state()['drift']);
        [$codigo, $r] = $this->monitor(['--check' => ['publication']]);
        $p = $r['checks']['publication'];
        $this->assertSame([0, [], [], []], [$codigo, $p['problems'], $p['driftParams'], $p['expectedDrift']]);
        $this->artisan('ultron-studio:monitor', ['--check' => ['publication']])->doesntExpectOutputToContain('deriva esperada')->assertSuccessful();
    }

    /** (a) Otro parámetro junto al de `canaryOnly`: la deriva no es SOLO la del General. */
    public function test_con_el_general_en_vigor_otro_parametro_junto_a_canary_only_sigue_abriendo_publication_drift(): void
    {
        $this->publicadaConElGeneralAprobado();
        // El entorno enciende el cobro que la versión declara apagado.
        config(['marketing.ultron.payment_links_enabled' => true]);
        $this->assertSame([['param' => 'rules.paymentLinksEnabled', 'declared' => false, 'engine' => true], self::DERIVA_DEL_GENERAL],
            app(StudioPublications::class)->state()['drift']);
        $registro = $this->registroDelMonitor();

        $this->assertAlarmaPorDeriva(['rules.paymentLinksEnabled', 'governance.canaryOnly']);
        $this->assertSame([['warning', ['publication' => 'drift'], false]], array_map(
            static fn (array $l): array => [$l['level'], $l['context']['checks'], array_key_exists('expected_drift', $l['context'])],
            $registro->getArrayCopy(),
        ));
        $this->assertTextoSinNota();
    }

    /** (b) La deriva de `canaryOnly` sin el General en vigor: una versión que declara `false` con el motor en Canarios. */
    public function test_la_deriva_de_canary_only_sin_el_general_en_vigor_sigue_abriendo_publication_drift(): void
    {
        config(['ultron_studio.monitor.expect' => $this->expectativaDelDoctor()]);
        $this->importBaseline();
        Carbon::setTestNow(Carbon::parse('2026-12-03T16:00:00Z'));
        $this->openKeys();
        $ana = $this->person(Admin::ROLE_ADMINISTRADOR, 'Ana');
        $root = $this->person(Admin::ROLE_SUPER_ADMIN, 'Root');
        // La API no deja aprobarla (bloqueo «Tráfico general»): sembrada, con su entrada firmada por la firma del motor.
        $v = $this->seededVersion($ana, $root, $this->contentWith(['governance' => ['canaryOnly' => false]]), 'CANARY');
        $this->seedEntry(D::ACTION_PUBLISH, $v, $this->partOf($v, $root->id, $root->id), null);
        $this->assertSame([['param' => 'governance.canaryOnly', 'declared' => false, 'engine' => true]], app(StudioPublications::class)->state()['drift']);

        $this->assertAlarmaPorDeriva(['governance.canaryOnly']);
        $this->assertTextoSinNota();
    }

    /** (c) Una lectura caída cuenta como deriva (`engine: null`, Q-5) y falla cerrado: no es la del General. */
    public function test_una_lectura_caida_sigue_abriendo_publication_drift_aunque_el_general_estuviera_en_vigor(): void
    {
        $this->publicadaConElGeneralAprobado();
        // La fila de ajustes deja de poder leerse: el lector de `canaryOnly` no está disponible.
        DB::table('marketing_agent_settings')->where('id', 1)->delete();
        $this->assertSame([['param' => 'governance.canaryOnly', 'declared' => true, 'engine' => null]], app(StudioPublications::class)->state()['drift']);

        $this->assertAlarmaPorDeriva(['governance.canaryOnly']);
        $this->assertTextoSinNota();
    }

    /**
     * (c) Un `engine: null` nunca es la deriva del General, aunque al decidir el General se confirmara en vigor: la
     * lectura cae al leer la deriva y la fila vuelve antes de una confirmación (que no debe llegar a contar).
     */
    public function test_una_lectura_caida_al_leer_la_deriva_no_es_la_del_general_aunque_al_confirmar_este_en_vigor(): void
    {
        $this->publicadaConElGeneralAprobado();
        $fila = (array) DB::table('marketing_agent_settings')->where('id', 1)->first();
        DB::table('marketing_agent_settings')->where('id', 1)->delete();
        $this->assertSame([['param' => 'governance.canaryOnly', 'declared' => true, 'engine' => null]], app(StudioPublications::class)->state()['drift']);
        $this->entreLaDerivaYLaConfirmacion(static function () use ($fila): void {
            DB::table('marketing_agent_settings')->insert($fila);
        });

        $this->assertAlarmaPorDeriva(['governance.canaryOnly']);
    }

    /** (b) al decidir: la deriva exacta se leyó con el General en vigor y otro proceso baja a Canarios antes de confirmarlo. */
    public function test_si_al_confirmar_el_general_ya_no_esta_en_vigor_sigue_abriendo_publication_drift(): void
    {
        $this->publicadaConElGeneralAprobado();
        $lecturas = $this->entreLaDerivaYLaConfirmacion(static function (): void {
            DB::table('marketing_agent_settings')->where('id', 1)->update(['scope' => 'canary', 'general_activated_at' => null]);
        });

        $this->assertAlarmaPorDeriva(['governance.canaryOnly']);
        $this->assertCount(2, $lecturas, 'la deriva y la confirmación leen los ajustes, una vez cada una');
    }

    /** (c) al decidir: la deriva exacta se leyó con el General en vigor y la confirmación no puede leer los ajustes. */
    public function test_si_al_confirmar_la_lectura_del_general_cae_sigue_abriendo_publication_drift(): void
    {
        $this->publicadaConElGeneralAprobado();
        $lecturas = $this->entreLaDerivaYLaConfirmacion(static function (): void {
            DB::table('marketing_agent_settings')->where('id', 1)->delete();
        });

        $this->assertAlarmaPorDeriva(['governance.canaryOnly']);
        $this->assertCount(2, $lecturas, 'la deriva y la confirmación leen los ajustes, una vez cada una');
    }

    /**
     * Producción desde el 03-12-2026: una versión publicada (declara `governance.canaryOnly = true`, como toda versión
     * que se puede aprobar) y el General aprobado, con la fila de ajustes como la deja la aprobación
     * (`OperationsState::decide()`: `scope = general` y `general_activated_at`). El motor lee entonces
     * `canaryOnly = false` (`StudioEngineReadings`: `! UltronScope::generalActive()`) y la deriva del SERVICIO es
     * exactamente {@see DERIVA_DEL_GENERAL}.
     *
     * @return array{0:Admin,1:Admin,2:StudioVersion} la autora, la Super Admin que publicó y la versión vigente
     */
    private function publicadaConElGeneralAprobado(): array
    {
        config(['ultron_studio.monitor.expect' => $this->expectativaDelDoctor()]);
        $this->importBaseline();
        Carbon::setTestNow(Carbon::parse('2026-12-03T16:00:00Z'));
        $this->openKeys();
        $ana = $this->person(Admin::ROLE_ADMINISTRADOR, 'Ana');
        $root = $this->person(Admin::ROLE_SUPER_ADMIN, 'Root');
        $v = $this->approvedVersion($ana, $root, 'Versión vigente con el General');
        $this->publishAs($root, $v->uuid)->assertCreated();

        // En Canarios cuadra sin deriva: el motor lee lo declarado.
        [$codigo, $r] = $this->monitor(['--check' => ['publication'], '--dry-run' => true]);
        $this->assertSame([0, [], []], [$codigo, $r['checks']['publication']['problems'], $r['checks']['publication']['driftParams']]);

        DB::table('marketing_agent_settings')->where('id', 1)->update([
            'scope' => 'general', 'general_activated_at' => now(), 'general_activated_by' => $ana->id, 'general_approved_by' => $root->id,
        ]);
        $this->assertSame([self::DERIVA_DEL_GENERAL], app(StudioPublications::class)->state()['drift'], 'la deriva del servicio, no la del monitor');

        return [$ana, $root, $v];
    }

    /**
     * La deriva no es la esperada: sale con 1 y abre `publication_drift` (alto) con la deriva ENTERA en la evidencia,
     * sin apartar nada. Una sola pasada. `expectedDrift`, el campo nuevo, va vacío: se comprueba al final.
     *
     * @param  list<string>  $parametros
     */
    private function assertAlarmaPorDeriva(array $parametros): void
    {
        [$codigo, $r] = $this->monitor(['--check' => ['publication']]);

        $this->assertSame(1, $codigo);
        $this->assertFalse($r['ok']);
        $p = $r['checks']['publication'];
        $this->assertSame([false, 'drift', ['drift']], [$p['ok'], $p['status'], $p['problems']]);
        $this->assertSame($parametros, $p['driftParams']);
        $incidente = Incident::query()->sole();
        $this->assertSame([MonitorCommand::SOURCE, MonitorCommand::KIND_PUBLICATION, Incident::SEVERITY_HIGH, Incident::STATUS_OPEN, ['drift'], $parametros],
            [$incidente->source, $incidente->kind, $incidente->severity, $incidente->status, $incidente->evidence['problems'], $incidente->evidence['drift_params']]);
        $this->assertSame([['check' => 'publication', 'id' => $incidente->id, 'kind' => 'publication_drift', 'severity' => 'high', 'occurrences' => 1]], $r['incidents']);
        $this->assertSame([], $p['expectedDrift'] ?? 'sin el campo expectedDrift');
    }

    /** En texto: NO CUADRA, sin la nota del General, y sale con 1 (en seco: no suma ocurrencias). */
    private function assertTextoSinNota(): void
    {
        $this->artisan('ultron-studio:monitor', ['--check' => ['publication'], '--dry-run' => true])
            ->expectsOutputToContain('publication: NO CUADRA (drift)')
            ->doesntExpectOutputToContain('deriva esperada')
            ->assertFailed();
    }

    /** `mode` del Centro de Operaciones, por su ruta real, como una Super Admin. */
    private function modo(Admin $quien, string $modo): void
    {
        $this->json('POST', '/api/admin/ultron/operations/mode', ['mode' => $modo, 'reason' => 'Prueba del monitor con el General', 'client_request_id' => (string) Str::uuid()],
            $this->actingAsAdmin($quien))->assertOk();
    }

    /**
     * Ejecuta `$otroProceso` UNA vez, justo antes de la SEGUNDA lectura de la fila de ajustes del motor: la primera es
     * la del lector de `governance.canaryOnly` dentro de `StudioPublications::state()` (la deriva); la segunda, la
     * confirmación del monitor. Es otra petición que se cuela entre las dos, como `beforeStatement()` de las fixtures.
     *
     * @param  Closure(): void  $otroProceso
     * @return ArrayObject<int,string> las lecturas de los ajustes que vio
     */
    private function entreLaDerivaYLaConfirmacion(Closure $otroProceso): ArrayObject
    {
        $lecturas = new ArrayObject;
        DB::connection()->beforeExecuting(function (string $query) use ($lecturas, $otroProceso): void {
            if (! str_contains($query, 'marketing_agent_settings') || ! str_starts_with(strtolower(ltrim($query)), 'select')) {
                return;
            }
            $lecturas[] = $query;
            if (count($lecturas) === 2) {
                $otroProceso();
            }
        });

        return $lecturas;
    }

    /**
     * Cada línea `ultron_studio.monitor` que se escriba desde ahora, con su nivel y su contexto: el registro real,
     * escuchado por su evento.
     *
     * @return ArrayObject<int,array{level:string,context:array<string,mixed>}>
     */
    private function registroDelMonitor(): ArrayObject
    {
        $lineas = new ArrayObject;
        Event::listen(MessageLogged::class, static function (MessageLogged $e) use ($lineas): void {
            if ($e->message === 'ultron_studio.monitor') {
                $lineas[] = ['level' => $e->level, 'context' => $e->context];
            }
        });

        return $lineas;
    }
}
