<?php

namespace App\ExerciseLibrary;

/**
 * Where a standard-library change came from, as the history's `source` column stores it.
 */
enum ExerciseLibraryChangeSource: string
{
    case Command = 'command';
    case Admin = 'admin';
    case Prism = 'prism';
    case Athlete = 'athlete';
    case Migration = 'migration';
}
