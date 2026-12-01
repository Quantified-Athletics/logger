<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\ExerciseAlias;

/**
 * The standard exercises (`user_id` null, not soft-deleted) in the shape the root's contracts read:
 * one object per row with `canonical_name` and every record field under its snake_case column, lists
 * as arrays, absent values as `null`, and `aliases` as the row's standard aliases. The row timestamps
 * `created_at` and `updated_at` are Logger's own and never exported.
 */
class ExerciseLibraryExportService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function standardExercises(): array
    {
        return Exercise::query()
            ->global()
            ->with(['aliases' => fn ($query) => $query->whereNull('user_id')->orderBy('alias_name')])
            ->orderBy('canonical_name')
            ->get()
            ->map(fn (Exercise $exercise): array => $this->row($exercise))
            ->values()
            ->all();
    }

    /**
     * Standard exercises as shared records (see `record()`), ordered by id: every one, or only those
     * whose `canonical_name` is in `$canonicalNames`. Aliases load in one query, not one per record.
     *
     * @param  list<string>|null  $canonicalNames
     * @return list<array<string, mixed>>
     */
    public function standardRecords(?array $canonicalNames = null): array
    {
        return $this->loadStandardRecords($canonicalNames, false);
    }

    /**
     * Standard exercises as records whose `logType` is the resolved `log_type`, not the override: for
     * Logger's own comparisons against the standard (a gym's diff, the gym form's standard values), never
     * for a record another app reads.
     *
     * @param  list<string>|null  $canonicalNames
     * @return list<array<string, mixed>>
     */
    public function resolvedStandardRecords(?array $canonicalNames = null): array
    {
        return $this->loadStandardRecords($canonicalNames, true);
    }

    /**
     * One standard exercise as the shared record: `id` (its `canonical_name`), then every record field
     * under its camelCase name, in the record's order, with the same values the export prints. `logType`
     * is the row's override, null without one (#88). Its standard aliases are read fresh, so the record
     * is right straight after a write.
     *
     * @return array<string, mixed>
     */
    public function record(Exercise $exercise): array
    {
        return $this->buildRecord($exercise, $this->freshAliasNames($exercise), false);
    }

    /**
     * One standard exercise as `record()` builds it, except that `logType` is the resolved `log_type`:
     * what the standard edit form shows and what its save compares against. Never sent to another app.
     *
     * @return array<string, mixed>
     */
    public function resolvedRecord(Exercise $exercise): array
    {
        return $this->buildRecord($exercise, $this->freshAliasNames($exercise), true);
    }

    /**
     * @param  list<string>|null  $canonicalNames
     * @return list<array<string, mixed>>
     */
    private function loadStandardRecords(?array $canonicalNames, bool $resolvedLogType): array
    {
        if ($canonicalNames === []) {
            return [];
        }

        return Exercise::query()
            ->global()
            ->when($canonicalNames !== null, fn ($query) => $query->whereIn('canonical_name', $canonicalNames))
            ->with(['aliases' => fn ($query) => $query->whereNull('user_id')->orderBy('alias_name')])
            ->orderBy('canonical_name')
            ->get()
            ->map(fn (Exercise $exercise): array => $this->buildRecord(
                $exercise,
                $exercise->aliases->map(fn (ExerciseAlias $alias): string => $alias->alias_name)->values()->all(),
                $resolvedLogType,
            ))
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function freshAliasNames(Exercise $exercise): array
    {
        return ExerciseAlias::query()
            ->where('exercise_id', $exercise->id)
            ->whereNull('user_id')
            ->orderBy('alias_name')
            ->pluck('alias_name')
            ->all();
    }

    /**
     * @param  list<string>  $aliasNames
     * @return array<string, mixed>
     */
    private function buildRecord(Exercise $exercise, array $aliasNames, bool $resolvedLogType): array
    {
        $record = ['id' => $exercise->canonical_name];

        foreach (RecordFields::SETTABLE as $field => $definition) {
            $column = $resolvedLogType ? $definition['column'] : RecordFields::recordColumn($field);
            $record[$field] = $this->value($exercise, $column, $definition['kind'], $aliasNames);
        }

        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Exercise $exercise): array
    {
        $row = ['canonical_name' => $exercise->canonical_name];
        $aliasNames = $exercise->aliases->map(fn (ExerciseAlias $alias): string => $alias->alias_name)->values()->all();

        foreach (RecordFields::SETTABLE as $field => $definition) {
            $row[$definition['column'] ?? 'aliases'] = $this->value($exercise, RecordFields::recordColumn($field), $definition['kind'], $aliasNames);
        }

        return $row;
    }

    /**
     * The field's value, read from `$column`: the record column (`RecordFields::recordColumn()`), where
     * `logType` is the row's override, or for a resolved record the column `SETTABLE` names.
     *
     * @param  list<string>  $aliasNames
     */
    private function value(Exercise $exercise, ?string $column, string $kind, array $aliasNames): mixed
    {
        return match ($kind) {
            RecordFields::KIND_ALIASES => $aliasNames,
            RecordFields::KIND_TIMESTAMP => $exercise->getAttribute($column)?->copy()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            default => $exercise->getAttribute($column),
        };
    }
}
