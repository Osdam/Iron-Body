<?php

namespace App\Services\Caja;

use App\Enums\CashShiftType;
use App\Models\CashShift;
use App\Services\Billing\Money;
use App\Services\Payments\PaymentSplits;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Proyección de lectura: nunca sustituye ni guarda los importes firmados. */
class CashShiftAdjustmentSummary
{
    /**
     * Una consulta de trazas y una de importes para toda la página, sin sumar
     * auditorías al dinero ni hacer una consulta de movimientos por turno.
     *
     * @param  iterable<CashShift>  $shifts
     * @param  list<int>|null  $auditedIds  Trazas ya leídas por CashShiftReport.
     * @return array<int,array{post_close_adjustment_total:float,adjusted_total:float}>
     */
    public function forMany(iterable $shifts, ?array $auditedIds = null): array
    {
        $closed = collect($shifts)->filter(fn (CashShift $s) => ! $s->isOpen() && $s->closed_at !== null && $s->sales_total !== null)->keyBy('id');
        if ($closed->isEmpty()) {
            return [];
        }
        $ids = $auditedIds ?? $this->auditedIds($closed->keys()->all());
        $closed = $closed->only($ids);
        if ($closed->isEmpty()) {
            return [];
        }
        $gym = $closed->filter(fn ($s) => $s->type === CashShiftType::GYM)->keys()->all();
        $products = $closed->filter(fn ($s) => $s->type === CashShiftType::PRODUCTS)->keys()->all();
        $all = $closed->keys()->all();

        // Mismos estados, devengo y selección por partes que el arqueo
        // canónico. Solo se proyecta el total; no se modifican sus cálculos.
        $queries = [
            DB::table('payments')->whereIn('payments.cash_shift_id', $gym)
                ->whereIn('payments.status', CashShiftTotalsService::GYM_COUNTED_STATUSES)
                ->whereRaw('(payments.method IS NULL OR LOWER(payments.method) <> ?)', [CashReceipts::ACCRUAL_METHOD])
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_splits')->whereColumn('payment_splits.payment_id', 'payments.id'))
                ->selectRaw('payments.cash_shift_id, SUM(payments.amount) AS total')->groupBy('payments.cash_shift_id'),
            DB::table('payment_splits')->join('payments', 'payments.id', '=', 'payment_splits.payment_id')
                ->whereIn('payments.cash_shift_id', $gym)->whereIn('payments.status', CashShiftTotalsService::GYM_COUNTED_STATUSES)
                ->whereRaw('(payments.method IS NULL OR LOWER(payments.method) <> ?)', [CashReceipts::ACCRUAL_METHOD])
                ->selectRaw('payments.cash_shift_id, SUM(payment_splits.amount) AS total')->groupBy('payments.cash_shift_id'),
            DB::table('product_sales')->whereIn('cash_shift_id', $products)
                ->whereIn('status', CashShiftTotalsService::PRODUCT_COUNTED_STATUSES)
                ->whereRaw('(payment_method IS NULL OR LOWER(payment_method) <> ?)', [PaymentSplits::MIXED])
                ->selectRaw('cash_shift_id, SUM(total) AS total')->groupBy('cash_shift_id'),
            DB::table('product_sale_splits')->join('product_sales', 'product_sales.id', '=', 'product_sale_splits.product_sale_id')
                ->whereIn('product_sales.cash_shift_id', $products)->whereIn('product_sales.status', CashShiftTotalsService::PRODUCT_COUNTED_STATUSES)
                ->selectRaw('product_sales.cash_shift_id, SUM(product_sale_splits.amount) AS total')->groupBy('product_sales.cash_shift_id'),
            DB::table('receivable_payments')->whereIn('cash_shift_id', $all)->where('status', 'applied')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('receivable_payment_splits')->whereColumn('receivable_payment_splits.receivable_payment_id', 'receivable_payments.id'))
                ->selectRaw('cash_shift_id, SUM(amount) AS total')->groupBy('cash_shift_id'),
            DB::table('receivable_payment_splits')->join('receivable_payments', 'receivable_payments.id', '=', 'receivable_payment_splits.receivable_payment_id')
                ->whereIn('receivable_payments.cash_shift_id', $all)->where('receivable_payments.status', 'applied')
                ->selectRaw('receivable_payments.cash_shift_id, SUM(receivable_payment_splits.amount) AS total')->groupBy('receivable_payments.cash_shift_id'),
            DB::table('cash_refunds')->whereIn('cash_shift_id', $all)
                ->selectRaw('cash_shift_id, -SUM(amount) AS total')->groupBy('cash_shift_id'),
        ];
        $union = array_shift($queries);
        foreach ($queries as $query) {
            $union->unionAll($query);
        }
        $totals = DB::query()->fromSub($union, 'shift_money')->selectRaw('cash_shift_id, SUM(total) AS total')->groupBy('cash_shift_id')->get()->keyBy('cash_shift_id');
        $result = [];
        foreach ($closed as $id => $shift) {
            $adjusted = Money::fromAmount((string) ($totals[$id]->total ?? '0.00'));
            $change = $adjusted->minus(Money::fromAmount($shift->sales_total));
            if (! $change->isZero()) {
                $result[$id] = ['post_close_adjustment_total' => $change->toFloat(), 'adjusted_total' => $adjusted->toFloat()];
            }
        }

        return $result;
    }

    /** @param list<int> $ids @return list<int> */
    private function auditedIds(array $ids): array
    {
        $queries = [];
        foreach (['payments' => 'pago', 'product_sales' => 'venta', 'receivable_payments' => 'abono'] as $table => $entity) {
            $queries[] = DB::table('audit_logs as a')->join($table.' as p', fn ($join) => $join->on('a.entity_id', '=', DB::raw('CAST(p.id AS VARCHAR)')))
                ->join('cash_shifts as s', 's.id', '=', 'p.cash_shift_id')
                ->whereIn('s.id', $ids)->where('a.entity', $entity)->whereIn('a.action', ['status', 'update', 'refund'])
                ->whereColumn('a.created_at', '>', 's.closed_at')->select('s.id as cash_shift_id');
        }
        $queries[] = DB::table('payment_reclassifications')->whereIn('cash_shift_id', $ids)->select('cash_shift_id');
        /** @var Builder $union */
        $union = array_shift($queries);
        foreach ($queries as $query) {
            $union->unionAll($query);
        }

        return DB::query()->fromSub($union, 'audited_shifts')->distinct()->pluck('cash_shift_id')->map(fn ($id) => (int) $id)->all();
    }
}
