<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;

/**
 * Writes an athlete's own exercise's facts (`equipment`, `motion`, `kinds`) where a writer once wrote a
 * log type (#128 S3, M7b). Nothing here sets `log_type`: the materialiser derives it as the row is saved.
 *
 * Facts that are sent replace the row's. A log type that is sent has `LogTypeFacts`' facts for it merged
 * in (a list gains the values it lacks, a motion is set only when the row has none), and the row's
 * override is cleared, when the merged facts resolve to that log type. Otherwise the facts sent win; with
 * none sent, the log type is kept as the override, as before M7: a log type with no facts
 * (`barbell-complex`, `added-weight`, one outside the registry) or one the row's own facts lead elsewhere.
 */
class ExerciseFactsWriter
{
    public const FACT_COLUMNS = ['equipment', 'motion', 'kinds'];

    public function __construct(
        private LogTypeFacts $logTypeFacts,
        private ExerciseLogTypeMaterialiser $materialiser,
        private LogTypeRules $rules,
    ) {}

    /**
     * Sets the facts, and the log type as facts or else as the override, on the unsaved exercise.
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

        $merged = $this->mergedFactsFor($exercise, $logType);
        if ($merged !== null) {
            foreach ($merged as $column => $value) {
                $exercise->setAttribute($column, $value);
            }
            $exercise->log_type_override = null;

            return;
        }

        if ($facts === []) {
            $exercise->log_type_override = $logType;
        }
    }

    /**
     * The row's fact columns with the log type's facts merged in, never removing one it has; null when
     * the log type has no facts or the merged facts resolve to another log type.
     *
     * @return array<string, mixed>|null
     */
    private function mergedFactsFor(Exercise $exercise, string $logType): ?array
    {
        $facts = $this->logTypeFacts->factsFor($logType);
        if ($facts === null) {
            return null;
        }

        $merged = [];
        foreach (['equipment', 'kinds'] as $listColumn) {
            $has = is_array($exercise->getAttribute($listColumn)) ? $exercise->getAttribute($listColumn) : [];
            $adds = array_values(array_diff($facts[$listColumn] ?? [], $has));
            if ($adds !== []) {
                $merged[$listColumn] = [...$has, ...$adds];
            }
        }

        $motion = $exercise->motion;
        if (isset($facts['motion']) && ! (is_string($motion) && $motion !== '')) {
            $merged['motion'] = $facts['motion'];
        }

        $record = [...$this->materialiser->record($exercise), ...$merged, 'logType' => null];

        return $this->rules->resolve($record) === $logType ? $merged : null;
    }

    private function presentOrNull(mixed $value): mixed
    {
        return $value === [] || $value === '' ? null : $value;
    }
}
