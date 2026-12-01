<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;

/**
 * The standard library for a client to pull (#53), in full or since a library version. A pull since a
 * version reads the changed ids from the standard change history and loads only those records, so it
 * stays cheap on a box the database shares. Gym changes (#91) move the version but never the records:
 * a pull after only gym changes is an empty delta.
 */
class ExerciseLibraryPullService
{
    /** The only ability of the token Relay reads the library with (#60). */
    public const READ_ABILITY = 'exercise-library:read';

    public function __construct(private ExerciseLibraryExportService $exportService) {}

    /**
     * `records` holds every standard record changed after `$since`, in full; `merged` every standard
     * record merged away after it, with its target. With no `$since`, 0, a version older than the
     * oldest history row or newer than the library, the answer is full: every standard record and no
     * merges.
     *
     * @return array{version: int, full: bool, records: list<array<string, mixed>>, merged: list<array{id: string, into: string}>}
     */
    public function pull(?int $since): array
    {
        $version = ExerciseLibraryChange::currentVersion();

        if ($this->needsFullPull($since, $version)) {
            return [
                'version' => $version,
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

        return ['version' => $version, 'full' => false, 'records' => $records, 'merged' => $merged];
    }

    private function needsFullPull(?int $since, int $version): bool
    {
        if ($since === null || $since === 0 || $since > $version) {
            return true;
        }

        $oldest = (int) ExerciseLibraryChange::query()->min('id');

        return $since < $oldest - 1;
    }
}
