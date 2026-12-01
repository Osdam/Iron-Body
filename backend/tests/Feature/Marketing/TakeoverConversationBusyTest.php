<?php

namespace Tests\Feature\Marketing;

use App\Models\Admin;
use App\Models\MarketingAgentAction;
use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Services\Marketing\ConversationBusyException;
use App\Services\Marketing\MarketingManualTakeoverService;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * El relevo con la conversación ocupada (A.3).
 *
 * Tomar el relevo exige el cerrojo `marketing:conversation:{id}`, el de la ingesta y el commit de ULTRON. Si otro
 * proceso lo tiene y no llega a tiempo, ninguna de las tres rutas que relevan responde 500: las tres dan 409
 * `conversation_busy` con un mensaje claro, y no queda nada a medias. Cuando el cerrojo se libera, la misma petición
 * funciona. La espera de producción (15 s) se acorta a 0 s solo aquí, inyectándola en el servicio.
 */
class TakeoverConversationBusyTest extends TestCase
{
    use RefreshDatabase;

    private MarketingConversation $conversation;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('meta.enabled', false);
        config()->set('marketing.ai.driver', 'fake');
        Http::fake();
        $this->app->instance(MarketingManualTakeoverService::class, new MarketingManualTakeoverService(lockWaitSeconds: 0));

        $admin = Admin::create(['name' => 'Asesora', 'email' => 'relevo-ocupado@ironbody.test', 'password' => 'x',
            'role' => Admin::ROLE_SUPER_ADMIN, 'status' => 'active']);
        $this->headers = $this->actingAsAdmin($admin);
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => '3000000101',
            'name' => 'Prospecto', 'status' => MarketingLead::STATUS_NEW]);
        $this->conversation = MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp',
            'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false]);
    }

    public function test_la_espera_de_produccion_no_cambia(): void
    {
        $this->assertSame(15, MarketingManualTakeoverService::LOCK_WAIT_SECONDS);
    }

    /** Ruta 1: «Pausar IA» del Inbox. */
    public function test_el_relevo_del_inbox_con_la_conversacion_ocupada_es_un_409_sin_efectos(): void
    {
        $relevar = fn (): TestResponse => $this->postJson($this->inbox('/takeover'), ['reason' => 'me encargo yo'], $this->headers);

        $this->conCerrojoRetenido(function () use ($relevar): void {
            $this->assertOcupada($relevar());
        });
        $this->assertSinRelevo();

        $relevar()->assertOk()->assertJsonPath('human_takeover', true);
        $this->assertTrue((bool) $this->conversation->fresh()->human_takeover, 'con el cerrojo libre, el relevo se hace');
    }

    /**
     * Ruta 2: la respuesta manual con «pausar la IA». La pausa va ANTES de registrar nada: con la conversación
     * ocupada, el mensaje de la persona no se registra ni se envía (ni a medias), y el Inbox lo dice con un 409.
     */
    public function test_la_respuesta_manual_con_pausa_y_la_conversacion_ocupada_no_registra_nada(): void
    {
        $responder = fn (bool $pausa): TestResponse => $this->postJson($this->inbox('/messages'),
            ['body' => 'Hola, te atiendo yo.', 'pause_ai' => $pausa], $this->headers);

        $this->conCerrojoRetenido(function () use ($responder): void {
            $this->assertOcupada($responder(true));
            $this->assertSame(0, MarketingMessage::query()->where('direction', 'outbound')->count(), 'ni registrado ni enviado');
            $this->assertSinRelevo();

            // Sin pausa no hace falta el cerrojo: la respuesta de la persona sale como siempre.
            $responder(false)->assertOk()->assertJsonPath('ok', true);
            $this->assertSame(1, MarketingMessage::query()->where('direction', 'outbound')->where('sender_type', 'human')->count());
        });
        $this->assertSinRelevo();

        $responder(true)->assertOk()->assertJsonPath('ai_paused', true);
        $this->assertTrue((bool) $this->conversation->fresh()->human_takeover);
        $this->assertSame(2, MarketingMessage::query()->where('direction', 'outbound')->count());
    }

    /** Ruta 3: ejecutar la sugerencia «pausar la IA» del agente. La acción no se marca fallida: sigue ejecutable. */
    public function test_la_accion_pausar_ia_con_la_conversacion_ocupada_sigue_ejecutable(): void
    {
        $accion = MarketingAgentAction::create([
            'marketing_lead_id' => $this->conversation->lead_id, 'marketing_conversation_id' => $this->conversation->id,
            'suggested_by' => 'ai', 'action_type' => MarketingAgentAction::TYPE_PAUSE_AI, 'status' => 'suggested',
            'priority' => 'normal', 'title' => 'Pausar la IA', 'payload' => ['reason' => 'tema sensible'],
        ]);
        $ejecutar = fn (): TestResponse => $this->postJson('/api/admin/marketing/agent-actions/'.$accion->id.'/execute', [], $this->headers);

        $this->conCerrojoRetenido(function () use ($ejecutar): void {
            $this->assertOcupada($ejecutar());
        });
        $this->assertSame('suggested', $accion->fresh()->status, 'no se marca fallida por algo pasajero');
        $this->assertSinRelevo();

        $ejecutar()->assertOk()->assertJsonPath('data.status', 'executed');
        $this->assertFalse((bool) $this->conversation->fresh()->ai_enabled);
    }

    private function inbox(string $ruta): string
    {
        return '/api/admin/marketing/inbox/conversations/'.$this->conversation->id.$ruta;
    }

    /** Otro proceso tiene el cerrojo de la conversación (como un commit de ULTRON en curso) mientras corre `$fn`. */
    private function conCerrojoRetenido(callable $fn): void
    {
        $cerrojo = Cache::lock('marketing:conversation:'.$this->conversation->id, 60);
        $this->assertInstanceOf(Lock::class, $cerrojo);
        $this->assertTrue($cerrojo->get(), 'la prueba retiene el cerrojo');
        try {
            $fn();
        } finally {
            $cerrojo->release();
        }
    }

    private function assertOcupada(TestResponse $r): void
    {
        $r->assertStatus(409)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', ConversationBusyException::CODE)
            ->assertJsonPath('message', 'La conversación tiene un turno en curso; inténtalo de nuevo en unos segundos.');
        $this->assertSame(['ok', 'code', 'message'], array_keys($r->json()), 'sin internals');
    }

    private function assertSinRelevo(): void
    {
        $c = $this->conversation->fresh();
        $this->assertSame([false, true], [(bool) $c->human_takeover, (bool) $c->ai_enabled], 'el relevo no se escribió');
        $this->assertSame(0, MarketingAiAction::query()->where('action_type', 'human_takeover')->count(), 'ni su constancia');
    }
}
