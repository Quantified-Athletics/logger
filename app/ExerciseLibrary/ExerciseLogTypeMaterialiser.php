<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\LiftLog;

/**
 * Materialises an exercise's log type into `log_type` as it is saved (#81): the log type rules'
 * (`LogTypeRules`) answer on the row's record fields, always (#132). It is the one writer of
 * `exercises.log_type`, a computed index: readers inside Logger read it; the shared record other apps
 * read carries no log type (Cue 3.0).
 *
 * A `log_type` set on a row before its save is read as the facts for it (`factsThatResolveTo`, the same
 * merge `ExerciseFactsWriter` does), so a seeder or fixture written before the facts keeps working; a
 * log type no facts reach is dropped, and the rules decide. Nothing in `app/` sets it (#132,
 * `NoExerciseLogTypeColumnTest`): a standard or gym record changes only through a library op or a gym save.
 *
 * A gym's row resolves on its layered record (#83, Cue Y2, `GymLayeredRecord`): a gym diff row's fields
 * over those of the live standard row on its `canonical_name`. A gym row with no live standard row is
 * gym-only and resolves on its own record.
 *
 * An exercise's lift logs never decide its log type (#96): a save takes the resolved log type whatever
 * PR family its logs are in, and a lift log never changes its exercise. When a save changes an existing
 * row's `log_type`, the `Exercise` model rebuilds its PRs (`LogTypeChangePrRebuilder`).
 *
 * A standard row and its gym rows stay consistent (#83 S2, Logger principle 33): saving or deleting a
 * standard row re-resolves the live gym rows on its `canonical_name`, in any gym (`reresolveGymRowsOn`),
 * with an activity log entry but no change row, since the gym's own record is unchanged (#91).
 */
class ExerciseLogTypeMaterialiser
{
    public function __construct(
        private LogTypeRules $rules,
        private LogTypeFacts $logTypeFacts,
    ) {}

    public function materialise(Exercise $exercise): void
    {
        if ($exercise->exists && ! array_key_exists('log_type', $exercise->getAttributes())) {
            return;
        }

        $logTypeSet = $exercise->isDirty('log_type') ? $this->presentOrNull($exercise->getAttributes()['log_type'] ?? null) : null;
        if ($logTypeSet !== null) {
            foreach ($this->factsThatResolveTo($exercise, $logTypeSet) ?? [] as $column => $value) {
                $exercise->setAttribute($column, $value);
            }
        }

        $exercise->log_type = $this->rules->resolve($this->resolvableRecord($exercise));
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

        return $this->rules->resolve([...$this->record($exercise), ...$merged]) === $logType ? $merged : null;
    }

    /**
     * Re-resolve the live gym rows layered on a standard row that was just saved or deleted, when
     * something they read from it changed: its record fields, its `canonical_name`, whether it is live
     * or, as on a promote, whether it is standard. Each is saved, and only when its log type changes. The activity log records that change; the change history does not, because the gym's own
     * record (`GymExerciseRecordService::feedRecord`) is unchanged (#91).
     */
    public function reresolveGymRowsOn(Exercise $standard): void
    {
        if ($standard->user_id !== null || $standard->gym_id !== null) {
            return;
        }

        $canonicalNames = $this->canonicalNamesItsGymRowsMayHold($standard);
        if ($canonicalNames === []) {
            return;
        }

        $gymRows = Exercise::query()
            ->whereNotNull('gym_id')
            ->whereIn('canonical_name', $canonicalNames)
            ->get();

        foreach ($gymRows as $gymRow) {
            $gymRow->save();
        }
    }

    /**
     * The record the rules resolve the row on: for a gym row, its layered record.
     *
     * @return array<string, mixed>
     */
    public function resolvableRecord(Exercise $exercise): array
    {
        $record = $this->record($exercise);

        if ($exercise->gym_id === null) {
            return $record;
        }

        return GymLayeredRecord::of($record, $this->standardRecordUnder($exercise));
    }

    /**
     * The row's record fields under their record names, as the rules read them.
     *
     * @return array<string, mixed>
     */
    public function record(Exercise $exercise): array
    {
        $record = [];

        foreach (RecordFields::SETTABLE as $field => $definition) {
            if ($definition['column'] === null
                || ! in_array($definition['kind'], [RecordFields::KIND_LIST, RecordFields::KIND_STRING], true)) {
                continue;
            }

            $record[$field] = $exercise->getAttribute($definition['column']);
        }

        return $record;
    }

    /**
     * The most frequent log type among each row's lift logs (ties: the most recent log's), soft-deleted
     * logs included, in one query, keyed by exercise id; a row whose logs hold no log type is left out.
     * Only the log type report reads it: it never decides a row's log type (#96).
     *
     * @param  list<int>  $exerciseIds
     * @return array<int, string>
     */
    public function logTypesTheLogsFit(array $exerciseIds): array
    {
        if ($exerciseIds === []) {
            return [];
        }

        $groups = LiftLog::withTrashed()
            ->whereIn('exercise_id', $exerciseIds)
            ->whereNotNull('log_type')
            ->where('log_type', '!=', '')
            ->selectRaw('exercise_id, log_type, count(*) as log_count, max(logged_at) as latest_logged_at, max(id) as latest_id')
            ->groupBy('exercise_id', 'log_type')
            ->orderByDesc('log_count')
            ->orderByDesc('latest_logged_at')
            ->orderByDesc('latest_id')
            ->toBase()
            ->get();

        $fit = [];
        foreach ($groups as $group) {
            $fit[(int) $group->exercise_id] ??= (string) $group->log_type;
        }

        return $fit;
    }

    /**
     * The `canonical_name`s whose gym rows a standard row's save or delete may re-resolve: none when
     * nothing they read from it changed.
     *
     * @return list<string>
     */
    private function canonicalNamesItsGymRowsMayHold(Exercise $standard): array
    {
        $columnsTheyRead = ['canonical_name', 'deleted_at', 'user_id'];
        foreach (RecordFields::SETTABLE as $definition) {
            if ($definition['column'] !== null
                && in_array($definition['kind'], [RecordFields::KIND_LIST, RecordFields::KIND_STRING], true)) {
                $columnsTheyRead[] = $definition['column'];
            }
        }

        $deleted = $standard->trashed();
        if (! $deleted && ! $standard->wasRecentlyCreated && ! $standard->wasChanged($columnsTheyRead)) {
            return [];
        }

        $previousName = $standard->wasChanged('canonical_name') ? ($standard->getPrevious()['canonical_name'] ?? null) : null;

        return array_values(array_unique(array_filter(
            [$standard->canonical_name, $previousName],
            fn (mixed $name): bool => is_string($name) && $name !== '',
        )));
    }

    /**
     * The live standard row's record under a gym row, read in one query
     * by `canonical_name`; null for a gym-only row.
     *
     * @return array<string, mixed>|null
     */
    private function standardRecordUnder(Exercise $exercise): ?array
    {
        $standard = Exercise::query()->standard()->where('canonical_name', $exercise->canonical_name)->first();

        if ($standard === null) {
            return null;
        }

        return $this->record($standard);
    }

    private function presentOrNull(mixed $logType): ?string
    {
        return is_string($logType) && $logType !== '' ? $logType : null;
    }
}
