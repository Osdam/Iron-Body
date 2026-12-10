<?php

namespace Tests\Feature\Outreach\W9;

use App\Jobs\ProcessMetaWebhookEvent;
use App\Models\AuditLog;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\MetaWebhookEvent;
use App\Services\Marketing\MarketingMessageDispatcher;
use App\Services\Marketing\OutreachTemplateMessage;
use App\Services\Marketing\WhatsappOutboxService;
use App\Services\Meta\MetaLeadService;
use App\Services\Meta\MetaMessagingService;
use App\Services\Meta\MetaWebhookService;
use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Facts\WhatsappSignals;
use App\Services\Outreach\Run\OutreachException;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\OutreachWhatsappProviderIdentities;
use App\Services\Outreach\Run\WhatsappC9Authorization;
use App\Services\Outreach\Run\WhatsappRetrySafety;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Outreach\Schema\OutreachConsentFixtures;
use Tests\Feature\Outreach\W9\Support\W9World;
use Tests\TestCase;

/** Datos y Graph sintéticos. El webhook se ingresa con firma real de prueba. Gate de producción permanece false. */
class WhatsappFirstContactProviderIdentityTest extends TestCase
{
    use OutreachConsentFixtures;
    use RefreshDatabase;
    use W9World;

    private const NOW = '2026-11-17 15:00:00';

    private const PHONE = '573001234567';

    private const USER_ID = 'CO.SyntheticFirstContact123';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('p', 32)), 'commercial.events_enabled' => true,
            'meta.whatsapp_business_account_id' => '123456789', 'meta.whatsapp_phone_number_id' => '1098765',
            'meta.webhook_secret' => 'synthetic-provider-signature', 'marketing.inbound.auto_analyze' => false,
            'outreach.whatsapp.contact_preparation_enabled' => false, 'outreach.whatsapp.verified_destinations_enabled' => false,
            'outreach_consents.require_confirmed_whatsapp_commercial' => false]);
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        Http::preventStrayRequests();
        Queue::fake();
        $this->threePeople();
    }

    protected function tearDown(): void
    {
        OutreachConsentFacts::forgetLedger();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_graph_devuelve_solo_el_wa_id_observado_y_no_lo_inventa_si_falta(): void
    {
        $this->metaOn();
        config(['outreach.whatsapp.contact_preparation_enabled' => true]);
        $this->graph(['input' => self::PHONE, 'wa_id' => self::PHONE]);
        $result = app(MetaMessagingService::class)->sendWhatsappTemplate(self::PHONE, 'synthetic_template', 'es', [], true);
        $this->assertSame([['input' => self::PHONE, 'wa_id' => self::PHONE]], $result['provider_contacts']);
        $this->graph(null);
        $result = app(MetaMessagingService::class)->sendWhatsappTemplate(self::PHONE, 'synthetic_template', 'es', [], true);
        $this->assertSame([], $result['provider_contacts']);
        $metadata = app(OutreachWhatsappProviderIdentities::class)->acknowledgementMetadata(self::PHONE, $result);
        $this->assertSame('not_observed', $metadata['state']);
        $this->graph(['input' => self::PHONE, 'wa_id' => self::PHONE]);
        $legacy = app(MetaMessagingService::class)->sendWhatsappTemplate(self::PHONE, 'synthetic_template', 'es');
        $this->assertArrayNotHasKey('provider_contacts', $legacy, 'La captura es opt-in del outbox H9, no de otras plantillas.');
    }

    public function test_primera_plantilla_a_telefono_y_ack_vinculan_sin_inventar_conversacion_previa(): void
    {
        $prepared = $this->outboundPrepared();
        $this->graph(['input' => self::PHONE, 'wa_id' => self::PHONE]);
        $this->assertSame(['started' => 1], $this->openDispatcher()->dispatch(now(), null, true)['results']);
        $message = MarketingMessage::query()->sole();
        $lead = MarketingLead::findOrFail($prepared['member']['lead']);
        $this->assertSame(self::PHONE, $lead->meta_user_id);
        $this->assertSame('unknown', $lead->consent_status);
        $this->assertSame('bound', data_get($message->metadata, OutreachWhatsappProviderIdentities::META.'.state'));
        $this->assertSame(1, DB::table(OutreachWhatsappProviderIdentities::TABLE)->count());
        $this->assertSame(1, $this->providerAudits());
        $this->assertNull($message->conversation->last_inbound_at);
        $this->assertNull($message->conversation->first_response_at);
        $this->assertSame(0, MarketingMessage::query()->where('direction', 'inbound')->count());
        Http::assertSent(fn ($request) => $request['to'] === self::PHONE && $request['type'] === 'template');
        Http::assertSentCount(1);
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
    }

    public function test_ack_binding_fallido_se_repara_sin_repetir_graph_ni_perder_aceptacion(): void
    {
        $prepared = $this->outboundPrepared();
        $this->graph(['input' => self::PHONE, 'wa_id' => self::PHONE]);
        $binder = new class extends OutreachWhatsappProviderIdentities
        {
            private bool $failed = false;

            public function reconcileAcknowledgement(MarketingMessage $message): void
            {
                if (! $this->failed) {
                    $this->failed = true;
                    throw new RuntimeException('synthetic reconciliation failure');
                }
                parent::reconcileAcknowledgement($message);
            }
        };
        $this->app->instance(OutreachWhatsappProviderIdentities::class, $binder);
        $this->assertSame(['started' => 1], $this->openDispatcher()->dispatch(now(), null, true)['results']);
        $message = MarketingMessage::query()->sole();
        $this->assertSame('sent', $message->status);
        $this->assertNotNull($message->meta_message_id);
        $this->assertSame('pending', data_get($message->metadata, OutreachWhatsappProviderIdentities::META.'.state'));
        $this->assertNotEmpty(data_get($message->metadata, OutreachWhatsappProviderIdentities::META.'.observation_encrypted'));
        $this->assertNull(MarketingLead::findOrFail($prepared['member']['lead'])->meta_user_id);
        $outbox = app(WhatsappOutboxService::class);
        $this->assertTrue($outbox->deliver($message->fresh(), self::PHONE)['sent']);
        $this->assertTrue($outbox->deliver($message->fresh(), self::PHONE)['sent']);
        $this->assertSame(self::PHONE, MarketingLead::findOrFail($prepared['member']['lead'])->meta_user_id);
        $this->assertSame(1, MarketingMessage::query()->count());
        $this->assertSame(1, DB::table(OutreachWhatsappProviderIdentities::TABLE)->count());
        $this->assertSame(1, $this->providerAudits());
        Http::assertSentCount(1);
    }

    public function test_baja_de_alias_ya_observado_se_procesa_con_preparacion_apagada_y_no_revive_al_habilitar(): void
    {
        $fixture = $this->inboundPrepared();
        $first = $this->signedEvent($this->payload(self::PHONE, self::USER_ID));
        app(MetaLeadService::class)->resolveAuthenticatedWhatsapp($first, $this->parsed($first));
        $aliases = DB::table(OutreachWhatsappProviderIdentities::TABLE)->count();
        $audits = $this->providerAudits();
        config(['outreach.whatsapp.contact_preparation_enabled' => false]);
        $event = $this->signedEvent($this->payload(null, self::USER_ID, 'BAJA', 'wamid.SYNTHETIC-OFF-BAJA'));
        $this->app->call([new ProcessMetaWebhookEvent($event->id), 'handle']);
        $this->app->call([new ProcessMetaWebhookEvent($event->id), 'handle']);

        $this->assertSame('processed', $event->fresh()->status);
        $message = MarketingMessage::query()->sole();
        $this->assertSame('BAJA', $message->body);
        $this->assertSame($fixture['lead'], $message->conversation->lead_id);
        $this->assertSame(1, DB::table('marketing_leads')->count());
        $this->assertSame($aliases, DB::table(OutreachWhatsappProviderIdentities::TABLE)->count());
        $this->assertSame($audits, $this->providerAudits(), 'El backout no adjunta identidades nuevas.');
        $this->assertSame(1, DB::table('outreach_consents')->where('kind', 'revoked')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('entity', 'whatsapp_signed_opt_out')->count());
        config(['outreach.whatsapp.contact_preparation_enabled' => true, 'outreach.whatsapp.verified_destinations_enabled' => true]);
        $subject = $this->snap(['m:'.$fixture['member']], now()->format('Y-m-d H:i:s'), CoreProjection::selectionFor([]))->subject('m:'.$fixture['member']);
        $this->assertSame('denied', CoreProjection::consentFor($subject->policy, 'whatsapp', 'commercial'));
        $this->assertTrue(app(WhatsappSignals::class)->everPossiblyOptedOut([$fixture['lead']]));
        Http::assertNothingSent();
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
    }

    public function test_primera_baja_aun_sin_alias_en_backout_queda_pendiente_durable_y_no_processed(): void
    {
        $this->inboundPrepared();
        config(['outreach.whatsapp.contact_preparation_enabled' => false]);
        $event = $this->signedEvent($this->payload(self::PHONE, self::USER_ID, 'BAJA'));
        $this->assertQuarantined(fn () => $this->app->call([new ProcessMetaWebhookEvent($event->id), 'handle']));
        $this->assertSame('failed', $event->fresh()->status);
        $this->assertNotEmpty($event->fresh()->payload);
        $this->assertSame(1, DB::table('marketing_leads')->count());
        $this->assertSame(0, DB::table(OutreachWhatsappProviderIdentities::TABLE)->count());
        $this->assertSame(0, MarketingMessage::query()->count());
        Http::assertNothingSent();
    }

    public function test_baja_firmada_antes_del_ack_reutiliza_contacto_y_conserva_negativas(): void
    {
        $fixture = $this->inboundPrepared();
        DB::table('marketing_leads')->where('id', $fixture['lead'])->update(['do_not_contact' => true, 'consent_status' => 'denied']);
        $this->revokeConsent(['member_id' => $fixture['member'], 'phone_ref' => PhoneRef::fromRaw(self::PHONE), 'created_at' => now()]);
        $event = $this->signedEvent($this->payload(self::PHONE, self::USER_ID, 'BAJA'));
        $this->app->call([new ProcessMetaWebhookEvent($event->id), 'handle']);

        $this->assertSame(1, DB::table('marketing_leads')->count());
        $lead = MarketingLead::findOrFail($fixture['lead']);
        $this->assertSame(self::PHONE, $lead->meta_user_id);
        $this->assertTrue($lead->do_not_contact);
        $this->assertSame('denied', $lead->consent_status);
        $message = MarketingMessage::query()->sole();
        $this->assertSame('BAJA', $message->body);
        $this->assertSame('inbound', $message->direction);
        $this->assertSame($fixture['lead'], $message->conversation->lead_id);
        $this->assertTrue(app(WhatsappSignals::class)->everPossiblyOptedOut([$fixture['lead']]));
        $this->assertSame(2, DB::table(OutreachWhatsappProviderIdentities::TABLE)->count());
        $this->assertSame(1, $this->providerAudits());
        Http::assertNothingSent();
    }

    public function test_fallo_real_de_auditoria_deshace_binding_pero_conserva_ack_cifrado_para_reparar(): void
    {
        $prepared = $this->outboundPrepared();
        $this->graph(['input' => self::PHONE, 'wa_id' => self::PHONE]);
        $dispatcher = AuditLog::getEventDispatcher();
        $isolated = clone $dispatcher;
        $isolated->listen('eloquent.creating: '.AuditLog::class, static function (AuditLog $audit): void {
            if ($audit->entity === 'whatsapp_provider_identity') {
                throw new RuntimeException('synthetic provider audit failure');
            }
        });
        AuditLog::setEventDispatcher($isolated);
        try {
            $this->assertSame(['started' => 1], $this->openDispatcher()->dispatch(now(), null, true)['results']);
        } finally {
            AuditLog::setEventDispatcher($dispatcher);
        }
        $message = MarketingMessage::query()->sole();
        $this->assertSame('sent', $message->status);
        $this->assertSame('pending', data_get($message->metadata, OutreachWhatsappProviderIdentities::META.'.state'));
        $this->assertNull(MarketingLead::findOrFail($prepared['member']['lead'])->meta_user_id);
        $this->assertSame(0, DB::table(OutreachWhatsappProviderIdentities::TABLE)->count());
        $this->assertSame(0, $this->providerAudits());
        $this->assertTrue(app(WhatsappOutboxService::class)->deliver($message->fresh(), self::PHONE)['sent']);
        $this->assertSame(1, DB::table(OutreachWhatsappProviderIdentities::TABLE)->count());
        $this->assertSame(1, $this->providerAudits());
        Http::assertSentCount(1);
    }

    public function test_ack_en_conflicto_con_otro_socio_conserva_entrega_sin_sobrescribir_ni_reenviar(): void
    {
        $prepared = $this->outboundPrepared();
        $other = $this->lead(['phone' => '3005550999', 'meta_user_id' => self::PHONE]);
        $this->graph(['input' => self::PHONE, 'wa_id' => self::PHONE]);
        $this->assertSame(['started' => 1], $this->openDispatcher()->dispatch(now(), null, true)['results']);
        $message = MarketingMessage::query()->sole();
        $this->assertSame('sent', $message->status);
        $this->assertSame('pending', data_get($message->metadata, OutreachWhatsappProviderIdentities::META.'.state'));
        $this->assertTrue(app(WhatsappOutboxService::class)->deliver($message->fresh(), self::PHONE)['sent']);
        $this->assertNull(MarketingLead::findOrFail($prepared['member']['lead'])->meta_user_id);
        $this->assertSame(self::PHONE, MarketingLead::findOrFail($other)->meta_user_id);
        $this->assertSame(0, DB::table(OutreachWhatsappProviderIdentities::TABLE)->count());
        $this->assertSame(0, $this->providerAudits());
        $this->assertSame(1, MarketingMessage::query()->count());
        Http::assertSentCount(1);
    }

    public function test_contexto_de_mensaje_h9_aceptado_permite_aprender_alias_opaco_sin_adivinar_telefono(): void
    {
        $prepared = $this->outboundPrepared();
        $this->graph(null);
        $this->assertSame(['started' => 1], $this->openDispatcher()->dispatch(now(), null, true)['results']);
        $outbound = MarketingMessage::query()->sole();
        $payload = $this->payload(null, self::USER_ID);
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['context'] = ['id' => $outbound->meta_message_id];
        config(['meta.webhook_secret' => 'synthetic-provider-signature']);
        $event = $this->signedEvent($payload);
        $lead = app(MetaLeadService::class)->resolveAuthenticatedWhatsapp($event, $this->parsed($event));
        $this->assertSame($prepared['member']['lead'], $lead->id);
        $this->assertSame(self::USER_ID, $lead->meta_user_id);
        $this->assertSame(1, DB::table(OutreachWhatsappProviderIdentities::TABLE)->count());
        $this->assertSame(1, $this->providerAudits());
        config(['outreach.whatsapp.verified_destinations_enabled' => true]);
        $subject = $this->snap(['m:'.$prepared['member']['member']], now()->format('Y-m-d H:i:s'), CoreProjection::selectionFor([]))->subject('m:'.$prepared['member']['member']);
        $this->assertTrue($subject->fact('subject.has_whatsapp_identity'), 'El ID opaco solo se reconoce por el alias autenticado.');
        Http::assertSentCount(1);
    }

    public function test_baja_autentica_ambigua_sin_identidad_en_ack_retiene_destino_y_bloquea_otro_envio_futuro(): void
    {
        $prepared = $this->outboundPrepared();
        $this->graph(null);
        $this->assertSame(['started' => 1], $this->openDispatcher()->dispatch(now(), null, true)['results']);
        $outbound = MarketingMessage::query()->sole();
        $this->assertSame('not_observed', data_get($outbound->metadata, OutreachWhatsappProviderIdentities::META.'.state'));
        $otherMember = $this->socio([], ['phone' => '573005550999'])['member'];
        $otherLead = $this->lead(['member_id' => $otherMember, 'phone' => '573005550999', 'meta_user_id' => self::USER_ID]);
        $otherMemberBefore = (array) DB::table('members')->find($otherMember);
        $otherLeadBefore = (array) DB::table('marketing_leads')->find($otherLead);
        $consentsBefore = DB::table('outreach_consents')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        config(['meta.webhook_secret' => 'synthetic-provider-signature']);
        $payload = $this->payload(self::PHONE, self::USER_ID, 'BAJA');
        $event = $this->signedEvent($payload);
        $this->assertQuarantined(fn () => $this->app->call([new ProcessMetaWebhookEvent($event->id), 'handle']));
        $heldAt = DB::table(WhatsappDestination::TABLE)->value('revoked_at');
        $this->assertNotNull($heldAt);
        $this->assertSame('failed', $event->fresh()->status);
        $this->assertSame($payload, $event->fresh()->payload);
        $audit = DB::table('audit_logs')->where('entity', 'whatsapp_destination_identity_hold')->sole();
        $this->assertNull($audit->actor_id);
        $this->assertSame('system', $audit->actor_role);
        $this->assertSame($otherMemberBefore, (array) DB::table('members')->find($otherMember));
        $this->assertSame($otherLeadBefore, (array) DB::table('marketing_leads')->find($otherLead));
        $this->assertSame($consentsBefore, DB::table('outreach_consents')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), 'La cuarentena no inventa una retirada ni otro permiso C9.');
        $this->assertNull(MarketingLead::findOrFail($prepared['member']['lead'])->meta_user_id);
        $this->assertSame(0, DB::table(OutreachWhatsappProviderIdentities::TABLE)->count());
        $this->assertSame(1, MarketingMessage::query()->count(), 'El evento ambiguo no se atribuye a ninguna conversación.');
        $this->assertQuarantined(fn () => $this->app->call([new ProcessMetaWebhookEvent($event->id), 'handle']));
        $this->assertSame($heldAt, DB::table(WhatsappDestination::TABLE)->value('revoked_at'));
        $this->assertSame(1, DB::table('audit_logs')->where('entity', 'whatsapp_destination_identity_hold')->count());

        // Otro trabajo válido, una semana después: la retención persiste más
        // allá de N1 o del vencimiento del primer trabajo, sin otro POST Graph.
        Carbon::setTestNow(now()->addDays(8));
        $subjectKey = 'm:'.$prepared['member']['member'];
        $subject = $this->snap([$subjectKey], now()->format('Y-m-d H:i:s'), CoreProjection::selectionFor([]))->subject($subjectKey);
        $this->assertFalse($subject->fact('subject.has_whatsapp_identity'));
        DB::table('outreach_enrollments')->where('id', $prepared['job']->enrollment_id)
            ->update(['status' => 'expired', 'ended_at' => now(), 'status_changed_at' => now()]);
        $enrollment = $this->insertEnrollment($prepared['live'], ['mode' => 'live', 'subject_key' => $subjectKey,
            'subject_ref' => $prepared['job']->subject_ref, 'member_id' => $prepared['member']['member'],
            'cycle_key' => 'held-future:'.Str::uuid(), 'enrolled_at' => now(), 'window_ends_at' => now()->addDays(2)]);
        $job = $this->insertJob($enrollment, ['channel' => 'whatsapp_template', 'medium' => $prepared['job']->medium,
            'template_version_id' => $prepared['job']->template_version_id, 'template_hash' => $prepared['job']->template_hash,
            'phone_ref' => PhoneRef::fromRaw(self::PHONE), 'not_before' => now(), 'expires_at' => now()->addDay(),
            'budget_day' => now('America/Bogota')->format('Y-m-d'), 'reserved_units' => 1, 'reserved_micros' => 50000]);
        DB::table('outreach_jobs')->where('id', $job)->update(['status' => 'claimed', 'claimed_at' => now(), 'status_changed_at' => now()]);
        DB::table('outreach_jobs')->where('id', $job)->update(['status' => 'dispatching', 'status_changed_at' => now()]);
        $result = app(MarketingMessageDispatcher::class)->dispatchWhatsappTemplate(MarketingLead::findOrFail($prepared['member']['lead']),
            OutreachTemplateMessage::fromStored($outbound->metadata, $outbound->body), DB::table('outreach_jobs')->where('id', $job)->value('uuid'));
        $this->assertFalse($result['sent']);
        $this->assertSame('whatsapp_identity_changed', $result['reason']);
        Http::assertSentCount(1);
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
    }

    public function test_alias_opaco_observado_con_telefono_resuelve_otra_respuesta_sin_telefono(): void
    {
        $fixture = $this->inboundPrepared();
        $first = $this->signedEvent($this->payload(self::PHONE, self::USER_ID));
        $resolver = app(MetaLeadService::class);
        $lead = $resolver->resolveAuthenticatedWhatsapp($first, $this->parsed($first));
        $this->assertSame($fixture['lead'], $lead->id);
        $second = $this->signedEvent($this->payload(null, self::USER_ID, 'BAJA', 'wamid.SYNTHETIC-SECOND'));
        $again = $resolver->resolveAuthenticatedWhatsapp($second, $this->parsed($second));
        $this->assertSame($fixture['lead'], $again->id);
        $this->assertSame(self::PHONE, $again->meta_user_id, 'El alias no sobrescribe el wa_id existente.');
        $row = DB::table(OutreachWhatsappProviderIdentities::TABLE)->where('provider_kind', 'user_id')->sole();
        $this->assertSame(self::USER_ID, Crypt::decryptString($row->provider_id_encrypted));
        $this->assertSame(1, $this->providerAudits());
        $this->assertSame(1, DB::table('marketing_leads')->count());
        Http::assertNothingSent();
    }

    public function test_registro_revocado_y_bandera_cerrada_quarantinan_en_vez_de_crear_otro_contacto(): void
    {
        $fixture = $this->inboundPrepared();
        $event = $this->signedEvent($this->payload(self::PHONE, self::USER_ID));
        config(['outreach.whatsapp.contact_preparation_enabled' => false]);
        $this->assertQuarantined(fn () => app(MetaLeadService::class)->resolveAuthenticatedWhatsapp($event, $this->parsed($event)));
        $this->assertQuarantined(fn () => app(MetaLeadService::class)->resolveLead('whatsapp', self::PHONE));
        config(['outreach.whatsapp.contact_preparation_enabled' => true]);
        DB::table(WhatsappDestination::TABLE)->where('id', $fixture['destination'])->update(['revoked_at' => now()]);
        $this->assertQuarantined(fn () => app(MetaLeadService::class)->resolveAuthenticatedWhatsapp($event, $this->parsed($event)));
        $this->assertSame(1, DB::table('marketing_leads')->count());
        $this->assertSame(0, DB::table(OutreachWhatsappProviderIdentities::TABLE)->count());
    }

    public function test_firma_invalida_y_payload_o_scope_falsificados_no_asocian(): void
    {
        $this->inboundPrepared();
        $payload = $this->payload(self::PHONE, self::USER_ID);
        $this->signedEvent($payload, false);
        $this->assertSame(0, MetaWebhookEvent::query()->count());
        $event = $this->signedEvent($payload);
        $parsed = $this->parsed($event);
        $parsed['message_id'] = 'wamid.FORGED';
        $this->assertQuarantined(fn () => app(MetaLeadService::class)->resolveAuthenticatedWhatsapp($event, $parsed));
        $parsed = $this->parsed($event);
        $parsed['phone_number_id'] = '999999';
        $this->assertQuarantined(fn () => app(MetaLeadService::class)->resolveAuthenticatedWhatsapp($event, $parsed));
        $foreign = $payload;
        $foreign['entry'][0]['id'] = '987654321';
        $wrongWaba = $this->signedEvent($foreign);
        $this->assertQuarantined(fn () => app(MetaLeadService::class)->resolveAuthenticatedWhatsapp($wrongWaba, $this->parsed($wrongWaba)));
        $this->assertSame(0, DB::table(OutreachWhatsappProviderIdentities::TABLE)->count());
        $this->assertSame(0, $this->providerAudits());
        $this->assertNull(DB::table(WhatsappDestination::TABLE)->value('revoked_at'));
        $this->assertSame(0, DB::table('audit_logs')->where('entity', 'whatsapp_destination_identity_hold')->count());
    }

    public function test_conflicto_con_otro_provider_id_no_sobrescribe_ni_fabrica_otro_lead(): void
    {
        $fixture = $this->inboundPrepared();
        $other = $this->lead(['phone' => '3005550999', 'meta_user_id' => self::USER_ID]);
        $event = $this->signedEvent($this->payload(self::PHONE, self::USER_ID));
        $this->assertQuarantined(fn () => app(MetaLeadService::class)->resolveAuthenticatedWhatsapp($event, $this->parsed($event)));
        $this->assertNull(MarketingLead::findOrFail($fixture['lead'])->meta_user_id);
        $this->assertSame(self::USER_ID, MarketingLead::findOrFail($other)->meta_user_id);
        $this->assertSame(2, DB::table('marketing_leads')->count());
        $this->assertSame(0, DB::table(OutreachWhatsappProviderIdentities::TABLE)->count());
    }

    private function outboundPrepared(): array
    {
        $p = $this->plannedWhatsappJob(self::utcAt(self::NOW));
        DB::table('marketing_conversations')->delete();
        DB::table('members')->where('id', $p['member']['member'])->update(['phone' => self::PHONE]);
        DB::table('marketing_leads')->where('id', $p['member']['lead'])->update(['meta_user_id' => null, 'consent_status' => 'unknown']);
        $this->destinationProof($p['member']['member'], $p['member']['lead']);
        config(['outreach.whatsapp.contact_preparation_enabled' => true, 'outreach.whatsapp.verified_destinations_enabled' => true,
            'outreach_consents.require_confirmed_whatsapp_commercial' => true]);
        $this->app->instance(WhatsappC9Authorization::class, new WhatsappC9Authorization(static fn (): bool => true));
        $this->app->instance(WhatsappRetrySafety::class, new WhatsappRetrySafety(static fn (): bool => true));

        return $p;
    }

    private function inboundPrepared(): array
    {
        $member = $this->socio([], ['phone' => self::PHONE])['member'];
        $lead = $this->lead(['member_id' => $member, 'phone' => self::PHONE, 'meta_user_id' => null, 'consent_status' => 'unknown']);
        $destination = $this->destinationProof($member, $lead);
        config(['meta.enabled' => false, 'outreach.whatsapp.contact_preparation_enabled' => true,
            'outreach.whatsapp.verified_destinations_enabled' => false, 'outreach_consents.require_confirmed_whatsapp_commercial' => true]);

        return compact('member', 'lead', 'destination');
    }

    private function destinationProof(int $member, int $lead): int
    {
        $grant = $this->resolveConsent($this->requestConsent(['member_id' => $member, 'subject_key' => 'm:'.$member,
            'phone_ref' => PhoneRef::fromRaw(self::PHONE), 'created_at' => now()]), 'granted', ['created_at' => now()]);

        return DB::table(WhatsappDestination::TABLE)->insertGetId(['uuid' => (string) Str::uuid(), 'client_request_id' => (string) Str::uuid(),
            'member_id' => $member, 'lead_id' => $lead, 'phone_ref' => PhoneRef::fromRaw(self::PHONE),
            'verified_by_admin_id' => $this->threePeople()['ana']->id, 'verified_by_identity_id' => $this->people()[1],
            'authorization_reference' => 'SYNTHETIC-PROVIDER-ONLY', 'evidence' => 'Identidad y titularidad sintéticas, sin personas ni autorizaciones reales.',
            'verified_at' => now(), 'revoked_at' => null, 'preparation_mode' => 'member_first_contact',
            'preparation_request_hash' => hash('sha256', 'synthetic-provider-proof'), 'consent_uuid' => $grant['uuid']]);
    }

    private function graph(?array $contact): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['messaging_product' => 'whatsapp', 'contacts' => $contact === null ? [] : [$contact],
            'messages' => [['id' => 'wamid.SYNTHETIC-ACCEPTED']]], 200)]);
    }

    private function payload(?string $phone, ?string $userId, string $text = 'Hola', string $messageId = 'wamid.SYNTHETIC-INBOUND'): array
    {
        $message = ['id' => $messageId, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]];
        if ($phone !== null) {
            $message['from'] = $phone;
        }
        if ($userId !== null) {
            $message['from_user_id'] = $userId;
        }

        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => '123456789', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1098765'],
            'contacts' => [['wa_id' => $phone, 'user_id' => $userId, 'profile' => ['name' => 'Persona sintética']]], 'messages' => [$message],
        ]]]]]];
    }

    private function signedEvent(array $payload, bool $valid = true): ?MetaWebhookEvent
    {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = $valid ? 'sha256='.hash_hmac('sha256', $raw, 'synthetic-provider-signature') : 'sha256=invalid';
        $this->call('POST', '/api/webhooks/meta', [], [], [], ['HTTP_X-Hub-Signature-256' => $signature, 'CONTENT_TYPE' => 'application/json'], $raw)
            ->assertStatus($valid ? 200 : 403);

        return $valid ? MetaWebhookEvent::query()->where('payload_hash', hash('sha256', $raw))->firstOrFail() : null;
    }

    private function parsed(MetaWebhookEvent $event): array
    {
        return app(MetaWebhookService::class)->parseEvents($event->payload)[0];
    }

    private function assertQuarantined(callable $operation): void
    {
        try {
            $operation();
            $this->fail('El evento conflictivo debe conservarse sin crear otro lead.');
        } catch (OutreachException $e) {
            $this->assertSame('provider_identity_unverifiable', $e->errorCode);
            $this->assertSame(409, $e->status);
        }
    }

    private function providerAudits(): int
    {
        return DB::table('audit_logs')->where('entity', 'whatsapp_provider_identity')->count();
    }
}
