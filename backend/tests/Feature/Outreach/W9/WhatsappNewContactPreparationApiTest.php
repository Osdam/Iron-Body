<?php

namespace Tests\Feature\Outreach\W9;

use App\Models\Admin;
use App\Models\MarketingLead;
use App\Models\MemberTrainerAssignment;
use App\Models\RolePermission;
use App\Models\UltronStudio\StudioAuditEvent;
use App\Services\Audit\AuditTrail;
use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Run\DatedCampaignSampleConsent;
use App\Services\Outreach\Run\OutreachAccess;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\OutreachWhatsappDestinationPreparation;
use App\Support\Access\CrmPermission;
use App\Support\Access\RolePermissionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Outreach\Schema\OutreachConsentFixtures;
use Tests\Feature\Outreach\W9\Support\W9World;
use Tests\TestCase;

class WhatsappNewContactPreparationApiTest extends TestCase
{
    use OutreachConsentFixtures;
    use RefreshDatabase;
    use W9World;

    private const URL = '/api/admin/commercial-automation/whatsapp-destinations/preparation';

    private const PHONE = '3005550191';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('n', 32)),
            'outreach.whatsapp.contact_preparation_enabled' => true,
            'outreach.whatsapp.verified_destinations_enabled' => false,
            'outreach_consents.require_confirmed_whatsapp_commercial' => true,
            'outreach_consents.legal.commercial' => ['version' => 'c9-fixture-local.2', 'text' => 'Autorización comercial sintética de pruebas locales. No representa un consentimiento real.'],
            'commercial.events_enabled' => true,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-10 18:00:00', 'UTC'));
        Http::preventStrayRequests();
        Http::fake();
        $this->usuariosDesde(880001);
    }

    protected function tearDown(): void
    {
        OutreachConsentFacts::forgetLedger();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function world(string $consent = 'granted'): array
    {
        $owner = $this->threePeople()['ana'];
        $member = $this->socio([], ['phone' => self::PHONE]);
        $grant = null;
        if ($consent !== 'missing') {
            $request = $this->requestConsent(['member_id' => $member['member'], 'phone_ref' => PhoneRef::fromRaw(self::PHONE), 'created_at' => now()]);
            if ($consent !== 'pending') {
                $grant = $this->resolveConsent($request, 'granted', ['created_at' => now()]);
            }
            if ($consent === 'revoked') {
                $this->revokeConsent(['member_id' => $member['member'], 'phone_ref' => PhoneRef::fromRaw(self::PHONE), 'created_at' => now()]);
            }
        }

        return ['actor' => $owner, 'headers' => $this->actingAsAdmin($owner), 'member' => $member['member'], 'user' => $member['user'], 'grant' => $grant, 'body' => [
            'memberId' => $member['member'], 'mode' => 'create', 'phoneRef' => PhoneRef::fromRaw(self::PHONE), 'clientRequestId' => (string) Str::uuid(),
            'authorizationReference' => 'PRUEBA-LOCAL-ALTA-WA', 'evidence' => 'Identidad y número comprobados en formulario sintético para pruebas locales.',
            'identityAttested' => true, 'numberOwnershipAttested' => true,
        ]];
    }

    private function assertNoDelivery(): void
    {
        $this->assertSame(0, DB::table('marketing_conversations')->count());
        $this->assertSame(0, DB::table('marketing_messages')->count());
        $this->assertSame(0, DB::table('outreach_jobs')->count());
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        Http::assertNothingSent();
    }

    private function offerGrant(array $p): array
    {
        $text = 'Autorización sintética de QA para oferta TOTAL ACCESS; no representa consentimiento real.';
        $version = 'c9-wa-total-access/2026-12-11.qa';
        config(['outreach_consents.profiles.enabled' => true, 'outreach_consents.profiles.total_access_offer' => ['version' => $version, 'text' => $text, 'strategies' => []]]);

        return $this->resolveConsent($this->requestConsent(['member_id' => $p['member'], 'phone_ref' => PhoneRef::fromRaw(self::PHONE),
            'legal_version' => $version, 'legal_hash' => hash('sha256', $text), 'created_at' => now()]), 'granted', ['created_at' => now()]);
    }

    public function test_c9_de_oferta_permite_preparar_contacto_nuevo_sin_identidad_ni_conversacion_previa(): void
    {
        $p = $this->world('missing');
        $grant = $this->offerGrant($p);
        $this->getJson('/api/admin/commercial-automation/consents?personType=member&personId='.$p['user'], $p['headers'])->assertOk()
            ->assertJsonPath('data.whatsappIdentity', false)->assertJsonPath('data.legalProfiles.total_access_offer.confirmedForCurrentPhone', true)
            ->assertJsonPath('data.legalProfiles.total_access_offer.doesNotEstablishSendingEligibility', true);
        $this->getJson(self::URL.'?memberId='.$p['member'], $p['headers'])->assertOk()->assertJsonPath('consent.confirmed', false);
        $this->getJson(self::URL.'?memberId='.$p['member'].'&legalProfile=total_access_offer', $p['headers'])->assertOk()
            ->assertJsonPath('consent.confirmed', true)->assertJsonPath('consent.grantUuid', $grant['uuid']);
        $body = $p['body'] + ['legalProfile' => 'total_access_offer'];
        $this->postJson(self::URL, $body, $p['headers'])->assertCreated()->assertJsonPath('consentProof.legalProfile', 'total_access_offer')->assertJsonPath('consentProof.grantUuid', $grant['uuid']);
        $this->postJson(self::URL, $body, $p['headers'])->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('consentProof.grantUuid', $grant['uuid']);
        $row = DB::table(WhatsappDestination::TABLE)->sole();
        $this->assertSame($grant['uuid'], $row->consent_uuid);
        $this->assertTrue(WhatsappDestination::hasPreparationProof($row));
        config(['ultron_studio.integrations.writes_enabled' => true]);
        $this->postJson('/api/admin/ultron-studio/integrations/canaries', [
            'clientRequestId' => (string) Str::uuid(), 'channel' => 'whatsapp', 'phone' => '+57'.self::PHONE,
            'alias' => 'Canario nuevo sintético QA', 'consentAttested' => true, 'consentGrantUuid' => $grant['uuid'],
        ], $p['headers'])->assertCreated()->assertJsonPath('data.number.status', 'pending');
        $this->assertNoDelivery();
    }

    public function test_canario_de_oferta_acredita_grant_actual_sin_recrear_identidad_legada_y_sin_activar(): void
    {
        $p = $this->world();
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertCreated();
        $legacyIdentity = DB::table(WhatsappDestination::TABLE)->sole();
        $grant = $this->offerGrant($p);
        config(['ultron_studio.integrations.writes_enabled' => true]);
        $body = ['clientRequestId' => (string) Str::uuid(), 'channel' => 'whatsapp', 'phone' => '+57'.self::PHONE,
            'alias' => 'Canario sintético QA', 'consentAttested' => true, 'consentGrantUuid' => $grant['uuid']];
        $url = '/api/admin/ultron-studio/integrations/canaries';
        $this->getJson($url, $p['headers'])->assertOk()->assertJsonPath('data.limits.consentGrantProofSupported', true);
        $created = $this->postJson($url, $body, $p['headers'])->assertCreated()->assertJsonPath('data.number.status', 'pending')
            ->assertJsonPath('data.consentProof.grantUuid', $grant['uuid'])->assertJsonPath('data.consentProof.legalProfile', 'total_access_offer');
        $this->postJson($url, $body, $p['headers'])->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.consentProof.grantUuid', $grant['uuid']);
        $this->postJson($url, array_diff_key($body, ['consentGrantUuid' => true]), $p['headers'])->assertConflict()->assertJsonPath('code', 'client_request_reused');
        $this->postJson($url, array_replace($body, ['consentGrantUuid' => (string) Str::uuid()]), $p['headers'])->assertConflict()->assertJsonPath('code', 'client_request_reused');
        $this->assertSame($legacyIdentity->consent_uuid, DB::table(WhatsappDestination::TABLE)->sole()->consent_uuid);
        $event = StudioAuditEvent::query()->where('subject_uuid', $created->json('data.number.uuid'))->where('event', 'canary_number.registered')->sole();
        $this->assertSame($grant['uuid'], $event->diff['consentProof']['grantUuid']);
        $this->assertSame('total_access_offer', $event->diff['consentProof']['legalProfile']);
        $this->assertSame(0, DB::table('ultron_studio_canary_numbers')->where('status', 'active')->count());
        $this->assertNoDelivery();
    }

    public function test_canario_de_oferta_rechaza_otro_numero_y_baja_actual(): void
    {
        $p = $this->world('missing');
        $grant = $this->offerGrant($p);
        $this->postJson(self::URL, $p['body'] + ['legalProfile' => 'total_access_offer'], $p['headers'])->assertCreated();
        config(['ultron_studio.integrations.writes_enabled' => true]);
        $body = ['clientRequestId' => (string) Str::uuid(), 'channel' => 'whatsapp', 'phone' => '+573005550192',
            'alias' => 'Canario sintético QA', 'consentAttested' => true, 'consentGrantUuid' => $grant['uuid']];
        $url = '/api/admin/ultron-studio/integrations/canaries';
        $this->postJson($url, $body, $p['headers'])->assertConflict()->assertJsonPath('code', 'canary_consent_required');
        $this->revokeConsent(['member_id' => $p['member'], 'phone_ref' => PhoneRef::fromRaw(self::PHONE), 'created_at' => now()]);
        $body['phone'] = '+57'.self::PHONE;
        $this->postJson($url, $body, $p['headers'])->assertConflict()->assertJsonPath('code', 'canary_consent_required');
        $this->assertSame(0, DB::table('ultron_studio_canary_numbers')->count());
        $this->assertNoDelivery();
    }

    public function test_muestra_real_lee_c9_de_oferta_sin_conceder_identidad_y_reacciona_a_baja(): void
    {
        $p = $this->world('missing');
        $this->offerGrant($p);
        $key = 'm:'.$p['member'];
        $reader = app(DatedCampaignSampleConsent::class);
        $subject = $this->snap([$key], now()->format('Y-m-d H:i:s'), CoreProjection::selectionFor([]))->subject($key);
        $this->assertSame('missing', $reader->read($subject)['consent']);
        $this->postJson(self::URL, $p['body'] + ['legalProfile' => 'total_access_offer'], $p['headers'])->assertCreated();
        config(['outreach.whatsapp.verified_destinations_enabled' => true]);
        $subject = $this->snap([$key], now()->format('Y-m-d H:i:s'), CoreProjection::selectionFor([]))->subject($key);
        $granted = $reader->read($subject);
        $this->assertTrue($subject->fact('subject.has_whatsapp_identity'));
        $this->assertSame('granted', $granted['consent']);
        $this->assertNotSame('granted', CoreProjection::consentFor($subject->policy, 'whatsapp', 'commercial'), 'La proyección genérica no autoriza la oferta.');
        $this->revokeConsent(['member_id' => $p['member'], 'phone_ref' => PhoneRef::fromRaw(self::PHONE), 'created_at' => now()]);
        $denied = $reader->read($subject);
        $this->assertSame('denied', $denied['consent']);
        $this->assertNotSame($granted['evidenceHash'], $denied['evidenceHash']);
        $this->assertNoDelivery();
    }

    public function test_alta_autorizada_sin_conversacion_ni_waid_conserva_c9_y_es_idempotente(): void
    {
        $p = $this->world();
        $consentsBefore = DB::table('outreach_consents')->orderBy('id')->get()->toJson();
        $status = $this->getJson(self::URL.'?memberId='.$p['member'], $p['headers'])->assertOk()
            ->assertJsonPath('can.prepare', true)->assertJsonPath('consent.confirmed', true)->assertJsonPath('canCreate', true);
        $this->assertNotSame($p['member'], $p['user'], 'La API de preparación usa members.id, no users.id.');
        $this->assertStringNotContainsString(self::PHONE, $status->getContent());
        $created = $this->postJson(self::URL, $p['body'], $p['headers'])->assertCreated()->assertJsonPath('prepared.providerIdentity', 'pending')->assertJsonPath('replayed', false);
        $lead = MarketingLead::query()->sole();
        $this->assertSame($p['member'], $lead->member_id);
        $this->assertNull($lead->meta_user_id);
        $this->assertSame('outreach_verified', $lead->source);
        $this->assertSame('unknown', $lead->consent_status);
        $this->assertNull($lead->first_message_at);
        $this->assertNull($lead->last_message_at);
        $row = DB::table(WhatsappDestination::TABLE)->sole();
        $this->assertSame('member_first_contact', $row->preparation_mode);
        $this->assertTrue(WhatsappDestination::hasPreparationProof($row));
        $this->assertSame(1, DB::table('audit_logs')->where('entity', 'whatsapp_destination')->count());
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertOk()->assertJsonPath('replayed', true)
            ->assertJsonPath('prepared.uuid', $created->json('prepared.uuid'));
        $this->assertSame(1, MarketingLead::query()->count());
        $this->assertSame(1, DB::table(WhatsappDestination::TABLE)->count());
        $this->assertSame($consentsBefore, DB::table('outreach_consents')->orderBy('id')->get()->toJson());
        // Preparar no cambia la estrategia congelada: elegibilidad sigue apagada.
        $key = 'm:'.$p['member'];
        $this->assertFalse($this->snap([$key], now()->format('Y-m-d H:i:s'), CoreProjection::selectionFor([]))->subject($key)->fact('subject.has_whatsapp_identity'));
        config(['outreach.whatsapp.verified_destinations_enabled' => true]);
        $s = $this->snap([$key], now()->format('Y-m-d H:i:s'), CoreProjection::selectionFor([]))->subject($key);
        $this->assertTrue($s->fact('subject.has_whatsapp_identity'));
        $this->assertSame('granted', CoreProjection::consentFor($s->policy, 'whatsapp', 'commercial'));
        $this->assertNoDelivery();
    }

    public function test_c9_distingue_usuario_y_socio_canonico_sin_cambiar_su_contrato_anterior(): void
    {
        $p = $this->world();
        $identity = (int) DB::table('identities')->insertGetId(['uuid' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('members')->where('id', $p['member'])->update(['identity_id' => $identity]);
        $duplicate = $this->socio([], ['identity_id' => $identity, 'phone' => self::PHONE]);
        $this->assertNotSame($p['member'], $duplicate['member']);
        $response = $this->getJson('/api/admin/commercial-automation/consents?personType=member&personId='.$p['user'], $p['headers'])
            ->assertOk()->assertJsonPath('data.person.id', $p['user'])->assertJsonPath('data.person.canonicalMemberId', $p['member'])
            ->assertJsonPath('data.purposes.commercial.state', 'granted')->assertJsonPath('data.purposes.commercial.effective', false);
        $canonical = $response->json('data.person.canonicalMemberId');
        $this->getJson('/api/admin/commercial-automation/consents?personType=member&personId='.$duplicate['user'], $p['headers'])
            ->assertOk()->assertJsonPath('data.person.canonicalMemberId', $p['member']);
        $this->getJson(self::URL.'?memberId='.$canonical, $p['headers'])->assertOk()->assertJsonPath('member.id', $p['member'])->assertJsonPath('consent.confirmed', true);
        $this->getJson(self::URL.'?memberId='.$p['user'], $p['headers'])->assertNotFound();
        $this->assertNoDelivery();
    }

    public function test_una_retirada_posterior_conserva_prueba_historica_y_bloquea_permiso_actual(): void
    {
        $p = $this->world();
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertCreated();
        $this->revokeConsent(['member_id' => $p['member'], 'phone_ref' => PhoneRef::fromRaw(self::PHONE), 'created_at' => now()]);
        $row = DB::table(WhatsappDestination::TABLE)->sole();
        $this->assertTrue(WhatsappDestination::hasPreparationProof($row), 'La identidad no se pierde al recibir una BAJA real.');
        $this->getJson(self::URL.'?memberId='.$p['member'], $p['headers'])->assertOk()->assertJsonPath('consent.status', 'revoked')->assertJsonPath('consent.confirmed', false);
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertConflict()->assertJsonPath('code', 'consent_revoked');
        config(['outreach.whatsapp.verified_destinations_enabled' => true]);
        $key = 'm:'.$p['member'];
        $snapshot = $this->snap([$key], now()->format('Y-m-d H:i:s'), CoreProjection::selectionFor([]))->subject($key);
        $this->assertTrue($snapshot->fact('subject.has_whatsapp_identity'));
        $this->assertSame('denied', CoreProjection::consentFor($snapshot->policy, 'whatsapp', 'commercial'));
        $this->assertSame(1, MarketingLead::count());
        $this->assertNull(MarketingLead::query()->sole()->meta_user_id);
        $this->assertNoDelivery();
    }

    public function test_no_acepta_como_prueba_c9_otra_finalidad_ni_token_compartido(): void
    {
        $p = $this->world();
        $this->getJson(self::URL.'?memberId='.$p['member'], $this->sharedTokenHeaders())->assertForbidden();
        $this->postJson(self::URL, $p['body'], $this->sharedTokenHeaders())->assertForbidden();
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertCreated();
        $collections = $this->resolveConsent($this->requestConsent(['member_id' => $p['member'], 'phone_ref' => PhoneRef::fromRaw(self::PHONE), 'purpose' => 'collections', 'created_at' => now()]), 'granted', ['created_at' => now()]);
        DB::table(WhatsappDestination::TABLE)->update(['consent_uuid' => $collections['uuid']]);
        $this->assertFalse(WhatsappDestination::hasPreparationProof(DB::table(WhatsappDestination::TABLE)->sole()));
        config(['outreach.whatsapp.verified_destinations_enabled' => true]);
        $key = 'm:'.$p['member'];
        $this->assertFalse($this->snap([$key], now()->format('Y-m-d H:i:s'), CoreProjection::selectionFor([]))->subject($key)->fact('subject.has_whatsapp_identity'));
        $this->assertNoDelivery();
    }

    public function test_un_id_opaco_no_se_reinterpreta_como_telefono_para_inventar_identidad(): void
    {
        $p = $this->world();
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertCreated();
        $lead = MarketingLead::query()->sole();
        $lead->forceFill(['meta_user_id' => 'CO.573005550191'])->save();
        $row = DB::table(WhatsappDestination::TABLE)->sole();
        $this->assertFalse(WhatsappDestination::providerKnown($row, $lead, '573005550191'));
        config(['outreach.whatsapp.verified_destinations_enabled' => true]);
        $key = 'm:'.$p['member'];
        $this->assertFalse($this->snap([$key], now()->format('Y-m-d H:i:s'), CoreProjection::selectionFor([]))->subject($key)->fact('subject.has_whatsapp_identity'));
        $this->assertNoDelivery();
    }

    public function test_un_entrenador_no_puede_consultar_la_preparacion_de_socios_ajenos(): void
    {
        $p = $this->world();
        $own = $this->socio([], ['phone' => '3005550192']);
        $trainerId = $this->trainer();
        MemberTrainerAssignment::create(['member_id' => $own['member'], 'trainer_id' => $trainerId, 'status' => MemberTrainerAssignment::STATUS_ACTIVE, 'assigned_at' => now()]);
        foreach ([OutreachAccess::VIEW, 'members.view', 'marketing.view'] as $permission) {
            RolePermission::query()->updateOrCreate(['role' => CrmPermission::ROLE_ENTRENADOR, 'permission' => $permission], ['granted' => true]);
        }
        Cache::forget('crm.role_permissions.v1');
        app(RolePermissionPolicy::class)->flush();
        $trainer = Admin::create(['name' => 'Entrenador sintético', 'email' => 'entrenador-prep@example.test', 'password' => 'fake-local-secret',
            'role' => CrmPermission::ROLE_ENTRENADOR, 'trainer_id' => $trainerId, 'status' => 'active']);
        $headers = $this->actingAsAdmin($trainer);
        $this->getJson(self::URL.'?memberId='.$p['member'], $headers)->assertNotFound();
        $this->getJson(self::URL.'?memberId='.$own['member'], $headers)->assertOk()->assertJsonPath('can.prepare', false);
        $this->assertNoDelivery();
    }

    public static function privateReferences(): array
    {
        return [['3005550191'], ['CC 1234567890'], ['TEL 3005550191'], ['persona@example.test']];
    }

    public static function unresolvedAcknowledgements(): array
    {
        return [['pending'], ['unverifiable']];
    }

    #[DataProvider('unresolvedAcknowledgements')]
    public function test_un_ack_aceptado_no_conciliado_bloquea_elegibilidad_incluso_con_identidad_conocida(string $state): void
    {
        $p = $this->world();
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertCreated();
        $lead = MarketingLead::query()->sole();
        $lead->forceFill(['meta_user_id' => '573005550191'])->save();
        $conversation = $this->conversation($lead->id);
        $metadata = ['kind' => 'outreach_template', 'outreach_provider_identity' => ['state' => $state]];
        $message = DB::table('marketing_messages')->insertGetId([
            'conversation_id' => $conversation, 'direction' => 'outbound', 'sender_type' => 'ai', 'body' => 'Aceptación sintética de prueba local.',
            'status' => 'sent', 'meta_message_id' => 'wamid.SYNTHETIC.UNRESOLVED', 'metadata' => json_encode($metadata), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = DB::table(WhatsappDestination::TABLE)->sole();
        $this->assertTrue(WhatsappDestination::hasUnresolvedAcknowledgement($row), 'Unverifiable también bloquea sin source opcional.');
        config(['outreach.whatsapp.verified_destinations_enabled' => true]);
        $key = 'm:'.$p['member'];
        $this->assertFalse($this->snap([$key], now()->format('Y-m-d H:i:s'), CoreProjection::selectionFor([]))->subject($key)->fact('subject.has_whatsapp_identity'));
        // Una reparación auténtica del mapper conserva el mismo mensaje y marca bound.
        $metadata['outreach_provider_identity']['state'] = 'bound';
        DB::table('marketing_messages')->where('id', $message)->update(['metadata' => json_encode($metadata)]);
        $this->assertFalse(WhatsappDestination::hasUnresolvedAcknowledgement($row));
        $this->assertTrue($this->snap([$key], now()->format('Y-m-d H:i:s'), CoreProjection::selectionFor([]))->subject($key)->fact('subject.has_whatsapp_identity'));
        $this->assertSame(1, DB::table('marketing_messages')->count());
        $this->assertSame(0, DB::table('outreach_jobs')->count());
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        Http::assertNothingSent();
    }

    #[DataProvider('privateReferences')]
    public function test_la_referencia_no_admite_telefono_documento_o_correo_obvios(string $reference): void
    {
        $p = $this->world();
        $this->postJson(self::URL, array_replace($p['body'], ['authorizationReference' => $reference]), $p['headers'])->assertUnprocessable();
        $this->assertSame(0, MarketingLead::count());
        $this->assertSame(0, DB::table(WhatsappDestination::TABLE)->count());
        $this->assertSame(0, DB::table('audit_logs')->where('entity', 'whatsapp_destination')->count());
        $this->assertNoDelivery();
    }

    public static function legitimateReferences(): array
    {
        return [['APROBACION-2026-12-10-27'], ['2026-12-10'], ['EXPEDIENTE-1234567890123'], ['00000000-0000-4000-8000-000000000001']];
    }

    #[DataProvider('legitimateReferences')]
    public function test_la_referencia_admite_fechas_y_ids_legitimos(string $reference): void
    {
        $p = $this->world();
        $this->postJson(self::URL, array_replace($p['body'], ['authorizationReference' => $reference]), $p['headers'])->assertCreated();
        $this->assertNoDelivery();
    }

    public function test_vinculo_requiere_id_explicito_y_preserva_historia_permiso_y_numero_del_contacto(): void
    {
        $p = $this->world();
        $leadId = $this->lead(['phone' => self::PHONE, 'member_id' => null, 'meta_user_id' => null, 'consent_status' => 'pending']);
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertConflict()->assertJsonPath('code', 'destination_contact_exists');
        $this->assertNull(MarketingLead::findOrFail($leadId)->member_id);
        $status = $this->getJson(self::URL.'?memberId='.$p['member'], $p['headers'])->assertOk()->assertJsonPath('canCreate', false);
        $this->assertSame($leadId, $status->json('existingContacts.0.id'));
        $body = array_replace($p['body'], ['mode' => 'reuse', 'leadId' => $leadId]);
        $this->postJson(self::URL, $body, $p['headers'])->assertCreated()->assertJsonPath('prepared.leadId', $leadId);
        $lead = MarketingLead::findOrFail($leadId);
        $this->assertSame('pending', $lead->consent_status);
        $this->assertSame(self::PHONE, $lead->phone);
        $this->assertNull($lead->meta_user_id);
        $this->assertSame($p['member'], $lead->member_id);
        $this->assertSame(1, MarketingLead::count());
        $this->assertNoDelivery();
    }

    public static function absentConsents(): array
    {
        return [['missing', 'consent_required'], ['pending', 'consent_required'], ['revoked', 'consent_revoked']];
    }

    #[DataProvider('absentConsents')]
    public function test_no_crea_ni_vincula_sin_c9_confirmada_actual(string $state, string $code): void
    {
        $p = $this->world($state);
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertConflict()->assertJsonPath('code', $code);
        $this->assertSame(0, MarketingLead::count());
        $this->assertSame(0, DB::table(WhatsappDestination::TABLE)->count());
        $this->assertNoDelivery();
    }

    public function test_texto_legal_ausente_y_bandera_preparacion_cerrada_no_escriben(): void
    {
        $p = $this->world();
        config(['outreach.whatsapp.contact_preparation_enabled' => false]);
        $this->getJson(self::URL.'?memberId='.$p['member'], $p['headers'])->assertOk()->assertJsonFragment(['code' => 'contact_preparation_disabled']);
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertConflict()->assertJsonPath('code', 'contact_preparation_disabled');
        config(['outreach.whatsapp.contact_preparation_enabled' => true, 'outreach_consents.legal.commercial' => null]);
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertConflict()->assertJsonPath('code', 'consent_legal_text_missing');
        $this->assertSame(0, MarketingLead::count());
        $this->assertSame(0, DB::table(WhatsappDestination::TABLE)->count());
        $this->assertNoDelivery();
    }

    public function test_otro_operador_solo_puede_consultar_y_no_obtiene_capacidad_de_preparar(): void
    {
        $p = $this->world();
        $operator = Admin::create(['name' => 'Preparadora sintética', 'email' => 'preparadora-local@example.test', 'password' => 'fake-local-secret', 'role' => Admin::ROLE_ADMINISTRADOR, 'status' => 'active']);
        config(['iron_crm.outreach_preparer_admin_uuids' => [$operator->uuid]]);
        $headers = $this->actingAsAdmin($operator);
        $this->getJson(self::URL.'?memberId='.$p['member'], $headers)->assertOk()->assertJsonPath('can.prepare', false);
        $this->postJson(self::URL, $p['body'], $headers)->assertForbidden();
        $this->assertSame(0, MarketingLead::count());
        $this->assertSame(0, DB::table(WhatsappDestination::TABLE)->count());
        $this->assertNoDelivery();
    }

    public function test_cambio_de_numero_uuid_reusado_e_intento_de_inventar_waid_se_rechazan(): void
    {
        $p = $this->world();
        $this->postJson(self::URL, $p['body'] + ['wa_id' => 'NO-ID-INVENTADO'], $p['headers'])->assertUnprocessable();
        DB::table('members')->where('id', $p['member'])->update(['phone' => '3005550192']);
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertConflict()->assertJsonPath('code', 'destination_phone_changed');
        DB::table('members')->where('id', $p['member'])->update(['phone' => self::PHONE]);
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertCreated();
        $this->postJson(self::URL, array_replace($p['body'], ['evidence' => 'Otra evidencia de prueba local, diferente de la inicial.']), $p['headers'])
            ->assertConflict()->assertJsonPath('code', 'destination_idempotency_conflict');
        $this->assertSame(1, MarketingLead::count());
        $this->assertSame(1, DB::table(WhatsappDestination::TABLE)->count());
        $this->assertNoDelivery();
    }

    public static function forbiddenMembers(): array
    {
        return [['minor'], ['age_unknown'], ['shared_number'], ['denied'], ['invalid'], ['do_not_contact']];
    }

    #[DataProvider('forbiddenMembers')]
    public function test_edad_ambiguedad_y_negativas_siempre_ganan(string $case): void
    {
        $p = $this->world();
        if ($case === 'minor') {
            DB::table('members')->where('id', $p['member'])->update(['birth_date' => '2015-01-01', 'is_minor' => true]);
        } elseif ($case === 'age_unknown') {
            DB::table('members')->where('id', $p['member'])->update(['birth_date' => null]);
        } elseif ($case === 'shared_number') {
            $this->socio([], ['phone' => self::PHONE]);
        } else {
            $leadId = $this->lead(['phone' => self::PHONE, 'member_id' => $p['member'], 'consent_status' => $case === 'denied' ? 'denied' : ($case === 'invalid' ? 'garbage' : 'granted'), 'do_not_contact' => $case === 'do_not_contact']);
            $p['body'] = array_replace($p['body'], ['mode' => 'reuse', 'leadId' => $leadId]);
        }
        $before = MarketingLead::query()->get()->toJson();
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertConflict();
        $this->assertSame($before, MarketingLead::query()->get()->toJson());
        $this->assertSame(0, DB::table(WhatsappDestination::TABLE)->count());
        $this->assertNoDelivery();
    }

    public function test_contacto_de_otra_persona_y_contactos_ambiguos_no_se_reasignan(): void
    {
        $p = $this->world();
        $other = $this->socio([], ['phone' => '3005550192']);
        $leadId = $this->lead(['phone' => self::PHONE, 'member_id' => $other['member']]);
        $body = array_replace($p['body'], ['mode' => 'reuse', 'leadId' => $leadId]);
        $this->postJson(self::URL, $body, $p['headers'])->assertConflict()->assertJsonPath('code', 'destination_linked_elsewhere');
        $this->assertSame($other['member'], MarketingLead::findOrFail($leadId)->member_id);
        $this->assertSame(0, DB::table(WhatsappDestination::TABLE)->count());
        $this->assertNoDelivery();
    }

    public function test_fallo_de_auditoria_revierte_lead_vinculo_y_registro_y_retiro_no_se_borra(): void
    {
        $p = $this->world();
        $this->app->instance(AuditTrail::class, new class extends AuditTrail
        {
            public function record(Request $request, array $event): void
            {
                parent::record($request, $event);
                throw new RuntimeException('Fallo sintético después de registrar auditoría');
            }
        });
        // Constructor con dependencia explícita para probar la transacción real.
        $service = new OutreachWhatsappDestinationPreparation(audit: app(AuditTrail::class));
        $request = Request::create('/ops/synthetic-preparation', 'POST');
        $request->attributes->set('auth_admin', $p['actor']);
        try {
            $service->prepare($request, $p['body']);
            $this->fail('Debió revertir por fallo de auditoría.');
        } catch (RuntimeException $e) {
            $this->assertSame('Fallo sintético después de registrar auditoría', $e->getMessage());
        }
        $this->assertSame(0, MarketingLead::count());
        $this->assertSame(0, DB::table(WhatsappDestination::TABLE)->count());
        $this->assertSame(0, DB::table('audit_logs')->where('entity', 'whatsapp_destination')->count());
        $this->revokeConsent(['member_id' => $p['member'], 'phone_ref' => PhoneRef::fromRaw(self::PHONE), 'created_at' => now()]);
        $this->postJson(self::URL, $p['body'], $p['headers'])->assertConflict()->assertJsonPath('code', 'consent_revoked');
        $this->assertSame(1, DB::table('outreach_consents')->where('kind', 'revoked')->count());
        $this->assertNoDelivery();
    }
}
