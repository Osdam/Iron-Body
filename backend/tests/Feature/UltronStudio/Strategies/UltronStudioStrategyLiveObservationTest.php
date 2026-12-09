<?php

namespace Tests\Feature\UltronStudio\Strategies;

use App\Models\UltronStudio\StudioStrategyVersion;
use App\Services\UltronStudio\StudioStrategyEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Outreach\Run\Support\RunWorld;
use Tests\TestCase;

/** P9-11: la sombra no sustituye las 24 horas de observación del canario real. */
class UltronStudioStrategyLiveObservationTest extends TestCase
{
    use RefreshDatabase;
    use RunWorld;

    private const NOW = '2026-12-09 15:00:00';

    private array $live;

    private int $template;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->subDays(3));
        config(['ultron_studio.strategies.canary_min_hours' => 24, 'ultron_studio.strategies.canary_min_touches' => 3]);
        $this->threePeople();
        $this->template = $this->approvedTemplate(['channel' => 'whatsapp']);
        $this->live = $this->liveStrategy($this->validContent($this->template));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Trabajo de prueba por el grafo real de estados; nunca toca un proveedor. */
    private function started(string $at, string $mode = 'live', string $channel = 'whatsapp_template'): array
    {
        Carbon::setTestNow(Carbon::parse($at, 'UTC'));
        $e = $this->insertEnrollment($this->live, [
            'mode' => $mode, 'enrolled_at' => now(), 'window_ends_at' => now()->addDays(14),
        ]);
        $j = $this->insertJob($e, [
            'channel' => $channel,
            'medium' => $channel === 'assisted' ? 'whatsapp' : null,
            'template_version_id' => $this->template,
            'template_hash' => DB::table('ultron_studio_message_templates')->where('id', $this->template)->value('content_hash'),
            'reserved_units' => $channel === 'simulated' ? 0 : 1,
            'not_before' => now(), 'expires_at' => now()->addHour(), 'budget_day' => now()->toDateString(),
        ]);
        $this->walkJob($j, $channel === 'simulated' ? 'simulated' : 'started');

        return ['enrollment' => $e, 'job' => $j];
    }

    private function confirm(array $job, string $observed, ?string $occurred = null, string $status = 'sent'): void
    {
        $this->insertOutcome($job['enrollment'], [
            'job' => $job['job'], 'source' => 'meta_status', 'outcome' => $status,
            'occurred_at' => $occurred ?? $observed, 'created_at' => $observed, 'next_action' => null,
        ]);
    }

    private function measure(): array
    {
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));

        return StudioStrategyEvidence::measure(StudioStrategyVersion::findOrFail($this->live['version']));
    }

    public function test_tres_dias_publicada_y_tres_envios_recientes_no_sustituyen_24_horas_reales(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $j = $this->started('2026-12-09 14:00:00');
            $this->confirm($j, '2026-12-09 14:01:00');
        }
        $e = $this->measure();
        $this->assertFalse($e['passes']);
        $this->assertSame(3, $e['dto']['touches']);
        $this->assertContains('min_hours', $e['dto']['failing']);
        $this->assertSame(0, $e['dto']['hours']);
        $this->assertSame('whatsapp_meta_status_recorded', $e['dto']['observationBasis']);
    }

    public function test_24_horas_exactas_desde_confirmacion_registrada_y_lectura_sin_escrituras(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $j = $this->started('2026-12-08 14:30:00');
            $this->confirm($j, '2026-12-08 15:00:00');
        }
        $before = $this->snapshot();
        $e = $this->measure();
        $this->assertTrue($e['passes']);
        $this->assertSame(24, $e['dto']['hours']);
        $this->assertSame('2026-12-08T15:00:00+00:00', $e['record']['observationStartedAt']);
        $this->assertSame('ultron-strategy-canary-evidence/2', $e['record']['format']);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($e['evidenceHash'], $this->measure()['evidenceHash']);
        Http::assertNothingSent();
    }

    public function test_23_horas_59_minutos_59_segundos_todavia_no_pasan(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $j = $this->started('2026-12-08 14:30:00');
            $this->confirm($j, '2026-12-08 15:00:01');
        }
        $e = $this->measure();
        $this->assertSame(23, $e['dto']['hours']);
        $this->assertFalse($e['passes']);
        $this->assertContains('min_hours', $e['dto']['failing']);
    }

    public function test_started_en_outbox_sin_confirmacion_no_es_contacto_real(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->started('2026-12-07 14:00:00');
        }
        $e = $this->measure();
        $this->assertFalse($e['passes']);
        $this->assertSame(0, $e['dto']['touches']);
        $this->assertSame(0, $e['dto']['hours']);
        $this->assertNull($e['dto']['observationStartedAt']);
        $this->assertContains('min_touches', $e['dto']['failing']);
        $this->assertContains('min_hours', $e['dto']['failing']);
    }

    public function test_configuracion_antigua_de_una_hora_no_reduce_el_nuevo_minimo_real_whatsapp(): void
    {
        config(['ultron_studio.strategies.canary_min_hours' => 1]);
        for ($i = 0; $i < 3; $i++) {
            $j = $this->started('2026-12-09 13:30:00');
            $this->confirm($j, '2026-12-09 14:00:00');
        }
        $e = $this->measure();
        $this->assertFalse($e['passes']);
        $this->assertSame(24, $e['record']['thresholds']['minHours']);
        $this->assertContains('min_hours', $e['dto']['failing']);
    }

    public function test_sombra_y_tres_estados_del_mismo_job_no_inflan_la_muestra(): void
    {
        $shadow = $this->started('2026-12-07 14:00:00', 'shadow', 'simulated');
        $this->confirm($shadow, '2026-12-07 14:10:00');
        $j = $this->started('2026-12-07 15:00:00');
        foreach (['sent', 'delivered', 'read'] as $status) {
            $this->confirm($j, '2026-12-07 15:01:00', status: $status);
        }
        $e = $this->measure();
        $this->assertSame(1, $e['dto']['touches']);
        $this->assertFalse($e['passes']);
        $this->assertContains('min_touches', $e['dto']['failing']);
    }

    public function test_callback_tardio_no_antidata_la_observacion(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $j = $this->started('2026-12-07 14:00:00');
            $this->confirm($j, '2026-12-09 14:00:00', '2026-12-07 14:30:00');
        }
        $e = $this->measure();
        $this->assertSame(1, $e['dto']['hours']);
        $this->assertFalse($e['passes']);
        $this->assertSame('2026-12-09T14:00:00+00:00', $e['record']['observationStartedAt']);
    }

    public function test_fechas_futuras_o_anteriores_a_publicacion_no_cuentan(): void
    {
        foreach ([
            ['2026-12-09 15:00:01', '2026-12-09 14:00:00'],
            ['2026-12-08 14:00:00', '2026-12-09 15:00:01'],
            ['2026-12-08 14:00:00', '2026-12-06 14:59:59'],
        ] as [$observed, $occurred]) {
            $j = $this->started('2026-12-07 14:00:00');
            $this->confirm($j, $observed, $occurred);
        }
        $e = $this->measure();
        $this->assertSame(0, $e['dto']['touches']);
        $this->assertNull($e['dto']['observationStartedAt']);
        $this->assertFalse($e['passes']);
    }

    public function test_el_criterio_anterior_de_estrategias_solo_asistidas_no_cambia(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 15:00:00', 'UTC'));
        $template = $this->assistedTemplate();
        $this->live = $this->liveStrategy($this->validContent($template), strategy: ['key' => 'asistido-compatible']);
        $this->template = $template;
        for ($i = 0; $i < 3; $i++) {
            $this->started('2026-12-09 14:00:00', 'live', 'assisted');
        }
        $e = $this->measure();
        $this->assertTrue($e['passes']);
        $this->assertSame(48, $e['dto']['hours']);
        $this->assertSame('publication', $e['record']['observationBasis']);
    }

    private function snapshot(): string
    {
        return json_encode(collect(['outreach_jobs', 'outreach_outcomes', 'ultron_studio_strategy_versions', 'ultron_studio_strategy_publications'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->all()])->all(), JSON_THROW_ON_ERROR);
    }
}
