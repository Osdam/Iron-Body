<?php

namespace Tests\Feature\Outreach\W9;

use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Services\Marketing\MarketingMessageDispatcher;
use App\Services\Marketing\OutreachTemplateMessage;
use App\Services\Marketing\WhatsappOutboxService;
use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\OutreachStop;
use App\Services\Outreach\Run\OutreachWhatsappDestinations;
use App\Services\Outreach\Run\WhatsappC9Authorization;
use App\Services\Outreach\Run\WhatsappRetrySafety;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Outreach\Schema\OutreachConsentFixtures;
use Tests\Feature\Outreach\W9\Support\W9World;
use Tests\TestCase;

/** SQLite efímero, identidades/consentimientos sintéticos y Graph falso; ningún pago ni envío real. */
class WhatsappVerifiedDestinationsDeliveryTest extends TestCase
{
    use OutreachConsentFixtures;
    use RefreshDatabase;
    use W9World;

    private const NOW = '2026-11-17 15:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('v', 32)), 'commercial.events_enabled' => true]);
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        OutreachConsentFacts::forgetLedger();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepared(bool $grant = true, ?string $legacy = 'unknown'): array
    {
        // Planifica por el mundo ya probado, antes de habilitar el perfil.
        $p = $this->plannedWhatsappJob(self::utcAt(self::NOW));
        $member = $p['member']['member'];
        $lead = $p['member']['lead'];
        DB::table('marketing_conversations')->where('lead_id', $lead)->delete();
        DB::table('members')->where('id', $member)->update(['phone' => '3001234567']);
        DB::table('marketing_leads')->where('id', $lead)->update(['meta_user_id' => '573001234567', 'consent_status' => $legacy]);
        $request = Request::create('/ops/local/verified-destination', 'POST');
        $request->attributes->set('auth_admin', $this->threePeople()['ana']);
        (new OutreachWhatsappDestinations)->verify($request, [
            'memberId' => $member, 'leadId' => $lead, 'phoneRef' => PhoneRef::fromRaw('3001234567'),
            'clientRequestId' => (string) Str::uuid(), 'authorizationReference' => 'PRUEBA-LOCAL-IDENTIDAD',
            'evidence' => 'Identidad y titularidad comprobadas en formulario de prueba local.',
            'identityAttested' => true, 'numberOwnershipAttested' => true, 'providerIdentityAttested' => true,
        ]);
        if ($grant) {
            $this->resolveConsent($this->requestConsent([
                'subject_key' => $p['member']['key'], 'member_id' => $member,
                'phone_ref' => PhoneRef::fromRaw('3001234567'), 'created_at' => now(),
            ]), 'granted', ['created_at' => now()]);
        }
        config(['outreach.whatsapp.verified_destinations_enabled' => true, 'outreach_consents.require_confirmed_whatsapp_commercial' => true]);

        return $p;
    }

    private function injectOpenTestDoors(): void
    {
        // Solo DI de este proceso de prueba; la constante de código sigue false.
        $this->app->instance(WhatsappC9Authorization::class, new WhatsappC9Authorization(static fn (): bool => true));
        $this->app->instance(WhatsappRetrySafety::class, new WhatsappRetrySafety(static fn (): bool => true));
    }

    private function templateFor(array $p): OutreachTemplateMessage
    {
        $t = DB::table('ultron_studio_message_templates')->where('id', $p['template'])->first();
        $content = json_decode($t->content_json, true);

        return new OutreachTemplateMessage($content['metaName'], $content['language'], $content['category'], $t->content_hash,
            ['Socio', '22 de noviembre de 2026'], 'Hola Socio, tu plan vence el 22 de noviembre de 2026. Responde BAJA para no recibir más mensajes.');
    }

    private function direct(array $p): array
    {
        DB::table('outreach_jobs')->where('id', $p['job']->id)->update(['status' => 'claimed', 'claimed_at' => now(), 'status_changed_at' => now()]);
        DB::table('outreach_jobs')->where('id', $p['job']->id)->update(['status' => 'dispatching', 'status_changed_at' => now()]);

        return app(MarketingMessageDispatcher::class)->dispatchWhatsappTemplate(
            MarketingLead::query()->findOrFail($p['member']['lead']), $this->templateFor($p), $p['job']->uuid,
        );
    }

    private function assertNoContactRows(): void
    {
        $this->assertSame(0, DB::table('marketing_messages')->count());
        $this->assertSame(0, DB::table('marketing_conversations')->count());
        Http::assertNothingSent();
    }

    public function test_puerta_real_cerrada_bloquea_incluso_invocacion_directa_con_c9_y_destino_validos(): void
    {
        $p = $this->prepared();
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        $subject = $this->snap([$p['member']['key']], now()->format('Y-m-d H:i:s'), CoreProjection::selectionFor([]))->subject($p['member']['key']);
        $this->assertTrue($subject->fact('subject.has_whatsapp_identity'));
        $this->assertSame('granted', CoreProjection::consentFor($subject->policy, 'whatsapp', 'commercial'));
        $this->assertSame('sends_disabled_in_code', $this->direct($p)['reason']);
        $this->assertNoContactRows();
    }

    public function test_sombra_no_crea_hilos_aun_con_dobles_de_puerta_abierta(): void
    {
        $p = $this->prepared();
        $this->injectOpenTestDoors();
        config(['outreach.mode' => 'shadow']);
        $this->assertSame('mode_not_live', $this->direct($p)['reason']);
        $this->assertNoContactRows();
    }

    public function test_primer_envio_legitimo_y_replay_conservan_un_hilo_y_un_mensaje_sin_inventar_entrantes(): void
    {
        $p = $this->prepared();
        $this->injectOpenTestDoors();
        $result = $this->openDispatcher()->dispatch(now(), null, true);
        $this->assertSame(['started' => 1], $result['results']);
        $message = MarketingMessage::query()->sole();
        $conversation = $message->conversation;
        $this->assertSame(1, DB::table('marketing_conversations')->count());
        $this->assertNull($conversation->last_inbound_at);
        $this->assertNull($conversation->first_response_at);
        $this->assertFalse($conversation->ai_enabled);
        $this->assertSame('outbound', $message->direction);
        $this->assertTrue($message->metadata['outreach_initiated_thread']);
        $this->assertSame($p['job']->uuid, $message->correlation_id);
        $this->assertSame('unknown', MarketingLead::findOrFail($p['member']['lead'])->consent_status);
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        $replay = app(MarketingMessageDispatcher::class)->dispatchWhatsappTemplate(
            MarketingLead::findOrFail($p['member']['lead']), OutreachTemplateMessage::fromStored($message->metadata, $message->body), $p['job']->uuid,
        );
        $this->assertTrue($replay['replayed']);
        $this->assertSame($message->id, $replay['message_id']);
        $this->assertSame(1, DB::table('marketing_messages')->count());
        Http::assertSentCount(1);
    }

    public function test_sin_c9_no_hay_hilo_ni_mensaje_aunque_legacy_conceda(): void
    {
        $p = $this->prepared(false, 'granted');
        $this->injectOpenTestDoors();
        $this->assertSame('no_consent_for_purpose_channel', $this->direct($p)['reason']);
        $this->assertNoContactRows();
    }

    public static function blockers(): array
    {
        return [
            'canario retirado' => ['canary', 'canary_scope_mismatch'],
            'presupuesto cero' => ['budget', 'budget_not_reserved'],
            'Meta sin aprobar' => ['meta', 'template_not_approved_by_meta'],
            'parada global' => ['stop', 'outreach_brake_active'],
            'horario cerrado' => ['hours', 'outside_strategy_schedule'],
            'legado denegado' => ['denied', 'do_not_contact'],
            'legado ilegible' => ['garbage', 'do_not_contact'],
            'no contactar' => ['dnc', 'do_not_contact'],
        ];
    }

    #[DataProvider('blockers')]
    public function test_guardas_completas_antes_de_crear_hilo_y_antes_del_primer_outbox(string $case, string $expected): void
    {
        $p = $this->prepared();
        $this->injectOpenTestDoors();
        match ($case) {
            'canary' => DB::table('ultron_studio_canary_numbers')->update(['status' => 'revoked', 'status_changed_at' => now()]),
            'budget' => config(['outreach.whatsapp.daily_budget_usd' => '0']),
            'meta' => $this->metaCheck($p['template'], ['status' => 'REJECTED', 'checked_at' => now()]),
            'stop' => app(OutreachStop::class)->stopAll('Parada de prueba local', null),
            'hours' => config(['outreach.own_hours' => '16:00-17:00']),
            'denied', 'garbage' => DB::table('marketing_leads')->where('id', $p['member']['lead'])->update(['consent_status' => $case]),
            'dnc' => DB::table('marketing_leads')->where('id', $p['member']['lead'])->update(['do_not_contact' => true]),
        };
        $this->assertSame($expected, $this->direct($p)['reason']);
        $this->assertNoContactRows();
    }

    public function test_fallo_al_registrar_el_saliente_revierte_tambien_el_hilo(): void
    {
        $p = $this->prepared();
        $this->injectOpenTestDoors();
        $original = MarketingMessage::getEventDispatcher();
        $isolated = clone $original;
        $isolated->listen('eloquent.creating: '.MarketingMessage::class, static function (): void {
            throw new RuntimeException('Fallo local al insertar mensaje');
        });
        MarketingMessage::setEventDispatcher($isolated);
        try {
            $this->assertSame(['failed' => 1], $this->openDispatcher()->dispatch(now(), null, true)['results']);
        } finally {
            MarketingMessage::setEventDispatcher($original);
        }
        $this->assertNoContactRows();
    }

    public function test_edad_desconocida_despues_de_verificar_bloquea_sin_crear_hilo(): void
    {
        $p = $this->prepared();
        $this->injectOpenTestDoors();
        DB::table('members')->where('id', $p['member']['member'])->update(['birth_date' => null]);
        DB::table('users')->where('id', $p['member']['user'])->update(['birth_date' => null]);
        $this->assertSame('adult_identity_required', $this->direct($p)['reason']);
        $this->assertNoContactRows();
    }

    public function test_n1_cuenta_otro_contacto_real_y_no_confunde_la_reserva_propia(): void
    {
        $p = $this->prepared();
        $this->injectOpenTestDoors();
        $otherLead = $this->lead(['member_id' => $p['member']['member'], 'phone' => '3005559090']);
        $otherConversation = $this->conversation($otherLead);
        $this->aiMessage($otherConversation, now()->format('Y-m-d H:i:s'));
        $this->assertSame('daily_contact_limit', $this->direct($p)['reason']);
        $this->assertSame(1, DB::table('marketing_messages')->count());
        $this->assertSame(1, DB::table('marketing_conversations')->count());
        Http::assertNothingSent();
    }

    public function test_primer_outbox_relee_c9_si_se_retira_justo_despues_de_registrar_el_saliente(): void
    {
        $p = $this->prepared();
        $this->injectOpenTestDoors();
        $original = MarketingMessage::getEventDispatcher();
        $isolated = clone $original;
        $isolated->listen('eloquent.created: '.MarketingMessage::class, function () use ($p): void {
            $this->revokeConsent(['member_id' => $p['member']['member'], 'phone_ref' => PhoneRef::fromRaw('3001234567'), 'created_at' => now()]);
        });
        MarketingMessage::setEventDispatcher($isolated);
        try {
            $result = $this->openDispatcher()->dispatch(now(), null, true);
        } finally {
            MarketingMessage::setEventDispatcher($original);
        }
        $this->assertSame(['failed' => 1], $result['results']);
        $message = MarketingMessage::query()->sole();
        $this->assertSame('dead', $message->status);
        $this->assertSame('no_consent_for_purpose_channel', $message->last_error_message);
        $this->assertNull($message->conversation->last_inbound_at);
        $this->assertNull($message->conversation->first_response_at);
        Http::assertNothingSent();
    }

    public function test_meta_desconfigurado_no_crea_hilo_nuevo_de_simulacro(): void
    {
        $p = $this->prepared();
        $this->injectOpenTestDoors();
        config(['meta.enabled' => false]);
        $this->assertSame('meta_disabled_or_unconfigured', $this->direct($p)['reason']);
        $this->assertNoContactRows();
    }

    public function test_reintento_con_c9_vigente_acepta_ausencia_legada_y_no_duplica_meta_aceptado(): void
    {
        $p = $this->prepared();
        $this->injectOpenTestDoors();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Rate limit', 'code' => 130429]], 429)
            ->push(['messages' => [['id' => 'wamid.VERIFIED_RETRY']]], 200)]);
        $this->assertSame(['started' => 1], $this->openDispatcher()->dispatch(now(), null, true)['results']);
        $message = MarketingMessage::query()->sole();
        $this->assertSame(1, $message->send_attempts);
        Carbon::setTestNow(now()->addMinutes(2));
        $this->assertTrue(app(WhatsappOutboxService::class)->deliver($message->fresh(), '573001234567')['sent']);
        $this->assertTrue(app(WhatsappOutboxService::class)->deliver($message->fresh(), '573001234567')['sent']);
        $this->assertSame('unknown', MarketingLead::findOrFail($p['member']['lead'])->consent_status);
        $this->assertSame(1, DB::table('marketing_messages')->count());
        $this->assertNull($message->conversation->fresh()->first_response_at);
        Http::assertSentCount(2);
    }

    public function test_revocacion_c9_posterior_al_primer_intento_frena_reintento(): void
    {
        $p = $this->prepared();
        $this->injectOpenTestDoors();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Rate limit', 'code' => 130429]], 429)]);
        $this->assertSame(['started' => 1], $this->openDispatcher()->dispatch(now(), null, true)['results']);
        $message = MarketingMessage::query()->sole();
        $this->revokeConsent(['member_id' => $p['member']['member'], 'phone_ref' => PhoneRef::fromRaw('3001234567'), 'created_at' => now()]);
        Carbon::setTestNow(now()->addMinutes(2));
        $result = app(WhatsappOutboxService::class)->deliver($message->fresh(), '573001234567');
        $this->assertFalse($result['sent']);
        $this->assertSame('no_consent_for_purpose_channel', $result['reason']);
        $this->assertSame('dead', $message->fresh()->status);
        $this->assertSame(1, DB::table('marketing_messages')->count());
        Http::assertSentCount(1);
    }
}
