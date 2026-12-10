<?php

namespace Tests\Feature\Outreach\W9;

use App\Services\Audit\AuditTrail;
use App\Services\Outreach\Facts\CoreProjection;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Facts\SubjectFacts;
use App\Services\Outreach\Facts\SubjectKey;
use App\Services\Outreach\Facts\WhatsappDestination;
use App\Services\Outreach\Facts\WhatsappRecipient;
use App\Services\Outreach\Run\OutreachException;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\OutreachWhatsappDestinations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Outreach\W9\Support\W9World;
use Tests\TestCase;

/**
 * Revisión adversarial independiente. Personas, números y evidencias son
 * fixtures sintéticos SQLite; nada acredita consentimientos reales ni toca
 * producción. No gira la constante de envíos y no realiza solicitudes HTTP.
 */
class WhatsappVerifiedDestinationsAdversarialTest extends TestCase
{
    use RefreshDatabase;
    use W9World;

    private const NOW = '2026-12-10 18:00:00';

    private int $destinationSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('v', 32)),
            'meta.enabled' => false,
            'outreach.whatsapp.verified_destinations_enabled' => true,
            'outreach_consents.require_confirmed_whatsapp_commercial' => true,
        ]);
        $this->threePeople();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_la_preparacion_con_flag_apagada_es_inerte_y_no_crea_hilos(): void
    {
        config(['outreach.whatsapp.verified_destinations_enabled' => false]);
        $fixture = $this->verifiedFixture();
        $result = $this->register($fixture);

        $this->assertFalse($result['replayed']);
        $this->assertDatabaseHas(WhatsappDestination::TABLE, ['uuid' => $result['uuid']]);
        $this->assertNull((new WhatsappRecipient)->leadFor($fixture['key']));
        $this->assertSame(0, DB::table('outreach_consents')->count());
        $this->assertNoCommunication();
    }

    public function test_el_destino_verificado_no_inventa_consentimiento(): void
    {
        $fixture = $this->verifiedFixture();
        $this->register($fixture);
        $subject = $this->snapshot($fixture);

        $this->assertSame($fixture['lead'], (new WhatsappRecipient)->leadFor($fixture['key']));
        $this->assertTrue($subject->fact('subject.has_whatsapp_identity'));
        $this->assertFalse($subject->policy('c9.whatsapp.commercial.granted'));
        $this->assertSame('missing', CoreProjection::consentFor($subject->policy, 'whatsapp', 'commercial'));
        $this->assertSame('unknown', DB::table('marketing_leads')->where('id', $fixture['lead'])->value('consent_status'));
        $this->assertNoCommunication();
    }

    public function test_repetir_la_misma_operacion_no_duplica_registro_ni_auditoria(): void
    {
        $fixture = $this->verifiedFixture();
        $first = $this->register($fixture);
        $again = $this->register($fixture);

        $this->assertSame($first['uuid'], $again['uuid']);
        $this->assertTrue($again['replayed']);
        $this->assertSame(1, DB::table(WhatsappDestination::TABLE)->count());
        $this->assertSame(1, $this->destinationAudits());
        $changed = $fixture;
        $changed['input']['evidence'] = 'Otra referencia sintética para probar el conflicto.';
        $this->assertDomain('destination_idempotency_conflict', fn () => $this->register($changed));
        $changed['input'] = array_replace($fixture['input'], ['clientRequestId' => (string) Str::uuid()]);
        $this->assertDomain('destination_already_registered', fn () => $this->register($changed));
        $this->assertSame(1, $this->destinationAudits());
    }

    public function test_cambios_actuales_de_numero_proveedor_o_canal_invalidan_la_identidad(): void
    {
        foreach (['member_phone', 'lead_phone', 'provider', 'channel'] as $change) {
            $fixture = $this->verifiedFixture();
            $this->register($fixture);
            $this->assertSame($fixture['lead'], (new WhatsappRecipient)->leadFor($fixture['key']));
            match ($change) {
                'member_phone' => DB::table('members')->where('id', $fixture['member'])->update(['phone' => '3005550999']),
                'lead_phone' => DB::table('marketing_leads')->where('id', $fixture['lead'])->update(['phone' => '3005550999']),
                'provider' => DB::table('marketing_leads')->where('id', $fixture['lead'])->update(['meta_user_id' => null]),
                'channel' => DB::table('marketing_leads')->where('id', $fixture['lead'])->update(['channel' => 'instagram']),
            };
            $this->assertNull((new WhatsappRecipient)->leadFor($fixture['key']), $change);
            $this->assertFalse($this->snapshot($fixture)->fact('subject.has_whatsapp_identity'), $change);
        }
        $this->assertNoCommunication();
    }

    public function test_retirar_la_designacion_no_cae_silenciosamente_a_un_hilo_distinto(): void
    {
        $fixture = $this->verifiedFixture();
        $result = $this->register($fixture);
        $otherLead = $this->lead(['member_id' => $fixture['member'], 'phone' => $fixture['phone']]);
        $this->conversation($otherLead); // Hilo de fixture: jamás una conversación real.
        $before = DB::table(WhatsappDestination::TABLE)->first();

        $service = new OutreachWhatsappDestinations;
        $service->revoke($fixture['request'], $result['uuid'], 'Retirada sintética de la designación verificada.');
        $service->revoke($fixture['request'], $result['uuid'], 'Retirada sintética de la designación verificada.');

        $this->assertNull((new WhatsappRecipient)->leadFor($fixture['key']));
        $this->assertFalse($this->snapshot($fixture)->fact('subject.has_whatsapp_identity'));
        $this->assertNotNull(DB::table(WhatsappDestination::TABLE)->value('revoked_at'));
        $this->assertSame($before->verified_at, DB::table(WhatsappDestination::TABLE)->value('verified_at'));
        $this->assertSame(2, $this->destinationAudits());
        $this->assertSame(0, DB::table('marketing_messages')->count());
        Http::assertNothingSent();
    }

    public function test_reasignar_el_lead_no_traslada_la_verificacion_a_otra_persona(): void
    {
        $fixture = $this->verifiedFixture();
        $this->register($fixture);
        $other = $this->socio([], ['phone' => '3005550998']);
        DB::table('marketing_leads')->where('id', $fixture['lead'])->update(['member_id' => $other['member']]);

        $this->assertNull((new WhatsappRecipient)->leadFor($fixture['key']));
        $this->assertNull((new WhatsappRecipient)->leadFor(SubjectKey::member($other['member'])));
        $this->assertNoCommunication();
    }

    public function test_phone_ref_de_la_foto_coincide_con_el_destino_designado_aunque_otro_lead_sea_mas_reciente(): void
    {
        $fixture = $this->verifiedFixture();
        $result = $this->register($fixture);
        $this->lead(['member_id' => $fixture['member'], 'channel' => 'instagram', 'phone' => '3005550996']);

        $this->assertSame($fixture['lead'], (new WhatsappRecipient)->leadFor($fixture['key']));
        $this->assertSame(PhoneRef::fromRaw($fixture['phone']), $this->snapshot($fixture)->phoneRef);
        (new OutreachWhatsappDestinations)->revoke($fixture['request'], $result['uuid'], 'Retirada sintética del destino para probar la foto.');
        $this->assertNull($this->snapshot($fixture)->phoneRef, 'Una designación retirada no puede reservar cupo para otro teléfono.');
        $this->assertNoCommunication();
    }

    public function test_edad_desconocida_imposible_menor_o_ficha_inactiva_fallan_cerrado(): void
    {
        foreach ([
            ['birth_date' => '1990-02-31'],
            ['birth_date' => null],
            ['birth_date' => '2015-01-01'],
            ['birth_date' => '2030-01-01'],
            ['is_minor' => true],
            ['status' => 'inactive'],
        ] as $invalid) {
            $fixture = $this->verifiedFixture($invalid);
            $this->assertDomain('adult_identity_required', fn () => $this->register($fixture));
        }
        $this->assertSame(0, DB::table(WhatsappDestination::TABLE)->count());
        $this->assertSame(0, $this->destinationAudits());
    }

    public function test_las_negativas_y_valores_ilegibles_no_admiten_el_registro(): void
    {
        foreach ([['do_not_contact' => true], ['consent_status' => 'denied'], ['consent_status' => 'not_a_known_value']] as $invalid) {
            $fixture = $this->verifiedFixture([], $invalid);
            $this->assertDomain('destination_contact_blocked', fn () => $this->register($fixture));
        }
        $this->assertSame(0, DB::table(WhatsappDestination::TABLE)->count());
        $this->assertNoCommunication();
    }

    public function test_numero_compartido_o_phone_ref_obsoleto_no_crean_registros(): void
    {
        $fixture = $this->verifiedFixture();
        $fixture['input']['phoneRef'] = (string) PhoneRef::fromRaw('3005550997');
        $this->assertDomain('destination_phone_changed', fn () => $this->register($fixture));
        $fixture['input']['phoneRef'] = (string) PhoneRef::fromRaw($fixture['phone']);
        $this->socio([], ['phone' => $fixture['phone']]);
        $this->assertDomain('destination_ambiguous', fn () => $this->register($fixture));
        $this->assertSame(0, DB::table(WhatsappDestination::TABLE)->count());
    }

    public function test_todas_las_atestaciones_y_el_actor_verificado_son_obligatorios(): void
    {
        $fixture = $this->verifiedFixture();
        foreach (['identityAttested', 'numberOwnershipAttested', 'providerIdentityAttested'] as $key) {
            $changed = $fixture;
            $changed['input'][$key] = false;
            $this->assertDomain('validation_failed', fn () => $this->register($changed));
        }
        $fixture['request']->attributes->set('auth_admin', $this->unboundAccount());
        $this->assertDomain('person_binding_required', fn () => $this->register($fixture));
        $fixture['request']->attributes->remove('auth_admin');
        $this->assertDomain('person_required', fn () => $this->register($fixture));
        $this->assertSame(0, DB::table(WhatsappDestination::TABLE)->count());
    }

    public function test_fallo_de_auditoria_deshace_la_operacion_completa(): void
    {
        $fixture = $this->verifiedFixture();
        $before = (array) DB::table('marketing_leads')->where('id', $fixture['lead'])->first();
        $audit = new class extends AuditTrail
        {
            public function record(Request $request, array $evento): void
            {
                throw new RuntimeException('synthetic audit failure');
            }
        };
        try {
            (new OutreachWhatsappDestinations($audit))->verify($fixture['request'], $fixture['input']);
            $this->fail('La operación debe fallar si no se escribe la auditoría.');
        } catch (RuntimeException $e) {
            $this->assertSame('synthetic audit failure', $e->getMessage());
        }
        $this->assertSame(0, DB::table(WhatsappDestination::TABLE)->count());
        $this->assertSame(0, $this->destinationAudits());
        $this->assertSame($before, (array) DB::table('marketing_leads')->where('id', $fixture['lead'])->first());
        $this->assertNoCommunication();
    }

    public function test_revertir_la_migracion_no_borra_destinos_ni_su_auditoria(): void
    {
        $fixture = $this->verifiedFixture();
        $this->register($fixture);
        $before = (array) DB::table(WhatsappDestination::TABLE)->sole();
        $audits = $this->destinationAudits();
        $migration = require database_path('migrations/2026_12_10_180001_create_outreach_whatsapp_destinations_table.php');

        try {
            $migration->down();
            $this->fail('La reversión debe conservar el historial de destinos ya registrados.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Conserva el registro auditado', $e->getMessage());
        }
        $this->assertSame($before, (array) DB::table(WhatsappDestination::TABLE)->sole());
        $this->assertSame($audits, $this->destinationAudits());
        $this->assertNoCommunication();
    }

    private function verifiedFixture(array $memberOverrides = [], array $leadOverrides = []): array
    {
        $phone = '300555'.str_pad((string) ++$this->destinationSequence, 4, '0', STR_PAD_LEFT);
        $person = $this->socio([], array_replace(['phone' => $phone], $memberOverrides));
        $lead = $this->lead(array_replace([
            'member_id' => $person['member'], 'phone' => $phone, 'meta_user_id' => '57'.$phone, 'consent_status' => 'unknown',
        ], $leadOverrides));
        $request = Request::create('/ops/synthetic-verification', 'POST');
        $request->attributes->set('auth_admin', $this->threePeople()['ana']);

        return [
            'member' => $person['member'], 'lead' => $lead, 'phone' => $phone,
            'key' => SubjectKey::member($person['member']), 'request' => $request,
            'input' => [
                'memberId' => $person['member'], 'leadId' => $lead, 'phoneRef' => (string) PhoneRef::fromRaw($phone),
                'clientRequestId' => (string) Str::uuid(), 'authorizationReference' => 'SYNTHETIC-REVIEW-ONLY',
                'evidence' => 'Evidencia enteramente sintética de identidad y titularidad; sin consentimiento real.',
                'identityAttested' => true, 'numberOwnershipAttested' => true, 'providerIdentityAttested' => true,
            ],
        ];
    }

    private function register(array $fixture): array
    {
        return (new OutreachWhatsappDestinations)->verify($fixture['request'], $fixture['input']);
    }

    private function snapshot(array $fixture): SubjectFacts
    {
        return $this->snap([$fixture['key']], self::NOW, CoreProjection::selectionFor([]))->subject($fixture['key']);
    }

    private function assertDomain(string $code, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Se esperaba un rechazo del dominio: '.$code);
        } catch (OutreachException $e) {
            $this->assertSame($code, $e->errorCode);
            $this->assertContains($e->status, [403, 409, 422]);
        }
    }

    private function destinationAudits(): int
    {
        return DB::table('audit_logs')->where('entity', 'whatsapp_destination')->count();
    }

    private function assertNoCommunication(): void
    {
        $this->assertSame(0, DB::table('marketing_conversations')->count());
        $this->assertSame(0, DB::table('marketing_messages')->count());
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        Http::assertNothingSent();
    }
}
