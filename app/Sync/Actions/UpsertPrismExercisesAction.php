<?php

namespace App\Sync\Actions;

use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class UpsertPrismExercisesAction
{
    public function __construct(private GymExerciseRecordService $gymExercises) {}

    /**
     * Store a gym's pushed exercise records as the gym's rows of `exercises`, and soft-delete the removed
     * ones. Returns the newest `updated_at` or `deleted_at` among the rows it touched.
     *
     * @param  array<int, array{exercise_id: string, record: array<string, mixed>}>  $upserts
     * @param  array<int, array{exercise_id: string}>  $removals
     */
    public function execute(string $gymId, array $upserts, array $removals): Carbon
    {
        $now = Carbon::now();

        if (empty($upserts) && empty($removals)) {
            return $now;
        }

        $touchedExerciseIds = [];

        DB::transaction(function () use ($gymId, $upserts, $removals, $now, &$touchedExerciseIds) {
            $standardRecords = $this->gymExercises->standardRecordsFor(
                array_map(fn (array $item): string => (string) $item['exercise_id'], $upserts),
            );

            foreach ($upserts as $item) {
                $exerciseId = (string) $item['exercise_id'];
                $touchedExerciseIds[] = $exerciseId;
                $this->gymExercises->save($gymId, $exerciseId, $item['record'], $standardRecords[$exerciseId] ?? null, $now);
            }

            foreach ($removals as $item) {
                $exerciseId = (string) $item['exercise_id'];
                $touchedExerciseIds[] = $exerciseId;
                $this->gymExercises->remove($gymId, $exerciseId, $now);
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
}
