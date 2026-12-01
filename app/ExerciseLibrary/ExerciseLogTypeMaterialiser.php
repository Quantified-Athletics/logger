<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\LiftLog;

/**
 * Materialises an exercise's resolved log type into `log_type` as it is saved (#81). The override is
 * `log_type_override`; without one, the log type rules (`LogTypeRules`) derive it from the row's record
 * fields. Readers inside Logger read `log_type`; the shared record other apps read carries only the
 * override (#88, `RecordFields::recordColumn()`).
 *
 * A writer that sets `log_type` itself, without touching `log_type_override`, writes the override: so
 * every writer from before the override column keeps working.
 *
 * A gym's row resolves on its layered record (#83, Cue Y2, `GymLayeredRecord`): a gym diff row's fields
 * over those of the live standard row on its `canonical_name`, with the gym's override, else the
 * standard's override (never the standard's resolved log type), else the rules. A gym row with no live
 * standard row is gym-only and resolves on its own record. `log_type_override` keeps holding only the
 * gym's own override, which is what the gym feed reads.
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
    ) {}

    public function materialise(Exercise $exercise): void
    {
        if ($exercise->exists && ! $this->holdsBothLogTypeColumns($exercise)) {
            return;
        }

        if ($exercise->isDirty('log_type') && ! $exercise->isDirty('log_type_override')) {
            $exercise->log_type_override = $this->presentOrNull($exercise->log_type);
        }

        $exercise->log_type_override = $this->presentOrNull($exercise->log_type_override);
        $exercise->log_type = $this->rules->resolve($this->resolvableRecord($exercise));
    }

    /**
     * Re-resolve the live gym rows layered on a standard row that was just saved or deleted, when
     * something they read from it changed: its record fields, its override, its `canonical_name`,
     * whether it is live or, as on a promote, whether it is standard. A gym row with its own override is left alone; the others are saved,
     * and only when their log type changes. The activity log records that change; the change history does not, because the gym's own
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
            ->where(fn ($query) => $query->whereNull('log_type_override')->orWhere('log_type_override', ''))
            ->get();

        foreach ($gymRows as $gymRow) {
            $gymRow->save();
        }
    }

    /**
     * The record the rules resolve the row on, with its override as `logType`: for a gym row, its
     * layered record.
     *
     * @return array<string, mixed>
     */
    public function resolvableRecord(Exercise $exercise): array
    {
        $record = [...$this->record($exercise), 'logType' => $this->presentOrNull($exercise->log_type_override)];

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
            if ($field === 'logType' || $definition['column'] === null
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
        $columnsTheyRead = ['log_type_override', 'canonical_name', 'deleted_at', 'user_id'];
        foreach (RecordFields::SETTABLE as $field => $definition) {
            if ($field !== 'logType' && $definition['column'] !== null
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
     * A row loaded with only some of its columns can't be resolved; it is saved as it is.
     */
    private function holdsBothLogTypeColumns(Exercise $exercise): bool
    {
        $attributes = $exercise->getAttributes();

        return array_key_exists('log_type', $attributes) && array_key_exists('log_type_override', $attributes);
    }

    /**
     * The live standard row's record under a gym row, with its override as `logType`, read in one query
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

        return [...$this->record($standard), 'logType' => $this->presentOrNull($standard->log_type_override)];
    }

    private function presentOrNull(mixed $logType): ?string
    {
        return is_string($logType) && $logType !== '' ? $logType : null;
    }
}
