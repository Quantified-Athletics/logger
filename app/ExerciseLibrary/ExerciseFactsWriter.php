<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;

/**
 * Writes an athlete's own exercise's facts (`equipment`, `motion`, `kinds`) where a writer once wrote a
 * log type (#128 S3, M7b). Nothing here sets `log_type`: the materialiser derives it as the row is saved.
 *
 * Facts that are sent replace the row's. A log type that is sent has `LogTypeFacts`' facts for it merged
 * in (a list gains the values it lacks, a motion is set only when the row has none) when the merged
 * facts resolve to that log type. Otherwise it is dropped and the rules decide (#132): a log type with
 * no facts (`barbell-complex` without `members`, `added-weight`, one outside the registry) or one the
 * row's own facts lead elsewhere.
 */
class ExerciseFactsWriter
{
    public const FACT_COLUMNS = ['equipment', 'motion', 'kinds'];

    public function __construct(
        private ExerciseLogTypeMaterialiser $materialiser,
    ) {}

    /**
     * Sets the facts, and the log type's facts when they reach it, on the unsaved exercise.
     *
     * @param  array{equipment?: list<string>|null, motion?: string|null, kinds?: list<string>|null}  $facts
     */
    public function write(Exercise $exercise, array $facts = [], ?string $logType = null): void
    {
        foreach (self::FACT_COLUMNS as $column) {
            if (array_key_exists($column, $facts)) {
                $exercise->setAttribute($column, $this->presentOrNull($facts[$column]));
            }
        }

        if ($logType === null || $logType === '') {
            return;
        }

        foreach ($this->materialiser->factsThatResolveTo($exercise, $logType) ?? [] as $column => $value) {
            $exercise->setAttribute($column, $value);
        }
    }

    private function presentOrNull(mixed $value): mixed
    {
        return $value === [] || $value === '' ? null : $value;
    }
}
