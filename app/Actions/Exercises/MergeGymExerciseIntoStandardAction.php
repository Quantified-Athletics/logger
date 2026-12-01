<?php

namespace App\Actions\Exercises;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsRefusedException;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\LiftLog;
use App\Models\PersonalRecord;
use App\Models\PRDetectionLog;
use App\Models\User;
use App\Models\WorkoutExercise;
use App\Services\ExerciseMergeService;
use App\Services\PRRecalculationService;
use App\Sync\Services\ExerciseResolverService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Merges a gym-only exercise into a different standard exercise an editor picks (#102), such as The
 * Cove's `db_pullover_1` into the standard `db_pullover`. No id is renamed: the gym id becomes a former
 * id of the target. A gym that pushes a merged id again has a gym-only row on a former id; it merges into
 * the exercise holding that id, and into no other.
 *
 * The target gets one `update` op in `ExerciseLibraryOpsService`, source `admin` (`prism` from the Sync API, #104), with the editor and the
 * reason: the gym exercise's name and gym aliases join the target's aliases (once each, compared without
 * case, never the target's own name), and the gym id joins its `formerIds`, so a log synced later on the
 * old id lands on the target. Its other fields are unchanged.
 *
 * The gym row's lift logs (with its PRs, PR detection logs and workout entries) move to the target.
 * Athletes' own exercises on the gym id, or whose name equals the gym exercise's name or a gym alias
 * (#110), that `isCompatibleForMerge` accepts are merged in through `ExerciseMergeService::mergeExercises`,
 * each with its owner's alias; the others stay as they are and are returned. Every athlete
 * whose logs moved gets their PRs on the target rebuilt on the soft-delete path. The gym row is removed
 * through `GymExerciseRecordService::remove`, which writes the gym's `remove` change row (none for a
 * retired row) and leaves the tombstone Prism's feed sends.
 *
 * It all runs in one transaction; a refusal comes back as the `library` errors and changes nothing.
 */
class MergeGymExerciseIntoStandardAction
{
    private int $foldedCopyCount = 0;

    public function __construct(
        private ExerciseLibraryOpsService $opsService,
        private GymExerciseRecordService $gymRecords,
        private ExerciseMergeService $mergeService,
        private PRRecalculationService $prRecalculation,
        private ExerciseResolverService $resolver,
    ) {}

    /**
     * How many athletes' own copies the last `execute` folded in.
     */
    public function foldedCopyCount(): int
    {
        return $this->foldedCopyCount;
    }

    /**
     * @return Collection<int, Exercise> the athletes' own exercises on the gym id left as they are
     */
    public function execute(Exercise $gymExercise, Exercise $target, string $reason, User $user, ExerciseLibraryChangeSource $source = ExerciseLibraryChangeSource::Admin): Collection
    {
        $this->refuseUnlessMergeable($gymExercise, $target);

        $gymRecord = $this->gymRecords->storedRecord($gymExercise);
        $gymId = $gymExercise->gym_id;
        $exerciseId = $gymExercise->canonical_name;
        $addedSpellings = array_values(array_filter([$gymRecord['name'] ?? null, ...($gymRecord['aliases'] ?? [])], 'is_string'));

        $this->refuseSpellingsHeldElsewhere($addedSpellings, $target);
        $this->foldedCopyCount = 0;

        $set = [
            'aliases' => $this->mergedAliases($target, $addedSpellings),
            'formerIds' => array_values(array_unique([...($target->former_ids ?? []), $exerciseId])),
        ];

        return DB::transaction(function () use ($gymExercise, $target, $reason, $user, $source, $gymId, $exerciseId, $set, $addedSpellings): Collection {
            try {
                $this->opsService->apply(
                    ['ops' => [['op' => 'update', 'id' => $target->canonical_name, 'set' => $set, 'reason' => $reason]]],
                    false,
                    $source,
                    $user,
                );
            } catch (ExerciseLibraryOpsRefusedException $exception) {
                throw ValidationException::withMessages(['library' => $exception->refusals]);
            }

            $target = $target->fresh();
            $athleteIds = $this->moveLogs($gymExercise, $target);

            $copiesLeft = new Collection;
            foreach ($this->athletesCopies($exerciseId, $addedSpellings) as $copy) {
                if (! $copy->isCompatibleForMerge($target)) {
                    $copiesLeft->push($copy);

                    continue;
                }

                $this->mergeService->mergeExercises($copy, $target, $user);
                $this->foldedCopyCount++;
                PersonalRecord::query()->where('exercise_id', $copy->id)->update(['exercise_id' => $target->id]);
                $athleteIds[] = (int) $copy->user_id;
            }

            $this->gymRecords->remove($gymId, $exerciseId, now(), null, $source, $user, $reason);

            foreach (array_unique($athleteIds) as $athleteId) {
                $this->prRecalculation->recalculateAllPRsForExercise($athleteId, $target->id);
            }

            return $copiesLeft;
        });
    }

    /**
     * The standard exercises a gym-only exercise may merge into, likely match first: the one whose id is
     * the gym id without a trailing `_<digits>`, then those whose name or a standard alias equals the gym
     * exercise's name (compared without case), then the rest, each group by name. Every live standard
     * exercise but the gym id's own is offered: a log is read by its exercise's log type, so a log type
     * mismatch rules nothing out.
     *
     * @return Collection<int, Exercise>
     */
    public function targetsFor(Exercise $gymExercise): Collection
    {
        $baseId = preg_replace('/_\d+$/', '', (string) $gymExercise->canonical_name);
        $gymName = mb_strtolower(trim((string) $gymExercise->name));

        $rank = function (Exercise $target) use ($gymExercise, $baseId, $gymName): int {
            if ($baseId !== $gymExercise->canonical_name && $target->canonical_name === $baseId) {
                return 0;
            }

            if ($gymName === '') {
                return 2;
            }

            $spellings = [$target->name, ...$target->aliases->pluck('alias_name')->all()];
            foreach ($spellings as $spelling) {
                if (mb_strtolower(trim((string) $spelling)) === $gymName) {
                    return 1;
                }
            }

            return 2;
        };

        return Exercise::query()
            ->standard()
            ->where('canonical_name', '!=', $gymExercise->canonical_name)
            ->with(['aliases' => fn ($query) => $query->whereNull('user_id')])
            ->get()
            ->sortBy([
                fn (Exercise $a, Exercise $b): int => $rank($a) <=> $rank($b),
                fn (Exercise $a, Exercise $b): int => strcasecmp((string) $a->name, (string) $b->name),
            ])
            ->values();
    }

    private function refuseUnlessMergeable(Exercise $gymExercise, Exercise $target): void
    {
        if (! $gymExercise->isGymOnly()) {
            throw ValidationException::withMessages(['library' => "Exercise '{$gymExercise->canonical_name}' is not a gym-only exercise."]);
        }

        if (! $target->isStandard() || $target->trashed()) {
            throw ValidationException::withMessages(['library' => 'The exercise to merge into must be a standard exercise.']);
        }

        $otherGymRow = Exercise::query()
            ->where('canonical_name', $gymExercise->canonical_name)
            ->whereNotNull('gym_id')
            ->where('id', '!=', $gymExercise->id)
            ->with('gym')
            ->orderBy('id')
            ->first();
        if ($otherGymRow !== null) {
            $gymName = $otherGymRow->gym?->name ?? $otherGymRow->gym_id;

            throw ValidationException::withMessages(['library' => "{$gymName} ({$otherGymRow->gym_id}) also has the exercise {$gymExercise->canonical_name}; merge or promote that gym's exercise first."]);
        }

        $formerHolder = $this->resolver->findStandardExerciseByFormerId($gymExercise->canonical_name);
        if ($formerHolder !== null && ! $formerHolder->is($target)) {
            throw ValidationException::withMessages(['library' => "{$formerHolder->canonical_name} already holds {$gymExercise->canonical_name} as a former id."]);
        }
    }

    /**
     * Refuse a name or alias another standard exercise already has, as its name or an alias, compared
     * without case as log matching does.
     *
     * @param  list<string>  $spellings
     */
    private function refuseSpellingsHeldElsewhere(array $spellings, Exercise $target): void
    {
        $held = [];

        foreach ($spellings as $spelling) {
            $key = mb_strtolower(trim($spelling));

            $named = Exercise::query()
                ->standard()
                ->where('id', '!=', $target->id)
                ->whereRaw('LOWER(name) = ?', [$key])
                ->first();
            if ($named !== null) {
                $held[] = "{$named->canonical_name} already has the name {$spelling}.";

                continue;
            }

            $alias = ExerciseAlias::query()
                ->whereNull('user_id')
                ->where('exercise_id', '!=', $target->id)
                ->whereRaw('LOWER(alias_name) = ?', [$key])
                ->whereHas('exercise', fn ($query) => $query->standard())
                ->first();
            if ($alias !== null) {
                $held[] = "{$alias->exercise->canonical_name} already holds the alias {$spelling}.";
            }
        }

        if ($held !== []) {
            throw ValidationException::withMessages(['library' => array_values(array_unique($held))]);
        }
    }

    /**
     * The target's standard aliases, then the gym's spellings it lacks, once each and compared without
     * case; the target's own name is no alias of itself.
     *
     * @param  list<string>  $addedSpellings
     * @return list<string>
     */
    private function mergedAliases(Exercise $target, array $addedSpellings): array
    {
        $targetAliases = ExerciseAlias::query()
            ->where('exercise_id', $target->id)
            ->whereNull('user_id')
            ->orderBy('id')
            ->pluck('alias_name')
            ->all();

        $taken = [mb_strtolower(trim((string) $target->name)) => true];
        $aliases = [];
        foreach ([...$targetAliases, ...$addedSpellings] as $spelling) {
            $key = mb_strtolower(trim($spelling));
            if ($key === '' || isset($taken[$key])) {
                continue;
            }

            $taken[$key] = true;
            $aliases[] = $spelling;
        }

        return $aliases;
    }

    /**
     * Move everything logged on the gym row to the target.
     *
     * @return list<int> the athletes whose lift logs moved
     */
    private function moveLogs(Exercise $gymExercise, Exercise $target): array
    {
        $athleteIds = LiftLog::query()
            ->where('exercise_id', $gymExercise->id)
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        LiftLog::withTrashed()->where('exercise_id', $gymExercise->id)->update(['exercise_id' => $target->id]);
        PersonalRecord::withTrashed()->where('exercise_id', $gymExercise->id)->update(['exercise_id' => $target->id]);
        PRDetectionLog::query()->where('exercise_id', $gymExercise->id)->update(['exercise_id' => $target->id]);
        WorkoutExercise::query()->where('exercise_id', $gymExercise->id)->update(['exercise_id' => $target->id]);

        return $athleteIds;
    }

    /**
     * Athletes' own exercises on the gym id, then those named as one of the gym's spellings, once each.
     *
     * @param  list<string>  $spellings
     * @return Collection<int, Exercise>
     */
    private function athletesCopies(string $exerciseId, array $spellings): Collection
    {
        $onTheId = Exercise::query()
            ->whereNotNull('user_id')
            ->where('canonical_name', $exerciseId)
            ->with('user')
            ->orderBy('id')
            ->get();

        return $onTheId->merge($this->mergeService->athletesCopiesNamed($spellings))->unique('id')->values();
    }
}
