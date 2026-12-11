<?php

namespace App\Services\Outreach\Facts;

use App\Http\Controllers\Api\PaymentController;
use App\Services\Outreach\Core\RelativeTime;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/** Lee pagos ya cobrados; no activa membresías, registra eventos ni interpreta facturas. */
final class HistoricalPaidPlanAudience
{
    public function __construct(
        private readonly HistoricalPlanDomains $domains = new HistoricalPlanDomains,
        private readonly SubjectResolver $resolver = new SubjectResolver,
    ) {}

    public function read(array $planIds, DateTimeInterface $asOf): array
    {
        $planIds = $this->domains->validate($planIds);
        $rows = DB::table('payments')->whereIn('plan_id', $planIds)
            ->whereIn(DB::raw('LOWER(status)'), PaymentController::PAID_STATUSES)
            ->whereRaw('COALESCE(paid_at,created_at) <= ?', [RelativeTime::utc($asOf)->format('Y-m-d H:i:s')])
            ->orderBy('id')->get(['id', 'member_id', 'user_id', 'plan_id']);
        $members = $this->resolver->forMemberIds($rows->pluck('member_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all());
        $users = $this->resolver->forUserIds($rows->pluck('user_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all());
        $subjects = [];
        $excluded = ['unresolved' => 0, 'conflicting_identity' => 0];
        foreach ($rows as $row) {
            $m = $row->member_id !== null ? ($members[(int) $row->member_id] ?? null) : null;
            $u = $row->user_id !== null ? ($users[(int) $row->user_id] ?? null) : null;
            if (($row->member_id !== null && ! $m?->resolved()) || ($row->user_id !== null && ! $u?->resolved()) || ($m === null && $u === null)) {
                $excluded['unresolved']++;

                continue;
            }
            if ($m !== null && $u !== null && $m->key !== $u->key) {
                $excluded['conflicting_identity']++;

                continue;
            }
            $s = $m ?? $u;
            if (! $s->isMember() || ! is_int($s->memberId)) {
                $excluded['unresolved']++;

                continue;
            }
            $key = $s->key;
            $subjects[$key] ??= ['subject_key' => $key, 'canonical_member_id' => $s->memberId, 'historical_plan_ids' => [], 'payment_ids' => []];
            $subjects[$key]['historical_plan_ids'][] = (int) $row->plan_id;
            $subjects[$key]['payment_ids'][] = (int) $row->id;
        }
        foreach ($subjects as &$subject) {
            $subject['historical_plan_ids'] = array_values(array_unique($subject['historical_plan_ids']));
            sort($subject['historical_plan_ids'], SORT_NUMERIC);
        }
        unset($subject);
        $subjects = array_values($subjects);
        usort($subjects, static fn (array $a, array $b): int => $a['canonical_member_id'] <=> $b['canonical_member_id']);

        return ['plan_ids' => $planIds, 'paid_rows_considered' => $rows->count(), 'excluded_identity_rows' => $excluded, 'subjects' => $subjects];
    }
}
