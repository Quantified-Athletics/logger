<?php

namespace App\Sync\Services;

/**
 * A section of a gym's Prism feed. The value is the section's key in the response; the cases are in the
 * order `/changes` answers them.
 */
enum PrismFeedStream: string
{
    case Programs = 'programs';
    case Cells = 'cells';
    case Exercises = 'exercises';
    case Preferences = 'preferences';
    case Dismissals = 'dismissals';
    case Destinations = 'destinations';
    case Comments = 'comments';
    case ExerciseFamilies = 'exercise_families';
}
