<?php

namespace App\Actions\Exercises;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsRefusedException;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\Models\Exercise;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Promotes a user's exercise to the standard library as one `add` op through
 * `ExerciseLibraryOpsService`, source `admin`, so it lands in the change history and raises the
 * library version. The same row becomes standard; its lift logs stay on it. A refused op changes
 * nothing, and its refusals are the `library` errors, as the edit form shows them.
 */
class PromoteExerciseToStandardAction
{
    public function __construct(private ExerciseLibraryOpsService $opsService) {}

    public function execute(Exercise $exercise, string $reason, User $user): Exercise
    {
        if ($exercise->isGlobal()) {
            throw ValidationException::withMessages(['error' => "Exercise '{$exercise->name}' is already global."]);
        }

        if (Exercise::global()->where('name', $exercise->name)->exists()) {
            throw ValidationException::withMessages(['error' => "A global exercise with the name '{$exercise->name}' already exists."]);
        }

        try {
            $this->opsService->promote($exercise, $reason, ExerciseLibraryChangeSource::Admin, $user);
        } catch (ExerciseLibraryOpsRefusedException $exception) {
            throw ValidationException::withMessages(['library' => $exception->refusals]);
        }

        return $exercise->fresh();
    }
}
