<?php

namespace App\Services\PR;

use App\Models\PersonalRecord;
use Illuminate\Support\Facades\DB;

/**
 * Finds live PR rows that share a natural key (#111). Read-only: it only selects. The duplicate check
 * command lists what it finds.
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

    /**
     * Whether a natural key belongs to speed PRs, whose rows at one load over several distances share it,
     * so a group of them may be real rather than copies.
     */
    public static function isSpeedKey(string $naturalKey): bool
    {
        return explode('|', $naturalKey)[3] === 'speed';
    }
}
