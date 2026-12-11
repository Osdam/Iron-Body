<?php

namespace App\Services\Outreach\Facts;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Dominio de preparación histórica; nunca altera el catálogo de planes vendibles. */
final class HistoricalPlanDomains
{
    public const DOMAIN = 'historical_plans';

    /** @return array{historical_plans:list<int>} */
    public function read(): array
    {
        return [self::DOMAIN => DB::table('plans')->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all()];
    }

    /** @return list<int> */
    public function validate(array $ids): array
    {
        if (! array_is_list($ids) || $ids === [] || count($ids) > 50) {
            throw new InvalidArgumentException('historical_plan_ids_invalid');
        }
        foreach ($ids as $id) {
            if (! is_int($id) || $id < 1) {
                throw new InvalidArgumentException('historical_plan_ids_invalid');
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        $found = DB::table('plans')->whereIn('id', $ids)->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        if ($found !== $ids) {
            throw new InvalidArgumentException('historical_plan_not_found');
        }

        return $ids;
    }
}
