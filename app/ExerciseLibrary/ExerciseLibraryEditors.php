<?php

namespace App\ExerciseLibrary;

use App\Models\User;

/**
 * The accounts that may change the standard exercise library: an Admin whose e-mail address is in
 * `exercise_library.editors`, compared without case (#138). The list alone is not enough, nor is the
 * role. An empty list means nobody may. Every web and sync route that changes the library asks this.
 */
class ExerciseLibraryEditors
{
    public static function includes(?User $user): bool
    {
        $email = $user?->email;
        if (! is_string($email) || $email === '' || ! $user->hasRole('Admin')) {
            return false;
        }

        $editors = array_map('strtolower', (array) config('exercise_library.editors', []));

        return in_array(strtolower($email), $editors, true);
    }
}
