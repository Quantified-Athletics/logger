<?php

namespace App\Actions\Exercises;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsRefusedException;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\ExerciseLibrary\RecordFields;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\LiftLog;
use App\Models\PersonalRecord;
use App\Models\PRDetectionLog;
use App\Models\User;
use App\Services\PRRecalculationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Merges a gym's edit of a standard exercise into that standard exercise (#100). One `update` op in
 * `ExerciseLibraryOpsService`, source `admin` (`prism` from the Sync API, #104), sets every record field the gym row holds, as the gym has
 * it. The aliases become the standard's plus the gym's, compared case-insensitively;
 * a gym edit that renames the exercise gives the standard its name, and the old standard name joins the
 * aliases.
 *
 * The gym row's lift logs (with its PRs and PR detection logs) move to the standard
 * exercise, and those athletes' PRs are rebuilt on the soft-delete path. The gym row is then removed
 * through `GymExerciseRecordService::remove`, which writes the gym's `remove` change row (none for a
 * retired row) and leaves the tombstone Prism's feed sends. Another gym's edit of the same standard is
 * left alone. It all runs in one transaction, and a refusal comes back as the `library` errors and
 * changes nothing.
 */
class MergeGymEditIntoStandardAction
{
    public function __construct(
        private ExerciseLibraryOpsService $opsService,
        private GymExerciseRecordService $gymRecords,
        private PRRecalculationService $prRecalculation,
    ) {}

    /**
     * The live standard exercise a gym row is an edit of, or null for a gym-only exercise.
     */
    public function standardExerciseFor(Exercise $gymRow): ?Exercise
    {
        return Exercise::query()->standard()->where('canonical_name', $gymRow->canonical_name)->first();
    }

    public function execute(Exercise $exercise, string $reason, User $user, ExerciseLibraryChangeSource $source = ExerciseLibraryChangeSource::Admin): Exercise
    {
        $standard = $exercise->isGymOwned() ? $this->standardExerciseFor($exercise) : null;
        if ($standard === null) {
            throw ValidationException::withMessages(['library' => "Exercise '{$exercise->name}' is not a gym's edit of a standard exercise."]);
        }

        $set = $this->mergedFields($this->gymRecords->storedRecord($exercise), $standard);

        if ($this->renamesStandard($set, $standard) && Exercise::standardNameTaken($set['name'], $standard->id)) {
            throw ValidationException::withMessages(['library' => "A global exercise with the name '{$set['name']}' already exists."]);
        }

        $heldElsewhere = $this->aliasesHeldByOtherStandardExercises($set['aliases'], $standard);
        if ($heldElsewhere !== []) {
            throw ValidationException::withMessages(['library' => $heldElsewhere]);
        }

        $gymId = $exercise->gym_id;
        $canonicalName = $exercise->canonical_name;

        return DB::transaction(function () use ($exercise, $standard, $set, $reason, $user, $source, $gymId, $canonicalName): Exercise {
            try {
                $this->opsService->apply(
                    ['ops' => [['op' => 'update', 'id' => $canonicalName, 'set' => $set, 'reason' => $reason]]],
                    false,
                    $source,
                    $user,
                );
            } catch (ExerciseLibraryOpsRefusedException $exception) {
                throw ValidationException::withMessages(['library' => $exception->refusals]);
            }

            $athleteIds = $this->moveLogs($exercise, $standard);

            $this->gymRecords->remove($gymId, $canonicalName, now(), null, $source, $user, $reason);

            foreach ($athleteIds as $athleteId) {
                $this->prRecalculation->recalculateAllPRsForExercise($athleteId, $standard->id);
            }

            return $standard->fresh();
        });
    }

    /**
     * The gym row's record fields for the standard's `update` op, with the merged aliases. A list field
     * the gym row stores as empty means the standard value and is left out (#108), so it never empties
     * the standard's list. A renamed gym edit keeps the standard's old name as an alias; the new name is
     * no alias of itself. A field the gym clears (#160) and doesn't set is removed from the standard (a
     * null in the op), so the standard reads as the gym's record did.
     *
     * @param  array<string, mixed>  $gymRecord
     * @return array<string, mixed>
     */
    private function mergedFields(array $gymRecord, Exercise $standard): array
    {
        $set = GymExerciseRecordService::withoutEmptyLists($gymRecord);
        unset($set['id'], $set[RecordFields::CLEARS]);

        foreach ($gymRecord[RecordFields::CLEARS] ?? [] as $cleared) {
            if (! array_key_exists($cleared, $set)) {
                $set[$cleared] = null;
            }
        }

        $name = $set['name'] ?? $standard->name;
        $renamed = $this->renamesStandard($set, $standard);

        $standardAliases = ExerciseAlias::query()
            ->where('exercise_id', $standard->id)
            ->whereNull('user_id')
            ->orderBy('id')
            ->pluck('alias_name')
            ->all();

        $spellings = [...$standardAliases, ...($gymRecord['aliases'] ?? []), ...($renamed ? [$standard->name] : [])];

        $taken = [mb_strtolower(trim($name)) => true];
        $aliases = [];
        foreach ($spellings as $spelling) {
            $key = mb_strtolower(trim($spelling));
            if ($key === '' || isset($taken[$key])) {
                continue;
            }

            $taken[$key] = true;
            $aliases[] = $spelling;
        }

        $set['aliases'] = $aliases;

        return $set;
    }

    /**
     * Whether the gym's record fields give the standard exercise a different name.
     *
     * @param  array<string, mixed>  $set
     */
    private function renamesStandard(array $set, Exercise $standard): bool
    {
        return isset($set['name']) && mb_strtolower(trim($set['name'])) !== mb_strtolower(trim($standard->name));
    }

    /**
     * The merged aliases another standard exercise already holds, compared without case as log
     * matching does.
     *
     * @param  list<string>  $aliasNames
     * @return list<string>
     */
    private function aliasesHeldByOtherStandardExercises(array $aliasNames, Exercise $standard): array
    {
        $held = [];

        foreach ($aliasNames as $aliasName) {
            $alias = ExerciseAlias::query()
                ->whereNull('user_id')
                ->where('exercise_id', '!=', $standard->id)
                ->whereRaw('LOWER(alias_name) = ?', [mb_strtolower($aliasName)])
                ->whereHas('exercise', fn ($query) => $query->standard())
                ->first();

            if ($alias !== null) {
                $held[] = "{$alias->exercise->canonical_name} already holds the alias {$aliasName}.";
            }
        }

        return $held;
    }

    /**
     * Move everything logged on the gym row to the standard exercise.
     *
     * @return list<int> the athletes whose lift logs moved
     */
    private function moveLogs(Exercise $gymRow, Exercise $standard): array
    {
        $athleteIds = LiftLog::query()
            ->where('exercise_id', $gymRow->id)
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        LiftLog::withTrashed()->where('exercise_id', $gymRow->id)->update(['exercise_id' => $standard->id]);
        PersonalRecord::withTrashed()->where('exercise_id', $gymRow->id)->update(['exercise_id' => $standard->id]);
        PRDetectionLog::query()->where('exercise_id', $gymRow->id)->update(['exercise_id' => $standard->id]);

        return $athleteIds;
    }
}
