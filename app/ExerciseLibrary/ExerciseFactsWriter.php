<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;

/**
 * Writes an athlete's own exercise's facts (`equipment`, `motion`, `kinds`) where a writer once wrote a
 * log type (#128 S3, M7b). Nothing here sets `log_type`: the row's log type is worked out from its facts
 * when it is read (#141, `ExerciseLogTypes`).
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
        private LogTypeRules $rules,
        private LogTypeFacts $logTypeFacts,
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

        foreach ($this->factsThatResolveTo($exercise, $logType) ?? [] as $column => $value) {
            $exercise->setAttribute($column, $value);
        }
    }

    /**
     * The row's fact columns with `LogTypeFacts`' facts for the log type merged in, never removing one
     * it has (a list gains the values it lacks, a motion is set only when the row has none); null when
     * the log type has no facts or the merged facts resolve to another log type.
     *
     * @return array<string, mixed>|null
     */
    public function factsThatResolveTo(Exercise $exercise, string $logType): ?array
    {
        $facts = $this->logTypeFacts->factsFor($logType);
        if ($facts === null) {
            return null;
        }

        $merged = [];
        foreach (['equipment', 'kinds'] as $listColumn) {
            $has = is_array($exercise->getAttribute($listColumn)) ? $exercise->getAttribute($listColumn) : [];
            $adds = array_values(array_filter($facts[$listColumn] ?? [], fn (string $value): bool => ! in_array($value, $has, true)));
            if ($adds !== []) {
                $merged[$listColumn] = [...$has, ...$adds];
            }
        }

        $motion = $exercise->motion;
        if (isset($facts['motion']) && ! (is_string($motion) && $motion !== '')) {
            $merged['motion'] = $facts['motion'];
        }

        $record = [...app(ExerciseLogTypes::class)->record($exercise), ...$merged];

        return $this->rules->resolve($record) === $logType ? $merged : null;
    }

    private function presentOrNull(mixed $value): mixed
    {
        return $value === [] || $value === '' ? null : $value;
    }
}
