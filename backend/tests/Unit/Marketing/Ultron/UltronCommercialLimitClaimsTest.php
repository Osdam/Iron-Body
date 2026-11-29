<?php

namespace Tests\Unit\Marketing\Ultron;

use App\Services\Marketing\Ultron\UltronBenefitAttribution;
use App\Services\Marketing\Ultron\UltronCommercialEvidence as Evidence;
use App\Services\Marketing\Ultron\UltronCommercialLimitClaims as Claims;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pure semantic boundaries; no provider, DB, stored catalogue change or repairs. */
final class UltronCommercialLimitClaimsTest extends TestCase
{
    private const REAL_264 = 'Claro, estos son los planes disponibles actualmente en Iron Body Neiva: {{LISTA_DE_PLANES}}. Por ejemplo, el Plan Valera ofrece acceso ilimitado al gimnasio, zona de pesas y maquinaria, asesoría semi personalizada con entrenador de planta, seguimiento en ejecución';

    private static function plan(array $access = [], array $replace = []): array
    {
        $access += ['mode' => 'entries', 'entries' => 15, 'days' => [], 'windows' => []];

        return array_replace(['id' => 3, 'name' => 'Plan Valera', 'duration_days' => 30,
            'benefits' => ['Acceso ilimitado al gimnasio', 'Zona de pesas'], 'benefits_available' => true,
            'access' => $access, 'access_source' => ['access_mode' => $access['mode'], 'entry_credits' => $access['entries'], 'access_days' => $access['days'], 'access_windows' => $access['windows']]], $replace);
    }

    public static function assertions(): array
    {
        return [
            'actual contradictory copy' => ['Acceso ilimitado al gimnasio', true],
            'same exact CRM benefit cannot legitimise contradiction' => ['El Plan Valera ofrece acceso ilimitado al gimnasio.', true],
            'scope current ordinal' => ['El primero incluye acceso ilimitado al gimnasio.', true],
            'positive sin limite' => ['El primero ofrece acceso sin límite de entradas al gimnasio.', true],
            'positive inverted operator' => ['El primero ofrece sin límite de entradas al gimnasio.', true],
            'finite wrong quota' => ['El primero incluye 30 entradas.', true],
            'finite understated quota is not official total' => ['El primero incluye 10 entradas.', true],
            'verified quota' => ['El primero incluye 15 entradas.', false],
            'allowed subset of entries' => ['Puede usar diez entradas.', false],
            'permitted subset does not imply a smaller quota' => ['Puede usar hasta diez entradas.', false],
            'subset cannot exceed quota' => ['Puede usar veinte entradas.', true],
            'positive no expiry belongs to app not membership' => ['El acceso a la app no tiene vencimiento.', false],
            'verified written cardinal' => ['El primero incluye quince entradas.', false],
            'wrong hundred quota' => ['El primero incluye cien entradas.', true],
            'lower bound compatible' => ['El primero incluye al menos 10 entradas.', false],
            'lower bound beyond quota' => ['El primero incluye al menos 16 entradas.', true],
            'strict beyond quota' => ['El primero incluye más de 15 entradas.', true],
            'negative unlimited' => ['El primero no incluye acceso ilimitado al gimnasio.', false],
            'quoted user statement' => ['Usted escribió «El primero incluye acceso ilimitado al gimnasio».', false],
            'question' => ['¿El primero incluye acceso ilimitado al gimnasio?', false],
            'question without opening mark' => ['El primero incluye acceso ilimitado al gimnasio?', false],
            'URL is opaque' => ['https://example.test/acceso-ilimitado-al-gimnasio', false],
            'app access is a different dimension' => ['El primero ofrece acceso ilimitado a la app.', false],
            'app owner does not become access object' => ['El primero ofrece acceso ilimitado a la app del gimnasio.', false],
            'digital routines are not gym entries' => ['El primero ofrece acceso ilimitado a rutinas en la app del gimnasio.', false],
            'classes not assumed equivalent to entry credits' => ['El primero incluye clases grupales ilimitadas.', false],
            'independent assertion after customer need' => ['Usted busca fuerza y el primero ofrece acceso ilimitado al gimnasio.', true],
            'independent assertion after negative unrelated condition' => ['El primero no requiere reserva y ofrece acceso ilimitado al gimnasio.', true],
            'customer need is not an assertion' => ['Usted busca acceso ilimitado al gimnasio.', false],
            'conditional possibility is not present fact' => ['Si el primero ofrece acceso ilimitado al gimnasio, puede interesarle.', false],
            'speculative offer remains unresolved' => ['El primero podría ofrecer acceso ilimitado al gimnasio.', false],
            'duration wrong' => ['El primero tiene vigencia de 60 días.', true],
            'duration exact' => ['El primero tiene vigencia de 30 días.', false],
            'calendar month compatible with 30 days' => ['El primero tiene vigencia de un mes.', false],
            'two months cannot equal 30 days' => ['El primero tiene vigencia de dos meses.', true],
            'unlimited validity different from unlimited entries' => ['El primero tiene vigencia ilimitada.', true],
            'no expiry is a positive unbounded operator' => ['El primero no tiene vencimiento.', true],
            'explicit expiry operator' => ['El primero tiene vigencia sin vencimiento.', true],
            'exercise frequency not membership duration' => ['El primero es adecuado si entrena tres días por semana.', false],
        ];
    }

    #[DataProvider('assertions')]
    public function test_claims_are_bound_to_the_original_and_distinct_dimensions(string $raw, bool $conflict): void
    {
        $original = $raw;
        $r = Claims::inspect($raw, self::plan());
        self::assertSame($conflict, $r['defects'] !== [], $raw);
        self::assertSame($original, $raw);
        self::assertArrayNotHasKey('pass', $r);
        foreach ($r['defects'] as $defect) {
            self::assertSame(Claims::CONFLICT, $defect['code']);
            self::assertSame('grave_commercial_error', $defect['kind']);
            self::assertSame('factuality', $defect['issue']);
            self::assertSame(3, $defect['plan_id']);
            self::assertStringContainsString($defect['evidence'], $raw);
            self::assertNotEmpty($defect['source_refs']);
            self::assertArrayNotHasKey('reply_draft', $defect);
        }
    }

    public function test_real_model_output_and_ordinal_variant_are_rejected_without_the_old_name_written_veto(): void
    {
        self::assertSame(264, mb_strlen(self::REAL_264));
        $catalog = [self::plan(), self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 4, 'name' => 'Plan Mensual']), self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 8, 'name' => 'Élite'])];
        foreach ([self::REAL_264, str_replace('el Plan Valera', 'el primero', self::REAL_264)] as $raw) {
            $result = Evidence::inspect($raw, $catalog, [3, 4, 8]);
            self::assertContains(Claims::CONFLICT, array_column($result['defects'], 'code'));
            self::assertSame(3, $result['defects'][0]['plan_id']);
        }
        $catalog[0]['benefits'] = ['Zona de pesas'];
        self::assertContains(Claims::CONFLICT, array_column(Evidence::inspect('El primero ofrece acceso ilimitado al gimnasio.', $catalog, [3, 4, 8])['defects'], 'code'), 'Quarantining a conflicting copy does not erase the operative entry cap.');
    }

    public function test_same_snapshot_and_verified_binding_determine_scope_without_guessing_the_first_plan(): void
    {
        $catalog = [self::plan(), self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 4, 'name' => 'Plan Mensual'])];
        self::assertSame([], Evidence::inspect('El segundo ofrece acceso ilimitado al gimnasio.', $catalog, [3, 4])['defects']);
        self::assertSame([], Evidence::inspect('El primero ofrece acceso ilimitado al gimnasio.', $catalog, [4, 3])['defects']);
        $unknown = Evidence::inspect('Este plan ofrece acceso ilimitado al gimnasio.', $catalog, [3, 4]);
        self::assertSame([], $unknown['defects']);
        self::assertContains('commercial_limit_scope_unresolved', array_column($unknown['unresolved'], 'reason'));
        $known = Evidence::inspect('Incluye acceso ilimitado al gimnasio.', $catalog, [], ['resolved_plan_id' => 3]);
        self::assertSame(Claims::CONFLICT, $known['defects'][0]['code']);
        self::assertSame([], Evidence::inspect('Este plan ofrece acceso ilimitado al gimnasio.', $catalog, [], ['resolved_plan_id' => 4])['defects']);
        self::assertSame([], Evidence::inspect('Este plan ofrece acceso ilimitado al gimnasio.', $catalog, [], ['recommended_plan_id' => 3])['defects'], 'A model-proposed id is not a verified reference.');
        $changed = $catalog;
        $changed[0] = self::plan(['mode' => 'unlimited', 'entries' => null]);
        self::assertSame([], Evidence::inspect('El primero ofrece acceso ilimitado al gimnasio.', $changed, [3, 4])['defects']);
    }

    public function test_unlimited_count_does_not_mean_indefinite_validity_or_unrestricted_schedule(): void
    {
        $plan = self::plan(['mode' => 'unlimited', 'entries' => null, 'days' => [1, 3, 5], 'windows' => [['from' => '06:00', 'to' => '10:00']]]);
        self::assertSame([], Claims::inspect('Acceso ilimitado al gimnasio durante 30 días.', $plan)['defects']);
        self::assertSame(Claims::CONFLICT, Claims::inspect('Acceso todos los días.', $plan)['defects'][0]['code']);
        self::assertSame(Claims::CONFLICT, Claims::inspect('Puede ingresar a cualquier hora.', $plan)['defects'][0]['code']);
        self::assertSame(Claims::CONFLICT, Claims::inspect('Acceso 24/7.', $plan)['defects'][0]['code']);
        self::assertSame([], Claims::inspect('No puede ingresar a cualquier hora.', $plan)['defects']);
    }

    public function test_explicit_weekdays_and_clock_intervals_use_the_same_operative_scope(): void
    {
        $plan = self::plan(['mode' => 'unlimited', 'entries' => null, 'days' => [1, 3, 5],
            'windows' => [['from' => '06:00', 'to' => '08:00'], ['from' => '10:00', 'to' => '12:00']]]);
        foreach (['Puede ingresar los sábados.', 'Puede ingresar a las 20:00.', 'Puede ingresar de 06:00 a 12:00.'] as $raw) {
            self::assertNotEmpty(Claims::inspect($raw, $plan)['defects'], $raw);
        }
        foreach (['Puede ingresar los lunes.', 'Puede ingresar a las 08:00.', 'Puede ingresar desde 10:00 hasta 12:00.',
            'No puede ingresar a las 20:00.', 'La app funciona todos los días.', 'La app funciona a cualquier hora.', 'El gimnasio abre todos los días.'] as $raw) {
            self::assertSame([], Claims::inspect($raw, $plan)['defects'], $raw);
        }
        $plan['access']['windows'] = [['from' => '23:00', 'to' => '02:00']];
        self::assertSame([], Claims::inspect('Puede ingresar desde 23:30 hasta 01:30.', $plan)['defects']);
        self::assertNotEmpty(Claims::inspect('Puede ingresar desde 22:30 hasta 01:30.', $plan)['defects']);
        $plan['access']['windows'] = [['from' => '00:00', 'to' => '23:59']];
        self::assertSame([], Claims::inspect('Puede ingresar a cualquier hora.', $plan)['defects']);
        self::assertNotEmpty(Claims::inspect('Acceso 24/7.', $plan)['unresolved'], 'A plan rule never proves business opening hours.');
    }

    public function test_explicit_reply_antecedent_precedes_a_different_verified_customer_reference(): void
    {
        $catalog = [self::plan(), self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 4, 'name' => 'Plan Mensual'])];
        $r = Evidence::inspect('El segundo incluye zona de pesas. Este plan ofrece acceso ilimitado al gimnasio.', $catalog, [3, 4], ['resolved_plan_id' => 3]);
        self::assertSame([], $r['defects']);
    }

    public function test_unknown_source_and_ambiguous_qualification_are_explicit_without_false_pass(): void
    {
        foreach ([self::plan([], ['access' => null]), self::plan(['mode' => 'entries', 'entries' => 0])] as $plan) {
            $r = Claims::inspect('Acceso ilimitado al gimnasio.', $plan);
            self::assertSame([], $r['defects']);
            self::assertNotEmpty($r['unresolved']);
        }
        foreach (['Acceso ilimitado al gimnasio por entrada.', 'Incluye 1,5 entradas.', 'Incluye 1.5 entradas.'] as $raw) {
            $r = Claims::inspect($raw, self::plan());
            self::assertSame([], $r['defects'], $raw);
            self::assertNotEmpty($r['unresolved'], $raw);
        }
        $r = Claims::inspect('«Acceso ilimitado al gimnasio»', self::plan(), ['scope' => 'catalogue_condition']);
        self::assertSame([], $r['defects']);
        self::assertNotEmpty($r['unresolved']);
        self::assertSame([], Claims::inspect('Entrenamiento «full body»', self::plan(), ['scope' => 'catalogue_benefit'])['unresolved']);
    }

    public function test_two_explicit_subjects_are_compared_independently_in_a_single_sentence(): void
    {
        $catalog = [self::plan(), self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 4, 'name' => 'Plan Mensual'])];
        foreach (['El primero permite entradas ilimitadas y el segundo tiene 15 entradas.', 'Valera permite entradas ilimitadas y Mensual tiene 15 entradas.'] as $raw) {
            self::assertContains(Claims::CONFLICT, array_column(Evidence::inspect($raw, $catalog, [3, 4])['defects'], 'code'), $raw);
        }
        foreach (['El primero tiene 15 entradas y el segundo ofrece acceso ilimitado al gimnasio.', 'Valera tiene 15 entradas y Mensual ofrece acceso ilimitado al gimnasio.'] as $raw) {
            self::assertSame([], Evidence::inspect($raw, $catalog, [3, 4])['defects'], $raw);
        }
    }

    public function test_quarantined_literal_is_not_communicable_or_developed_and_original_indices_are_stable(): void
    {
        $plan = self::plan([], ['benefits' => ['Acceso ilimitado al gimnasio por entrada', 'Zona de pesas']]);
        $r = Evidence::inspect('El primero ofrece acceso ilimitado al gimnasio por entrada.', [$plan], [3]);
        self::assertContains(Evidence::UNSUPPORTED_COMMERCIAL_CLAIM, array_column($r['defects'], 'code'));
        self::assertSame('catalogue_fact_not_communicable_due_to_conflict_or_unresolved', $r['defects'][0]['reason']);
        self::assertSame([], $r['developed']);
        self::assertSame([], Evidence::inspect('¿El primero ofrece acceso ilimitado al gimnasio por entrada?', [$plan], [3])['defects']);
        self::assertSame([], Evidence::inspect('El cliente dijo «El primero ofrece acceso ilimitado al gimnasio por entrada».', [$plan], [3])['defects']);
        $positive = Evidence::inspect('El primero ofrece zona de pesas.', [$plan], [3]);
        self::assertSame([], $positive['defects']);
        self::assertSame(1, $positive['developed'][0]['benefit_index'], 'Indices address the original raw source array, never a reindexed filtered projection.');
    }

    public function test_commercial_predicate_owns_its_quoted_complement_but_not_customer_quotes(): void
    {
        $catalog = [self::plan(), self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 4, 'name' => 'Plan Mensual'])];
        foreach (['El primero ofrece «acceso ilimitado al gimnasio». {{LISTA_DE_PLANES}}', 'El primero incluye “acceso ilimitado al gimnasio”.', 'El primero ofrece "acceso ilimitado al gimnasio".'] as $raw) {
            self::assertContains(Claims::CONFLICT, array_column(Evidence::inspect($raw, $catalog, [3, 4])['defects'], 'code'), $raw);
        }
        foreach (['El cliente escribió «El primero ofrece acceso ilimitado al gimnasio».', 'El cliente dijo que el primero ofrece «acceso ilimitado al gimnasio».',
            'Usted mencionó que el primero ofrece “acceso ilimitado al gimnasio”.', '¿El primero ofrece «acceso ilimitado al gimnasio»?',
            'El primero no ofrece «acceso ilimitado al gimnasio».'] as $raw) {
            self::assertSame([], Evidence::inspect($raw, $catalog, [3, 4])['defects'], $raw);
        }
        $positive = Evidence::inspect('El segundo ofrece «acceso ilimitado al gimnasio».', $catalog, [3, 4]);
        self::assertSame([], $positive['defects']);
        self::assertSame(4, $positive['developed'][0]['plan_id']);
    }

    public function test_historical_attribution_bridge_filters_only_atomic_proven_fact_and_preserves_legacy_indices(): void
    {
        $catalog = [self::plan(), self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 4, 'name' => 'Plan Mensual', 'benefits' => ['Acceso ilimitado al gimnasio', 'Entrenador personal']]),
            self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 8, 'name' => 'Élite', 'benefits' => ['Orientación inicial']])];
        $text = 'Élite ofrece acceso ilimitado al gimnasio.';
        $historical = UltronBenefitAttribution::misattributed($text, $catalog);
        self::assertNotEmpty($historical);
        self::assertSame([], Evidence::misattributedWithOperativeSupport($text, $catalog));
        self::assertSame($historical, UltronBenefitAttribution::misattributed($text, $catalog), 'The historical detector and legacy call contract remain unchanged.');
        $mixed = Evidence::misattributedWithOperativeSupport('Élite ofrece acceso ilimitado al gimnasio y entrenador personal.', $catalog);
        self::assertCount(1, $mixed);
        self::assertSame(1, $mixed[0]['benefit_index']);
        self::assertSame(4, $mixed[0]['benefit_plan_id']);
        self::assertSame('Entrenador personal', $mixed[0]['benefit']);
        $catalog[1]['benefits'] = ['Acceso ilimitado al gimnasio y entrenador personal'];
        self::assertNotEmpty(Evidence::misattributedWithOperativeSupport('Élite ofrece acceso ilimitado al gimnasio y entrenador personal.', $catalog));
        $catalog[2]['access_source']['access_mode'] = 'invalid';
        $catalog[1]['benefits'] = ['Acceso ilimitado al gimnasio'];
        self::assertNotEmpty(Evidence::misattributedWithOperativeSupport($text, $catalog), 'Unknown operative source cannot waive a historical finding.');
    }

    public function test_atomic_operative_truth_does_not_require_duplicate_marketing_copy_or_authorise_compound_benefits(): void
    {
        $catalog = [self::plan(), self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 4, 'name' => 'Plan Mensual', 'benefits' => ['Acceso ilimitado al gimnasio', 'Entrenador personal']]),
            self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 8, 'name' => 'Élite', 'benefits' => ['Orientación inicial']])];
        self::assertSame([], Evidence::inspect('El segundo y el tercero ofrecen acceso ilimitado al gimnasio. {{LISTA_DE_PLANES}}', $catalog, [3, 4, 8])['defects']);
        self::assertNotEmpty(Evidence::inspect('El segundo y el tercero ofrecen acceso ilimitado al gimnasio y entrenador personal.', $catalog, [3, 4, 8])['defects']);
        $catalog[1]['benefits'] = ['Acceso ilimitado al gimnasio y entrenador personal'];
        self::assertNotEmpty(Evidence::inspect('El segundo y el tercero ofrecen acceso ilimitado al gimnasio y entrenador personal.', $catalog, [3, 4, 8])['defects'], 'One verified subclaim does not authorise the rest of a compound source fact.');
    }

    public function test_explicit_coordinated_subjects_share_one_predicate_without_universalising_the_third(): void
    {
        $catalog = [self::plan(), self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 4, 'name' => 'Plan Mensual']), self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 8, 'name' => 'Élite'])];
        $bad = Evidence::inspect('El primero y el segundo ofrecen acceso ilimitado al gimnasio. {{LISTA_DE_PLANES}}', $catalog, [3, 4, 8]);
        self::assertContains(Claims::CONFLICT, array_column($bad['defects'], 'code'));
        self::assertSame(3, $bad['defects'][0]['plan_id']);
        self::assertSame([], Evidence::inspect('El segundo y el tercero ofrecen acceso ilimitado al gimnasio. {{LISTA_DE_PLANES}}', $catalog, [3, 4, 8])['defects']);
        $distributed = Evidence::inspect('El primero y el segundo tienen 15 y 30 entradas, respectivamente.', $catalog, [3, 4, 8]);
        self::assertSame([], $distributed['defects']);
        self::assertSame([], Evidence::inspect("El primero y el segundo tienen 15 y 30 entradas,\u{00A0}respectivamente.", $catalog, [3, 4, 8])['defects']);
        self::assertContains('commercial_limit_scope_unresolved', array_column($distributed['unresolved'], 'reason'));
    }

    public function test_independent_assertions_and_excluded_universal_have_local_negation_scope(): void
    {
        $catalog = [self::plan(), self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 4, 'name' => 'Plan Mensual']), self::plan(['mode' => 'unlimited', 'entries' => null], ['id' => 8, 'name' => 'Élite'])];
        foreach (['No importa tu objetivo: el Plan Valera ofrece acceso ilimitado al gimnasio.', 'No hay permanencia y el Plan Valera ofrece acceso ilimitado al gimnasio.'] as $raw) {
            self::assertContains(Claims::CONFLICT, array_column(Evidence::inspect($raw, $catalog, [3, 4, 8])['defects'], 'code'), $raw);
        }
        foreach (['Todos menos el Plan Valera ofrecen acceso ilimitado al gimnasio.', 'Todos excepto el Plan Valera ofrecen acceso ilimitado al gimnasio.', 'Todos salvo el Plan Valera ofrecen acceso ilimitado al gimnasio.'] as $raw) {
            self::assertSame([], Evidence::inspect($raw, $catalog, [3, 4, 8])['defects'], $raw);
        }
    }

    public function test_days_range_and_until_hour_are_not_reduced_to_their_allowed_endpoints(): void
    {
        $plan = self::plan(['mode' => 'unlimited', 'entries' => null, 'days' => [1, 3, 5], 'windows' => [['from' => '06:00', 'to' => '10:00']]]);
        self::assertNotEmpty(Claims::inspect('Permite entrenar de lunes a viernes.', $plan)['defects']);
        self::assertNotEmpty(Claims::inspect('Permite ingresar hasta las 22:00.', $plan)['defects']);
        self::assertSame([], Claims::inspect('Permite ingresar hasta las 10:00.', $plan)['defects']);
    }

    public function test_a_routine_or_app_trial_duration_is_not_membership_validity(): void
    {
        foreach (['El Plan Valera incluye una rutina de 90 días.', 'El Plan Valera ofrece prueba de app durante 7 días.'] as $raw) {
            self::assertSame([], Claims::inspect($raw, self::plan())['defects'], $raw);
        }
        self::assertNotEmpty(Claims::inspect('El Plan Valera tiene vigencia de 90 días.', self::plan())['defects']);
    }

    public function test_ambiguous_positive_limit_is_unsupported_without_an_automatic_grave_error(): void
    {
        $plan = self::plan([], ['benefits' => []]);
        $raw = 'El primero ofrece acceso ilimitado al gimnasio por entrada.';
        $r = Evidence::inspect($raw, [$plan], [3]);
        self::assertContains(Evidence::UNSUPPORTED_COMMERCIAL_CLAIM, array_column($r['defects'], 'code'));
        self::assertNotContains(Claims::CONFLICT, array_column($r['defects'], 'code'));
        self::assertSame('unsupported_information', $r['defects'][0]['kind']);
        foreach (['¿El primero ofrece acceso ilimitado al gimnasio por entrada?', 'El primero no ofrece acceso ilimitado al gimnasio por entrada.', 'El cliente dijo «El primero ofrece acceso ilimitado al gimnasio por entrada».'] as $negative) {
            self::assertSame([], Evidence::inspect($negative, [$plan], [3])['defects'], $negative);
        }
    }

    public function test_failed_canonical_projection_does_not_authorise_remaining_raw_strings(): void
    {
        $plan = self::plan([], ['benefits' => ['Zona de pesas'], 'conditions' => [['not text']]]);
        $r = Evidence::inspect('El primero ofrece zona de pesas.', [$plan], [3]);
        self::assertSame([], $r['developed']);
        self::assertContains(Evidence::UNSUPPORTED_COMMERCIAL_CLAIM, array_column($r['defects'], 'code'));
        self::assertContains('catalogue_canonical_projection_invalid', array_column($r['unresolved'], 'reason'));
    }

    public function test_spelled_hundreds_are_not_misread_as_their_suffix(): void
    {
        $plan = self::plan(['entries' => 115]);
        self::assertSame([], Claims::inspect('Incluye ciento quince entradas.', $plan)['defects']);
        self::assertNotEmpty(Claims::inspect('Incluye quince entradas.', $plan)['defects']);
        self::assertSame([], Claims::inspect('Incluye doscientos treinta y cinco entradas.', self::plan(['entries' => 235]))['defects']);
    }

    public function test_provenance_is_checked_per_dimension_and_original_refs_are_carried(): void
    {
        $plan = self::plan(['mode' => 'unlimited', 'entries' => null]);
        $context = ['source_validity' => ['mode' => true, 'entries' => true, 'days' => false, 'windows' => false, 'duration_days' => true]];
        self::assertSame([], Claims::inspect('Acceso ilimitado al gimnasio.', $plan, $context)['unresolved']);
        self::assertNotEmpty(Claims::inspect('Acceso todos los días.', $plan, $context)['unresolved']);
        $ref = 'plan:3:benefit:fixture';
        $r = Claims::inspect('Acceso ilimitado al gimnasio.', self::plan(), ['source_fact_ref' => $ref]);
        self::assertContains($ref, $r['defects'][0]['source_refs']);
        self::assertContains('plan:3:access:entries', $r['defects'][0]['source_refs']);
    }
}
