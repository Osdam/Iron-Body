<?php

namespace Tests\Feature\Outreach;

use App\Exceptions\UltronStudioException;
use App\Models\UltronStudio\StudioMessageTemplate;
use App\Services\Meta\Templates\TemplateRequestGuard;
use App\Services\Outreach\Core\CanonicalCondition;
use App\Services\Outreach\Core\CanonicalJson;
use App\Services\Outreach\Core\ConditionEvaluator;
use App\Services\Outreach\Core\ContactCalendar;
use App\Services\Outreach\Core\FactSnapshot;
use App\Services\Outreach\Core\RelativeTime;
use App\Services\Outreach\Run\OutreachConfig;
use App\Services\UltronStudio\StudioAccess;
use App\Services\UltronStudio\StudioMessageTemplates;
use App\Services\UltronStudio\StudioPersonBindings;
use App\Services\UltronStudio\StudioStrategyValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\Feature\UltronStudio\Strategies\StrategyFixtures;
use Tests\TestCase;

/** Paquete offline: prueba propuestas con servicios reales y personas sintéticas. */
class AcceleratedAcceptancePackageTest extends TestCase
{
    use RefreshDatabase;
    use StrategyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->grantStrategyPermissions();
        $this->strategyFlags();
    }

    protected function tearDown(): void
    {
        Http::assertNothingSent();
        parent::tearDown();
    }

    private function path(string $name): string
    {
        return base_path('docs/ultron-studio/ops/activacion-acelerada/'.$name);
    }

    private function read(string $name): array
    {
        return json_decode(file_get_contents($this->path($name)), true, 512, JSON_THROW_ON_ERROR);
    }

    private function resolvedContent(StudioMessageTemplate $template): array
    {
        $content = $this->read('estrategia-borrador.json')['content'];
        $content['sequence'][0]['templates']['whatsapp_template']['uuid'] = $template->uuid;
        $content['studio'] = $this->strategyContent($template)['studio'];

        return $content;
    }

    public function test_la_plantilla_b_se_conserva_exacta_y_su_payload_pasa_la_puerta_real_sin_red(): void
    {
        $draft = $this->read('plantilla-studio-borrador.json');
        $source = file_get_contents(base_path('docs/ultron-studio/plans/informes-cierre/plantillas-propuestas.md'));
        $this->assertSame(1, preg_match('/\*\*B · Membresía por vencer\*\*.*?```\n(.*?)\n```/s', $source, $match));
        $this->assertSame($match[1], $draft['content']['bodyPreview']);
        $this->assertSame(209, mb_strlen($match[1]));
        $result = StudioMessageTemplates::content('whatsapp', 'commercial', $draft['content']);
        $this->assertSame([], $result['errors']);
        $this->assertSame($draft['contentHash'], $result['hash']);
        $payload = StudioMessageTemplates::metaPayload($result['canonical']);
        $this->assertSame($this->read('plantilla-meta-payload.json'), $payload);
        $this->assertSame('MARKETING', $payload['category']);
        $this->assertSame([['Laura', 'Iron Body', '15 de diciembre de 2026']], $payload['components'][0]['example']['body_text']);
        $this->assertSame($payload, json_decode(TemplateRequestGuard::payload($payload), true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_no_se_disfraza_la_renovacion_comercial_como_utilidad_y_los_ejemplos_son_obligatorios(): void
    {
        $content = $this->read('plantilla-studio-borrador.json')['content'];
        $content['category'] = 'utility';
        $bad = StudioMessageTemplates::content('whatsapp', 'commercial', $content);
        $this->assertContains('category_purpose_mismatch', array_column($bad['errors'], 'code'));
        $content = $this->read('plantilla-studio-borrador.json')['content'];
        unset($content['examples']);
        $this->expectException(InvalidArgumentException::class);
        StudioMessageTemplates::metaPayload($content);
    }

    public function test_el_borrador_sin_referencias_reales_no_es_una_estrategia_publicable(): void
    {
        $draft = $this->read('estrategia-borrador.json');
        $this->assertNull($draft['productionUuid']);
        $this->assertNull($draft['canonicalPublishedContentHash']);
        $this->assertNull($draft['content']['sequence'][0]['templates']['whatsapp_template']['uuid']);
        $this->assertNull($draft['content']['studio']);
        $validation = StudioStrategyValidator::validate($draft['content'], StudioStrategyValidator::context(), 'commercial');
        $this->assertFalse($validation['valid']);
        $this->assertNotEmpty($validation['errors']);
        $this->assertNull($validation['contentHash']);
    }

    public function test_la_propuesta_resuelve_en_fixture_y_valida_por_el_catalogo_sin_inventar_ids_productivos(): void
    {
        [$author, $reviewer] = $this->bootstrapPair();
        $draft = $this->read('plantilla-studio-borrador.json');
        $template = $this->approvedTemplate($author, $reviewer, 'whatsapp', 'commercial', $draft['content'], $draft['studioKey']);
        $content = $this->resolvedContent($template);
        $validation = StudioStrategyValidator::validate($content, StudioStrategyValidator::context(), 'commercial');
        $this->assertTrue($validation['valid'], json_encode($validation));
        $this->assertSame([], $validation['blocking']);
        $this->assertSame(3, $validation['canonical']['trigger']['params']['daysBefore']);
        $this->assertSame(['whatsapp_template'], $validation['canonical']['sequence'][0]['channels']);
        $this->assertCount(1, $validation['canonical']['sequence']);
        $this->assertSame(1, $validation['canonical']['limits']['maxTouches']);
        $this->assertSame(3, $validation['canonical']['limits']['contactsPerDay']);
        $this->assertSame(3, $validation['canonical']['limits']['newEnrollmentsPerDay']);
        $this->assertSame(30, $validation['canonical']['limits']['cooldownDays']);
        $this->assertNull($this->read('estrategia-borrador.json')['productionUuid']);
    }

    public function test_el_mismo_borrador_no_elude_la_aprobacion_de_otra_persona(): void
    {
        [$author, $reviewer] = $this->bootstrapPair();
        $draft = $this->read('plantilla-studio-borrador.json');
        $template = $this->draftTemplate($author, 'whatsapp', 'commercial', $draft['content'], $draft['studioKey']);
        $validation = StudioStrategyValidator::validate($this->resolvedContent($template), StudioStrategyValidator::context(), 'commercial');
        $this->assertFalse($validation['valid']);
        $this->assertContains('template_not_approved', array_column($validation['blocking'], 'code'));
        try {
            app(StudioMessageTemplates::class)->approve(new StudioAccess($author), Request::create('/'), app(StudioPersonBindings::class), $template->uuid, null);
            $this->fail('La persona autora no puede aprobar su plantilla.');
        } catch (UltronStudioException $e) {
            $this->assertSame('four_eyes_required', $e->errorCode);
        }
        $approved = app(StudioMessageTemplates::class)->approve(new StudioAccess($reviewer), Request::create('/'), app(StudioPersonBindings::class), $template->uuid, null);
        $this->assertSame(StudioMessageTemplate::STATUS_APPROVED, $approved->status);
    }

    public function test_el_manifiesto_preserva_huellas_y_detecta_un_cambio_del_payload(): void
    {
        $manifest = $this->read('manifiesto-borrador.json');
        foreach ($manifest['files'] as $name => $hashes) {
            $this->assertSame($hashes['sha256CanonicalJson'], CanonicalJson::hash($this->read($name)), $name);
            $this->assertSame($hashes['sha256File'], hash_file('sha256', $this->path($name)), $name);
        }
        $payload = $this->read('plantilla-meta-payload.json');
        $this->assertSame($manifest['metaRequestSha256'], hash('sha256', TemplateRequestGuard::payload($payload)));
        $payload['components'][0]['text'] .= ' Texto diferente.';
        $this->assertNotSame($manifest['files']['plantilla-meta-payload.json']['sha256CanonicalJson'], CanonicalJson::hash($payload));
    }

    public function test_no_hay_aprobaciones_ni_observaciones_ni_destinatarios_fabricados_y_el_consentimiento_es_borrador(): void
    {
        $manifest = $this->read('manifiesto-borrador.json');
        $this->assertSame([], $manifest['candidates']);
        foreach ($manifest['approvals'] as $approval) {
            $this->assertNull($approval);
        }
        $this->assertSame(0, $manifest['observations']['shadowObservedHours']);
        $this->assertSame(0, $manifest['observations']['canaryObservedHours']);
        $this->assertFalse($manifest['productionWritesPerformed']);
        $this->assertFalse($manifest['metaSubmissionPerformed']);
        $this->assertFalse($manifest['realSendsPerformed']);
        $consent = $this->read('consentimiento-borrador.json');
        $this->assertSame('DRAFT_LEGAL_REVIEW_REQUIRED', $consent['status']);
        $this->assertSame('IRONBODY — Fredy Alberto Pajoy Medina', $consent['controllerLegalName']);
        $this->assertFalse($consent['legalApproval']);
        $this->assertSame('https://api.ironbodyneiva.cloud/privacy-policy.html', $consent['privacyPolicyUrl']);
        $this->assertNull($consent['registeredVersion']);
        $this->assertNull($consent['approvedAt']);
        $this->assertStringContainsString($consent['privacyPolicyUrl'], $consent['text']);
        $this->assertStringContainsString($consent['controllerLegalName'], $consent['text']);
        $this->assertContains('audit_current_meta_restrictions_and_approved_scope', $manifest['requiredPending']);
        $this->assertStringContainsString('BAJA', $consent['text']);
        $this->assertStringContainsString('voluntaria', $consent['text']);
        $this->assertSame(['commercial', 'whatsapp'], [$consent['purpose'], $consent['channel']]);
    }

    public function test_la_audiencia_solo_acepta_membresia_activa_a_cero_tres_dias_y_falla_sin_hechos(): void
    {
        $tree = $this->read('estrategia-borrador.json')['content']['audience'];
        $condition = CanonicalCondition::parse($tree);
        $now = RelativeTime::parseInstant('2026-12-09T15:00:00Z');
        foreach ([0 => true, 3 => true, 4 => false, -1 => false] as $days => $expected) {
            $facts = FactSnapshot::fromArray(['facts' => ['membership.active' => true, 'membership.days_to_expiry' => $days]]);
            $this->assertSame($expected, ConditionEvaluator::evaluate($condition, $facts, $now)->value);
        }
        $inactive = FactSnapshot::fromArray(['facts' => ['membership.active' => false, 'membership.days_to_expiry' => 1]]);
        $this->assertFalse(ConditionEvaluator::evaluate($condition, $inactive, $now)->isTrue());
        $this->assertFalse(ConditionEvaluator::evaluate($condition, FactSnapshot::fromArray([]), $now)->isTrue());
    }

    public function test_las_ventanas_propuestas_cortan_sabado_domingo_festivo_y_los_bordes(): void
    {
        $config = $this->read('configuracion-propuesta.json');
        config(['outreach.own_hours' => $config['calendar']['ownHours']]);
        $schedule = $this->read('estrategia-borrador.json')['content']['schedule'];
        foreach ([
            '2026-12-09T14:59:59Z' => false, '2026-12-09T15:00:00Z' => true,
            '2026-12-09T21:59:59Z' => true, '2026-12-09T22:00:00Z' => false,
            '2026-12-12T18:59:59Z' => true, '2026-12-12T19:00:00Z' => false,
            '2026-12-13T16:00:00Z' => false, '2026-12-25T16:00:00Z' => false,
        ] as $at => $expected) {
            $this->assertSame($expected, ContactCalendar::allows(RelativeTime::parseInstant($at), OutreachConfig::ownHours(), $schedule), $at);
        }
    }

    public function test_las_tarifas_positivas_y_los_topes_son_exactos_y_no_abren_el_envio(): void
    {
        $proposal = $this->read('configuracion-propuesta.json');
        $wa = $proposal['whatsapp'];
        config([
            'outreach.whatsapp.daily_cap' => $wa['dailyCap'],
            'outreach.whatsapp.daily_budget_usd' => $wa['dailyBudgetUsd'],
            'outreach.whatsapp.price_marketing_usd' => $wa['priceMarketingUsd'],
            'outreach.whatsapp.price_utility_usd' => $wa['priceUtilityUsd'],
        ]);
        $this->assertSame(12500, OutreachConfig::whatsappPriceMicros('marketing'));
        $this->assertSame(800, OutreachConfig::whatsappPriceMicros('utility'));
        $this->assertSame(37500, OutreachConfig::whatsappDailyCap() * OutreachConfig::whatsappPriceMicros('marketing'));
        $this->assertSame(100000, OutreachConfig::whatsappDailyBudgetMicros());
        $this->assertFalse($proposal['applied']);
        foreach ($proposal['execution'] as $action) {
            $this->assertFalse($action);
        }
        $this->assertSame(24, $proposal['observation']['liveCanaryMinimumHoursAfterConfirmedSend']);
        $this->assertSame(3, $proposal['observation']['canaryMinimumTouches']);
        $this->assertSame('required', $proposal['observation']['simulationGate']);
        $this->assertTrue($proposal['consent']['requireConfirmedCommercialWhatsapp']);
        $this->assertTrue($proposal['consent']['proposedEnvironment']['OUTREACH_CONSENT_REQUIRE_CONFIRMED_WHATSAPP_COMMERCIAL']);
        $this->assertFalse($proposal['stages']['automaticCapIncrease']);
        $this->assertSame($wa['dailyCap'], $proposal['stages']['firstApprovedPromotionDailyCap']);
        $this->assertSame($wa['dailyBudgetUsd'], $proposal['stages']['firstApprovedPromotionDailyBudgetUsd']);
    }
}
