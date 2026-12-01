<?php

namespace App\Services\PR;

use App\Models\PersonalRecord;
use App\Services\PRRecalculationService;

/**
 * Fills the slot on stored PR rows that have none (#119), in place. plan() only reads: for each athlete and
 * exercise holding such a row, trashed rows included, it computes the PRs the rebuild would write
 * (PRRecalculationService::computedRowsForExercise) and gives each row the slot of the one computed PR on
 * its log with its type and value. A row matching no computed PR, or more than one, is left out and listed.
 * apply() writes only `pr_slot`, only where it is still null, and never creates, deletes or touches
 * anything else on a row, so its id, activity and timestamps stay as they are.
 */
class PrSlotFiller
{
    public function __construct(private PRRecalculationService $recalculation) {}

    /**
     * @return array{
     *     fills: array<int, string>,
     *     unmatched: array<int, array{id: int, type: string, log: int, value: string, matches: int}>
     * }
     */
    public function plan(): array
    {
        $pairs = PersonalRecord::withTrashed()
            ->whereNull('pr_slot')
            ->select(['user_id', 'exercise_id'])
            ->distinct()
            ->orderBy('user_id')
            ->orderBy('exercise_id')
            ->toBase()
            ->get();

        $fills = [];
        $unmatched = [];

        foreach ($pairs as $pair) {
            $slotsByMatch = [];
            foreach ($this->recalculation->computedRowsForExercise((int) $pair->user_id, (int) $pair->exercise_id) as $row) {
                $slotsByMatch[self::matchKey($row['lift_log_id'], $row['pr_type'], $row['value'])][] = $row['pr_slot'];
            }

            $rows = PersonalRecord::withTrashed()
                ->whereNull('pr_slot')
                ->where('user_id', $pair->user_id)
                ->where('exercise_id', $pair->exercise_id)
                ->orderBy('id')
                ->toBase()
                ->get(['id', 'lift_log_id', 'pr_type', 'value']);

            foreach ($rows as $row) {
                $slots = $slotsByMatch[self::matchKey($row->lift_log_id, $row->pr_type, $row->value)] ?? [];

                if (count($slots) === 1) {
                    $fills[(int) $row->id] = $slots[0];

                    continue;
                }

                $unmatched[] = [
                    'id' => (int) $row->id,
                    'type' => $row->pr_type,
                    'log' => (int) $row->lift_log_id,
                    'value' => self::value($row->value),
                    'matches' => count($slots),
                ];
            }
        }

        return ['fills' => $fills, 'unmatched' => $unmatched];
    }

    /**
     * Writes each planned slot onto its row, where the row's slot is still null.
     *
     * @param  array<int, string>  $fills
     */
    public function apply(array $fills): void
    {
        foreach ($fills as $id => $slot) {
            PersonalRecord::withTrashed()
                ->whereKey($id)
                ->whereNull('pr_slot')
                ->toBase()
                ->update(['pr_slot' => $slot]);
        }
    }

    private static function matchKey(int|string $logId, string $type, mixed $value): string
    {
        return $logId.'|'.$type.'|'.self::value($value);
    }

    /**
     * A PR value as the column stores it: two decimals.
     */
    private static function value(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
