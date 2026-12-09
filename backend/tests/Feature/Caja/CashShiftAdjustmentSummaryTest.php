<?php

namespace Tests\Feature\Caja;

use App\Enums\CashShiftType;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\CashShift;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Receivable;
use App\Models\ReceivablePayment;
use App\Models\User;
use App\Services\Caja\CashShiftAdjustmentSummary;
use App\Services\Caja\CashShiftTotalsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashShiftAdjustmentSummaryTest extends TestCase
{
    use RefreshDatabase;

    private Admin $actor;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = Admin::create([
            'name' => 'Operador sintético', 'email' => 'ajuste@example.test',
            'password' => 'testing-password', 'role' => Admin::ROLE_SUPER_ADMIN, 'status' => 'active',
        ]);
        $this->user = User::create([
            'name' => 'Socio sintético', 'email' => 'socio-ajuste@example.test',
            'password' => 'testing-password',
        ]);
    }

    private function shift(string $signed = '695002.00', CashShiftType $type = CashShiftType::GYM, array $over = []): CashShift
    {
        return CashShift::create(array_merge([
            'type' => $type->value, 'status' => 'closed', 'opened_by' => $this->actor->id,
            'opened_by_name' => 'Ana sintética', 'opened_at' => now()->subHours(8), 'opening_amount' => 0,
            'closed_by' => $this->actor->id, 'closed_by_name' => 'Ana sintética', 'closed_at' => now()->subHour(),
            'sales_total' => $signed, 'cash_sales_total' => $signed, 'transfer_total' => 0,
            'card_total' => 0, 'wompi_total' => 0, 'other_total' => 0,
            'operations_count' => 1, 'expected_amount' => $signed,
        ], $over));
    }

    private function payment(CashShift $shift, string $amount, string $method = 'cash', string $status = 'paid'): Payment
    {
        return Payment::create([
            'user_id' => $this->user->id, 'cash_shift_id' => $shift->id, 'amount' => $amount,
            'method' => $method, 'status' => $status, 'paid_at' => now()->subHours(2),
        ]);
    }

    private function audit(int $sourceId, string $entity = 'abono', array $over = []): void
    {
        AuditLog::create(array_merge([
            'action' => 'update', 'module' => 'caja', 'entity' => $entity, 'entity_id' => (string) $sourceId,
            'summary' => 'Ajuste posterior al cierre autorizado, fixture sintético',
            'actor_name' => $this->actor->name, 'created_at' => now(),
        ], $over));
    }

    private function mixedAdjustment(CashShift $shift): ReceivablePayment
    {
        $member = Member::create([
            'user_id' => $this->user->id, 'full_name' => 'Socio sintético',
            'document_number' => '900'.Str::random(10), 'access_hash' => Str::uuid(), 'status' => Member::STATUS_ACTIVE,
        ]);
        $debt = Receivable::create([
            'member_id' => $member->id, 'type' => $shift->type->value, 'concept' => 'Ajuste sintético',
            'total_amount' => 50000, 'status' => 'paid',
        ]);
        $payment = ReceivablePayment::create([
            'receivable_id' => $debt->id, 'cash_shift_id' => $shift->id,
            'amount' => '50000.00', 'method' => 'mixed', 'status' => 'applied',
            'balance_before' => 50000, 'balance_after' => 0, 'created_by' => $this->actor->id,
            'client_request_id' => 'synthetic-adjustment-'.Str::uuid(),
        ]);
        $payment->splits()->createMany([
            ['method' => 'cash', 'amount' => '20000.00'],
            ['method' => 'transfer', 'amount' => '30000.00'],
        ]);
        $this->audit($payment->id);

        return $payment;
    }

    private function moneySnapshot(): array
    {
        $snapshot = [];
        foreach (['cash_shifts', 'payments', 'payment_splits', 'receivables', 'receivable_payments', 'receivable_payment_splits', 'cash_refunds', 'receipts', 'receipt_sources', 'audit_logs'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $snapshot;
    }

    public function test_history_and_report_expose_the_adjustment_without_rewriting_signed_or_payment_data(): void
    {
        $shift = $this->shift();
        $this->payment($shift, '695002.00');
        $adjustment = $this->mixedAdjustment($shift);
        $before = $this->moneySnapshot();
        $headers = $this->actingAsAdmin($this->actor);

        $history = $this->getJson('/api/admin/caja/shifts?type=gym&status=closed', $headers)->assertOk();
        $report = $this->getJson('/api/admin/caja/shifts/'.$shift->id, $headers)->assertOk();
        foreach ([$history->json('data.0'), $report->json('shift')] as $summary) {
            $this->assertEquals(695002, $summary['gross_total']);
            $this->assertEquals(50000, $summary['post_close_adjustment_total']);
            $this->assertEquals(745002, $summary['adjusted_total']);
        }
        $this->assertFalse($report->json('consistency.matches'), 'El cierre firmado conserva su diferencia explicada.');
        $this->assertEquals(745002, $report->json('consistency.detail_total'));
        $this->assertCount(1, $report->json('post_close_corrections'));
        $row = collect($report->json('transactions'))->firstWhere('source_type', 'receivable_payment');
        $this->assertEquals($adjustment->id, $row['source_id']);
        $this->assertEquals(50000, $row['total']);
        $this->assertSame($before, $this->moneySnapshot(), 'Consultar solo lee; no vuelve a registrar ni audita otro pago.');
    }

    public function test_duplicate_audit_events_never_duplicate_the_money(): void
    {
        $shift = $this->shift();
        $this->payment($shift, '695002.00');
        $adjustment = $this->mixedAdjustment($shift);
        $this->audit($adjustment->id);
        $this->audit($adjustment->id);

        $summary = app(CashShiftAdjustmentSummary::class)->forMany([$shift]);
        $this->assertSame(['post_close_adjustment_total' => 50000.0, 'adjusted_total' => 745002.0], $summary[$shift->id]);
    }

    public function test_a_negative_cent_is_exact_and_never_changes_the_frozen_total(): void
    {
        $shift = $this->shift('100.10');
        $payment = $this->payment($shift, '100.09');
        $this->audit($payment->id, 'pago');
        $summary = app(CashShiftAdjustmentSummary::class)->forMany([$shift]);

        $this->assertSame(['post_close_adjustment_total' => -0.01, 'adjusted_total' => 100.09], $summary[$shift->id]);
        $this->assertSame('100.10', $shift->fresh()->sales_total);
    }

    public function test_an_unexplained_mismatch_or_a_pre_close_audit_is_not_labelled_as_an_adjustment(): void
    {
        $shift = $this->shift('100.10');
        $payment = $this->payment($shift, '50.00');
        $this->audit($payment->id, 'pago', ['created_at' => $shift->closed_at->subMinute()]);

        $this->assertSame([], app(CashShiftAdjustmentSummary::class)->forMany([$shift]));
        $this->getJson('/api/admin/caja/shifts/'.$shift->id, $this->actingAsAdmin($this->actor))
            ->assertOk()->assertJsonMissingPath('shift.adjusted_total')->assertJsonMissingPath('shift.post_close_adjustment_total');
    }

    public function test_open_shifts_and_closed_shifts_without_a_net_change_keep_the_existing_shape(): void
    {
        $closed = $this->shift('100.00');
        $payment = $this->payment($closed, '100.00');
        $this->audit($payment->id, 'pago');
        $open = $this->shift('0.00', CashShiftType::PRODUCTS, ['status' => 'open', 'closed_at' => null]);

        $this->assertSame([], app(CashShiftAdjustmentSummary::class)->forMany([$closed, $open]));
    }

    public function test_history_projection_uses_two_queries_for_a_whole_page(): void
    {
        $shifts = [];
        for ($i = 0; $i < 12; $i++) {
            $shift = $this->shift('100.00');
            $payment = $this->payment($shift, '100.01');
            $this->audit($payment->id, 'pago');
            $shifts[] = $shift;
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $summary = app(CashShiftAdjustmentSummary::class)->forMany($shifts);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(12, $summary);
        $this->assertCount(2, $queries, 'La paginación no hace una consulta contable por turno.');
    }

    public function test_projection_matches_canonical_totals_for_splits_accrual_refunds_and_other_shift_types(): void
    {
        $gym = $this->shift('0.00');
        $paid = $this->payment($gym, '30.10', 'mixed', 'refunded');
        $paid->splits()->createMany([['method' => 'cash', 'amount' => '10.01'], ['method' => 'transfer', 'amount' => '20.09']]);
        $this->payment($gym, '1000.00', 'receivable'); // Devengo, no dinero recibido.
        $this->payment($gym, '99.00', 'cash', 'cancelled');
        $this->payment($gym, '7.00', 'transfer');
        $this->mixedAdjustment($gym);
        DB::table('cash_refunds')->insert([
            'cash_type' => 'gym', 'cash_shift_id' => $gym->id, 'refundable_type' => Payment::class,
            'refundable_id' => $paid->id, 'amount' => '0.01', 'method' => 'cash', 'reason' => 'Sintético',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $products = $this->shift('0.00', CashShiftType::PRODUCTS);
        $sale = DB::table('product_sales')->insertGetId([
            'uuid' => Str::uuid(), 'code' => 'SYNTHETIC', 'cash_shift_id' => $products->id,
            'status' => 'delivered', 'payment_method' => 'mixed', 'total' => '3.03',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_sale_splits')->insert([
            ['product_sale_id' => $sale, 'method' => 'cash', 'amount' => '1.01', 'created_at' => now(), 'updated_at' => now()],
            ['product_sale_id' => $sale, 'method' => 'card', 'amount' => '2.02', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('product_sales')->insert([
            'uuid' => Str::uuid(), 'code' => 'SYNTHETIC-SIMPLE', 'cash_shift_id' => $products->id,
            'status' => 'paid', 'payment_method' => 'cash', 'total' => '4.04',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit($sale, 'venta');
        $summary = app(CashShiftAdjustmentSummary::class)->forMany([$gym, $products]);

        foreach ([$gym, $products] as $shift) {
            $canonical = app(CashShiftTotalsService::class)->for($shift);
            $this->assertEquals($canonical['gross_total'], $summary[$shift->id]['adjusted_total']);
        }
        $this->assertSame(50037.09, $summary[$gym->id]['adjusted_total']);
        $this->assertSame(7.07, $summary[$products->id]['adjusted_total']);
    }
}
