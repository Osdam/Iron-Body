<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingAgentSetting;
use App\Models\MarketingAiAction;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\MetaWebhookEvent;
use App\Services\Marketing\CommercialPhaseMachine as P;
use App\Services\Marketing\MarketingMessageDispatcher;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\UltronScope;
use App\Services\Marketing\Ultron\UltronSource;
use App\Services\Marketing\WhatsappOutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Coexistencia con la app WhatsApp Business (G-1).
 *
 * El número está en coexistencia: el equipo contesta desde la app o WhatsApp Web y Meta lo devuelve como eco
 * (`smb_message_echoes`, `value.message_echoes[]`, formato de la referencia oficial de Meta). Hasta ahora el CRM no lo
 * procesaba, así que `UltronScope::recentHumanIntervention()` nunca veía al personal y ULTRON podía contestar a la vez
 * que una persona. Estas pruebas entran por el webhook REAL firmado y fijan: el eco es un saliente humano en la
 * conversación del cliente (la misma que la de sus entrantes), no es un entrante ni abre turno, no duplica ni convierte
 * en humano lo que escribió la máquina, deja la conversación fuera del General durante la cortesía, para el turno que
 * estaba en vuelo (commit y envío diferido) y una forma inesperada se salta sin romper el job.
 *
 * Números sintéticos (`5730000003xx`), nunca reales.
 */
class CoexistenciaEcosTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE_ID = '123456';

    private const SECRET = 'test-internal-secret';

    private const CLIENTE = '573000000301';

    private MarketingLead $lead;

    private MarketingConversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('meta.enabled', false);
        config()->set('meta.webhook_secret', 'wsecret');
        config()->set('meta.whatsapp_phone_number_id', self::PHONE_ID);
        config()->set('marketing.ai.driver', 'fake');
        config()->set('marketing.ai.enabled', true);
        config()->set('marketing.inbound.auto_analyze', false);
        config()->set('marketing.ultron.enabled', true);
        config()->set('marketing.ultron.webhook_url', 'https://n8n.example.test/webhook/iron-body-ultron');
        config()->set('marketing.ultron.payment_links_enabled', false);
        config()->set('automation.webhook_secret', 'n8n-shared-secret');
        config()->set('automation.internal_secret', self::SECRET);

        Http::fake(['n8n.example.test/*' => Http::response(['ok' => true], 200)]);

        $this->lead = MarketingLead::create([
            'channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3000000301',
            'meta_user_id' => self::CLIENTE, 'name' => 'Prospecto', 'status' => MarketingLead::STATUS_NEW,
        ]);
        $this->conversation = MarketingConversation::create([
            'lead_id' => $this->lead->id, 'channel' => 'whatsapp', 'status' => 'open',
            'ai_enabled' => true, 'human_takeover' => false,
        ]);
    }

    // ── El eco es un saliente humano, no un entrante ────────────────────────

    public function test_un_eco_de_texto_queda_como_saliente_humano_en_la_conversacion_del_cliente(): void
    {
        $this->eco($this->texto('wamid.ECO-TEXTO', self::CLIENTE, 'Hola, te escribe Laura del gimnasio'))->assertOk();

        $eco = MarketingMessage::sole();
        $this->assertSame($this->conversation->id, (int) $eco->conversation_id);
        $this->assertSame(
            [MarketingMessage::DIRECTION_OUTBOUND, MarketingMessage::SENDER_HUMAN, 'sent', 'wamid.ECO-TEXTO', 'Hola, te escribe Laura del gimnasio', null],
            [$eco->direction, $eco->sender_type, $eco->status, $eco->meta_message_id, $eco->body, $eco->sender_user_id],
        );
        $this->assertSame('business_app', data_get($eco->metadata, 'origin'));
        $this->assertSame('text', data_get($eco->metadata, 'message_type'));

        // No es un entrante: no suma no-leídos ni abre turno de ULTRON, y n8n no se entera.
        $conversacion = $this->conversation->fresh();
        $this->assertSame(0, (int) $conversacion->unread_count);
        $this->assertNull($conversacion->last_inbound_at);
        $this->assertNotNull($conversacion->last_outbound_at);
        $this->assertSame(0, MarketingAutomationEvent::count());
        $this->assertSame(0, MarketingMessage::where('direction', MarketingMessage::DIRECTION_INBOUND)->count());
        Http::assertNothingSent();
        $this->assertSame(MetaWebhookEvent::STATUS_PROCESSED, MetaWebhookEvent::sole()->status);
    }

    public function test_un_eco_multimedia_guarda_solo_el_tipo_sin_descargar_nada(): void
    {
        $this->eco([
            'from' => '15550000000', 'to' => self::CLIENTE, 'id' => 'wamid.ECO-FOTO', 'timestamp' => (string) now()->timestamp,
            'type' => 'image', 'image' => ['caption' => 'Mira el horario', 'mime_type' => 'image/jpeg', 'id' => '1234567890'],
        ])->assertOk();

        $eco = MarketingMessage::sole();
        $this->assertSame([MarketingMessage::SENDER_HUMAN, null, 'image'], [$eco->sender_type, $eco->body, data_get($eco->metadata, 'message_type')]);
        $this->assertSame(0, $eco->attachments()->count());
        Http::assertNothingSent();
    }

    /** Un número sin lead: se crea como con un entrante, y su respuesta posterior cae en esa misma conversación. */
    public function test_un_eco_a_un_numero_nuevo_crea_lead_y_conversacion_y_el_entrante_cae_en_ella(): void
    {
        // `to` con «+»: la referencia de Meta lo documenta así; el entrante llega sin él.
        $this->eco($this->texto('wamid.ECO-NUEVO', '+573000000302', 'Hola, ¿te ayudo con algo?'))->assertOk();

        $lead = MarketingLead::where('meta_user_id', '573000000302')->sole();
        $this->assertSame('573000000302', $lead->phone);
        $conversacion = MarketingConversation::where('lead_id', $lead->id)->sole();
        $this->assertSame(MarketingMessage::SENDER_HUMAN, MarketingMessage::where('conversation_id', $conversacion->id)->sole()->sender_type);

        $this->entrante('573000000302', 'wamid.RESPUESTA-CLIENTE', 'sí, quiero saber precios')->assertOk();

        $respuesta = MarketingMessage::where('meta_message_id', 'wamid.RESPUESTA-CLIENTE')->sole();
        $this->assertSame($conversacion->id, (int) $respuesta->conversation_id);
        $this->assertSame(1, MarketingLead::where('meta_user_id', '573000000302')->count());
    }

    // ── Sin duplicados y sin confundir a la máquina con una persona ─────────

    public function test_un_eco_reentregado_no_se_duplica(): void
    {
        $eco = $this->texto('wamid.ECO-DOBLE', self::CLIENTE, 'Ya te confirmo');

        // Dos entregas del mismo eco en dos POST distintos (otro cuerpo, mismo id de mensaje).
        $this->eco($eco, 'waba-1')->assertOk();
        $this->eco($eco, 'waba-2')->assertOk();

        $this->assertSame(2, MetaWebhookEvent::count());
        $this->assertSame(1, MarketingMessage::where('meta_message_id', 'wamid.ECO-DOBLE')->count());
    }

    public function test_el_eco_de_un_mensaje_de_ultron_no_se_registra_como_humano(): void
    {
        MarketingMessage::create([
            'conversation_id' => $this->conversation->id, 'direction' => MarketingMessage::DIRECTION_OUTBOUND,
            'sender_type' => MarketingMessage::SENDER_AI, 'body' => 'Hola, con gusto te cuento.',
            'meta_message_id' => 'wamid.ULTRON-1', 'status' => 'sent', 'metadata' => ['origin' => 'ultron'],
        ]);

        $this->eco($this->texto('wamid.ULTRON-1', self::CLIENTE, 'Hola, con gusto te cuento.'))->assertOk();
        // El mismo id hacia un número que no es lead tampoco crea nada.
        $this->eco($this->texto('wamid.ULTRON-1', '573000000309', 'Hola, con gusto te cuento.'))->assertOk();

        $this->assertSame(MarketingMessage::SENDER_AI, MarketingMessage::where('meta_message_id', 'wamid.ULTRON-1')->sole()->sender_type);
        $this->assertSame(0, MarketingLead::where('meta_user_id', '573000000309')->count());
        $this->assertFalse(app(UltronScope::class)->recentHumanIntervention($this->conversation, 1440));

        // Control: el eco de lo que sí escribió una persona se registra, y es el único humano.
        $this->eco($this->texto('wamid.HUMANO-1', self::CLIENTE, 'Te escribe Laura, sigo yo'))->assertOk();
        $this->assertSame('wamid.HUMANO-1', MarketingMessage::where('sender_type', MarketingMessage::SENDER_HUMAN)->sole()->meta_message_id);
        $this->assertTrue(app(UltronScope::class)->recentHumanIntervention($this->conversation, 1440));
    }

    // ── La atención humana manda: admisión, decide, commit y envío diferido ─

    public function test_en_general_la_conversacion_queda_fuera_durante_la_cortesia(): void
    {
        MarketingAgentSetting::query()->whereKey(1)->update(['human_cooldown_minutes' => 1440]);

        // Control: sin eco, un entrante de otra persona sí abre turno en General.
        $this->entrante('573000000303', 'wamid.CONTROL', 'hola, info por favor')->assertOk();
        $this->assertSame(1, MarketingAutomationEvent::count());

        $this->eco($this->texto('wamid.ECO-CORTESIA', self::CLIENTE, 'Hola, soy Laura, te ayudo yo'))->assertOk();
        $this->entrante(self::CLIENTE, 'wamid.TRAS-EL-ECO', 'ok gracias, cuánto vale?')->assertOk();

        $this->assertSame(1, MarketingAutomationEvent::count(), 'el entrante posterior al eco no abre turno');
        $entrante = MarketingMessage::where('meta_message_id', 'wamid.TRAS-EL-ECO')->sole();
        $this->assertSame($this->conversation->id, (int) $entrante->conversation_id);
        $decision = app(UltronScope::class)->admitsTurn($this->conversation->fresh(), $entrante);
        $this->assertFalse($decision->allowed);
        $this->assertSame('recent_human_intervention', $decision->reason);
    }

    /** n8n ya pensaba la respuesta y una persona contestó desde la app: ni decide ni commit la dejan salir. */
    public function test_un_turno_en_vuelo_no_sale_si_llega_un_eco_antes_del_commit(): void
    {
        $entrante = $this->entranteDirecto('wamid.EN-VUELO', 'hola, cuánto vale el mes?');
        $token = $this->decide($entrante)->assertOk()->json('decide_token');
        $this->assertIsString($token);

        $this->eco($this->texto('wamid.ECO-EN-VUELO', self::CLIENTE, 'Hola, ya te paso los precios'))->assertOk();

        $this->decide($entrante)->assertStatus(422)->assertJsonPath('reason', 'human_replied');
        $this->commit($entrante, $token)->assertOk()
            ->assertJsonPath('outcome', 'blocked')
            ->assertJsonPath('blocked_reason', 'human_replied');

        $this->assertSame(0, MarketingMessage::where('sender_type', MarketingMessage::SENDER_AI)->count());
        $this->assertSame('human_replied', data_get(MarketingAiAction::where('source_event_id', $entrante->id)->sole()->metadata, 'blocked_reason'));
    }

    /** El commit ya dejó la respuesta en el outbox y el eco llega antes de que salga: no sale. */
    public function test_un_envio_diferido_no_sale_si_llega_un_eco_antes_del_envio(): void
    {
        config()->set('meta.enabled', true);
        config()->set('meta.access_token', 'token-de-prueba');
        config()->set('meta.app_secret', 'secreto-de-prueba');
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.NO-DEBE-SALIR']]], 200)]);

        $entrante = $this->entranteDirecto('wamid.DIFERIDO', 'quiero el plan mensual');
        $accion = MarketingAiAction::create([
            'lead_id' => $this->lead->id, 'conversation_id' => $this->conversation->id, 'action_type' => 'reply',
            'status' => 'executed', 'source_type' => UltronSource::INBOUND_MESSAGE, 'source_event_id' => $entrante->id,
            'idempotency_key' => 'wamid.DIFERIDO', 'metadata' => ['origin' => 'ultron'],
        ]);
        $respuesta = MarketingMessage::create([
            'conversation_id' => $this->conversation->id, 'direction' => MarketingMessage::DIRECTION_OUTBOUND,
            'sender_type' => MarketingMessage::SENDER_AI, 'body' => 'Claro, te cuento del plan mensual.',
            'status' => WhatsappOutboxService::STATUS_QUEUED,
            'metadata' => ['outbox_deferred' => true, 'origin' => 'ultron', 'ai_action_id' => $accion->id, 'recipient' => self::CLIENTE],
        ]);

        $this->eco($this->texto('wamid.ECO-DIFERIDO', self::CLIENTE, 'Hola, te atiendo yo'))->assertOk();

        $envio = app(MarketingMessageDispatcher::class)->deliverPrepared($respuesta->id);

        $this->assertSame([false, 'human_replied'], [$envio['sent'], $envio['reason']]);
        $respuesta->refresh();
        $this->assertSame([WhatsappOutboxService::STATUS_DEAD, 'human_replied', null], [$respuesta->status, $respuesta->last_error_message, $respuesta->meta_message_id]);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com'));
    }

    // ── Una forma inesperada no rompe nada ──────────────────────────────────

    public function test_un_eco_con_forma_inesperada_se_registra_y_se_salta_sin_romper_el_job(): void
    {
        Log::spy();

        $valido = $this->texto('wamid.ECO-VALIDO', self::CLIENTE, 'Este sí');
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'waba-1', 'changes' => [
            ['field' => 'smb_message_echoes', 'value' => ['metadata' => ['phone_number_id' => self::PHONE_ID], 'message_echoes' => 'no-soy-una-lista']],
            ['field' => 'smb_message_echoes', 'value' => ['metadata' => ['phone_number_id' => self::PHONE_ID], 'message_echoes' => [
                ['from' => '15550000000', 'to' => self::CLIENTE, 'timestamp' => '1739321024', 'type' => 'text', 'text' => ['body' => 'sin id']],
                ['from' => '15550000000', 'id' => 'wamid.SIN-DESTINO', 'to_user_id' => 'CO.123', 'type' => 'text', 'text' => ['body' => 'sin to']],
                'texto-suelto',
                ['from' => '15550000000', 'to' => self::CLIENTE, 'id' => 'wamid.REVOCA', 'type' => 'revoke', 'revoke' => ['original_message_id' => 'wamid.X']],
                $valido,
            ]]],
        ]]]];

        $this->firmado($payload)->assertOk();

        $this->assertSame(MetaWebhookEvent::STATUS_PROCESSED, MetaWebhookEvent::sole()->status);
        $this->assertSame('wamid.ECO-VALIDO', MarketingMessage::sole()->meta_message_id);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (...$args) => ($args[0] ?? null) === 'meta.echo.skipped' && ($args[1]['reason'] ?? null) === 'malformed_echo')
            ->times(4);
        Log::shouldHaveReceived('info')
            ->withArgs(fn (...$args) => ($args[0] ?? null) === 'meta.echo.skipped' && ($args[1]['reason'] ?? null) === 'edit_or_revoke')
            ->once();
    }

    // ── Ayudantes ───────────────────────────────────────────────────────────

    /** Un eco de texto con la forma de la referencia oficial de Meta. */
    private function texto(string $id, string $to, string $body): array
    {
        return [
            'from' => '15550000000', 'to' => $to, 'to_user_id' => 'CO.13491208655302741918', 'id' => $id,
            'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $body],
        ];
    }

    /** El webhook `smb_message_echoes` firmado como lo firma Meta. */
    private function eco(array $eco, string $waba = 'waba-1'): TestResponse
    {
        return $this->firmado(['object' => 'whatsapp_business_account', 'entry' => [['id' => $waba, 'changes' => [['field' => 'smb_message_echoes', 'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '15550000000', 'phone_number_id' => self::PHONE_ID],
            'contacts' => [['wa_id' => ltrim((string) ($eco['to'] ?? ''), '+'), 'user_id' => 'CO.13491208655302741918']],
            'message_echoes' => [$eco],
        ]]]]]]);
    }

    /** Un entrante real de WhatsApp, firmado. */
    private function entrante(string $from, string $id, string $body): TestResponse
    {
        return $this->firmado(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'metadata' => ['phone_number_id' => self::PHONE_ID],
            'contacts' => [['profile' => ['name' => 'Prospecto'], 'wa_id' => $from]],
            'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $body]]],
        ]]]]]]);
    }

    private function firmado(array $payload): TestResponse
    {
        $raw = json_encode($payload) ?: '{}';

        return $this->call('POST', '/api/webhooks/meta', [], [], [], [
            'HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $raw, 'wsecret'),
            'CONTENT_TYPE' => 'application/json',
        ], $raw);
    }

    /** Un entrante ya guardado, como lo deja la ingesta antes de que n8n pida contexto. */
    private function entranteDirecto(string $wamid, string $body): MarketingMessage
    {
        return MarketingMessage::create([
            'conversation_id' => $this->conversation->id, 'direction' => MarketingMessage::DIRECTION_INBOUND,
            'sender_type' => MarketingMessage::SENDER_LEAD, 'body' => $body, 'meta_message_id' => $wamid, 'status' => 'received',
        ]);
    }

    private function decide(MarketingMessage $m): TestResponse
    {
        return $this->postJson('/api/internal/marketing/ai/decide', [
            'conversation_id' => $this->conversation->id, 'message_id' => $m->id,
        ], ['Authorization' => 'Bearer '.self::SECRET]);
    }

    private function commit(MarketingMessage $m, string $token): TestResponse
    {
        return $this->postJson('/api/internal/marketing/ai/commit', [
            'source_type' => 'inbound_message',
            'source_event_id' => $m->id,
            'idempotency_key' => $m->meta_message_id,
            'conversation_id' => $this->conversation->id,
            'decide_token' => $token,
            'proposal' => [
                'strategy_goal' => 'collect_data',
                'next_state' => P::GOAL_DISCOVERY,
                'intent' => SalesIntents::GENERAL_INFO,
                'reply_draft' => 'Claro, te cuento. ¿Qué te gustaría lograr?',
                'recommended_plan_id' => null,
                'main_barrier' => null,
                'next_best_action' => 'ask_discovery',
                'confidence' => 0.82,
                'tools_requested' => [],
            ],
            'critic' => ['verdict' => 'pass', 'attempt' => 1, 'score' => 0.9],
        ], ['Authorization' => 'Bearer '.self::SECRET]);
    }
}
