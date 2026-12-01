<?php

namespace App\Sync\Actions;

use App\Actions\Exercises\MergeGymEditIntoStandardAction;
use App\Actions\Exercises\MergeGymExerciseIntoStandardAction;
use App\Actions\Exercises\PromoteGymExerciseToStandardAction;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsRefusedException;
use App\Models\Exercise;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Prism's promote or merge of a gym exercise (#104), running the web UI's actions with source `prism`.
 * The row is the gym's live row on the id, retired or not. Without `into`, a gym-only exercise is promoted
 * in place and a gym's edit merges into its standard exercise; with `into`, a gym-only exercise merges into
 * that live standard exercise. A refusal is thrown as `ExerciseLibraryOpsRefusedException`, every reason
 * at index 0, and changes nothing.
 */
class PromotePrismGymExerciseAction
{
    public function __construct(
        private PromoteGymExerciseToStandardAction $promoteGymExercise,
        private MergeGymEditIntoStandardAction $mergeGymEdit,
        private MergeGymExerciseIntoStandardAction $mergeGymExercise,
    ) {}

    /**
     * The gym's live row on the id, retired rows included.
     */
    public function gymRowOrNull(string $gymId, string $exerciseId): ?Exercise
    {
        return Exercise::query()
            ->where('gym_id', $gymId)
            ->where('canonical_name', $exerciseId)
            ->orderBy('id')
            ->first();
    }

    /**
     * @return Exercise the standard exercise the gym row became or merged into
     *
     * @throws ExerciseLibraryOpsRefusedException
     */
    public function execute(Exercise $gymRow, string $reason, ?string $into, User $user): Exercise
    {
        $source = ExerciseLibraryChangeSource::Prism;
        $isGymEdit = $this->mergeGymEdit->standardExerciseFor($gymRow) !== null;

        try {
            if ($into === null) {
                return $isGymEdit
                    ? $this->mergeGymEdit->execute($gymRow, $reason, $user, $source)
                    : $this->promoteGymExercise->execute($gymRow, $reason, $user, $source);
            }

            if ($isGymEdit) {
                throw $this->refused(["a gym's edit merges into its own standard exercise"]);
            }

            $target = Exercise::query()->standard()->where('canonical_name', $into)->first();
            if ($target === null) {
                throw $this->refused(["'{$into}' is not a standard exercise."]);
            }

            $this->mergeGymExercise->execute($gymRow, $target, $reason, $user, $source);

            return $target->fresh();
        } catch (ValidationException $exception) {
            throw $this->refused(array_values($exception->errors()['library'] ?? $exception->validator->errors()->all()));
        }
    }

    /**
     * @param  list<string>  $reasons
     */
    private function refused(array $reasons): ExerciseLibraryOpsRefusedException
    {
        return new ExerciseLibraryOpsRefusedException($reasons, array_fill(0, count($reasons), 0));
    }
}
