<?php

namespace Tests\Feature\Marketing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * UN VECINO RUIDOSO NO DEJA MUDO AL ASESOR.
 *
 * Nace de un incidente físico completo. El detector diario de cumplimiento
 * emitió 3.758 eventos en 28 segundos; n8n los relevó a `notify-member` a unas
 * veinte peticiones por segundo y vació el cubo de rate limit. Tres minutos
 * después llegaron tres mensajes de WhatsApp y sus llamadas a `/ai/decide` se
 * encontraron un 429. El agente no se equivocó: no llegó a enterarse de que
 * alguien había escrito.
 *
 * La causa era que `throttle:120,1` —el limitador anónimo de Laravel— construye
 * su clave con el DOMINIO y la IP, no con la ruta. Las dos puertas internas
 * compartían un único cubo, y todo lo que entra por n8n sale de la misma IP.
 *
 * Lo que se fija aquí es la separación, no los números: que una puerta se
 * quede sin presupuesto NO puede gastar el de la otra.
 *
 * LA COMPROBACIÓN DEL BORRADOR TIENE SU CUBO (R-2 de seguridad; Enmienda A4-6
 * del contrato H5; PT-15). Con «regenerar antes de sustituir», un turno del
 * Studio hace hasta dos `ai/check` además de su `decide` y su `commit`. En
 * el cubo común, las comprobaciones agotaban el cupo y el `commit` del mismo
 * turno recibía un 429: la persona se quedaba sin respuesta. Un 429 de la
 * comprobación no deja mudo a nadie (n8n trata todo lo que no sea un 200 bien
 * formado como «no reescribir»); el del commit, sí.
 */
class LimitadoresInternosTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-internal-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('automation.internal_secret', self::SECRET);
        // Topes minúsculos: lo que se mide es el aislamiento, no la cifra.
        config()->set('automation.rate_limits.automation', 3);
        config()->set('automation.rate_limits.marketing_ai', 3);
        config()->set('automation.rate_limits.marketing_ai_check', 3);
        RateLimiter::clear('internal-automation');
        RateLimiter::clear('internal-marketing-ai');
        RateLimiter::clear('internal-marketing-ai-check');
    }

    private function h(): array
    {
        return ['Authorization' => 'Bearer '.self::SECRET];
    }

    /** Agota la puerta de automatización hasta que responde 429. */
    private function inundarAutomatizacion(): int
    {
        $rechazos = 0;

        foreach (range(1, 8) as $i) {
            $r = $this->postJson('/api/internal/automation/notify-member', [
                'member_id' => 1, 'type' => 'daily.compliance_missing',
                'title' => 'Aun puedes cumplir hoy', 'body' => 'Texto.',
            ], $this->h());

            if ($r->getStatusCode() === 429) {
                $rechazos++;
            }
        }

        return $rechazos;
    }

    public function test_an_automation_flood_does_not_silence_the_advisor(): void
    {
        $this->assertGreaterThan(0, $this->inundarAutomatizacion(), 'la inundación no llegó a agotar su propio cubo');

        // Y ahora el asesor. Da igual qué conteste —el contexto de un turno
        // inventado será 4xx— mientras NO sea el 429 del vecino.
        $r = $this->postJson('/api/internal/marketing/ai/decide', [
            'conversation_id' => 999999, 'message_id' => 999999,
        ], $this->h());

        $this->assertNotSame(
            429,
            $r->getStatusCode(),
            'la avalancha de notificaciones dejó al asesor sin poder pedir su contexto',
        );

        // Y que llegó al endpoint de verdad: un 404 también «no es 429», y
        // dejaría esta prueba pasando sin medir nada.
        $this->assertSame(422, $r->getStatusCode(), 'la petición del asesor ni siquiera llegó al controlador');
    }

    /** Y al revés: el asesor tampoco puede dejar sin notificaciones a nadie. */
    public function test_the_advisor_does_not_starve_the_notifications(): void
    {
        foreach (range(1, 8) as $i) {
            $this->postJson('/api/internal/marketing/ai/decide', [
                'conversation_id' => 999999, 'message_id' => 999999,
            ], $this->h());
        }

        $r = $this->postJson('/api/internal/automation/notify-member', [
            'member_id' => 1, 'type' => 'daily.compliance_missing',
            'title' => 'Aun puedes cumplir hoy', 'body' => 'Texto.',
        ], $this->h());

        $this->assertNotSame(429, $r->getStatusCode(), 'el asesor se comió el cubo de las notificaciones');
    }

    /** Cada puerta sigue teniendo tope: esto no es abrir la mano. */
    public function test_each_door_still_has_a_ceiling(): void
    {
        $this->assertGreaterThan(0, $this->inundarAutomatizacion(), 'la puerta de automatización dejó de tener tope');
    }

    /** Llama a una de las tres puertas del turno con un cuerpo que el controlador rechaza por sí mismo. */
    private function turno(string $puerta): int
    {
        return $this->postJson('/api/internal/marketing/ai/'.$puerta, [
            'conversation_id' => 999999, 'message_id' => 999999,
        ], $this->h())->getStatusCode();
    }

    /** Agota la comprobación del borrador y dice cuántas veces respondió 429. */
    private function inundarComprobacion(): int
    {
        $rechazos = 0;
        foreach (range(1, 8) as $i) {
            if ($this->turno('check') === 429) {
                $rechazos++;
            }
        }

        return $rechazos;
    }

    /** R-2: las comprobaciones de un turno no pueden dejar sin cupo a su `decide` ni a su `commit`. */
    public function test_r2_las_comprobaciones_no_gastan_el_cupo_de_decide_ni_del_commit(): void
    {
        // El cubo del asesor, con sitio para las cuatro llamadas de esta prueba y no para las ocho comprobaciones:
        // con el cubo común de antes, las comprobaciones lo agotan y el `decide` de abajo recibe el 429.
        config()->set('automation.rate_limits.marketing_ai', 6);
        $sinInundar = ['decide' => $this->turno('decide'), 'commit' => $this->turno('commit')];
        $this->assertNotContains(429, $sinInundar, 'el cuerpo de la prueba no vale: ya da 429 sin inundar');
        $this->assertNotContains(404, $sinInundar, 'la petición no llega al controlador');

        $this->assertGreaterThan(0, $this->inundarComprobacion(), 'la comprobación no llegó a agotar su propio cubo');

        $this->assertSame($sinInundar['decide'], $this->turno('decide'), 'las comprobaciones dejaron al asesor sin poder pedir su contexto');
        $this->assertSame($sinInundar['commit'], $this->turno('commit'), 'las comprobaciones dejaron al turno sin poder confirmar su respuesta');
    }

    /** Y al revés: agotar el cubo del asesor no deja sin comprobación al borrador. */
    public function test_r2_decide_y_commit_no_gastan_el_cupo_de_la_comprobacion(): void
    {
        $sinInundar = $this->turno('check');
        $this->assertNotContains($sinInundar, [429, 404], 'el cuerpo de la prueba no vale');

        $rechazos = 0;
        foreach (range(1, 8) as $i) {
            $rechazos += $this->turno($i % 2 === 0 ? 'decide' : 'commit') === 429 ? 1 : 0;
        }
        $this->assertGreaterThan(0, $rechazos, 'el cubo del asesor dejó de tener tope');

        $this->assertSame($sinInundar, $this->turno('check'), 'el asesor se comió el cubo de la comprobación');
    }

    /**
     * La comprobación tiene su tope propio y configurable: no es abrir la mano. El tope es DISTINTO del del asesor
     * (N-5 del revisor): con el cubo común de antes, o con un limitador que leyera la clave del asesor (3), de ocho
     * comprobaciones se rechazarían cinco y no seis.
     */
    public function test_r2_la_comprobacion_tiene_su_propio_tope(): void
    {
        config()->set('automation.rate_limits.marketing_ai_check', 2);

        $this->assertSame(6, $this->inundarComprobacion(), 'con un tope propio de 2, de 8 comprobaciones se rechazan 6');
    }
}
