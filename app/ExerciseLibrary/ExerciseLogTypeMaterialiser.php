<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;

/**
 * What is left of the writer of the stored `exercises.log_type` copy (#81), kept only because two data
 * migrations that have already run in production call it: `2026_12_01_130000` (#83, gym rows' log types)
 * and `2026_12_01_190000` (#128, own exercises' facts). They run again on every fresh database, the test database included, and a migration that has run is never edited.
 *
 * Nothing in `app/` calls it (#141): an exercise's log type is worked out when it is read
 * (`ExerciseLogTypes`), and no save writes the column.
 */
class ExerciseLogTypeMaterialiser
{
    /**
     * Write the row's computed log type into its stored `log_type` column, unsaved; a no-op on a saved
     * row without the column.
     */
    public function materialise(Exercise $exercise): void
    {
        if ($exercise->exists && ! array_key_exists('log_type', $exercise->getAttributes())) {
            return;
        }

        $exercise->setRawAttributes([...$exercise->getAttributes(), 'log_type' => app(ExerciseLogTypes::class)->for($exercise)]);
    }

    /**
     * The row's record fields under their record names, as the rules read them.
     *
     * @return array<string, mixed>
     */
    public function record(Exercise $exercise): array
    {
        return app(ExerciseLogTypes::class)->record($exercise);
    }
}
