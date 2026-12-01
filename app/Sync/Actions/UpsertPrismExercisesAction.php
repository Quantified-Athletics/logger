<?php

namespace App\Sync\Actions;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class UpsertPrismExercisesAction
{
    public function __construct(private GymExerciseRecordService $gymExercises) {}

    /**
     * Store a gym's pushed exercise records as the gym's rows of `exercises`, and soft-delete the removed
     * ones. A removed row that has lift logs, soft-deleted ones included, is never soft-deleted, following
     * `Exercise::canBeDeletedBy`: it is retired instead (#97). Each add, change and removal of the gym's own record is a change row from
     * `prism` by the pushing coach, with no reason (#91). Returns the newest `updated_at` or `deleted_at` among the rows it touched.
     *
     * @param  array<int, array{exercise_id: string, record: array<string, mixed>}>  $upserts
     * @param  array<int, array{exercise_id: string}>  $removals
     */
    public function execute(string $gymId, array $upserts, array $removals, ?User $user): Carbon
    {
        $now = Carbon::now();

        if (empty($upserts) && empty($removals)) {
            return $now;
        }

        $touchedExerciseIds = [];

        DB::transaction(function () use ($gymId, $upserts, $removals, $user, $now, &$touchedExerciseIds) {
            $standardRecords = $this->gymExercises->standardRecordsFor(
                array_map(fn (array $item): string => (string) $item['exercise_id'], $upserts),
            );

            foreach ($upserts as $item) {
                $exerciseId = (string) $item['exercise_id'];
                $touchedExerciseIds[] = $exerciseId;
                $this->gymExercises->save($gymId, $exerciseId, $item['record'], $standardRecords[$exerciseId] ?? null, $now, ExerciseLibraryChangeSource::Prism, $user);
            }

            foreach ($removals as $item) {
                $exerciseId = (string) $item['exercise_id'];
                $touchedExerciseIds[] = $exerciseId;
                if ($this->hasLiftLogs($gymId, $exerciseId)) {
                    $this->gymExercises->retire($gymId, $exerciseId, $now, ExerciseLibraryChangeSource::Prism, $user);

                    continue;
                }
                $this->gymExercises->remove($gymId, $exerciseId, $now, null, ExerciseLibraryChangeSource::Prism, $user);
            }
        });

        $touched = Exercise::withTrashed()
            ->where('gym_id', $gymId)
            ->whereIn('canonical_name', array_values(array_unique($touchedExerciseIds)));

        $timestamps = array_filter([(clone $touched)->max('updated_at'), (clone $touched)->max('deleted_at')]);

        if (empty($timestamps)) {
            return $now;
        }

        return max(array_map(fn ($timestamp) => Carbon::parse($timestamp), $timestamps));
    }

    /**
     * Whether the gym's row for this exercise id has any lift log, soft-deleted ones included: a deleted
     * log can be restored and must not come back onto a removed exercise.
     */
    private function hasLiftLogs(string $gymId, string $exerciseId): bool
    {
        return LiftLog::withTrashed()
            ->whereIn('exercise_id', Exercise::withTrashed()
                ->where('gym_id', $gymId)
                ->where('canonical_name', $exerciseId)
                ->select('id'))
            ->exists();
    }
}
