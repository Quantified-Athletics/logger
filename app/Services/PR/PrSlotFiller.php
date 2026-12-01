<?php

namespace App\Services\PR;

use App\Models\PersonalRecord;
use App\Services\PRRecalculationService;

/**
 * Fills the slot on stored PR rows that have none (#119, #124), in place. plan() only reads: for each
 * athlete and exercise holding such a row, trashed rows included, it computes the PRs the rebuild would
 * write (PRRecalculationService::computedRowsForExercise) and gives each row the slot of the one computed PR
 * on its log with its type, value, rep_count and weight, value and weight at two decimals and null equal to
 * null. A row matching no computed PR, or more than one, is left out and listed. apply() writes only
 * `pr_slot`, only where it is still null, and never creates, deletes or touches anything else on a row, so
 * its id, activity and timestamps stay as they are. rebuild() runs the soft rebuild on one athlete and
 * exercise, which soft-deletes a row without a slot (it has no key, #120) and writes the PR afresh.
 */
class PrSlotFiller
{
    public function __construct(private PRRecalculationService $recalculation) {}

    /**
     * @return array{
     *     fills: array<int, string>,
     *     unmatched: array<int, array{id: int, user: int, exercise: int, type: string, log: int, value: string, matches: int, trashed: bool}>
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
                $slotsByMatch[self::matchKey($row['lift_log_id'], $row['pr_type'], $row['value'], $row['rep_count'], $row['weight'])][] = $row['pr_slot'];
            }

            $rows = PersonalRecord::withTrashed()
                ->whereNull('pr_slot')
                ->where('user_id', $pair->user_id)
                ->where('exercise_id', $pair->exercise_id)
                ->orderBy('id')
                ->toBase()
                ->get(['id', 'lift_log_id', 'pr_type', 'value', 'rep_count', 'weight', 'deleted_at']);

            foreach ($rows as $row) {
                $slots = $slotsByMatch[self::matchKey($row->lift_log_id, $row->pr_type, $row->value, $row->rep_count, $row->weight)] ?? [];

                if (count($slots) === 1) {
                    $fills[(int) $row->id] = $slots[0];

                    continue;
                }

                $unmatched[] = [
                    'id' => (int) $row->id,
                    'user' => (int) $pair->user_id,
                    'exercise' => (int) $pair->exercise_id,
                    'type' => $row->pr_type,
                    'log' => (int) $row->lift_log_id,
                    'value' => self::value($row->value),
                    'matches' => count($slots),
                    'trashed' => $row->deleted_at !== null,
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

    /**
     * The athletes and exercises whose unmatched rows include a live one, each once, in plan order.
     *
     * @param  array<int, array{user: int, exercise: int, trashed: bool}>  $unmatched
     * @return array<int, array{user: int, exercise: int}>
     */
    public function pairsToRebuild(array $unmatched): array
    {
        $pairs = [];
        foreach ($unmatched as $row) {
            if (! $row['trashed']) {
                $pairs[$row['user'].'|'.$row['exercise']] = ['user' => $row['user'], 'exercise' => $row['exercise']];
            }
        }

        return array_values($pairs);
    }

    /**
     * Rebuilds one athlete's PRs on one exercise on the soft path, which updates matched rows in place and
     * soft-deletes the rest, rows without a slot among them; nothing is hard-deleted. A soft-deleted exercise keeps its
     * family, as in plan().
     */
    public function rebuild(int $userId, int $exerciseId): void
    {
        $this->recalculation->recalculateAllPRsForExercise($userId, $exerciseId, includeTrashedExercise: true);
    }

    /**
     * How many stored rows still have no slot.
     *
     * @return array{live: int, trashed: int}
     */
    public function nullCounts(): array
    {
        return [
            'live' => PersonalRecord::query()->whereNull('pr_slot')->count(),
            'trashed' => PersonalRecord::onlyTrashed()->whereNull('pr_slot')->count(),
        ];
    }

    private static function matchKey(int|string $logId, string $type, mixed $value, mixed $repCount, mixed $weight): string
    {
        return implode('|', [
            $logId,
            $type,
            self::value($value),
            $repCount === null ? '' : (string) (int) $repCount,
            $weight === null ? '' : self::value($weight),
        ]);
    }

    /**
     * A PR value as the column stores it: two decimals.
     */
    private static function value(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
