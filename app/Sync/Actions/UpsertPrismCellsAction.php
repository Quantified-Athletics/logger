<?php

namespace App\Sync\Actions;

use App\Sync\DeviceTime;
use App\Sync\Models\PrismCellRevision;
use App\Sync\Models\PrismProgramCell;
use App\Sync\PrismCellRevisionPlan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class UpsertPrismCellsAction
{
    /**
     * Upsert a batch of Prism program cells, tombstone removals, and return the
     * max of updated_at/deleted_at across the touched rows.
     *
     * An upsert clears any existing tombstone (deleted_at => null), so a
     * re-created cell un-tombstones. A removal flips deleted_at non-null while
     * keeping the row (and its cell_id) for the unique key.
     *
     * A cell that carries a `workout_uuid` stores it; a cell without one (an older client) leaves the
     * stored uuid alone. A removal clears it: the workout at that position is gone.
     *
     * Each day the push changes is recorded in `prism_cell_revisions` (#174) in the same transaction, before
     * the write; `PrismCellRevisionPlan` decides what to record. The write itself is unchanged by it.
     *
     * @param  array<int, array{cell_id: string, text: string, workout_uuid?: string|null, commit?: array<string, string|null>|null}>  $cells
     * @param  array<int, array{cell_id: string, commit?: array<string, string|null>|null}>  $removals
     */
    public function execute(string $gymId, string $programUuid, array $cells, array $removals, ?string $deviceId, ?int $userId = null): Carbon
    {
        if (empty($cells) && empty($removals)) {
            return Carbon::now();
        }

        return DB::transaction(function () use ($gymId, $programUuid, $cells, $removals, $deviceId, $userId): Carbon {
            $now = Carbon::now();
            $this->recordRevisions($gymId, $programUuid, $cells, $removals, $deviceId, $userId, $now);

            return $this->writeCells($gymId, $programUuid, $cells, $removals, $deviceId, $now);
        });
    }

    /**
     * Today's write of the pushed days, unchanged: upserts, then tombstones, then the latest timestamp.
     *
     * @param  array<int, array{cell_id: string, text: string, workout_uuid?: string|null}>  $cells
     * @param  array<int, array{cell_id: string}>  $removals
     */
    private function writeCells(string $gymId, string $programUuid, array $cells, array $removals, ?string $deviceId, Carbon $now): Carbon
    {
        $touchedCellIds = [];

        if (! empty($cells)) {
            // Upsert updates a fixed column list per call, so cells with and without a workout_uuid go in
            // separate batches: only the first may overwrite the stored uuid.
            $withUuid = [];
            $withoutUuid = [];
            foreach ($cells as $cell) {
                $cellId = (string) $cell['cell_id'];
                $touchedCellIds[] = $cellId;
                $row = [
                    'gym_id' => $gymId,
                    'program_uuid' => $programUuid,
                    'cell_id' => $cellId,
                    'text' => $cell['text'],
                    'device_id' => $deviceId,
                    'deleted_at' => null,
                ];
                if (! empty($cell['workout_uuid'])) {
                    $withUuid[] = $row + ['workout_uuid' => (string) $cell['workout_uuid']];
                } else {
                    $withoutUuid[] = $row;
                }
            }

            if (! empty($withUuid)) {
                PrismProgramCell::upsert(
                    $withUuid,
                    ['gym_id', 'program_uuid', 'cell_id'],
                    ['text', 'workout_uuid', 'device_id', 'deleted_at']
                );
            }

            if (! empty($withoutUuid)) {
                PrismProgramCell::upsert(
                    $withoutUuid,
                    ['gym_id', 'program_uuid', 'cell_id'],
                    ['text', 'device_id', 'deleted_at']
                );
            }
        }

        if (! empty($removals)) {
            $removalRows = [];
            $nowFormatted = $now->format('Y-m-d H:i:s.u');
            foreach ($removals as $removal) {
                $cellId = (string) $removal['cell_id'];
                $touchedCellIds[] = $cellId;
                $removalRows[] = [
                    'gym_id' => $gymId,
                    'program_uuid' => $programUuid,
                    'cell_id' => $cellId,
                    'text' => '',
                    'workout_uuid' => null,
                    'device_id' => $deviceId,
                    'deleted_at' => $nowFormatted,
                ];
            }

            PrismProgramCell::upsert(
                $removalRows,
                ['gym_id', 'program_uuid', 'cell_id'],
                ['text', 'workout_uuid', 'device_id', 'deleted_at']
            );
        }

        $maxUpdatedAt = PrismProgramCell::query()
            ->where('gym_id', $gymId)
            ->where('program_uuid', $programUuid)
            ->whereIn('cell_id', array_unique($touchedCellIds))
            ->max('updated_at');

        $maxDeletedAt = PrismProgramCell::query()
            ->where('gym_id', $gymId)
            ->where('program_uuid', $programUuid)
            ->whereIn('cell_id', array_unique($touchedCellIds))
            ->max('deleted_at');

        $timestamps = array_filter([$maxUpdatedAt, $maxDeletedAt]);

        if (empty($timestamps)) {
            return $now;
        }

        $carbonTimestamps = array_map(fn ($ts) => Carbon::parse($ts), $timestamps);

        return max($carbonTimestamps);
    }

    /**
     * Reads the pushed days' stored rows and whether each already has a revision, then appends what the plan
     * says, in push order (cells, then removals, so a day in both records the upsert, then the removal). A
     * commit already recorded for the day (a retried push) is skipped by the unique key.
     *
     * @param  array<int, array{cell_id: string, text: string, workout_uuid?: string|null, commit?: array<string, string|null>|null}>  $cells
     * @param  array<int, array{cell_id: string, commit?: array<string, string|null>|null}>  $removals
     */
    private function recordRevisions(string $gymId, string $programUuid, array $cells, array $removals, ?string $deviceId, ?int $userId, Carbon $now): void
    {
        $pushedDays = [];
        foreach ($cells as $cell) {
            $pushedDays[] = [(string) $cell['cell_id'], [
                'kind' => PrismCellRevision::KIND_UPSERT,
                'text' => (string) $cell['text'],
                'workout_uuid' => empty($cell['workout_uuid']) ? null : (string) $cell['workout_uuid'],
                'commit' => $cell['commit'] ?? null,
            ]];
        }
        foreach ($removals as $removal) {
            $pushedDays[] = [(string) $removal['cell_id'], [
                'kind' => PrismCellRevision::KIND_REMOVAL,
                'text' => '',
                'workout_uuid' => null,
                'commit' => $removal['commit'] ?? null,
            ]];
        }

        $cellIds = array_values(array_unique(array_column($pushedDays, 0)));

        $storedDays = PrismProgramCell::query()
            ->where('gym_id', $gymId)
            ->where('program_uuid', $programUuid)
            ->whereIn('cell_id', $cellIds)
            ->get(['cell_id', 'text', 'workout_uuid', 'deleted_at'])
            ->mapWithKeys(fn (PrismProgramCell $row): array => [$row->cell_id => [
                'text' => (string) $row->text,
                'workout_uuid' => $row->workout_uuid,
                'removed' => $row->deleted_at !== null,
            ]])
            ->all();

        $daysWithRevisions = array_fill_keys(PrismCellRevision::query()
            ->where('gym_id', $gymId)
            ->where('program_uuid', $programUuid)
            ->whereIn('cell_id', $cellIds)
            ->distinct()
            ->pluck('cell_id')
            ->all(), true);

        $receivedAt = $now->format('Y-m-d H:i:s.u');
        $rows = [];

        foreach ($pushedDays as [$cellId, $pushed]) {
            $stored = $storedDays[$cellId] ?? null;

            foreach (PrismCellRevisionPlan::revisionsFor($stored, isset($daysWithRevisions[$cellId]), $pushed) as $revision) {
                $isBaseline = $revision['kind'] === PrismCellRevision::KIND_BASELINE;
                $rows[] = [
                    'gym_id' => $gymId,
                    'program_uuid' => $programUuid,
                    'cell_id' => $cellId,
                    ...$revision,
                    'committed_at' => $revision['committed_at'] === null ? null : DeviceTime::parse($revision['committed_at'])->format('Y-m-d H:i:s.u'),
                    'user_id' => $isBaseline ? null : $userId,
                    'device_id' => $isBaseline ? null : $deviceId,
                    'created_at' => $receivedAt,
                ];
                $daysWithRevisions[$cellId] = true;
            }

            $storedDays[$cellId] = PrismCellRevisionPlan::storedAfter($stored, $pushed);
        }

        if (! empty($rows)) {
            PrismCellRevision::query()->insertOrIgnore($rows);
        }
    }
}
