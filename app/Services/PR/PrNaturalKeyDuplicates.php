<?php

namespace App\Services\PR;

use App\Models\PersonalRecord;
use Illuminate\Support\Facades\DB;

/**
 * Finds live PR rows that share a natural key (#111 S3). Read-only: it only selects. The duplicate check
 * command lists what it finds, and the natural-key index migration refuses to run while it finds any.
 */
class PrNaturalKeyDuplicates
{
    /**
     * Each duplicated natural key with the ids of its live rows, ascending.
     *
     * @return array<string, array<int, int>>
     */
    public function find(): array
    {
        $expression = PrNaturalKey::sqlExpression(DB::connection()->getDriverName());

        $keys = PersonalRecord::query()
            ->selectRaw("{$expression} as natural_key")
            ->groupByRaw($expression)
            ->havingRaw('COUNT(*) > 1')
            ->toBase()
            ->pluck('natural_key')
            ->all();

        if ($keys === []) {
            return [];
        }

        $duplicates = array_fill_keys($keys, []);
        PersonalRecord::query()
            ->selectRaw("id, {$expression} as natural_key")
            ->whereIn(DB::raw($expression), $keys)
            ->orderBy('id')
            ->toBase()
            ->get()
            ->each(function (object $row) use (&$duplicates): void {
                $duplicates[$row->natural_key][] = (int) $row->id;
            });
        ksort($duplicates);

        return $duplicates;
    }
}
