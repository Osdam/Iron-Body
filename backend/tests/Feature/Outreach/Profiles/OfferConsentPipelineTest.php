<?php

namespace Tests\Feature\Outreach\Profiles;

use App\Models\MarketingMessage;
use App\Services\Marketing\WhatsappOutboxService;
use App\Services\Outreach\Facts\PhoneRef;
use App\Services\Outreach\Run\OutreachConsentConfig;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\WhatsappC9Authorization;
use App\Services\Outreach\Run\WhatsappRetrySafety;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Outreach\Schema\OutreachConsentFixtures;
use Tests\Feature\Outreach\W9\Support\W9World;
use Tests\TestCase;

/** Proveedor falso y dobles privados; no modifica la constante de Gate. */
class OfferConsentPipelineTest extends TestCase
{
    use OutreachConsentFixtures;
    use RefreshDatabase;
    use W9World;

    private const NOW = '2026-11-17 15:00:00';

    private const VERSION = 'c9-wa-total-access/2026-12-11.1';

    private const TEXT = 'Autorización sintética QA exclusivamente para probar la oferta, sin autorización real.';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        config(['commercial.events_enabled' => true]);
        $this->app->instance(WhatsappC9Authorization::class, new WhatsappC9Authorization(static fn (): bool => true));
        $this->app->instance(WhatsappRetrySafety::class, new WhatsappRetrySafety(static fn (): bool => true));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function world(bool $correctScope = true, bool $enabled = true): array
    {
        $this->whatsappLive();
        $this->metaOn();
        $template = $this->whatsappTemplate();
        $this->metaCheck($template);
        $live = $this->whatsappStrategy($template);
        $member = $this->qualifyingMember(self::utcAt(self::NOW), 5, '3001234567');
        config([
            'outreach.whatsapp.verified_destinations_enabled' => true,
            'outreach_consents.require_confirmed_whatsapp_commercial' => true,
            'outreach_consents.profiles.enabled' => $enabled,
            'outreach_consents.profiles.total_access_offer' => ['version' => self::VERSION, 'text' => self::TEXT, 'strategies' => [
                $live['strategyUuid'] => ['version_uuid' => $live['versionUuid'], 'content_hash' => $live['contentHash'], 'profile' => OutreachConsentConfig::TOTAL_ACCESS_PROFILE],
            ]],
        ]);
        $request = $this->requestConsent(['member_id' => $member['member'], 'phone_ref' => PhoneRef::fromRaw('3001234567'),
            'legal_version' => $correctScope ? self::VERSION : 'c9-wa-comercial/2026-12-10.2',
            'legal_hash' => $correctScope ? hash('sha256', self::TEXT) : '353d28f15d8a034f74a26c5fc143436e72bfcf130ad78038f9db4bcde54b9ab8', 'created_at' => now()]);
        $this->resolveConsent($request, 'granted', ['created_at' => now()]);
        $planner = $this->openPlanner();
        $planner->sweep(now(), true);
        $planned = $planner->planDue(now());
        Carbon::setTestNow(now()->addMinutes(15));

        return compact('member', 'live', 'planned');
    }

    private function waiting(): array
    {
        $p = $this->world();
        $this->assertSame(1, $p['planned']['planned'], json_encode($p['planned']).json_encode(DB::table('outreach_decisions')->get(['reasons'])));
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::sequence()->push(['error' => ['message' => 'Rate limit hit', 'code' => 130429]], 429)->push(['messages' => [['id' => 'wamid.OFFER_SCOPE_QA']]], 200)]);
        $result = $this->openDispatcher()->dispatch(now(), null, true);
        $this->assertSame(['started' => 1], $result['results'], json_encode($result).json_encode(DB::table('outreach_decisions')->get(['reasons'])));
        $p['message'] = MarketingMessage::query()->sole();
        $this->assertSame('failed', $p['message']->status);
        $this->assertSame(1, $p['message']->send_attempts);
        Carbon::setTestNow(now()->addMinutes(2));

        return $p;
    }

    public function test_punto_2_no_planifica_la_oferta_y_el_flag_off_tampoco(): void
    {
        $p = $this->world(false);
        $this->assertSame(0, $p['planned']['planned']);
        $this->assertSame(0, DB::table('outreach_jobs')->count());
        Http::assertNothingSent();
    }

    public function test_el_perfil_off_impide_planificar_con_consentimiento_de_oferta(): void
    {
        $p = $this->world(true, false);
        $this->assertSame(0, $p['planned']['planned']);
        $this->assertSame(0, DB::table('outreach_jobs')->count());
        Http::assertNothingSent();
    }

    public function test_perfil_correcto_revalida_en_canal_dispatch_y_retry_sin_otra_reserva(): void
    {
        $p = $this->waiting();
        $before = DB::table('outreach_budget_counters')->orderBy('scope')->get()->toJson();
        $this->assertTrue(app(WhatsappOutboxService::class)->deliver($p['message']->fresh(), '573001234567')['sent']);
        $this->assertSame(1, MarketingMessage::count());
        $this->assertSame(1, DB::table('outreach_jobs')->count());
        $this->assertSame($before, DB::table('outreach_budget_counters')->orderBy('scope')->get()->toJson());
        Http::assertSentCount(2);
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
    }

    public function test_baja_despues_del_plan_cancela_sin_http(): void
    {
        $p = $this->world();
        $this->assertSame(1, $p['planned']['planned']);
        $this->revokeConsent(['member_id' => $p['member']['member'], 'phone_ref' => PhoneRef::fromRaw('3001234567'), 'created_at' => now()]);
        $result = $this->openDispatcher()->dispatch(now(), null, true);
        $this->assertSame(['denied' => 1], $result['results']);
        $this->assertSame(0, MarketingMessage::count());
        Http::assertNothingSent();
    }

    public function test_baja_despues_del_429_impide_segundo_post(): void
    {
        $p = $this->waiting();
        $this->revokeConsent(['member_id' => $p['member']['member'], 'phone_ref' => PhoneRef::fromRaw('3001234567'), 'created_at' => now()]);
        $r = app(WhatsappOutboxService::class)->deliver($p['message']->fresh(), '573001234567');
        $this->assertFalse($r['sent']);
        $this->assertSame('no_consent_for_purpose_channel', $r['reason']);
        Http::assertSentCount(1);
    }

    public function test_eliminar_registry_y_apagar_perfil_no_recurre_a_c9_punto_2_en_retry(): void
    {
        $p = $this->waiting();
        $this->resolveConsent($this->requestConsent(['member_id' => $p['member']['member'], 'phone_ref' => PhoneRef::fromRaw('3001234567'),
            'legal_version' => 'c9-wa-comercial/2026-12-10.2', 'legal_hash' => '353d28f15d8a034f74a26c5fc143436e72bfcf130ad78038f9db4bcde54b9ab8', 'created_at' => now()]), 'granted', ['created_at' => now()]);
        config(['outreach_consents.profiles.enabled' => false, 'outreach_consents.profiles.total_access_offer.strategies' => [], 'outreach_consents.legal.commercial' => null]);
        $r = app(WhatsappOutboxService::class)->deliver($p['message']->fresh(), '573001234567');
        $this->assertFalse($r['sent']);
        $this->assertSame('consent_scope_unknown', $r['reason']);
        Http::assertSentCount(1);
    }
}
