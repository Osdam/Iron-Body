<?php

namespace Tests\Unit\Voice;

use App\Services\Voice\Dto\OutboundCallRequest;
use App\Services\Voice\ElevenLabs\ElevenLabsCallStarter;
use App\Services\Voice\VoiceCallPolicy;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\Voice\Support\FreshHttpFake;

/**
 * El iniciador de salientes de ElevenLabs (contrato H8, D8-3 y D8-12).
 *
 * LO QUE SE PROTEGE.
 *  - CON LAS LLAMADAS ABIERTAS EN EL CÓDIGO (C-4, `voice(calls-open)`) Y LA
 *    CONFIGURACIÓN COMPLETA sale UNA petición: un POST a la ruta de la
 *    integración nativa, con la clave solo en `xi-api-key` y el cuerpo puro.
 *  - Sin la configuración completa (apagado, sin clave o sin región) no sale
 *    nada (`not_configured`), aunque la clase se instancie a mano.
 *  - El cuerpo (puro): el agente sellado, el número importado, el destino, la
 *    grabación apagada en los dos sitios [P-7], la detección de contestador
 *    que cuelga (el único buzón, [P-10] y E1-8) salvo en la saliente al
 *    registro canario, que va sin ella (Enmienda 23 del H8, 03-12-2026),
 *    `user_id = call_ref` y las variables de la puerta.
 *  - La tabla de resultados (pura): `started` solo con éxito y los dos ids;
 *    nunca un «no se marcó» cuando no se sabe (`ambiguous`).
 *  - Ningún resultado lleva el número.
 *
 * El estado cerrado (la vuelta atrás: `not_attempted` por
 * `calls_disabled_in_code` sin red) no se alcanza desde el árbol abierto: lo
 * prueba `ElevenLabsClosedCopyTest` con la copia cerrada en proceso y lo
 * recorre la copia cerrada del E2E (`H8E2ECerradaTest`, con el arnés).
 */
class ElevenLabsCallStarterTest extends TestCase
{
    use FreshHttpFake;

    private const DESTINO = '+573000000042';

    private const REF = '9a7c1e2b-3d4f-4a5b-8c6d-7e8f9a0b1c2d';

    private static function peticion(string $buzon = 'hang_up'): OutboundCallRequest
    {
        return new OutboundCallRequest('agent_sealed_0001', 'phnum_0001', self::DESTINO, self::REF, [
            'call_direction' => 'saliente', 'call_ref' => self::REF, 'caller_authorized' => 'si', 'version_label' => 'v12',
        ], 30, $buzon);
    }

    /** @param  array<string, mixed>  $cambios */
    private static function configurado(array $cambios = []): void
    {
        config(['voice.elevenlabs' => $cambios + [
            'enabled' => true, 'api_key' => 'xi-centinela', 'agent_id' => 'agent_verify', 'webhook_secret' => 'whsec', 'region' => 'default',
            'agent_phone_number_id' => 'phnum_0001', 'tool_secret' => 't', 'initiation_secret' => 'i', 'base_url' => 'http://127.0.0.1:8096', 'timeout_seconds' => 10,
        ]]);
    }

    public function test_con_las_llamadas_abiertas_en_el_codigo_y_todo_configurado_sale_una_sola_peticion(): void
    {
        $this->assertTrue(VoiceCallPolicy::CALLS_ENABLED_IN_CODE, 'esta prueba describe el árbol abierto (voice(calls-open))');
        self::configurado();
        $sid = 'CA'.str_repeat('a', 32);
        self::freshFake(['*' => Http::response(['success' => true, 'conversation_id' => 'conv_1', 'callSid' => $sid], 200)]);

        $r = (new ElevenLabsCallStarter)->startOutbound(self::peticion());

        $this->assertSame(['started', null, 'conv_1', $sid, 200], [$r->outcome, $r->reason, $r->conversationId, $r->callSid, $r->httpStatus]);
        Http::assertSentCount(1);
        [$peticion] = Http::recorded()[0];
        $this->assertSame('POST', $peticion->method());
        $this->assertSame('http://127.0.0.1:8096'.ElevenLabsCallStarter::PATH, $peticion->url());
        $this->assertSame(['xi-centinela'], $peticion->header('xi-api-key'));
        $this->assertSame(ElevenLabsCallStarter::requestBody(self::peticion()), $peticion->data(), 'el cuerpo es el puro, sin nada añadido');
        $this->assertStringNotContainsString('xi-centinela', (string) json_encode($peticion->data()), 'la clave solo en la cabecera');
        $this->assertStringNotContainsString(self::DESTINO, (string) json_encode($r->toArray()), 'el resultado no lleva el número');
    }

    public function test_con_las_llamadas_abiertas_sin_la_configuracion_completa_no_sale_nada(): void
    {
        foreach ([
            'apagado (ELEVENLABS_DISABLED)' => ['enabled' => false],
            'sin clave (ELEVENLABS_NOT_CONFIGURED)' => ['api_key' => null],
            'sin agente de verificación' => ['agent_id' => null],
            'región desconocida (sin URL base)' => ['region' => 'marte'],
        ] as $caso => $cambios) {
            self::configurado($cambios);
            self::freshFake(['*' => Http::response(['success' => true, 'conversation_id' => 'conv_1', 'callSid' => 'CA'.str_repeat('a', 32)], 200)]);

            $r = (new ElevenLabsCallStarter)->startOutbound(self::peticion());

            $this->assertSame(['not_attempted', 'not_configured', null, null, null], [$r->outcome, $r->reason, $r->conversationId, $r->callSid, $r->httpStatus], $caso);
            Http::assertNothingSent();
        }
    }

    public function test_el_cuerpo_de_la_peticion(): void
    {
        $colgar = ElevenLabsCallStarter::requestBody(self::peticion());
        $this->assertSame([
            'agent_id' => 'agent_sealed_0001',
            'agent_phone_number_id' => 'phnum_0001',
            'to_number' => self::DESTINO,
            'call_recording_enabled' => false,
            'telephony_call_config' => [
                'ringing_timeout_secs' => 30,
                'twilio_call_recording_enabled' => false,
                'twilio_machine_detection' => ['mode' => 'enable', 'actions' => [['action' => 'hang_up', 'answered_by' => ['fax', 'machine_start']]]],
            ],
            'conversation_initiation_client_data' => [
                'user_id' => self::REF,
                'dynamic_variables' => ['call_direction' => 'saliente', 'call_ref' => self::REF, 'caller_authorized' => 'si', 'version_label' => 'v12'],
            ],
        ], $colgar);
        $this->assertArrayNotHasKey('conversation_config_override', $colgar['conversation_initiation_client_data'], 'sin sobrescrituras (D8-11)');

        // Enmienda 1 (E1-8, E1-9): el buzón solo admite colgar; con otro, la petición ni se construye.
        $this->expectException(\InvalidArgumentException::class);
        self::peticion('leave_message');
    }

    /**
     * El registro canario (Enmienda 23 del H8, P-10 y E1-8, 03-12-2026): su
     * saliente va SIN detección de contestador. La clave se OMITE —es como la
     * apaga la referencia del proveedor («Omit or set to null to disable it»),
     * y su `mode` no tiene un `disable`— y todo lo demás del cuerpo es idéntico
     * y en el mismo orden. Cualquier otro destino la lleva como hasta hoy,
     * también sin decirlo (el valor por defecto).
     */
    public function test_el_registro_canario_va_sin_deteccion_de_contestador_y_el_resto_del_cuerpo_no_cambia(): void
    {
        $variables = ['call_direction' => 'saliente', 'call_ref' => self::REF, 'caller_authorized' => 'si', 'version_label' => 'v12'];
        $alCanario = ElevenLabsCallStarter::requestBody(new OutboundCallRequest('agent_sealed_0001', 'phnum_0001', self::DESTINO, self::REF, $variables, 30, 'hang_up', canaryRegistry: true));
        $aOtro = ElevenLabsCallStarter::requestBody(new OutboundCallRequest('agent_sealed_0001', 'phnum_0001', self::DESTINO, self::REF, $variables, 30, 'hang_up', canaryRegistry: false));

        // Otro destino: la detección que cuelga ante una máquina o un fax, la de siempre (E1-8); sin decirlo, igual.
        $this->assertSame(['mode' => 'enable', 'actions' => [['action' => 'hang_up', 'answered_by' => ['fax', 'machine_start']]]], $aOtro['telephony_call_config']['twilio_machine_detection']);
        $this->assertSame(ElevenLabsCallStarter::requestBody(self::peticion()), $aOtro, 'sin decirlo, la petición no es al registro canario');

        // El canario: sin la clave y sin un valor inventado en su lugar.
        $this->assertArrayNotHasKey('twilio_machine_detection', $alCanario['telephony_call_config']);
        $this->assertStringNotContainsString('machine', (string) json_encode($alCanario), 'ni la clave ni un `disable` en otro sitio');

        // El resto, idéntico y en el mismo orden: la grabación apagada en los dos sitios [P-7], el timbre [P-10], user_id y las variables.
        $sinDeteccion = $aOtro;
        unset($sinDeteccion['telephony_call_config']['twilio_machine_detection']);
        $this->assertSame($sinDeteccion, $alCanario);
        $this->assertSame([false, false, 30, self::REF], [$alCanario['call_recording_enabled'], $alCanario['telephony_call_config']['twilio_call_recording_enabled'],
            $alCanario['telephony_call_config']['ringing_timeout_secs'], $alCanario['conversation_initiation_client_data']['user_id']]);
    }

    /** @return iterable<string, array{0:int, 1:string, 2:string, 3:?string, 4:?string, 5:?int}> */
    public static function tabla(): iterable
    {
        $sid = 'CA'.str_repeat('b', 32);
        $ok = json_encode(['success' => true, 'message' => 'ok', 'conversation_id' => 'conv_0001', 'callSid' => $sid]);
        yield '200 con éxito y los dos ids' => [200, (string) $ok, 'started', null, 'conv_0001', $sid];
        yield '201 con éxito y los dos ids' => [201, (string) $ok, 'started', null, 'conv_0001', $sid];
        yield '200 sin éxito' => [200, (string) json_encode(['success' => false, 'message' => 'Twilio error', 'conversation_id' => null, 'callSid' => null]), 'rejected', 'provider_declined', null, null];
        yield '200 sin éxito con ids' => [200, (string) json_encode(['success' => false, 'message' => 'x', 'conversation_id' => 'conv_2', 'callSid' => $sid]), 'rejected', 'provider_declined', 'conv_2', $sid];
        yield '200 con éxito sin callSid' => [200, (string) json_encode(['success' => true, 'message' => 'ok', 'conversation_id' => 'conv_3', 'callSid' => null]), 'ambiguous', 'missing_ids', 'conv_3', null];
        yield '200 con un callSid sin forma' => [200, (string) json_encode(['success' => true, 'message' => 'ok', 'conversation_id' => 'conv_4', 'callSid' => 'CAxyz']), 'ambiguous', 'missing_ids', 'conv_4', null];
        yield '200 con success como texto' => [200, (string) json_encode(['success' => 'true', 'conversation_id' => 'conv_5', 'callSid' => $sid]), 'ambiguous', 'missing_ids', 'conv_5', $sid];
        yield '200 que no es JSON' => [200, '<html>ok</html>', 'ambiguous', 'unreadable_response', null, null];
        yield '200 con una lista JSON' => [200, '[1,2]', 'ambiguous', 'unreadable_response', null, null];
        yield '408' => [408, '', 'ambiguous', 'server_error', null, null];
        yield '500' => [500, '{"detail":"boom"}', 'ambiguous', 'server_error', null, null];
        yield '503' => [503, '', 'ambiguous', 'server_error', null, null];
        yield '400' => [400, '{"detail":"bad"}', 'rejected', 'client_error', null, null];
        yield '401' => [401, '', 'rejected', 'client_error', null, null];
        yield '404' => [404, '', 'rejected', 'client_error', null, null];
        yield '422' => [422, '{"detail":[{"msg":"to_number"}]}', 'rejected', 'client_error', null, null];
        yield '429' => [429, '', 'rejected', 'client_error', null, null];
        yield '302 (no se sigue)' => [302, '', 'ambiguous', 'unexpected', null, null];
        yield 'un estado imposible' => [999, '', 'ambiguous', 'unexpected', null, null];
    }

    #[DataProvider('tabla')]
    public function test_la_tabla_de_resultados(int $estado, string $cuerpo, string $resultado, ?string $motivo, ?string $conversacion, ?string $sid): void
    {
        $r = ElevenLabsCallStarter::resultFrom($estado, $cuerpo);

        $this->assertSame([$resultado, $motivo, $conversacion, $sid], [$r->outcome, $r->reason, $r->conversationId, $r->callSid]);
        $this->assertSame($estado >= 100 && $estado <= 599 ? $estado : null, $r->httpStatus);
    }

    public function test_ningun_resultado_lleva_el_numero(): void
    {
        $r = ElevenLabsCallStarter::resultFrom(200, (string) json_encode(['success' => true, 'conversation_id' => 'conv_1', 'callSid' => 'CA'.str_repeat('c', 32), 'to' => self::DESTINO]));
        $this->assertStringNotContainsString(self::DESTINO, (string) json_encode($r->toArray()));
        $this->assertStringNotContainsString(self::DESTINO, (string) json_encode(self::peticion()->toArray()));
        $this->assertSame('0042', self::peticion()->toArray()['toLast4']);
    }
}
