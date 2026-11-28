<?php

namespace App\ExerciseLibrary;

use App\Models\User;

/**
 * The accounts that may change the standard exercise library: those whose e-mail address is in
 * `exercise_library.editors`, compared without case. An empty list means nobody may.
 */
class ExerciseLibraryEditors
{
    public static function includes(?User $user): bool
    {
        $email = $user?->email;
        if (! is_string($email) || $email === '') {
            return false;
        }

        $editors = array_map('strtolower', (array) config('exercise_library.editors', []));

        return in_array(strtolower($email), $editors, true);
    }
}
