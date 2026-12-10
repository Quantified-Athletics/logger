<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;

/**
 * The standard library for a client to pull (#53), in full or since a library version. A pull since a
 * version reads the changed ids from the standard change history and loads only those records, so it
 * stays cheap on a box the database shares. Gym changes (#91) move the version but never the records:
 * a pull after only gym changes is an empty delta. A pull for a gym (#94) adds that gym's own records
 * under `gym`, read from the gym's change history the same way.
 */
class ExerciseLibraryPullService
{
    /** The only ability of the token Relay reads the library with (#60). */
    public const READ_ABILITY = 'exercise-library:read';

    public function __construct(
        private ExerciseLibraryExportService $exportService,
        private GymExerciseRecordService $gymRecords,
    ) {}

    /**
     * `records` holds every standard record changed after `$since`, in full; `merged` every standard
     * record merged away after it, with its target. With no `$since`, 0, a version older than the
     * oldest history row or newer than the library, or a `$mark` that is not the history's mark at
     * `$since` (a restored database reused the id), the answer is full: every standard record and no merges.
     * `mark` names the answered version's history; the client sends it back with its next `since`.
     *
     * With a `$gymId`, `gym` follows: the gym's own record (`GymExerciseRecordService::feedRecord()`) for
     * every gym exercise changed after `$since` and the ids it removed after it, by id; under the same
     * full rule, every live gym record and no removals. Without one, the answer has no `gym` key.
     *
     * @return array{version: int, mark: string, full: bool, records: list<array<string, mixed>>, merged: list<array{id: string, into: string}>, gym?: array{id: string, full: bool, records: list<array<string, mixed>>, removed: list<string>}}
     */
    public function pull(?int $since, ?string $gymId = null, ?string $mark = null): array
    {
        $answer = $this->standardPull($since, $mark);

        if ($gymId !== null) {
            $answer['gym'] = $this->gymPull($gymId, $answer['full'] ? null : $since, $answer['version']);
        }

        return $answer;
    }

    /**
     * @return array{version: int, mark: string, full: bool, records: list<array<string, mixed>>, merged: list<array{id: string, into: string}>}
     */
    private function standardPull(?int $since, ?string $mark): array
    {
        ['version' => $version, 'mark' => $historyMark] = ExerciseLibraryChange::state();

        if ($this->needsFullPull($since, $version, $mark)) {
            return [
                'version' => $version,
                'mark' => $historyMark,
                'full' => true,
                'records' => $this->exportService->standardRecords(),
                'merged' => [],
            ];
        }

        $changes = ExerciseLibraryChange::query()
            ->standard()
            ->where('id', '>', $since)
            ->where('id', '<=', $version)
            ->orderBy('id')
            ->get(['id', 'canonical_name', 'op', 'into']);

        $changedIds = [];
        $mergedInto = [];
        foreach ($changes as $change) {
            if ($change->op === 'merge' && $change->into !== null && $change->into !== $change->canonical_name) {
                $mergedInto[$change->canonical_name] = $change->into;
                $changedIds[$change->into] = true;

                continue;
            }

            $changedIds[$change->canonical_name] = true;
        }

        $records = $this->exportService->standardRecords(array_keys($changedIds));

        $standardIds = $mergedInto === [] ? [] : Exercise::query()
            ->global()
            ->whereIn('canonical_name', array_keys($mergedInto))
            ->pluck('canonical_name')
            ->all();

        $merged = [];
        foreach ($mergedInto as $id => $into) {
            if (! in_array($id, $standardIds, true)) {
                $merged[] = ['id' => (string) $id, 'into' => $into];
            }
        }

        return ['version' => $version, 'mark' => $historyMark, 'full' => false, 'records' => $records, 'merged' => $merged];
    }

    /**
     * The gym's own records: every live one when `$since` is null, else those changed after `$since` up to
     * `$version`, with the changed ids that are no longer live as `removed`.
     *
     * @return array{id: string, full: bool, records: list<array<string, mixed>>, removed: list<string>}
     */
    private function gymPull(string $gymId, ?int $since, int $version): array
    {
        $rows = Exercise::query()->where('gym_id', $gymId)->whereNull('retired_at')->with('aliases');

        if ($since === null) {
            return [
                'id' => $gymId,
                'full' => true,
                'records' => $this->gymRecordsOf($rows->orderBy('canonical_name')->get()->all()),
                'removed' => [],
            ];
        }

        $changedIds = ExerciseLibraryChange::query()
            ->where('gym_id', $gymId)
            ->where('id', '>', $since)
            ->where('id', '<=', $version)
            ->distinct()
            ->orderBy('canonical_name')
            ->pluck('canonical_name')
            ->all();

        $live = $changedIds === [] ? [] : $rows->whereIn('canonical_name', $changedIds)->orderBy('canonical_name')->get()->all();
        $liveIds = array_map(fn (Exercise $row): string => $row->canonical_name, $live);

        return [
            'id' => $gymId,
            'full' => false,
            'records' => $this->gymRecordsOf($live),
            'removed' => array_values(array_diff($changedIds, $liveIds)),
        ];
    }

    /**
     * @param  list<Exercise>  $rows
     * @return list<array<string, mixed>>
     */
    private function gymRecordsOf(array $rows): array
    {
        $standardIds = $this->gymRecords->idsOverLiveStandard($rows);

        return array_map(fn (Exercise $row): array => $this->gymRecords->feedRecord($row, isset($standardIds[$row->canonical_name])), $rows);
    }

    private function needsFullPull(?int $since, int $version, ?string $mark): bool
    {
        if ($since === null || $since === 0 || $since > $version) {
            return true;
        }

        if ($mark !== null && ExerciseLibraryChange::markAt($since) !== $mark) {
            return true;
        }

        $oldest = (int) ExerciseLibraryChange::query()->min('id');

        return $since < $oldest - 1;
    }
}
