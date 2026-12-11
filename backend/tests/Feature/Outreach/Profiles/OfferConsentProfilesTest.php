<?php

namespace Tests\Feature\Outreach\Profiles;

use App\Models\Admin;
use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\SubjectFacts;
use App\Services\Outreach\Facts\SubjectKey;
use App\Services\Outreach\Run\LiveStrategy;
use App\Services\Outreach\Run\OfferConsentAuthorization;
use App\Services\Outreach\Run\OutreachConsentConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Facts\Support\FactsWorld;
use Tests\Feature\Outreach\Schema\OutreachConsentFixtures;
use Tests\Feature\Outreach\Schema\OutreachSchemaFixtures;
use Tests\TestCase;

class OfferConsentProfilesTest extends TestCase
{
    use FactsWorld;
    use OutreachConsentFixtures;
    use OutreachSchemaFixtures;
    use RefreshDatabase;

    private const OFFER_VERSION = 'c9-wa-total-access/2026-12-11.1';

    private const OFFER_TEXT = 'Consentimiento sintético QA exclusivamente para la oferta de clases, no es una autorización real.';

    private const EXPIRY_TEXT = 'Autorizo de forma voluntaria a IRONBODY — Fredy Alberto Pajoy Medina (Iron Body Neiva) a tratar mis datos de contacto y de vigencia de membresía para enviarme por WhatsApp recordatorios comerciales sobre su próximo vencimiento y la posibilidad de renovación. Este aviso se aplica a esta autorización comercial registrada en recepción o en el CRM y es independiente de la política de la aplicación Iron Body Workout. Para entregar los mensajes se utiliza WhatsApp Business de Meta. Esta autorización no incluye llamadas, otros fines comerciales ni publicidad de terceros. Mi decisión no condiciona el acceso a los servicios del gimnasio. Puedo retirar esta autorización en cualquier momento respondiendo BAJA por WhatsApp o solicitándolo en recepción o a Ironbodyneiva@gmail.com. Puedo conocer, actualizar, rectificar o solicitar la supresión de mis datos y consultar al responsable en ese correo. La identidad y los canales de contacto del responsable también están publicados en https://api.ironbodyneiva.cloud/privacy-policy.html.';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->usuariosDesde(980001);
        config([
            'outreach_consents.require_confirmed_whatsapp_commercial' => true,
            'outreach_consents.legal.commercial' => ['version' => OfferConsentAuthorization::EXPIRY_LEGAL_VERSION, 'text' => self::EXPIRY_TEXT],
            'outreach_consents.profiles.enabled' => false,
            'outreach_consents.profiles.total_access_offer' => ['version' => null, 'text' => null, 'strategies' => []],
        ]);
    }

    protected function tearDown(): void
    {
        OutreachConsentFacts::forgetLedger();
        parent::tearDown();
    }

    private function person(string $phone = '3001110001'): array
    {
        $p = $this->socio();
        $lead = $this->lead(['member_id' => $p['member'], 'phone' => $phone, 'consent_status' => 'granted']);
        $this->conversation($lead, ['last_inbound_at' => self::utc('2026-11-22 15:00:00')]);

        return $p + ['lead' => $lead, 'key' => SubjectKey::member($p['member']), 'ref' => PhoneRef::fromRaw($phone)];
    }

    private function snapshot(array $p): SubjectFacts
    {
        return $this->snap([$p['key']], '2026-11-22 16:00:00', CoreProjection::selectionFor([]))->subject($p['key']);
    }

    private function live(bool $expiry = false): LiveStrategy
    {
        return new LiveStrategy(
            strategyId: 1, strategyUuid: $expiry ? OfferConsentAuthorization::EXPIRY_STRATEGY_UUID : (string) Str::uuid(),
            strategyKey: 'no-se-infiere-el-alcance-por-el-titulo', purpose: 'commercial', versionId: 1,
            versionUuid: $expiry ? OfferConsentAuthorization::EXPIRY_VERSION_UUID : (string) Str::uuid(), versionNumber: 1,
            versionStatus: 'CANARY', contentHash: $expiry ? OfferConsentAuthorization::EXPIRY_CONTENT_HASH : hash('sha256', 'synthetic-approved-offer'),
            content: [], contentReason: null, catalogVersion: 'test', evaluatorVersion: 'test', studioRefKind: 'catalog',
            studioVersionUuid: null, studioContentHash: hash('sha256', 'studio'), part: 'canary', publicationSeq: 1,
            chainStatus: 'active', chainVerified: 'ok', studio: ['referenceValid' => true, 'paymentLinksEnabled' => false, 'canaryOnly' => true, 'reason' => null],
        );
    }

    private function enable(LiveStrategy $offer): void
    {
        config([
            'outreach_consents.profiles.enabled' => true,
            'outreach_consents.profiles.total_access_offer' => ['version' => self::OFFER_VERSION, 'text' => self::OFFER_TEXT, 'strategies' => [
                $offer->strategyUuid => ['version_uuid' => $offer->versionUuid, 'content_hash' => $offer->contentHash, 'profile' => OutreachConsentConfig::TOTAL_ACCESS_PROFILE],
            ]],
        ]);
    }

    private function grant(array $p, bool $offer = false): array
    {
        return $this->resolveConsent($this->requestConsent([
            'member_id' => $p['member'], 'phone_ref' => $p['ref'],
            'legal_version' => $offer ? self::OFFER_VERSION : OfferConsentAuthorization::EXPIRY_LEGAL_VERSION,
            'legal_hash' => $offer ? hash('sha256', self::OFFER_TEXT) : OfferConsentAuthorization::EXPIRY_LEGAL_HASH,
        ]));
    }

    private function decision(LiveStrategy $live, array $p): array
    {
        return app(OfferConsentAuthorization::class)->decision($live, $this->snapshot($p));
    }

    public function test_el_hash_del_aviso_estrecho_sigue_exacto_y_perfil_nuevo_nace_sin_texto(): void
    {
        $this->assertSame(OfferConsentAuthorization::EXPIRY_LEGAL_HASH, hash('sha256', self::EXPIRY_TEXT));
        $this->assertFalse(OutreachConsentConfig::profilesEnabled());
        $this->assertNull(OutreachConsentConfig::legalText('commercial', OutreachConsentConfig::TOTAL_ACCESS_PROFILE));
        $this->assertCount(0, DB::table('outreach_consents')->get());
    }

    public function test_c9_de_vencimiento_no_habilita_estrategia_desconocida_ni_con_el_perfil_off(): void
    {
        $p = $this->person();
        $this->grant($p);
        $this->assertSame('granted', $this->decision($this->live(true), $p)['consent']);
        $this->assertSame('consent_scope_unknown', $this->decision($this->live(), $p)['reason']);
    }

    public function test_c9_punto_2_no_habilita_la_oferta_registrada(): void
    {
        $p = $this->person();
        $offer = $this->live();
        $this->enable($offer);
        $this->grant($p);
        $this->assertSame('no_consent_for_purpose_channel', $this->decision($offer, $p)['reason']);
    }

    public function test_permiso_de_oferta_no_habilita_v1_ni_el_booleano_generico(): void
    {
        $p = $this->person();
        $offer = $this->live();
        $this->enable($offer);
        $this->grant($p, true);
        $this->assertSame('granted', $this->decision($offer, $p)['consent']);
        $this->assertNotSame('granted', $this->decision($this->live(true), $p)['consent']);
        $this->assertFalse($this->snapshot($p)->policy('c9.whatsapp.commercial.granted'));
        config(['outreach_consents.profiles.enabled' => false]);
        $this->assertSame('consent_profile_disabled', $this->decision($offer, $p)['reason']);
        $this->assertFalse($this->snapshot($p)->policy('c9.whatsapp.commercial.granted'));
    }

    public function test_los_dos_permisos_coexisten_y_baja_comercial_frena_ambos(): void
    {
        $p = $this->person();
        $offer = $this->live();
        $this->enable($offer);
        $this->grant($p);
        $this->grant($p, true);
        $this->assertSame('granted', $this->decision($this->live(true), $p)['consent']);
        $this->assertSame('granted', $this->decision($offer, $p)['consent']);
        $this->revokeConsent(['member_id' => $p['member'], 'phone_ref' => $p['ref']]);
        $this->assertSame('denied', $this->decision($this->live(true), $p)['consent']);
        $this->assertSame('denied', $this->decision($offer, $p)['consent']);
    }

    public function test_baja_en_otra_ficha_del_mismo_numero_prevalece_para_cada_perfil(): void
    {
        $p = $this->person();
        $offer = $this->live();
        $this->enable($offer);
        $this->grant($p);
        $this->grant($p, true);
        $lead = $this->lead(['phone' => '3001110001']);
        $this->revokeConsent(['member_id' => null, 'lead_id' => $lead, 'phone_ref' => $p['ref']]);
        $this->assertSame('denied', $this->decision($this->live(true), $p)['consent']);
        $this->assertSame('denied', $this->decision($offer, $p)['consent']);
        $this->resolveConsent($this->requestConsent(['member_id' => null, 'lead_id' => $lead, 'phone_ref' => $p['ref'], 'legal_version' => OfferConsentAuthorization::EXPIRY_LEGAL_VERSION, 'legal_hash' => OfferConsentAuthorization::EXPIRY_LEGAL_HASH]));
        $this->assertSame('denied', $this->decision($offer, $p)['consent'], 'Reconsentir vencimiento no levanta baja para oferta');
    }

    public function test_cambiar_numero_version_hash_o_binding_no_recicla_el_permiso(): void
    {
        $p = $this->person();
        $offer = $this->live();
        $this->enable($offer);
        $this->grant($p, true);
        config(['outreach_consents.profiles.total_access_offer.strategies.'.$offer->strategyUuid.'.content_hash' => str_repeat('a', 64)]);
        $this->assertSame('consent_scope_unknown', $this->decision($offer, $p)['reason']);
        $this->enable($offer);
        config(['outreach_consents.profiles.total_access_offer.text' => self::OFFER_TEXT.' Cambio.']);
        $this->assertNotSame('granted', $this->decision($offer, $p)['consent']);
        $this->enable($offer);
        DB::table('marketing_leads')->where('id', $p['lead'])->update(['phone' => '3001110002']);
        $this->assertNotSame('granted', $this->decision($offer, $p)['consent']);
    }

    public function test_mapping_no_puede_reasignar_la_v1_y_eliminarlo_no_permite_fallback(): void
    {
        $p = $this->person();
        $expiry = $this->live(true);
        $this->enable($expiry);
        $this->grant($p, true);
        $this->assertNotSame('granted', $this->decision($expiry, $p)['consent']);
        $offer = $this->live();
        $this->enable($offer);
        $this->grant($p);
        config(['outreach_consents.profiles.enabled' => false, 'outreach_consents.profiles.total_access_offer.strategies' => []]);
        $this->assertSame('consent_scope_unknown', $this->decision($offer, $p)['reason']);
    }

    public function test_el_alcance_persistido_no_se_amplia_al_cambiar_o_quitar_texto_global(): void
    {
        $p = $this->person();
        $this->grant($p);
        $unknown = $this->live();
        foreach ([null, ['version' => 'c9-other/2026-12-11.1', 'text' => 'Otro texto, sin aprobación en esta prueba']] as $changed) {
            config(['outreach_consents.legal.commercial' => $changed]);
            $this->assertSame('consent_scope_unknown', $this->decision($unknown, $p)['reason']);
            $this->assertNotSame('granted', $this->decision($this->live(true), $p)['consent']);
        }
    }

    public function test_version_estrecha_con_hash_erroneo_tampoco_se_vuelve_generica(): void
    {
        $p = $this->person();
        $this->resolveConsent($this->requestConsent(['member_id' => $p['member'], 'phone_ref' => $p['ref'], 'legal_version' => OfferConsentAuthorization::EXPIRY_LEGAL_VERSION, 'legal_hash' => str_repeat('a', 64)]));
        config(['outreach_consents.legal.commercial' => null]);
        $this->assertSame('consent_scope_unknown', $this->decision($this->live(), $p)['reason']);
    }

    public function test_copiar_aviso_punto_2_al_perfil_de_oferta_no_amplia_su_alcance(): void
    {
        $this->enable($this->live());
        config(['outreach_consents.profiles.total_access_offer.text' => self::EXPIRY_TEXT]);
        $this->assertNull(OutreachConsentConfig::legalText('commercial', OutreachConsentConfig::TOTAL_ACCESS_PROFILE));
    }

    private function admin(string $name): Admin
    {
        return Admin::create(['name' => $name, 'email' => Str::uuid().'@profiles.test', 'password' => 'synthetic-password', 'role' => Admin::ROLE_SUPER_ADMIN, 'status' => 'active']);
    }

    private function requestPayload(array $p, bool $offer = true): array
    {
        return ['clientRequestId' => (string) Str::uuid(), 'personType' => 'member', 'personId' => $p['user'], 'purpose' => 'commercial', 'source' => 'reception_form', 'evidence' => 'Prueba sintética QA, no corresponde a personas reales', 'legalVersion' => $offer ? self::OFFER_VERSION : OfferConsentAuthorization::EXPIRY_LEGAL_VERSION, 'legalHash' => $offer ? hash('sha256', self::OFFER_TEXT) : OfferConsentAuthorization::EXPIRY_LEGAL_HASH] + ($offer ? ['legalProfile' => OutreachConsentConfig::TOTAL_ACCESS_PROFILE] : []);
    }

    public function test_api_perfil_off_o_texto_ausente_no_registra_y_no_modifica_vencimiento(): void
    {
        $p = $this->person();
        $admin = $this->admin('Registrar QA');
        $data = $this->requestPayload($p);
        $this->postJson('/api/admin/commercial-automation/consents', $data, $this->actingAsAdmin($admin))->assertStatus(409)->assertJsonPath('code', 'consent_legal_text_missing');
        config(['outreach_consents.profiles.enabled' => true]);
        $this->postJson('/api/admin/commercial-automation/consents', $data, $this->actingAsAdmin($admin))->assertStatus(409);
        $this->assertSame(0, DB::table('outreach_consents')->count());
        $this->assertSame(OfferConsentAuthorization::EXPIRY_LEGAL_HASH, OutreachConsentConfig::legalText('commercial')['hash']);
    }

    public function test_api_mismo_actor_no_confirma_idempotencia_y_coexistencia_de_pendientes(): void
    {
        $p = $this->person();
        $offer = $this->live();
        $this->enable($offer);
        $a = $this->admin('Autor QA');
        $b = $this->admin('Revisor QA');
        $data = $this->requestPayload($p);
        $r = $this->postJson('/api/admin/commercial-automation/consents', $data, $this->actingAsAdmin($a))->assertCreated()->assertJsonPath('data.legalProfile', OutreachConsentConfig::TOTAL_ACCESS_PROFILE);
        $uuid = $r->json('data.uuid');
        $this->postJson('/api/admin/commercial-automation/consents', $data, $this->actingAsAdmin($a))->assertOk()->assertJsonPath('meta.replayed', true);
        $this->postJson('/api/admin/commercial-automation/consents', $this->requestPayload($p, false), $this->actingAsAdmin($a))->assertCreated();
        $confirm = ['clientRequestId' => (string) Str::uuid()];
        $this->postJson('/api/admin/commercial-automation/consents/'.$uuid.'/confirm', $confirm, $this->actingAsAdmin($a))->assertForbidden()->assertJsonPath('code', 'four_eyes_required');
        $this->postJson('/api/admin/commercial-automation/consents/'.$uuid.'/confirm', $confirm, $this->actingAsAdmin($b))->assertCreated();
        $this->postJson('/api/admin/commercial-automation/consents/'.$uuid.'/confirm', $confirm, $this->actingAsAdmin($b))->assertOk()->assertJsonPath('meta.replayed', true);
        $this->assertSame('granted', $this->decision($offer, $p)['consent']);
        $this->getJson('/api/admin/commercial-automation/consents?personType=member&personId='.$p['user'], $this->actingAsAdmin($b))->assertOk()->assertJsonPath('data.legalProfiles.total_access_offer.confirmedForCurrentPhone', true)->assertJsonCount(1, 'data.purposes.commercial.pending');
        $this->assertSame(3, DB::table('outreach_consents')->count());
    }

    public function test_baja_comercial_sigue_disponible_con_perfil_off_y_sin_textos_legales(): void
    {
        $p = $this->person();
        $this->enable($this->live());
        $this->grant($p, true);
        $admin = $this->admin('Registrar QA');
        config(['outreach_consents.profiles.enabled' => false, 'outreach_consents.profiles.total_access_offer.text' => null, 'outreach_consents.legal.commercial' => null]);
        $data = ['clientRequestId' => (string) Str::uuid(), 'personType' => 'member', 'personId' => $p['user'], 'purpose' => 'commercial', 'source' => 'member_request', 'evidence' => 'Retirada sintética QA solicitada sin texto legal activo'];
        $this->postJson('/api/admin/commercial-automation/consents/revoke', $data, $this->actingAsAdmin($admin))->assertCreated()->assertJsonPath('data.kind', 'revoked');
        $this->postJson('/api/admin/commercial-automation/consents/revoke', $data, $this->actingAsAdmin($admin))->assertOk()->assertJsonPath('meta.replayed', true);
        $this->assertSame(1, DB::table('outreach_consents')->where('kind', 'revoked')->count());
    }

    public function test_api_baja_entre_registro_y_confirmacion_y_flag_off_frenan(): void
    {
        $p = $this->person();
        $this->enable($this->live());
        $a = $this->admin('Autor QA');
        $b = $this->admin('Revisor QA');
        $r = $this->postJson('/api/admin/commercial-automation/consents', $this->requestPayload($p), $this->actingAsAdmin($a))->assertCreated();
        $uuid = $r->json('data.uuid');
        config(['outreach_consents.profiles.enabled' => false]);
        $this->postJson('/api/admin/commercial-automation/consents/'.$uuid.'/confirm', ['clientRequestId' => (string) Str::uuid()], $this->actingAsAdmin($b))->assertStatus(409)->assertJsonPath('code', 'consent_legal_text_missing');
        $this->enable($this->live());
        $this->revokeConsent(['member_id' => $p['member'], 'phone_ref' => $p['ref']]);
        $this->postJson('/api/admin/commercial-automation/consents/'.$uuid.'/confirm', ['clientRequestId' => (string) Str::uuid()], $this->actingAsAdmin($b))->assertStatus(409)->assertJsonPath('code', 'consent_request_superseded');
    }
}
