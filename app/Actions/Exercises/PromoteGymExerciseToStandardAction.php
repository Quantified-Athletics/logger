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
use App\Models\PersonalRecord;
use App\Models\User;
use App\Services\ExerciseMergeService;
use App\Services\PRRecalculationService;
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
 * changes feed send the id as removed. Athletes' own copies that `isCompatibleForMerge` accepts are folded
 * in, their PRs moved along and rebuilt on the soft-delete path: those on the same id with no alias, and
 * those whose name equals the gym exercise's name or a gym alias (#110), whatever their id, each with its
 * owner's alias. The others stay as they are (`copiesLeftAsTheyAre`). Another gym's row on the id is left alone. It all runs
 * in one transaction, and a refusal comes back as the `library` errors and changes nothing.
 */
class PromoteGymExerciseToStandardAction
{
    private int $foldedCopyCount = 0;

    public function __construct(
        private ExerciseLibraryOpsService $opsService,
        private ExerciseLibraryHistoryService $history,
        private GymExerciseRecordService $gymRecords,
        private ExerciseMergeService $mergeService,
        private PRRecalculationService $prRecalculation,
        private ExerciseLogTypeMaterialiser $logTypeMaterialiser,
        private LogTypeRules $logTypeRules,
    ) {}

    /**
     * How many athletes' own copies the last `execute` folded in.
     */
    public function foldedCopyCount(): int
    {
        return $this->foldedCopyCount;
    }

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
        $gymRecord = $this->gymRecords->storedRecord($exercise);
        $spellings = array_values(array_filter([$gymRecord['name'] ?? null, ...($gymRecord['aliases'] ?? [])], 'is_string'));
        $this->foldedCopyCount = 0;

        return DB::transaction(function () use ($exercise, $reason, $user, $source, $gymId, $canonicalName, $gymRecordBefore, $spellings): Exercise {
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
            $this->foldCompatibleCopies($standard, $user, $spellings);

            return $standard;
        });
    }

    /**
     * Athletes' own exercises on the standard exercise's id, or named as it or one of its standard aliases,
     * that could not be folded in, with their owners.
     *
     * @return Collection<int, Exercise>
     */
    public function copiesLeftAsTheyAre(Exercise $standard): Collection
    {
        $standardAliases = $standard->aliases()->whereNull('user_id')->pluck('alias_name')->all();

        return $this->athletesCopies($standard, [(string) $standard->name, ...$standardAliases]);
    }

    /**
     * @param  list<string>  $spellings
     */
    private function foldCompatibleCopies(Exercise $standard, User $user, array $spellings): void
    {
        $athleteIds = [];

        foreach ($this->athletesCopies($standard, $spellings) as $copy) {
            if (! $copy->isCompatibleForMerge($standard)) {
                continue;
            }

            $this->mergeService->mergeExercises($copy, $standard, $user, $copy->canonical_name !== $standard->canonical_name);
            $this->foldedCopyCount++;
            PersonalRecord::query()->where('exercise_id', $copy->id)->update(['exercise_id' => $standard->id]);
            $athleteIds[$copy->user_id] = $copy->user_id;
        }

        foreach ($athleteIds as $athleteId) {
            $this->prRecalculation->recalculateAllPRsForExercise($athleteId, $standard->id);
        }
    }

    /**
     * Athletes' own exercises on the standard exercise's id, then those named as one of the spellings, once
     * each.
     *
     * @param  list<string>  $spellings
     * @return Collection<int, Exercise>
     */
    private function athletesCopies(Exercise $standard, array $spellings): Collection
    {
        $onTheId = Exercise::query()
            ->whereNotNull('user_id')
            ->where('canonical_name', $standard->canonical_name)
            ->with('user')
            ->orderBy('id')
            ->get();

        return $onTheId->merge($this->mergeService->athletesCopiesNamed($spellings))->unique('id')->values();
    }
}
