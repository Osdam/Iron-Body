<?php

namespace Tests\Unit\Marketing\Ultron;

use App\Models\Plan;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\CommercialTurnPolicy as P;
use App\Services\Marketing\Ultron\ConversationMemory;
use App\Services\Marketing\Ultron\MemoryRedactor;
use App\Services\Marketing\Ultron\UltronCommercialCatalog as C;
use App\Services\Marketing\Ultron\UltronCommercialEvidence as E;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommercialTurnPolicyC9Test extends TestCase
{
    private static function catalog(): array
    {
        $rows = [];
        foreach ([
            ['id' => 10, 'name' => 'Oferta Destacada', 'price' => 180000, 'is_recommended' => true],
            ['id' => 20, 'name' => 'Oferta Clases', 'price' => 60000, 'features' => ['classes' => true]],
            ['id' => 30, 'name' => 'Oferta Entradas', 'price' => 30000, 'access_mode' => 'entries', 'entry_credits' => 4],
            ['id' => 40, 'name' => 'Oferta Corta', 'price' => 20000, 'duration_days' => 7],
            ['id' => 50, 'name' => 'Oferta Alterna', 'price' => 70000, 'features' => ['classes' => true]],
            ['id' => 99, 'name' => 'Oferta Reservada', 'price' => 1, 'sellable' => false],
        ] as $data) {
            $rows[] = (new Plan)->setDateFormat('Y-m-d H:i:s')->forceFill($data + [
                'duration_days' => 30, 'active' => true, 'sellable' => true, 'archived_at' => null,
                'sort_order' => 0, 'features' => [], 'benefits' => '["Acceso a equipos"]', 'is_recommended' => false,
            ]);
        }

        return C::fromRows($rows)['plans'];
    }

    private static function policy(string $inbound, bool $c9 = true, ?ConversationMemory $memory = null, string $intent = SalesIntents::GENERAL_INFO): array
    {
        return P::decide($intent, 'exploring', $memory ?? ConversationMemory::empty(), self::catalog(), [], $inbound, $c9);
    }

    public static function mixedRequests(): array
    {
        return [
            ['¿Qué planes tienen y qué clases incluyen?', ['plans', 'classes']],
            ['¿Qué planes tienen y cuál es el horario?', ['plans', 'schedule']],
            ['¿Qué planes tienen y dónde quedan?', ['plans', 'location']],
            ['¿Qué planes tienen y qué beneficios tiene cada uno?', ['plans', 'benefits']],
            ['¿Qué planes tienen y qué medios de pago aceptan?', ['plans', 'payment_methods']],
            ['¿Qué planes tienen y cuál me recomienda?', ['plans']],
            ['No quiero clases. ¿Qué planes tienen?', ['plans', 'classes']],
        ];
    }

    #[DataProvider('mixedRequests')]
    public function test_c9_preserves_detected_needs_and_permits_requested_list_without_changing_c8(string $inbound, array $needs): void
    {
        $policy = self::policy($inbound);
        $this->assertTrue(P::pideElPanorama($inbound, $policy, []));
        $this->assertSame(C::POLICY_CONTRACT, $policy['commercial_policy']['contract']);
        foreach ($needs as $need) {
            $this->assertContains($need, $policy['commercial_policy']['requested']['questions']);
        }
        $this->assertArrayNotHasKey('commercial_policy', self::policy($inbound, false));
    }

    public static function protectedTurns(): array
    {
        return [
            ['¿Qué planes tienen? Necesito hablar con un asesor', SalesIntents::GENERAL_INFO],
            ['¿Qué planes tienen? Tengo una lesión de rodilla', SalesIntents::GENERAL_INFO],
            ['¿Qué planes tienen? Quiero pagar hoy', SalesIntents::HIGH_INTENT_CLOSE],
            ['No quiero que me muestres los planes, ¿qué ofrecen?', SalesIntents::GENERAL_INFO],
            ['Ya los vi. ¿Qué planes tienen?', SalesIntents::GENERAL_INFO],
            ['¿Qué planes tienen para estudiantes?', SalesIntents::GENERAL_INFO],
        ];
    }

    #[DataProvider('protectedTurns')]
    public function test_sensitive_specific_or_rejected_requests_keep_precedence(string $inbound, string $intent): void
    {
        $this->assertFalse(P::pideElPanorama($inbound, self::policy($inbound, true, null, $intent), []));
    }

    public function test_detected_additional_question_cannot_be_silently_answered_with_only_a_plan_list(): void
    {
        $inbound = '¿Qué planes tienen y alguno incluye clases grupales?';
        $p = P::withOfferedPlans(self::policy($inbound), [10, 20, 30]);
        foreach (['{{LISTA_DE_PLANES}}', 'Estos son nuestros planes: {{LISTA_DE_PLANES}}'] as $raw) {
            $defects = P::commercialDefects($raw, $p, self::catalog(), [10, 20, 30]);
            $this->assertContains(P::VIOLACION_SIN_HECHO, array_column($defects, 'code'));
            $this->assertContains('requested_content_absent', array_column($defects, 'kind'));
        }
        foreach ([
            '{{LISTA_DE_PLANES}} El segundo incluye clases grupales',
            '{{LISTA_DE_PLANES}} Falta confirmar qué clases incluye cada plan',
            '{{LISTA_DE_PLANES}} No tengo confirmado ese detalle',
        ] as $raw) {
            $this->assertSame([], P::commercialDefects($raw, $p, self::catalog(), [10, 20, 30]));
        }
        foreach (['¿Qué planes tienen?', 'No quiero clases, ¿qué planes tienen?'] as $simple) {
            $policy = P::withOfferedPlans(self::policy($simple), [10, 20, 30]);
            $this->assertSame([], P::commercialDefects('{{LISTA_DE_PLANES}}', $policy, self::catalog(), [10, 20, 30]));
        }
    }

    public function test_c9_recommendation_cannot_override_sensitive_intents_or_existing_turn_modes(): void
    {
        foreach ([...SalesIntents::STAFF_REVIEW_INTENTS, SalesIntents::NOT_INTERESTED,
            SalesIntents::DO_NOT_CONTACT_REQUEST, SalesIntents::PAYMENT_LINK_REQUEST,
            SalesIntents::HIGH_INTENT_CLOSE, SalesIntents::SPAM_LOW_QUALITY] as $intent) {
            $text = '¿Cuál me recomienda? Busco clases';
            $old = self::policy($text, false, null, $intent);
            $new = self::policy($text, true, null, $intent);
            $this->assertFalse($new['commercial_policy']['recommendation']['requested'], $intent);
            $this->assertSame('none', $new['commercial_policy']['recommendation']['mode']);
            foreach (['intent', 'forbidden_actions', 'allowed_next_actions', 'required_facts', 'allowed_plan_ids', 'answer_first'] as $key) {
                $this->assertSame($old[$key], $new[$key], $intent.' '.$key);
            }
        }
        $goal = ConversationMemory::fromArray(['active_goal' => ['kind' => 'courtesy_request', 'status' => 'collecting', 'data' => []]]);
        foreach ([
            ['Hola', SalesIntents::GREETING, ConversationMemory::empty(), 'reception_mode'],
            ['Recuérdame a qué hora era mi visita y aconséjeme algo', SalesIntents::GENERAL_INFO, ConversationMemory::empty(), 'memory_mode'],
            ['Aconséjeme, busco clases', SalesIntents::GENERAL_INFO, $goal, 'goal_takes_turn'],
        ] as [$text, $intent, $memory, $mode]) {
            $old = self::policy($text, false, $memory, $intent);
            $new = self::policy($text, true, $memory, $intent);
            $this->assertTrue($old[$mode], $mode);
            $this->assertFalse($new['commercial_policy']['recommendation']['requested'], $mode);
            $this->assertSame($old['forbidden_actions'], $new['forbidden_actions'], $mode);
            $this->assertSame($old['allowed_next_actions'], $new['allowed_next_actions'], $mode);
        }
    }

    public function test_revenue_priority_is_removed_only_in_current_c9_and_missing_need_is_a_clarification(): void
    {
        $old = self::policy('¿Qué plan me recomienda?', false);
        $this->assertSame(10, $old['required_plan_id']);
        $this->assertSame('commercial_priority', $old['required_plan_source']);
        $new = self::policy('¿Qué plan me recomienda?');
        $this->assertNull($new['required_plan_id']);
        $this->assertNull($new['preferred_commercial_plan']);
        $this->assertSame('clarify', $new['commercial_policy']['recommendation']['mode']);
        $this->assertNotContains('recommend_plan', $new['allowed_next_actions']);
        $this->assertContains('plan_recommendation', $new['forbidden_actions']);
        $this->assertFalse($new['answer_first']);
    }

    public function test_a_commercially_flagged_plan_is_not_excluded_if_it_really_fits_the_customer(): void
    {
        $plans = self::catalog();
        foreach ($plans as &$plan) {
            if ($plan['id'] === 10) {
                $plan['price'] = 10000;
            }
        }
        unset($plan);
        $p = P::decide(SalesIntents::GENERAL_INFO, 'exploring', ConversationMemory::empty(), $plans, [],
            'Quiero algo más económico, mi presupuesto es 70k. ¿Cuál me recomienda?', true);
        $this->assertContains(10, $p['allowed_plan_ids']);
        $this->assertNotContains(10, $p['forbidden_plan_ids']);
        $this->assertSame([10], $p['commercial_policy']['comparison']['cheapest_total_plan_ids']);
        $m = ConversationMemory::fromArray(['last_recommendation' => ['plan_ids' => [20]]]);
        $alt = P::decide(SalesIntents::GENERAL_INFO, 'exploring', $m, $plans, [], 'Muéstreme otro plan, ¿cuál recomienda?', true);
        $this->assertContains(20, $alt['forbidden_plan_ids']);
        $this->assertNotContains(10, $alt['forbidden_plan_ids']);
    }

    public function test_budget_and_authorized_classes_constrain_recommendations_without_exposing_prices(): void
    {
        $p = self::policy('Busco clases; mi presupuesto mensual es $70.000. ¿Cuál me recomienda?');
        $r = $p['commercial_policy']['recommendation'];
        $this->assertSame('supported_candidates', $r['mode']);
        $this->assertSame([20, 50], $r['candidate_plan_ids']);
        $this->assertSame([20, 50], $p['allowed_plan_ids']);
        $this->assertSame('month', $r['constraints']['budget']['period']);
        $this->assertTrue($r['constraints']['requires_classes']);
        $encoded = json_encode($p['commercial_policy'], JSON_THROW_ON_ERROR);
        foreach (['180000', '60000', '70000', '"price":', '"original_price":'] as $price) {
            $this->assertStringNotContainsString($price, $encoded);
        }
        $this->assertNotContains(99, $p['commercial_policy']['coverage']['eligible_plan_ids']);
    }

    public static function budgets(): array
    {
        return [
            ['Mi presupuesto es 70 mil; ¿cuál me recomienda?', 'total', [20, 30, 40, 50]],
            ['Mi presupuesto es 70k al mes; ¿cuál me recomienda?', 'month', [20, 30, 50]],
            ['Mi presupuesto es 70.000 COP al mes; ¿cuál me recomienda?', 'month', [20, 30, 50]],
            ['No puedo gastar más de $60.000; ¿cuál me recomienda?', 'total', [20, 30, 40]],
            ['Mi presupuesto es 100; ¿cuál me recomienda?', 'total', []],
        ];
    }

    #[DataProvider('budgets')]
    public function test_budget_basis_and_duration_are_not_silently_equated(string $text, string $period, array $ids): void
    {
        $r = self::policy($text)['commercial_policy']['recommendation'];
        $this->assertSame($period, $r['constraints']['budget']['period']);
        $this->assertSame($ids, $r['candidate_plan_ids']);
    }

    public function test_numbers_or_multiple_conflicting_budgets_are_not_guessed_as_verified_funds(): void
    {
        foreach (['Tengo 50 años, ¿cuál me recomienda?', 'Mi presupuesto es 70k o mi presupuesto es 100k. ¿Cuál me recomienda?'] as $text) {
            $r = self::policy($text)['commercial_policy']['recommendation'];
            $this->assertFalse($r['constraints']['budget']['present']);
            $this->assertSame('clarify', $r['mode']);
        }
    }

    public function test_frequency_is_preserved_without_inventing_an_attendance_calendar(): void
    {
        $r = self::policy('Entreno tres veces por semana. ¿Cuál me recomienda?')['commercial_policy']['recommendation'];
        $this->assertSame(3, $r['constraints']['visits_per_week']);
        $this->assertSame('clarify', $r['mode']);
    }

    public function test_complete_prior_customer_need_is_used_without_model_inferred_memory(): void
    {
        $memory = ConversationMemory::fromArray(['last_user_question' => ['source' => 'lead_verbatim',
            'text' => 'Mi presupuesto es 70k al mes, quiero clases, ¿cuáles hay?', 'message_id' => 12]]);
        $r = self::policy('¿Cuál me recomienda?', true, $memory)['commercial_policy']['recommendation'];
        $this->assertSame([20, 50], $r['candidate_plan_ids']);
        $this->assertSame('last_user_question_verbatim', $r['constraints']['source']);
        foreach (['model_inferred', 'agent'] as $source) {
            $m = ConversationMemory::fromArray(['last_user_question' => ['source' => $source, 'text' => 'Mi presupuesto es 70k al mes, quiero clases']]);
            $this->assertSame('clarify', self::policy('¿Cuál me recomienda?', true, $m)['commercial_policy']['recommendation']['mode']);
        }
        $changed = self::policy('Ahora tengo otro objetivo, ¿cuál me recomienda?', true, $memory);
        $this->assertSame('current_turn', $changed['commercial_policy']['recommendation']['constraints']['source']);
    }

    public function test_truncated_real_memory_cannot_reuse_a_need_that_the_omitted_tail_changed(): void
    {
        $original = 'Quiero clases, mi presupuesto es 70k al mes. '.str_repeat('Información previa. ', 15)
            .'Ahora cambié de intención: no quiero clases, prefiero entrenamiento libre. ¿Cuál me recomienda?';
        $stored = MemoryRedactor::lead(mb_substr($original, 0, 200));
        $this->assertSame(MemoryRedactor::MAX, mb_strlen($stored));
        $memory = ConversationMemory::empty()->userAsked($stored, '2026-11-25T00:00:00Z', 12);
        $r = self::policy('¿Cuál me recomienda?', true, $memory)['commercial_policy']['recommendation'];
        $this->assertSame('current_turn', $r['constraints']['source']);
        $this->assertFalse($r['constraints']['requires_classes']);
        $this->assertSame('clarify', $r['mode']);
        foreach ([MemoryRedactor::MAX - 1 => true, MemoryRedactor::MAX => false] as $length => $reuse) {
            $base = 'Quiero clases. Mi presupuesto es 70k. ¿Cuáles hay?';
            $text = $base.str_repeat('.', $length - mb_strlen($base));
            $memory = ConversationMemory::empty()->userAsked(MemoryRedactor::lead($text), '2026-11-25T00:00:00Z', 13);
            $r = self::policy('¿Cuál me recomienda?', true, $memory)['commercial_policy']['recommendation'];
            $this->assertSame($reuse, $r['constraints']['source'] === 'last_user_question_verbatim');
        }
    }

    public function test_redaction_after_question_truncation_cannot_make_incomplete_memory_look_complete(): void
    {
        $original = 'Quiero clases. Mi presupuesto es 70k al mes. '.str_repeat('5', 200)
            .'. Ahora cambié: no quiero clases y mi presupuesto es 30k. ¿Cuál recomienda?';
        $question = mb_substr(trim(preg_replace('/\s+/u', ' ', $original)), 0, 200);
        $stored = MemoryRedactor::lead($question);
        $this->assertLessThan(MemoryRedactor::MAX, mb_strlen($stored));
        $this->assertStringContainsString('[numero]', $stored);
        $memory = ConversationMemory::empty()->userAsked($stored, '2026-11-25T00:00:00Z', 12);
        $r = self::policy('¿Cuál me recomienda?', true, $memory)['commercial_policy']['recommendation'];
        $this->assertSame('current_turn', $r['constraints']['source']);
        $this->assertFalse($r['constraints']['requires_classes']);
        $this->assertSame('clarify', $r['mode']);
        foreach (['[numero]', '[correo]'] as $placeholder) {
            $memory = ConversationMemory::empty()->userAsked('Quiero clases. Mi presupuesto es 70k. '.$placeholder, '2026-11-25T00:00:00Z', 13);
            $r = self::policy('¿Cuál me recomienda?', true, $memory)['commercial_policy']['recommendation'];
            $this->assertSame('current_turn', $r['constraints']['source']);
        }
        $memory = ConversationMemory::empty()->userAsked(MemoryRedactor::lead('Quiero clases. Mi presupuesto es 70k. ¿Cuáles hay?'), '2026-11-25T00:00:00Z', 14);
        $r = self::policy('¿Cuál me recomienda?', true, $memory)['commercial_policy']['recommendation'];
        $this->assertSame('last_user_question_verbatim', $r['constraints']['source']);
        $this->assertTrue($r['constraints']['requires_classes']);
    }

    public function test_frequency_and_budget_cannot_make_insufficient_entry_capacity_a_supported_fit(): void
    {
        $p = self::policy('Entreno cinco veces por semana; mi presupuesto mensual es 100k. ¿Cuál me recomienda?');
        $r = $p['commercial_policy']['recommendation'];
        $this->assertSame([20, 50], $r['candidate_plan_ids']);
        $checks = array_column($r['constraints']['frequency_checks'], null, 'plan_id');
        $this->assertSame('incompatible', $checks[30]['state']);
        $this->assertSame(20, $checks[30]['minimum_visits_over_full_weeks']);
        $this->assertSame(25, $checks[30]['maximum_visits_upper_bound']);
        $this->assertNotContains(30, $p['allowed_plan_ids']);
        $this->assertNotSame([], P::commercialDefects('Le recomiendo Oferta Entradas', $p, self::catalog(), [], 30));
    }

    public function test_ambiguous_entry_calendar_or_restricted_window_requires_clarification(): void
    {
        foreach ([['entry_credits' => 20], ['entry_credits' => 30, 'access_windows' => [['from' => '06:00', 'to' => '08:00', 'label' => null]]]] as $change) {
            // Change the official inputs, then derive both access and conditions
            // together. Editing the projection alone creates a real conflict.
            $plan = C::fromRows([(new Plan)->forceFill($change + [
                'id' => 30, 'name' => 'Oferta Entradas', 'price' => 30000,
                'duration_days' => 30, 'active' => true, 'sellable' => true,
                'access_mode' => 'entries', 'benefits' => '["Acceso a equipos"]',
            ])])['plans'][0];
            $f = C::decisionFacts([$plan], 'Entreno cinco veces por semana; mi presupuesto es 100k. ¿Cuál me recomienda?', [30]);
            $this->assertSame('clarify', $f['recommendation']['mode']);
            $this->assertSame([], $f['recommendation']['candidate_plan_ids']);
            $this->assertContains('frequency_scope', $f['recommendation']['missing']);
        }
    }

    public function test_customer_need_uses_exact_official_benefit_and_unknown_equivalence_is_not_invented(): void
    {
        $plans = self::catalog();
        foreach ($plans as &$plan) {
            if ($plan['id'] === 20) {
                $plan['benefits'][] = 'Plan nutricional personalizado';
            }
        }
        unset($plan);
        $p = P::decide(SalesIntents::GENERAL_INFO, 'exploring', ConversationMemory::empty(), $plans, [],
            'Busco plan nutricional personalizado; mi presupuesto es 100k. ¿Cuál me recomienda?', true);
        $this->assertSame([20], $p['commercial_policy']['recommendation']['candidate_plan_ids']);
        $this->assertSame('supported_candidates', $p['commercial_policy']['recommendation']['mode']);
        $this->assertSame(['plan:20:benefit:'.hash('sha256', 'Plan nutricional personalizado')],
            $p['commercial_policy']['recommendation']['constraints']['requested_benefit_refs']);
        $unknown = P::decide(SalesIntents::GENERAL_INFO, 'exploring', ConversationMemory::empty(), $plans, [],
            'Busco asesoría nutricional médica; mi presupuesto es 100k. ¿Cuál me recomienda?', true);
        $this->assertSame('clarify', $unknown['commercial_policy']['recommendation']['mode']);
        $this->assertTrue($unknown['commercial_policy']['recommendation']['constraints']['unresolved_explicit_need']);
        $this->assertContains('verified_benefit', $unknown['commercial_policy']['recommendation']['missing']);
    }

    public static function statedBudgets(): array
    {
        return [
            ['Mi presupuesto es 70k, ¿cuál me recomienda?', true],
            ['Mi presupuesto mensual es $70.000, ¿cuál me recomienda?', true],
            ['Máximo $70000, ¿cuál me recomienda?', true],
            ['Hasta 70 mil, ¿cuál me recomienda?', true],
            ['Hasta 3 días por semana, ¿cuál me recomienda?', false],
            ['Máximo 2 entradas, ¿cuál me recomienda?', false],
            ['Puedo ir hasta 10000 pasos, ¿cuál me recomienda?', false],
            ['Mi presupuesto es 0, ¿cuál me recomienda?', false],
            ['Mi presupuesto es 70k o mi presupuesto es 100k, ¿cuál me recomienda?', false],
        ];
    }

    #[DataProvider('statedBudgets')]
    public function test_only_unambiguous_money_is_a_customer_budget(string $text, bool $present): void
    {
        $r = self::policy($text)['commercial_policy']['recommendation'];
        $this->assertSame($present, $r['constraints']['budget']['present']);
    }

    public function test_total_price_comparison_exposes_duration_entries_scope_and_never_a_false_unit_ranking(): void
    {
        $c = self::policy('¿Cuál es el más económico?')['commercial_policy']['comparison'];
        $this->assertSame('official_total_price', $c['basis']);
        $this->assertSame([10, 20, 30, 40, 50], $c['scope_plan_ids']);
        $this->assertSame([40], $c['cheapest_total_plan_ids']);
        $this->assertFalse($c['unit_value_ranking_available']);
        $this->assertSame([[20, 50]], $c['equivalent_scope_groups']);
        $units = array_column($c['units'], null, 'plan_id');
        $this->assertSame('entries', $units[30]['access_mode']);
        $this->assertSame(4, $units[30]['entry_credits']);
        $this->assertSame(7, $units[40]['duration_days']);
    }

    public function test_comparison_scope_is_the_named_eligible_pair_and_not_the_whole_catalogue(): void
    {
        $c = self::policy('Compara Oferta Clases con Oferta Entradas')['commercial_policy']['comparison'];
        $this->assertEqualsCanonicalizing([20, 30], $c['scope_plan_ids']);
        $this->assertSame([30], $c['cheapest_total_plan_ids']);
        $this->assertSame([], $c['equivalent_scope_groups']);
    }

    public function test_a_single_named_superlative_is_compared_to_the_eligible_catalogue(): void
    {
        $p = self::policy('¿Oferta Destacada es el más económico de todos los planes?');
        $comparison = $p['commercial_policy']['comparison'];
        $this->assertSame([10, 20, 30, 40, 50], $comparison['scope_plan_ids']);
        $this->assertSame([40], $comparison['cheapest_total_plan_ids']);
        $defects = P::commercialDefects('Oferta Destacada es el más económico de todos los planes', $p, self::catalog());
        $this->assertContains(E::UNSUPPORTED_COMMERCIAL_CLAIM, array_column($defects, 'code'));
    }

    public function test_a_lone_named_plan_without_a_subset_is_compared_against_all_eligible_options(): void
    {
        $p = self::policy('¿Oferta Clases es el más económico?');
        $this->assertSame([10, 20, 30, 40, 50], $p['commercial_policy']['comparison']['scope_plan_ids']);
        $this->assertSame([40], $p['commercial_policy']['comparison']['cheapest_total_plan_ids']);
        $this->assertNotSame([], P::commercialDefects('Oferta Clases es el más económico', $p, self::catalog()));
        $this->assertSame([], P::commercialDefects('¿Oferta Clases es el más económico?', $p, self::catalog()));
    }

    public function test_explicit_global_comparison_overrides_a_named_pair(): void
    {
        $p = self::policy('Compare Oferta Clases y Oferta Alterna: ¿cuál es el más económico de todo el catálogo?');
        $this->assertSame([10, 20, 30, 40, 50], $p['commercial_policy']['comparison']['scope_plan_ids']);
        $this->assertSame([40], $p['commercial_policy']['comparison']['cheapest_total_plan_ids']);
    }

    public function test_a_subset_winner_does_not_become_a_global_winner_in_the_original_reply(): void
    {
        $p = self::policy('Compare Oferta Clases y Oferta Alterna: ¿cuál es más económico?');
        $this->assertEqualsCanonicalizing([20, 50], $p['commercial_policy']['comparison']['scope_plan_ids']);
        $this->assertSame([20], $p['commercial_policy']['comparison']['cheapest_total_plan_ids']);
        $this->assertNotSame([], P::commercialDefects('Oferta Clases es el más económico de todos los planes', $p, self::catalog()));
        $this->assertSame([], P::commercialDefects('Oferta Clases es el más económico solo entre estos dos', $p, self::catalog()));
        $this->assertSame([], P::commercialDefects('Oferta Clases es el más económico solo entre Oferta Clases y Oferta Alterna', $p, self::catalog()));
        $this->assertNotSame([], P::commercialDefects('Oferta Alterna es el más económico solo entre Oferta Clases y Oferta Alterna', $p, self::catalog()));
    }

    public function test_a_true_local_comparative_is_not_misread_as_a_global_superlative(): void
    {
        $p = self::policy('¿Cuál es el más económico de todos los planes?');
        $this->assertSame([], P::commercialDefects('Oferta Clases es más económico que Oferta Alterna', $p, self::catalog()));
        $this->assertNotSame([], P::commercialDefects('Oferta Alterna es más económico que Oferta Clases', $p, self::catalog()));
        $this->assertSame([], P::commercialDefects('El primero es más económico que el segundo', $p, self::catalog(), [20, 50]));
        $this->assertNotSame([], P::commercialDefects('El segundo es más económico que el primero', $p, self::catalog(), [20, 50]));
    }

    public function test_relative_price_operators_and_equality_are_verified_against_official_total_prices(): void
    {
        $p = self::policy('Compare Oferta Clases y Oferta Alterna');
        foreach ([
            ['Oferta Clases es más caro que Oferta Alterna', false],
            ['Oferta Alterna es más caro que Oferta Clases', true],
            ['Oferta Clases cuesta más que Oferta Alterna', false],
            ['Oferta Clases cuesta menos que Oferta Alterna', true],
            ['Oferta Clases tiene un precio mayor que Oferta Alterna', false],
            ['Oferta Clases tiene un precio menor que Oferta Alterna', true],
            ['Oferta Clases tiene el mismo precio que Oferta Alterna', false],
        ] as [$raw, $valid]) {
            $this->assertSame($valid, P::commercialDefects($raw, $p, self::catalog()) === [], $raw);
        }
        $plans = self::catalog();
        foreach ($plans as &$plan) {
            if ($plan['id'] === 50) {
                $plan['price'] = 60000;
            }
        }
        unset($plan);
        $p['commercial_policy'] = C::decisionFacts($plans, 'Compare Oferta Clases y Oferta Alterna', array_column($plans, 'id'));
        foreach ([
            ['Oferta Clases es más barato que Oferta Alterna', false],
            ['Oferta Clases es más caro que Oferta Alterna', false],
            ['Oferta Clases tiene el mismo precio que Oferta Alterna', true],
            ['Oferta Clases cuesta igual que Oferta Alterna', true],
            ['Oferta Clases es el más económico solo entre estos dos', true],
        ] as [$raw, $valid]) {
            $this->assertSame($valid, P::commercialDefects($raw, $p, $plans) === [], $raw);
        }
    }

    public function test_total_price_ties_and_changed_prices_are_computed_with_exact_scope(): void
    {
        $plans = self::catalog();
        foreach ($plans as &$plan) {
            if ($plan['id'] === 30) {
                $plan['price'] = 20000;
            }
        }
        unset($plan);
        $ids = array_column($plans, 'id');
        $facts = C::decisionFacts($plans, '¿Oferta Entradas es el más barato?', $ids);
        $this->assertSame([30, 40], $facts['comparison']['cheapest_total_plan_ids']);
        $this->assertNotContains(99, $facts['comparison']['scope_plan_ids']);
        $p = self::policy('¿Cuál es el más económico?');
        $p['commercial_policy'] = $facts;
        $this->assertSame([], P::commercialDefects('Oferta Entradas es el más barato de todos los planes', $p, $plans));
        foreach ($plans as &$plan) {
            if ($plan['id'] === 30) {
                $plan['price'] = 90000;
            }
        }
        unset($plan);
        $p['commercial_policy'] = C::decisionFacts($plans, '¿Oferta Entradas es el más barato?', $ids);
        $this->assertSame([40], $p['commercial_policy']['comparison']['cheapest_total_plan_ids']);
        $this->assertNotSame([], P::commercialDefects('Oferta Entradas es el más barato de todos los planes', $p, $plans));
    }

    public function test_catalogue_price_change_invalidates_derived_ranking_instead_of_cached_facts(): void
    {
        $plans = self::catalog();
        $before = C::decisionFacts($plans, '¿Cuál es más barato?', array_column($plans, 'id'));
        foreach ($plans as &$plan) {
            if ($plan['id'] === 40) {
                $plan['price'] = 90000;
            }
        }
        unset($plan);
        $after = C::decisionFacts($plans, '¿Cuál es más barato?', array_column($plans, 'id'));
        $this->assertSame([40], $before['comparison']['cheapest_total_plan_ids']);
        $this->assertSame([30], $after['comparison']['cheapest_total_plan_ids']);
    }

    public function test_coverage_records_offered_subset_without_confusing_it_with_all_eligible_plans(): void
    {
        $p = P::withOfferedPlans(self::policy('¿Qué planes tienen?'), [10, 20, 30]);
        $this->assertSame([10, 20, 30], $p['commercial_policy']['coverage']['offered_plan_ids']);
        $this->assertFalse($p['commercial_policy']['coverage']['full_catalogue_represented']);
        $all = P::withOfferedPlans($p, [10, 20, 30, 40, 50]);
        $this->assertTrue($all['commercial_policy']['coverage']['full_catalogue_represented']);
        $old = self::policy('¿Qué planes tienen?', false);
        $this->assertSame($old, P::withOfferedPlans($old, [10, 20, 30]));
    }

    public static function assertions(): array
    {
        return [
            ['Estos son todos los planes: {{LISTA_DE_PLANES}}', '¿Qué planes tienen?', [10, 20, 30], null, E::ANNOUNCED_CONTENT_ABSENT],
            ['Le muestro todos los planes: {{LISTA_DE_PLANES}}', '¿Qué planes tienen?', [10, 20, 30], null, E::ANNOUNCED_CONTENT_ABSENT],
            ['Oferta Clases es el más económico', '¿Cuál es el más económico?', [], null, E::UNSUPPORTED_COMMERCIAL_CLAIM],
            ['Oferta Clases y Oferta Entradas son equivalentes', 'Compare Oferta Clases y Oferta Entradas', [], null, E::UNSUPPORTED_COMMERCIAL_CLAIM],
            ['Oferta Corta es el más económico por mes', '¿Cuál es el más económico?', [], null, E::UNSUPPORTED_COMMERCIAL_CLAIM],
            ['Le recomiendo Oferta Destacada', 'Mi presupuesto es 70k, ¿cuál me recomienda?', [], 10, E::UNSUPPORTED_COMMERCIAL_CLAIM],
            ['Oferta Destacada es ideal para usted', '¿Cuál me recomienda?', [], 10, E::UNSUPPORTED_COMMERCIAL_CLAIM],
        ];
    }

    #[DataProvider('assertions')]
    public function test_known_incorrect_claims_block_using_existing_semantic_codes(string $raw, string $inbound, array $po, ?int $recommended, string $code): void
    {
        $p = P::withOfferedPlans(self::policy($inbound), $po);
        $defects = P::commercialDefects($raw, $p, self::catalog(), $po, $recommended);
        $this->assertContains($code, array_column($defects, 'code'));
        $this->assertSame([], P::commercialDefects($raw, self::policy($inbound, false), self::catalog(), $po, $recommended));
    }

    public static function correctAssertions(): array
    {
        return [
            ['Estos son algunos planes: {{LISTA_DE_PLANES}}', '¿Qué planes tienen?', [10, 20, 30], null],
            ['No son todos los planes: {{LISTA_DE_PLANES}}', '¿Qué planes tienen?', [10, 20, 30], null],
            ['Oferta Corta tiene el menor precio total; dura 7 días', '¿Cuál es el más económico?', [], null],
            ['Oferta Corta es el más económico', '¿Cuál es el más económico?', [], null],
            ['Oferta Clases y Oferta Alterna son equivalentes', 'Compare Oferta Clases y Oferta Alterna', [], null],
            ['Oferta Clases y Oferta Entradas tienen duraciones y alcances diferentes', 'Compare Oferta Clases y Oferta Entradas', [], null],
            ['¿Oferta Clases es el más económico?', '¿Cuál es el más económico?', [], null],
            ['Usted preguntó «Oferta Clases es el más económico». Tiene otro alcance', '¿Cuál es el más económico?', [], null],
            ['Oferta Destacada no es el más económico', '¿Cuál es el más económico?', [], null],
            ['Para recomendarle necesito conocer su frecuencia de entrenamiento', '¿Cuál me recomienda?', [], 10],
            ['¿Cuántos días desea entrenar?', '¿Cuál me recomienda?', [], 10],
            ['Le recomiendo Oferta Clases por las clases que solicitó', 'Busco clases; mi presupuesto es 70k al mes, ¿cuál me recomienda?', [], 20],
            ['Estos son todos los planes: {{LISTA_DE_PLANES}}', '¿Qué planes tienen?', [10, 20, 30, 40, 50], null],
        ];
    }

    #[DataProvider('correctAssertions')]
    public function test_correct_partial_uncertain_or_nonassertive_responses_are_not_falsely_rejected(string $raw, string $inbound, array $po, ?int $recommended): void
    {
        $p = P::withOfferedPlans(self::policy($inbound), $po);
        $this->assertSame([], P::commercialDefects($raw, $p, self::catalog(), $po, $recommended));
    }

    public function test_relevant_benefits_include_candidates_and_comparison_without_reserved_rows(): void
    {
        $snapshot = ['contract' => C::CONTRACT, 'plans' => self::catalog(), 'hash' => C::hash(self::catalog())];
        foreach (['¿Qué beneficios tiene cada uno?', '¿Cuál es el más económico?', 'Busco clases; mi presupuesto es 70k al mes. ¿Cuál me recomienda?'] as $inbound) {
            $p = self::policy($inbound)['commercial_policy'];
            $ids = C::relevantIds($snapshot, [], $inbound, [], $p);
            $this->assertNotSame([], $ids);
            $this->assertNotContains(99, $ids);
            $this->assertSame($ids, array_column(C::forPrompt($snapshot, $ids)['plans'], 'plan_id'));
        }
        $inbound = 'Busco clases, ¿cuál me recomienda?';
        $p = self::policy($inbound)['commercial_policy'];
        $this->assertSame('clarify', $p['recommendation']['mode']);
        $this->assertSame([], C::relevantIds($snapshot, [], $inbound, [], $p),
            'Unverified candidates must not leak benefits into a clarification turn.');
    }
}
