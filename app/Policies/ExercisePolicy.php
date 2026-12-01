<?php

namespace App\Policies;

use App\ExerciseLibrary\ExerciseLibraryEditors;
use App\Models\Exercise;
use App\Models\User;

class ExercisePolicy
{
    /**
     * Determine if the user can view the exercise index.
     */
    public function viewAny(User $user): bool
    {
        return $user->hasRole('Admin');
    }

    /**
     * Determine if the user can see the gym exercises page (#100): an admin who is a library editor.
     */
    public function viewGymExercises(User $user): bool
    {
        return $user->hasRole('Admin') && ExerciseLibraryEditors::includes($user);
    }

    /**
     * Determine if the user can create global exercises.
     */
    public function createGlobalExercise(User $user): bool
    {
        return $user->hasRole('Admin');
    }

    /**
     * Determine if the user can open the exercise's edit page. An admin who isn't an exercise-library
     * editor sees a standard exercise's page, or a gym's exercise, read-only.
     */
    public function edit(User $user, Exercise $exercise): bool
    {
        if (($exercise->isGlobal() || $exercise->isGymOwned()) && ExerciseLibraryEditors::includes($user)) {
            return true;
        }

        return $exercise->canBeEditedBy($user);
    }

    /**
     * Determine if the user can update the exercise. Only an exercise-library editor may change a
     * standard exercise or a gym's exercise; the Admin role alone is not enough.
     */
    public function update(User $user, Exercise $exercise): bool
    {
        if ($exercise->isGlobal() || $exercise->isGymOwned()) {
            return ExerciseLibraryEditors::includes($user);
        }

        return $exercise->canBeEditedBy($user);
    }

    /**
     * Determine if the user can delete the exercise. A standard exercise takes an admin who is also an
     * exercise-library editor; the controller then refuses it, as the library has no op that removes a record.
     * A gym's exercise is never deleted here: the gym removes it through Prism.
     */
    public function delete(User $user, Exercise $exercise): bool
    {
        if ($exercise->isGymOwned()) {
            return false;
        }

        if ($exercise->isGlobal() && !ExerciseLibraryEditors::includes($user)) {
            return false;
        }

        return $exercise->canBeEditedBy($user);
    }

    /**
     * Determine whether the user can promote the exercise to global. Promoting adds a record to the
     * standard library, so it takes an admin who is also an exercise-library editor.
     */
    public function promoteToGlobal(User $user, Exercise $exercise): bool
    {
        if (!$user->hasRole('Admin') || !ExerciseLibraryEditors::includes($user)) {
            return false;
        }
        
        // An athlete's exercise or a gym's (#100) can be taken into the standard library; a standard one can't
        return $exercise->isUserOwned() || $exercise->isGymOwned();
    }

    /**
     * Determine whether the user can unpromote the exercise to user exercise. It takes an admin who is also
     * an exercise-library editor; the controller then refuses it, as the library has no op that removes a record.
     */
    public function unpromoteToUser(User $user, Exercise $exercise): bool
    {
        if (!$user->hasRole('Admin') || !ExerciseLibraryEditors::includes($user)) {
            return false;
        }
        
        // Can only unpromote global exercises
        return $exercise->isGlobal();
    }

    /**
     * Determine whether the user can merge the exercise. An admin merges an athlete's exercise; a gym-only
     * exercise, retired ones included, takes an admin who is also an exercise-library editor (#102). A
     * gym's edit of a standard exercise is never a merge source here: it merges into its own standard
     * exercise through the promote.
     */
    public function merge(User $user, Exercise $exercise): bool
    {
        if (! $user->hasRole('Admin')) {
            return false;
        }

        if ($exercise->isGymOwned()) {
            return ExerciseLibraryEditors::includes($user) && $exercise->isGymOnly();
        }

        return true;
    }
}