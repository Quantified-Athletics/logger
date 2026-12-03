<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;

/**
 * Writes an athlete's own exercise's facts (`equipment`, `motion`, `kinds`) (#128 S3, M7b). Nothing here
 * sets `log_type`: the row's log type is worked out from its facts when it is read (#141,
 * `ExerciseLogTypes`). Facts that are sent replace the row's; a fact that isn't sent is left alone. It
 * writes only the facts it is given, never ones it derives from a log type (#154).
 */
class ExerciseFactsWriter
{
    public const FACT_COLUMNS = ['equipment', 'motion', 'kinds'];

    /**
     * Sets the facts on the unsaved exercise.
     *
     * @param  array{equipment?: list<string>|null, motion?: string|null, kinds?: list<string>|null}  $facts
     */
    public function write(Exercise $exercise, array $facts): void
    {
        foreach (self::FACT_COLUMNS as $column) {
            if (array_key_exists($column, $facts)) {
                $exercise->setAttribute($column, $this->presentOrNull($facts[$column]));
            }
        }
    }

    private function presentOrNull(mixed $value): mixed
    {
        return $value === [] || $value === '' ? null : $value;
    }
}
