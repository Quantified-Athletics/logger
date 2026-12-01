<?php

namespace App\Actions\Exercises;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryHistoryService;
use App\ExerciseLibrary\ExerciseLibraryOpsRefusedException;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\ExerciseLogTypeMaterialiser;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\ExerciseLibrary\LogTypeRules;
use App\Models\Exercise;
use App\Models\User;
use App\Services\ExerciseMergeService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes a gym-only exercise into the standard library in place (#100). The same row becomes standard
 * through one `add` op in `ExerciseLibraryOpsService`, source `admin` (`prism` from the Sync API, #104), with every record field it holds
 * and its aliases; its lift logs stay on it, and its log type is whatever the save resolves for it as a
 * standard row.
 *
 * The gym gets a `remove` change row (before = the gym's record as its feed sent it; none for a retired
 * row, whose removal was already written) and a tombstone, so the library pull's gym part and Prism's
 * changes feed send the id as removed. Every athlete's own copy on the same id is folded in with no alias,
 * whatever its log type (#109): `ExerciseMergeService::mergeExercises` moves its PRs along and rebuilds
 * them on the soft-delete path. Another gym's row on the id is left alone. It all runs in one
 * transaction, and a refusal comes back as the `library` errors and changes nothing.
 */
class PromoteGymExerciseToStandardAction
{
    public function __construct(
        private ExerciseLibraryOpsService $opsService,
        private ExerciseLibraryHistoryService $history,
        private GymExerciseRecordService $gymRecords,
        private ExerciseMergeService $mergeService,
        private ExerciseLogTypeMaterialiser $logTypeMaterialiser,
        private LogTypeRules $logTypeRules,
    ) {}

    /**
     * The log type the exercise will get as a standard row: its override if it has one, else the rules
     * on its own record, as the save resolves it on a promote.
     */
    public function logTypeAsStandard(Exercise $exercise): string
    {
        $override = $exercise->log_type_override;

        return $this->logTypeRules->resolve([
            ...$this->logTypeMaterialiser->record($exercise),
            'logType' => is_string($override) && $override !== '' ? $override : null,
        ]);
    }

    public function execute(Exercise $exercise, string $reason, User $user, ExerciseLibraryChangeSource $source = ExerciseLibraryChangeSource::Admin): Exercise
    {
        if (! $exercise->isGymOwned()) {
            throw ValidationException::withMessages(['library' => "Exercise '{$exercise->name}' is not a gym's exercise."]);
        }

        if ($exercise->name !== null && Exercise::standardNameTaken($exercise->name, $exercise->id)) {
            throw ValidationException::withMessages(['library' => "A global exercise with the name '{$exercise->name}' already exists."]);
        }

        $gymId = $exercise->gym_id;
        $canonicalName = $exercise->canonical_name;
        $gymRecordBefore = $this->gymRecords->feedRecord($exercise);

        return DB::transaction(function () use ($exercise, $reason, $user, $source, $gymId, $canonicalName, $gymRecordBefore): Exercise {
            try {
                $this->opsService->promote($exercise, $reason, $source, $user);
            } catch (ExerciseLibraryOpsRefusedException $exception) {
                throw ValidationException::withMessages(['library' => $exception->refusals]);
            }

            if ($gymRecordBefore !== null) {
                $this->history->write('remove', $canonicalName, $gymRecordBefore, $gymRecordBefore, null, $reason, $source, $user, $gymId);
            }
            $this->gymRecords->remove($gymId, $canonicalName, now());

            $standard = $exercise->fresh();
            $this->foldCopies($standard, $user);

            return $standard;
        });
    }

    private function foldCopies(Exercise $standard, User $user): void
    {
        foreach ($this->athletesCopies($standard) as $copy) {
            $this->mergeService->mergeExercises($copy, $standard, $user, false);
        }
    }

    /**
     * @return Collection<int, Exercise>
     */
    private function athletesCopies(Exercise $standard): Collection
    {
        return Exercise::query()
            ->whereNotNull('user_id')
            ->where('canonical_name', $standard->canonical_name)
            ->with('user')
            ->orderBy('id')
            ->get();
    }
}
