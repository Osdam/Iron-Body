<?php

namespace Tests\Feature\Outreach\Preparation;

use App\Services\Outreach\Core\OutreachCatalog;
use App\Services\Outreach\Facts\CatalogDomains;
use App\Services\Outreach\Facts\HistoricalPaidPlanAudience;
use App\Services\Outreach\Facts\HistoricalPlanDomains;
use App\Services\Outreach\Run\DatedCampaignPreparation;
use App\Services\Outreach\Run\OutreachSendGate;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Outreach\Facts\Support\FactsWorld;
use Tests\Feature\UltronStudio\Strategies\StrategyFixtures;
use Tests\TestCase;

class HistoricalCampaignPreparationTest extends TestCase
{
    use FactsWorld;
    use RefreshDatabase;
    use StrategyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-11 20:00:00', 'UTC'));
        config(['outreach.campaign_preparation.enabled' => true]);
        $this->usuariosDesde(880001);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function plans(): void
    {
        $this->plan(['id' => 15, 'name' => 'Legacy QA especial', 'active' => false, 'sellable' => false]);
        $this->plan(['id' => 22, 'name' => 'Legacy QA elite', 'active' => false, 'sellable' => false, 'archived_at' => now()]);
    }

    private function paid(array $person, int $plan = 15, array $extra = []): int
    {
        return (int) DB::table('payments')->insertGetId($extra + [
            'user_id' => $person['user'], 'member_id' => $person['member'], 'plan_id' => $plan,
            'amount' => 100000, 'method' => 'cash', 'status' => 'paid',
            'paid_at' => '2026-10-01 12:00:00', 'created_at' => '2026-10-01 11:00:00', 'updated_at' => '2026-10-01 12:00:00',
        ]);
    }

    private function preview(array $plans = [15, 22]): array
    {
        return (new DatedCampaignPreparation)->preview('qa-total-access', '2026-12-14', $plans, now()->toDateTimeImmutable());
    }

    public function test_off_no_hace_sql_ni_cambia_hash_de_catalogo(): void
    {
        config(['outreach.campaign_preparation.enabled' => false]);
        $queries = [];
        DB::listen(static function (QueryExecuted $q) use (&$queries): void {
            $queries[] = $q->sql;
        });
        $r = $this->preview();
        $this->assertFalse($r['enabled']);
        $this->artisan('outreach:campaign-preparation')->assertSuccessful();
        $this->assertSame([], $queries);
        $this->assertSame('4dc263fab79b04ba9be7700686f31e07db039c6de232b2fd2a3ff46e387f7d7b', OutreachCatalog::hash());
        config(['outreach.campaign_preparation.enabled' => true]);
        $this->assertSame('4dc263fab79b04ba9be7700686f31e07db039c6de232b2fd2a3ff46e387f7d7b', OutreachCatalog::hash());
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        Http::assertNothingSent();
    }

    public function test_dominios_historico_y_vendible_son_distintos_sin_reactivar_planes(): void
    {
        $this->plans();
        $this->assertSame(['historical_plans' => [15, 22]], (new HistoricalPlanDomains)->read());
        $this->assertSame([], (new CatalogDomains)->read()['plans']);
        $this->assertSame([15, 22], (new HistoricalPlanDomains)->validate([22, 15, 22]));
        $this->assertSame(0, DB::table('plans')->where('active', true)->count());
        $this->assertSame(0, DB::table('plans')->where('sellable', true)->count());
    }

    public function test_cobra_historia_canonica_no_plan_actual_ni_telefono(): void
    {
        $this->plans();
        $a = $this->socio(['plan' => 'Otro plan'], ['phone' => '3005550100']);
        $b = $this->socio(['plan' => 'Legacy QA especial'], ['phone' => '3005550100']);
        $pa = $this->paid($a);
        $this->paid($a, 22);
        // B comparte teléfono y etiqueta, pero no tiene compra cobrada.
        $r = (new HistoricalPaidPlanAudience)->read([22, 15], now()->toDateTimeImmutable());
        $this->assertSame(2, $r['paid_rows_considered']);
        $this->assertSame([$a['member']], array_column($r['subjects'], 'canonical_member_id'));
        $this->assertSame([15, 22], $r['subjects'][0]['historical_plan_ids']);
        $this->assertContains($pa, $r['subjects'][0]['payment_ids']);
        $this->assertNotContains($b['member'], array_column($r['subjects'], 'canonical_member_id'));
    }

    public function test_dos_fichas_con_misma_identidad_se_deduplican_y_no_se_confunden_ids_de_usuario(): void
    {
        $this->plans();
        $identity = $this->identity();
        $a = $this->socio([], ['identity_id' => $identity->id]);
        $b = $this->socio([], ['identity_id' => $identity->id]);
        $this->assertNotSame($a['user'], $a['member']);
        $this->paid($a);
        $this->paid($b, 22);
        $r = (new HistoricalPaidPlanAudience)->read([15, 22], now()->toDateTimeImmutable());
        $this->assertCount(1, $r['subjects']);
        $this->assertSame(min($a['member'], $b['member']), $r['subjects'][0]['canonical_member_id']);
        $this->assertCount(2, $r['subjects'][0]['payment_ids']);
    }

    public static function notPaid(): array
    {
        return array_map(static fn ($s): array => [$s], ['cancelled', 'refunded', 'reversed', 'failed', 'pending', 'declined']);
    }

    #[DataProvider('notPaid')]
    public function test_estados_no_cobrados_no_se_vuelven_audiencia(?string $status): void
    {
        $this->plans();
        $a = $this->socio();
        $this->paid($a, 15, ['status' => $status]);
        $this->assertSame([], (new HistoricalPaidPlanAudience)->read([15], now()->toDateTimeImmutable())['subjects']);
    }

    public function test_fechas_futuras_o_nulas_no_prueban_historia_y_created_at_es_fallback_autentico(): void
    {
        $this->plans();
        $a = $this->socio();
        $this->paid($a, 15, ['paid_at' => '2026-12-12 12:00:00']);
        $this->paid($a, 15, ['paid_at' => null, 'created_at' => '2026-12-12 12:00:00']);
        $this->paid($a, 15, ['paid_at' => null, 'created_at' => null]);
        $good = $this->paid($a, 15, ['paid_at' => null]);
        $r = (new HistoricalPaidPlanAudience)->read([15], now()->toDateTimeImmutable());
        $this->assertSame(1, $r['paid_rows_considered']);
        $this->assertSame([$good], $r['subjects'][0]['payment_ids']);
    }

    public function test_conflicto_entre_persona_del_pago_y_usuario_se_excluye_sin_fallback(): void
    {
        $this->plans();
        $a = $this->socio();
        $b = $this->socio();
        $this->paid($a, 15, ['user_id' => $b['user']]);
        $noMember = $this->socio();
        DB::table('members')->where('id', $noMember['member'])->delete();
        $this->paid($noMember, 15, ['member_id' => null]);
        $r = (new HistoricalPaidPlanAudience)->read([15], now()->toDateTimeImmutable());
        $this->assertSame([], $r['subjects']);
        $this->assertSame(['unresolved' => 1, 'conflicting_identity' => 1], $r['excluded_identity_rows']);
    }

    public function test_edad_desconocida_y_menores_se_cuentan_sin_dar_consentimiento_para_oferta(): void
    {
        $this->plans();
        foreach ([['birth_date' => '1990-01-01'], ['birth_date' => null, 'is_minor' => false], ['birth_date' => '2015-01-01']] as $m) {
            $this->paid($this->socio(['birth_date' => null], $m));
        }
        $r = $this->preview();
        $this->assertSame(1, $r['counts']['adults']);
        $this->assertSame(1, $r['counts']['minors']);
        $this->assertSame(1, $r['counts']['age_unknown']);
        $this->assertSame(0, $r['counts']['offer_consent_verified']);
        $this->assertFalse($r['operational_strategy']);
    }

    public function test_preview_es_solo_lectura_no_mueve_facturas_eventos_c9_jobs_o_caja(): void
    {
        $this->plans();
        $this->paid($this->socio());
        $tables = ['payments', 'plans', 'users', 'members', 'outreach_consents', 'commercial_events', 'outreach_jobs', 'marketing_messages'];
        $before = [];
        foreach ($tables as $t) {
            $before[$t] = DB::table($t)->orderBy('id')->get()->toJson();
        }
        $writes = [];
        DB::listen(static function (QueryExecuted $q) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|alter|drop|create|truncate)\b/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $this->preview();
        $this->assertSame([], $writes);
        foreach ($tables as $t) {
            $this->assertSame($before[$t], DB::table($t)->orderBy('id')->get()->toJson(), $t);
        }
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        Http::assertNothingSent();
    }

    public function test_clave_preparacion_estable_al_reordenar_planes_y_cambia_con_fecha_sin_claim(): void
    {
        $this->plans();
        $this->paid($this->socio());
        $a = $this->preview([15, 22]);
        $b = $this->preview([22, 15, 22]);
        $this->assertSame($a['preparation_cycle_key'], $b['preparation_cycle_key']);
        $c = (new DatedCampaignPreparation)->preview('qa-total-access', '2026-12-15', [15, 22], now()->toDateTimeImmutable());
        $this->assertNotSame($a['preparation_cycle_key'], $c['preparation_cycle_key']);
        $this->assertSame(0, DB::table('outreach_canary_claims')->count());
        $this->assertSame(0, DB::table('outreach_enrollments')->count());
    }

    public function test_interseccion_de_canarios_no_hereda_historial_ni_consentimientos(): void
    {
        $this->plans();
        $a = $this->socio([], ['id' => 913]);
        $this->socio([], ['id' => 5846]);
        $this->paid($a);
        $r = $this->preview();
        $this->assertSame([true, false, false], array_column($r['canary_intersection'], 'in_historical_cohort'));
        $this->assertSame([913, 5846, 6431], array_column($r['canary_intersection'], 'canonical_member_id'));
        $this->assertSame([false, false, false], array_column($r['canary_intersection'], 'offer_consent_verified'));
    }

    public function test_cli_exige_persona_y_permisos_y_oculta_ids_fuente_por_defecto(): void
    {
        $this->plans();
        $this->paid($this->socio());
        $args = ['--campaign-key' => 'qa-total-access', '--on' => '2026-12-14'];
        $this->artisan('outreach:campaign-preparation', $args)->assertExitCode(2);
        $this->strategyFlags();
        $this->grantStrategyPermissions();
        [$actor] = $this->bootstrapPair();
        $this->artisan('outreach:campaign-preparation', $args + ['--by' => (string) $actor->id])
            ->expectsOutputToContain('"read_only":true')->doesntExpectOutputToContain('payment_ids')->assertSuccessful();
        $this->assertSame(0, DB::table('ultron_studio_strategies')->count());
        Http::assertNothingSent();
    }

    public function test_plan_ajeno_y_fecha_imposible_fallan_sin_historia_inventada(): void
    {
        $this->plans();
        try {
            (new HistoricalPlanDomains)->validate([999]);
            $this->fail('plan not found');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('historical_plan_not_found', $e->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        (new DatedCampaignPreparation)->preview('qa-total-access', '2026-02-30', [15], now()->toDateTimeImmutable());
    }

    public function test_cli_usa_cache_en_memoria_y_no_escribe_cache_persistente_en_preview(): void
    {
        $this->plans();
        $this->paid($this->socio());
        $this->strategyFlags();
        $this->grantStrategyPermissions();
        [$actor] = $this->bootstrapPair();
        config(['cache.default' => 'database']);
        $writes = [];
        DB::listen(static function (QueryExecuted $q) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|alter|drop|create|truncate)\b/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $this->artisan('outreach:campaign-preparation', ['--by' => (string) $actor->id, '--campaign-key' => 'qa-total-access', '--on' => '2026-12-14'])->assertSuccessful();
        $this->assertSame([], $writes);
        $this->assertSame('database', config('cache.default'));
    }
}
