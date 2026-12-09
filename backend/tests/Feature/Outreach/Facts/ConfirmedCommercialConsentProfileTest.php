<?php

namespace Tests\Feature\Outreach\Facts;

use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Facts\OutreachConsentFacts;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\SubjectKey;
use App\Services\Outreach\Run\OutreachConsentConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Outreach\Facts\Support\FactsWorld;
use Tests\Feature\Outreach\Schema\OutreachConsentFixtures;
use Tests\Feature\Outreach\Schema\OutreachSchemaFixtures;
use Tests\TestCase;

class ConfirmedCommercialConsentProfileTest extends TestCase
{
    use FactsWorld;
    use OutreachConsentFixtures;
    use OutreachSchemaFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        OutreachConsentFacts::forgetLedger();
        parent::tearDown();
    }

    private function person(): array
    {
        $s = $this->socio();
        $lead = $this->lead(['member_id' => $s['member'], 'phone' => '3001110001', 'consent_status' => 'granted']);
        $this->conversation($lead, ['last_inbound_at' => self::utc('2026-11-22 15:00:00')]);

        return $s + ['lead' => $lead, 'key' => SubjectKey::member($s['member']), 'ref' => (string) PhoneRef::fromRaw('3001110001')];
    }

    private function state(array $person, string $purpose = 'commercial'): string
    {
        $snapshot = $this->snap([$person['key']], '2026-11-22 16:00:00', CoreProjection::selectionFor([]));

        return CoreProjection::policyInput($snapshot->subject($person['key']), $purpose, $snapshot->global)['consent']['whatsapp'];
    }

    public function test_legacy_granted_sin_prueba_no_autoriza_y_el_perfil_anterior_se_conserva(): void
    {
        $person = $this->person();
        config(['outreach_consents.require_confirmed_whatsapp_commercial' => false]);
        $this->assertSame('granted', $this->state($person));
        config(['outreach_consents.require_confirmed_whatsapp_commercial' => true]);
        $this->assertSame('missing', $this->state($person));
        $this->assertSame('granted', $this->state($person, 'service'), 'No modifica las respuestas de servicio');
    }

    public function test_solo_una_confirmacion_c9_actual_concede_y_retirar_gana(): void
    {
        config(['outreach_consents.require_confirmed_whatsapp_commercial' => true]);
        $p = $this->person();
        $request = $this->requestConsent(['member_id' => $p['member'], 'phone_ref' => $p['ref']]);
        $this->assertSame('missing', $this->state($p), 'Solicitar no equivale a conceder');
        $this->resolveConsent($request);
        $this->assertSame('granted', $this->state($p));
        $this->revokeConsent(['member_id' => $p['member'], 'phone_ref' => $p['ref']]);
        $this->assertSame('denied', $this->state($p), 'La retirada gana aunque el lead siga granted');
    }

    public function test_cambiar_numero_o_finalidad_no_recicla_autorizacion(): void
    {
        config(['outreach_consents.require_confirmed_whatsapp_commercial' => true]);
        $p = $this->person();
        $this->resolveConsent($this->requestConsent(['member_id' => $p['member'], 'phone_ref' => $p['ref']]));
        $this->assertSame('granted', $this->state($p));
        $this->assertSame('missing', $this->state($p, 'collections'));
        DB::table('marketing_leads')->where('id', $p['lead'])->update(['phone' => '3001110002']);
        $this->assertSame('missing', $this->state($p));
    }

    public function test_una_negativa_no_se_sustituye_por_una_confirmacion(): void
    {
        config(['outreach_consents.require_confirmed_whatsapp_commercial' => true]);
        $p = $this->person();
        $this->resolveConsent($this->requestConsent(['member_id' => $p['member'], 'phone_ref' => $p['ref']]));
        DB::table('marketing_leads')->where('id', $p['lead'])->update(['do_not_contact' => true]);
        $this->assertNotSame('granted', $this->state($p));
    }

    public function test_valores_de_configuracion_ilegibles_no_suprimen_el_control(): void
    {
        foreach ([true, null, 'invalid', 0, 'false'] as $value) {
            config(['outreach_consents.require_confirmed_whatsapp_commercial' => $value]);
            $this->assertTrue(OutreachConsentConfig::requiresConfirmedCommercialWhatsapp());
        }
        config(['outreach_consents.require_confirmed_whatsapp_commercial' => false]);
        $this->assertFalse(OutreachConsentConfig::requiresConfirmedCommercialWhatsapp());
    }
}
