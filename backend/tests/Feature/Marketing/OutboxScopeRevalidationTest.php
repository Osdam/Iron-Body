<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingAgentSetting;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\UltronAbort;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\MarketingMessageDispatcher;
use App\Services\Marketing\WhatsappOutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * La revalidación de ULTRON en el último momento (Centro de Operaciones, bloque A.2).
 *
 * Todo saliente de la máquina (`ai`) vuelve a preguntar a `UltronScope::authorizes()` justo antes de la red: el envío
 * directo y el diferido, el primer intento y cada reintento (H1 y H2). Si se deniega, queda muerto, con su motivo y sin
 * reintento. Lo que escribe una persona o el sistema, los cobros, los avisos transaccionales y las plantillas salen
 * igual. Y el despachador diferido (`preparedDeliveryRefusal`) decide lo mismo que antes con una plaza.
 */
class OutboxScopeRevalidationTest extends TestCase
{
    use RefreshDatabase;

    private MarketingConversation $canaria;

    private MarketingConversation $otra;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('marketing.ultron.enabled', true);
        config()->set('meta.enabled', true);
        config()->set('meta.access_token', 'token-de-prueba');
        config()->set('meta.app_secret', 'secreto-de-prueba');
        config()->set('meta.whatsapp_phone_number_id', '123456');
        config()->set('marketing.outbox.max_attempts', 3);

        $this->canaria = $this->conversacion('3000000101');
        $this->otra = $this->conversacion('3000000102');
        $this->ultronSoloCanaria($this->canaria);
    }

    // ── La respuesta de la IA, en el último momento ─────────────────────────

    public function test_una_respuesta_de_la_ia_de_una_plaza_liberada_no_sale(): void
    {
        $this->aceptaMeta();
        $m = $this->encolado($this->canaria, MarketingMessage::SENDER_AI, ['kind' => 'reply', 'origin' => 'ultron']);
        $this->ultronSinAlcance();

        $r = $this->outbox()->deliver($m, $this->destino($m->conversation));

        $this->assertSame([false, 'not_canary_conversation', false], [$r['sent'], $r['reason'], $r['retryable']]);
        $this->assertBloqueado($m, 'not_canary_conversation');
        $this->assertFalse($this->outbox()->deliver($m->fresh(), $this->destino($m->conversation))['sent'], 'y no se reintenta');
        Http::assertNothingSent();
    }

    public function test_con_el_freno_echado_no_sale_ni_el_primer_intento(): void
    {
        $this->aceptaMeta();
        $m = $this->encolado($this->canaria, MarketingMessage::SENDER_AI, ['kind' => 'reply', 'origin' => 'ultron']);
        $this->frena();

        $this->assertSame('ultron_aborted', $this->outbox()->deliver($m, $this->destino($m->conversation))['reason']);
        $this->assertBloqueado($m, 'ultron_aborted');
        Http::assertNothingSent();
    }

    /** H1: el reintento de un envío directo (el de todo turno Legacy) también pregunta. */
    public function test_con_el_freno_echado_no_sale_el_reintento(): void
    {
        Http::fakeSequence('graph.facebook.com/*')
            ->push(['error' => ['message' => 'too many', 'type' => 'OAuthException', 'code' => 130429]], 429)
            ->push(['messages' => [['id' => 'wamid.NO-DEBE-SALIR']]], 200);
        $envio = app(MarketingMessageDispatcher::class)->dispatchWhatsapp($this->canaria->lead, 'whatsapp', 'Hola, con gusto te cuento.',
            ['kind' => 'reply'], conversation: $this->canaria);
        $this->assertTrue($envio['will_retry'], 'el 429 deja un reintento programado');
        $m = MarketingMessage::query()->findOrFail($envio['message_id']);
        $this->frena();

        $this->travel(2)->hours();
        $this->artisan('marketing:retry-outbox')->run();

        $this->assertBloqueado($m, 'ultron_aborted');
        Http::assertSentCount(1);
    }

    public function test_el_envio_diferido_tambien_pregunta_con_los_codigos_de_siempre(): void
    {
        $this->aceptaMeta();
        $diferido = ['outbox_deferred' => true, 'origin' => 'ultron', 'ai_action_id' => 999999];
        $m = $this->encolado($this->canaria, MarketingMessage::SENDER_AI, $diferido);
        $this->frena();
        $this->assertSame('ultron_aborted', app(MarketingMessageDispatcher::class)->deliverPrepared($m->id)['reason']);

        UltronAbort::query()->update(['released_at' => now(), 'released_by' => 'Prueba']);
        $otro = $this->encolado($this->canaria, MarketingMessage::SENDER_AI, $diferido);
        $this->ultronSinAlcance();
        $this->assertSame('not_canary', app(MarketingMessageDispatcher::class)->deliverPrepared($otro->id)['reason'], 'el código histórico de esta puerta');
        Http::assertNothingSent();
    }

    public function test_la_pausa_sigue_mandando_antes_que_el_alcance(): void
    {
        $this->aceptaMeta();
        $m = $this->encolado($this->otra, MarketingMessage::SENDER_AI, ['kind' => 'reply']);
        MarketingAgentSetting::query()->whereKey(MarketingAgentSwitch::ROW_ID)->update(['paused' => true, 'paused_at' => now()]);

        $this->assertSame(MarketingAgentSwitch::REASON, $this->outbox()->deliver($m, $this->destino($m->conversation))['reason']);
        Http::assertNothingSent();
    }

    public function test_en_alcance_la_respuesta_de_la_ia_sale_como_siempre(): void
    {
        $this->aceptaMeta();
        $m = $this->encolado($this->canaria, MarketingMessage::SENDER_AI, ['kind' => 'reply', 'origin' => 'ultron']);

        $r = $this->outbox()->deliver($m, $this->destino($m->conversation));

        $this->assertSame([true, 'wamid.ACEPTADO'], [$r['sent'], $r['provider_message_id']]);
        Http::assertSentCount(1);
    }

    // ── Lo que no es de la IA no cambia ─────────────────────────────────────

    /** @return array<string, array{string, array<string,mixed>}> */
    public static function ajenos(): array
    {
        return [
            'una persona desde el Inbox' => [MarketingMessage::SENDER_HUMAN, []],
            'el sistema' => [MarketingMessage::SENDER_SYSTEM, []],
            // El de ULTRON (`origin=ultron`) ya no: pasa el techo y el freno (R4, ver sus pruebas).
            'el enlace de cobro de otro origen' => [MarketingMessage::SENDER_AI, ['kind' => 'payment_link']],
            'el cobro aplazado a una persona' => [MarketingMessage::SENDER_AI, ['kind' => 'payment_pending']],
            'la confirmación de un pago' => [MarketingMessage::SENDER_AI, ['kind' => 'onboarding', 'origin' => 'ultron']],
            'el aviso de reclamo de pago' => [MarketingMessage::SENDER_AI, ['kind' => 'claim_notice', 'origin' => 'system']],
        ];
    }

    /** Con el freno echado, ULTRON apagado y la conversación fuera de alcance: salen igual. */
    #[DataProvider('ajenos')]
    public function test_los_salientes_que_no_son_respuestas_de_la_ia_siguen_saliendo(string $remitente, array $metadata): void
    {
        $this->aceptaMeta();
        $this->frena();
        $this->ultronSinAlcance();
        config()->set('marketing.ultron.enabled', false);
        $m = $this->encolado($this->otra, $remitente, $metadata);

        $r = $this->outbox()->deliver($m, $this->destino($m->conversation));

        $this->assertSame([true, 'wamid.ACEPTADO'], [$r['sent'], $r['provider_message_id']]);
        $this->assertSame(WhatsappOutboxService::STATUS_SENT, $m->fresh()->status);
        Http::assertSentCount(1);
    }

    // ── R4 · el enlace de cobro de ULTRON pasa el techo y el freno ──────────

    /** Antes salía en su reintento con el freno echado: el cobro estaba exento de todo. */
    public function test_el_enlace_de_cobro_de_ultron_no_sale_en_el_reintento_con_el_freno_echado(): void
    {
        Http::fakeSequence('graph.facebook.com/*')
            ->push(['error' => ['message' => 'too many', 'type' => 'OAuthException', 'code' => 130429]], 429)
            ->push(['messages' => [['id' => 'wamid.NO-DEBE-SALIR']]], 200);
        $envio = app(MarketingMessageDispatcher::class)->dispatchWhatsapp($this->canaria->lead, 'whatsapp', 'Aquí tienes tu enlace de pago.',
            ['kind' => 'payment_link', 'origin' => 'ultron'], conversation: $this->canaria);
        $this->assertTrue($envio['will_retry'], 'el 429 deja un reintento programado');
        $m = MarketingMessage::query()->findOrFail($envio['message_id']);
        $this->frena();

        $this->travel(2)->hours();
        $this->artisan('marketing:retry-outbox')->run();

        $this->assertBloqueado($m, 'ultron_aborted');
        Http::assertSentCount(1);
    }

    /** El techo y el freno, también en el primer intento; el alcance no: es un cobro. */
    public function test_el_enlace_de_cobro_de_ultron_pasa_el_techo_y_el_freno_pero_no_el_alcance(): void
    {
        $this->aceptaMeta();
        $enlace = ['kind' => 'payment_link', 'origin' => 'ultron'];

        $fuera = $this->encolado($this->otra, MarketingMessage::SENDER_AI, $enlace);
        $this->assertTrue($this->outbox()->deliver($fuera, $this->destino($fuera->conversation))['sent'], 'sin plaza sale: no lo gobierna el alcance');

        config()->set('marketing.ultron.enabled', false);
        $apagado = $this->encolado($this->canaria, MarketingMessage::SENDER_AI, $enlace);
        $this->assertSame('ultron_disabled', $this->outbox()->deliver($apagado, $this->destino($apagado->conversation))['reason']);
        $this->assertBloqueado($apagado, 'ultron_disabled');

        config()->set('marketing.ultron.enabled', true);
        $this->frena();
        $frenado = $this->encolado($this->canaria, MarketingMessage::SENDER_AI, $enlace);
        $this->assertSame('ultron_aborted', $this->outbox()->deliver($frenado, $this->destino($frenado->conversation))['reason']);
        $this->assertBloqueado($frenado, 'ultron_aborted');

        Http::assertSentCount(1);
    }

    public function test_las_plantillas_de_la_automatizacion_comercial_no_las_gobierna_el_alcance(): void
    {
        $plantilla = $this->encolado($this->otra, MarketingMessage::SENDER_AI, ['kind' => 'outreach_template']);
        $respuesta = $this->encolado($this->otra, MarketingMessage::SENDER_AI, ['kind' => 'reply']);
        $sinTipo = $this->encolado($this->otra, MarketingMessage::SENDER_AI, []);

        $this->assertFalse(WhatsappOutboxService::scopeGoverned($plantilla));
        $this->assertTrue(WhatsappOutboxService::scopeGoverned($respuesta));
        $this->assertTrue(WhatsappOutboxService::scopeGoverned($sinTipo), 'lo que escribe la máquina sin tipo, sí');
    }

    // ── Paridad del despachador diferido (`preparedDeliveryRefusal`) ────────

    /** Las puertas de antes (`MarketingMessageDispatcher.php:263-272` en `db838555`) y lo que venía después. */
    private static function rechazoAnterior(bool $techo, bool $freno, ?int $canaria, int $conversacion): string
    {
        return match (true) {
            ! $techo => 'ultron_disabled',
            $freno => 'ultron_aborted',
            $canaria !== null && $canaria !== $conversacion => 'not_canary',
            // Después venía la acción del turno, que aquí no existe; la pausa se juzgaba más abajo todavía.
            default => 'source_context_mismatch',
        };
    }

    /** @return array<string, array{bool, bool, bool, string}> */
    public static function estados(): array
    {
        $casos = [];
        foreach ([true, false] as $techo) {
            foreach ([false, true] as $freno) {
                foreach ([false, true] as $pausa) {
                    foreach (['canaria', 'otra'] as $quien) {
                        $casos[sprintf('techo=%s · freno=%s · pausa=%s · %s', $techo ? 'sí' : 'no', $freno ? 'sí' : 'no', $pausa ? 'sí' : 'no', $quien)] = [$techo, $freno, $pausa, $quien];
                    }
                }
            }
        }

        return $casos;
    }

    #[DataProvider('estados')]
    public function test_paridad_del_rechazo_diferido_con_una_plaza(bool $techo, bool $freno, bool $pausa, string $quien): void
    {
        $conversacion = $quien === 'canaria' ? $this->canaria : $this->otra;
        $m = $this->encolado($conversacion, MarketingMessage::SENDER_AI, ['outbox_deferred' => true, 'origin' => 'ultron', 'ai_action_id' => 999999]);
        config()->set('marketing.ultron.enabled', $techo);
        if ($freno) {
            $this->frena();
        }
        if ($pausa) {
            MarketingAgentSetting::query()->whereKey(MarketingAgentSwitch::ROW_ID)->update(['paused' => true, 'paused_at' => now()]);
        }

        $this->assertSame(
            self::rechazoAnterior($techo, $freno, (int) $this->canaria->id, (int) $conversacion->id),
            app(MarketingMessageDispatcher::class)->preparedDeliveryRefusal($m->fresh(), $this->destino($conversacion)),
        );
    }

    // ── Ayudantes ───────────────────────────────────────────────────────────

    private function outbox(): WhatsappOutboxService
    {
        return app(WhatsappOutboxService::class);
    }

    private function aceptaMeta(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.ACEPTADO']]], 200)]);
    }

    private function frena(): void
    {
        UltronAbort::query()->create(['reason' => UltronAbort::REASON_MANUAL, 'engaged_by' => 'Prueba', 'engaged_at' => now()]);
    }

    private function conversacion(string $telefono): MarketingConversation
    {
        $lead = MarketingLead::create([
            'channel' => 'whatsapp', 'source' => 'inbound', 'phone' => $telefono, 'meta_user_id' => '57'.$telefono,
            'name' => 'Prospecto', 'status' => MarketingLead::STATUS_NEW,
        ]);

        return MarketingConversation::create([
            'lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false,
        ]);
    }

    /** Un saliente ya registrado y en cola, como lo deja el despachador antes de ir a la red. */
    private function encolado(MarketingConversation $c, string $remitente, array $metadata): MarketingMessage
    {
        return MarketingMessage::create([
            'conversation_id' => $c->id, 'direction' => MarketingMessage::DIRECTION_OUTBOUND, 'sender_type' => $remitente,
            'body' => 'Hola, con gusto te cuento.', 'status' => WhatsappOutboxService::STATUS_QUEUED,
            'metadata' => $metadata + ['recipient' => $this->destino($c)],
        ]);
    }

    /** El número normalizado del prospecto de la conversación, el mismo que el despachador guarda en `recipient`. */
    private function destino(MarketingConversation $c): string
    {
        return '57'.$c->lead->phone;
    }

    private function assertBloqueado(MarketingMessage $m, string $motivo): void
    {
        $m->refresh();
        $this->assertSame([WhatsappOutboxService::STATUS_DEAD, $motivo, null, null], [$m->status, $m->last_error_message, $m->next_attempt_at, $m->meta_message_id]);
        $this->assertSame($motivo, data_get($m->metadata, 'failure.code'));
        $this->assertNotEmpty(data_get($m->metadata, 'failure.title'), 'el Inbox lo explica');
    }
}
