<?php

namespace Tests\Feature\Outreach\W9;

use App\Models\MarketingMessage;
use App\Services\Marketing\WhatsappOutboxService;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\OutreachStop;
use App\Services\Outreach\Run\WhatsappRetrySafety;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Outreach\Schema\OutreachConsentFixtures;
use Tests\Feature\Outreach\W9\Support\W9World;
use Tests\TestCase;

/** La vía permitida solo se ensaya con la constante abierta en una copia del banco. */
class StrictWhatsappRetrySafetyTest extends TestCase
{
    use OutreachConsentFixtures;
    use RefreshDatabase;
    use W9World;

    private const NOW = '2026-11-17 15:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        config(['commercial.events_enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function waiting(bool $requireOpen = true): array
    {
        if ($requireOpen && ! OutreachSendGate::sendsEnabledInCode()) {
            $this->markTestSkipped('Solo banco aislado sends-open: nunca se abre la constante del árbol compartido.');
        }
        $p = $this->plannedWhatsappJob(self::utcAt(self::NOW));
        $ref = PhoneRef::fromRaw('3001234567');
        $r = $this->requestConsent([
            'subject_key' => $p['member']['key'], 'member_id' => $p['member']['member'],
            'phone_ref' => $ref, 'created_at' => now(),
        ]);
        $this->resolveConsent($r, 'granted', ['created_at' => now()]);
        config(['outreach_consents.require_confirmed_whatsapp_commercial' => true]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Rate limit hit', 'code' => 130429]], 429)
            ->push(['messages' => [['id' => 'wamid.STRICT_RETRY']]], 200)]);
        $result = $this->openDispatcher()->dispatch(now(), null, true);
        $this->assertSame(['started' => 1], $result['results']);
        $m = MarketingMessage::query()->sole();
        $this->assertSame('failed', $m->status);
        $this->assertSame(1, $m->send_attempts);
        $this->assertNotNull($m->next_attempt_at);
        $p['message'] = $m;
        $p['phone_ref'] = $ref;
        Carbon::setTestNow(now()->addMinutes(2));

        return $p;
    }

    private function retry(array $p, ?string $reason): void
    {
        $m = $p['message']->fresh();
        $result = app(WhatsappOutboxService::class)->deliver($m, '573001234567');
        $this->assertSame($reason === null, $result['sent']);
        if ($reason !== null) {
            $this->assertSame($reason, $result['reason']);
            $this->assertSame('dead', $m->fresh()->status);
            Http::assertSentCount(1);
        } else {
            $this->assertSame('sent', $m->fresh()->status);
            Http::assertSentCount(2);
        }
    }

    public function test_la_constante_de_codigo_sigue_siendor_obligatoria_en_reintentos(): void
    {
        $p = $this->waiting(false);
        $this->retry($p, OutreachSendGate::sendsEnabledInCode() ? null : 'sends_disabled_in_code');
    }

    public function test_c9_vigente_permite_el_mismo_mensaje_sin_otra_reserva_ni_contacto(): void
    {
        $p = $this->waiting();
        $before = DB::table('outreach_budget_counters')->orderBy('scope')->get()->toJson();
        $this->retry($p, null);
        $this->assertSame($before, DB::table('outreach_budget_counters')->orderBy('scope')->get()->toJson());
        $this->assertSame(1, DB::table('outreach_jobs')->count());
        $this->assertSame(1, MarketingMessage::count());
    }

    public function test_revocacion_c9_tras_primer_intento_gana_a_lead_granted(): void
    {
        $p = $this->waiting();
        $this->revokeConsent([
            'subject_key' => $p['member']['key'], 'member_id' => $p['member']['member'],
            'phone_ref' => $p['phone_ref'], 'created_at' => now(),
        ]);
        $this->assertSame('granted', DB::table('marketing_leads')->where('id', $p['member']['lead'])->value('consent_status'));
        $this->retry($p, 'no_consent_for_purpose_channel');
    }

    public function test_cambio_del_numero_nunca_traslada_un_permiso_o_un_mensaje(): void
    {
        $p = $this->waiting();
        DB::table('marketing_leads')->where('id', $p['member']['lead'])->update(['phone' => '3009998877']);
        $this->retry($p, 'whatsapp_identity_changed');
    }

    public function test_una_negativa_legacy_de_otra_ficha_gana_a_c9_y_al_lead_actual(): void
    {
        $p = $this->waiting();
        DB::table('marketing_leads')->insert([
            'channel' => 'whatsapp', 'source' => 'inbound', 'status' => 'new',
            'member_id' => $p['member']['member'], 'phone' => '3001234567',
            'consent_status' => 'denied', 'do_not_contact' => false,
            'created_at' => now()->subYear(), 'updated_at' => now()->subYear(),
        ]);
        $this->retry($p, 'no_consent_for_purpose_channel');
    }

    public function test_estrategia_pausada_despues_del_primer_intento_no_reintenta(): void
    {
        $p = $this->waiting();
        $this->pauseStrategy($p['live']);
        $this->retry($p, 'strategy_moved');
    }

    public function test_cierre_de_inscripcion_detiene_la_entrega_pendiente(): void
    {
        $p = $this->waiting();
        DB::table('outreach_enrollments')->where('id', $p['job']->enrollment_id)->update([
            'status' => 'exited', 'exit_reason' => 'context_changed', 'ended_at' => now(), 'status_changed_at' => now(),
        ]);
        $this->retry($p, 'enrollment_closed');
    }

    public function test_fuera_de_horario_y_dia_presupuestado_no_sale(): void
    {
        $p = $this->waiting();
        config(['outreach.own_hours' => 'L-V 16:00-17:00']);
        $this->retry($p, 'outside_strategy_schedule');
    }

    public function test_parada_global_y_canal_apagado_tienen_efecto_antes_de_meta(): void
    {
        $p = $this->waiting();
        app(OutreachStop::class)->stopAll('Parada de prueba', null);
        $this->retry($p, 'outreach_brake_active');
    }

    public function test_canal_apagado_detiene_un_reintento_previamente_autorizado(): void
    {
        $p = $this->waiting();
        config(['outreach.whatsapp.enabled' => false]);
        $this->retry($p, 'channel_disabled');
    }

    public function test_la_validacion_es_de_solo_lectura_y_no_reclama_otro_trabajo(): void
    {
        $p = $this->waiting();
        $tables = ['outreach_consents', 'outreach_jobs', 'outreach_enrollments', 'outreach_outcomes', 'outreach_budget_counters'];
        $snapshot = fn () => json_encode(collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()->all()])->all());
        $before = $snapshot();
        $this->assertNull(app(WhatsappRetrySafety::class)->refusal((string) $p['job']->uuid, (int) $p['message']->id, '573001234567', now()->toDateTimeImmutable()));
        $this->assertSame($before, $snapshot());
        Http::assertSentCount(1);
    }
}
