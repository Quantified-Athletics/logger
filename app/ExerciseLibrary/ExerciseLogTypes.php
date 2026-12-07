<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;

/**
 * Works out an exercise's log type when it is read (#141): the log type rules (`LogTypeRules`) on the
 * row's record, or for a gym row on its layered record (`GymLayeredRecord`), the gym's fields over those
 * of the live standard row on its `canonical_name`. A gym row with no live standard row is gym-only and
 * resolves on its own record. `Exercise::logType()` reads it, so `$exercise->log_type` is always the
 * rules' current answer, never null.
 *
 * Scoped: it remembers each exercise's log type by id for the request. A save or delete of an exercise
 * forgets its entry, and a standard row's save or delete forgets every gym row's, since they read it
 * (`forget`). A row read with an unsaved change to its record, or without all its record columns, is
 * worked out afresh and not remembered.
 *
 * Gym rows are read in batches: every gym row a query loads is noted (`expect`), and the first gym row
 * whose log type is asked for resolves them all with `forMany`, so a list of gym rows costs one query for
 * their standard rows, not one each.
 */
class ExerciseLogTypes
{
    /**
     * @var array<int, string>
     */
    private array $remembered = [];

    /**
     * The ids of the remembered rows that are gym rows.
     *
     * @var array<int, true>
     */
    private array $rememberedGymRows = [];

    /**
     * Gym rows loaded and not yet resolved, keyed by id.
     *
     * @var array<int, Exercise>
     */
    private array $expectedGymRows = [];

    public function __construct(private LogTypeRules $rules) {}

    public function for(Exercise $exercise): string
    {
        if (! $this->rememberable($exercise)) {
            return $this->resolve($exercise, $this->standardRecordsUnder([$exercise]));
        }

        if (isset($this->remembered[$exercise->id])) {
            return $this->remembered[$exercise->id];
        }

        if ($exercise->gym_id === null) {
            return $this->remember($exercise, $this->resolve($exercise, []));
        }

        $batch = $this->expectedGymRows;
        $batch[$exercise->id] = $exercise;
        $this->expectedGymRows = [];

        return $this->forMany($batch)[$exercise->id];
    }

    /**
     * Each exercise's log type, keyed by id, reading the standard rows under the gym rows among them in one
     * query.
     *
     * @param  iterable<Exercise>  $exercises
     * @return array<int, string>
     */
    public function forMany(iterable $exercises): array
    {
        $exercises = is_array($exercises) ? $exercises : iterator_to_array($exercises, false);
        $standardRecords = $this->standardRecordsUnder(array_filter(
            $exercises,
            fn (Exercise $exercise): bool => $exercise->gym_id !== null
                && ! ($this->rememberable($exercise) && isset($this->remembered[$exercise->id])),
        ));

        $logTypes = [];
        foreach ($exercises as $exercise) {
            if (! $this->rememberable($exercise)) {
                $logTypes[$exercise->id] = $this->resolve($exercise, $standardRecords);

                continue;
            }

            unset($this->expectedGymRows[$exercise->id]);
            $logTypes[$exercise->id] = $this->remembered[$exercise->id]
                ?? $this->remember($exercise, $this->resolve($exercise, $standardRecords));
        }

        return $logTypes;
    }

    /**
     * Note the gym rows a query just loaded, so the first one read resolves them together.
     *
     * @param  array<int|string, mixed>  $models
     */
    public function expect(array $models): void
    {
        foreach ($models as $model) {
            if ($model instanceof Exercise && $model->gym_id !== null && $model->id !== null
                && ! isset($this->remembered[$model->id])) {
                $this->expectedGymRows[$model->id] = $model;
            }
        }
    }

    /**
     * Forget a saved or deleted exercise's log type; for a standard row, every gym row's too.
     */
    public function forget(Exercise $exercise): void
    {
        if ($exercise->id !== null) {
            unset($this->remembered[$exercise->id], $this->rememberedGymRows[$exercise->id]);
        }

        if ($exercise->isStandard()) {
            $this->remembered = array_diff_key($this->remembered, $this->rememberedGymRows);
            $this->rememberedGymRows = [];
        }
    }

    /**
     * The row's record fields under their record names, as the rules read them.
     *
     * @return array<string, mixed>
     */
    public function record(Exercise $exercise): array
    {
        $record = [];

        foreach (self::recordColumns() as $field => $column) {
            $record[$field] = $exercise->getAttribute($column);
        }

        return $record;
    }

    /**
     * The record the rules resolve the row on: for a gym row, its layered record, with the fields it clears
     * read as absent (#160).
     *
     * @param  array<string, array<string, mixed>>  $standardRecords  live standard records by `canonical_name`
     * @return array<string, mixed>
     */
    private function resolvableRecord(Exercise $exercise, array $standardRecords): array
    {
        $record = $this->record($exercise);

        if ($exercise->gym_id === null) {
            return $record;
        }

        return GymLayeredRecord::of(
            [...$record, RecordFields::CLEARS => $exercise->cleared_fields ?? []],
            $standardRecords[$exercise->canonical_name] ?? null,
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $standardRecords
     */
    private function resolve(Exercise $exercise, array $standardRecords): string
    {
        return $this->rules->resolve($this->resolvableRecord($exercise, $standardRecords));
    }

    private function remember(Exercise $exercise, string $logType): string
    {
        $this->remembered[$exercise->id] = $logType;
        if ($exercise->gym_id !== null) {
            $this->rememberedGymRows[$exercise->id] = true;
        }

        return $logType;
    }

    /**
     * Whether the row's log type may be remembered by id: a stored row read with every record column and
     * no unsaved change to them.
     */
    private function rememberable(Exercise $exercise): bool
    {
        if (! $exercise->exists || $exercise->id === null) {
            return false;
        }

        $columns = [...array_values(self::recordColumns()), 'gym_id', 'canonical_name'];
        $attributes = $exercise->getAttributes();
        foreach ($columns as $column) {
            if (! array_key_exists($column, $attributes)) {
                return false;
            }
        }

        return ! $exercise->isDirty($columns);
    }

    /**
     * The live standard rows' records under the given gym rows, in one query, by `canonical_name`.
     *
     * @param  array<int|string, Exercise>  $exercises
     * @return array<string, array<string, mixed>>
     */
    private function standardRecordsUnder(array $exercises): array
    {
        $canonicalNames = [];
        foreach ($exercises as $exercise) {
            if ($exercise->gym_id !== null && is_string($exercise->canonical_name) && $exercise->canonical_name !== '') {
                $canonicalNames[$exercise->canonical_name] = true;
            }
        }

        if ($canonicalNames === []) {
            return [];
        }

        $records = [];
        $standards = Exercise::query()->standard()->whereIn('canonical_name', array_keys($canonicalNames))->get();
        foreach ($standards as $standard) {
            $records[$standard->canonical_name] = $this->record($standard);
        }

        return $records;
    }

    /**
     * The record fields the rules may read, each with its column: the list and string fields.
     *
     * @return array<string, string>
     */
    private static function recordColumns(): array
    {
        $columns = [];
        foreach (RecordFields::SETTABLE as $field => $definition) {
            if ($definition['column'] !== null
                && in_array($definition['kind'], [RecordFields::KIND_LIST, RecordFields::KIND_STRING], true)) {
                $columns[$field] = $definition['column'];
            }
        }

        return $columns;
    }
}
