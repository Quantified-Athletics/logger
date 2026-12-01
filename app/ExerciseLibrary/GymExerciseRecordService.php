<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\ExerciseAlias;
use Illuminate\Support\Carbon;

/**
 * A gym's exercises as rows of `exercises` owned by the gym (`gym_id`), keyed by Prism's exercise id in
 * `canonical_name`. A row on a standard id holds only what differs from the standard record
 * (`GymRecordDiff`); every other record column is null, meaning "the standard value". A gym-only row
 * holds its whole record. A gym's log type is its `log_type_override` (#81). The gym's spellings are
 * `exercise_aliases` rows on the gym row. Gym rows have no history: they are written without activity
 * log entries.
 */
class GymExerciseRecordService
{
    public function __construct(private ExerciseLibraryExportService $exportService) {}

    /**
     * The standard records among the given ids, keyed by id, in one query. Their `logType` is the
     * standard's resolved log type, not its override (#88): a gym's diff and the gym form compare against
     * what the standard resolves to, so a gym repeating it stores no override of its own.
     *
     * @param  list<string>  $exerciseIds
     * @return array<string, array<string, mixed>>
     */
    public function standardRecordsFor(array $exerciseIds): array
    {
        $records = [];
        foreach ($this->exportService->resolvedStandardRecords(array_values(array_unique($exerciseIds))) as $record) {
            $records[$record['id']] = $record;
        }

        return $records;
    }

    /**
     * Store a gym's whole record: as its diff on a standard id, whole otherwise. A removed row comes back.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>|null  $standardRecord
     */
    public function save(string $gymId, string $exerciseId, array $record, ?array $standardRecord, Carbon $at): Exercise
    {
        $fields = GymRecordDiff::of($record, $standardRecord);
        $row = $this->rowFor($gymId, $exerciseId);

        foreach (RecordFields::SETTABLE as $field => $definition) {
            if ($definition['column'] === null) {
                continue;
            }

            $value = $fields[$field] ?? null;
            $row->setAttribute(
                RecordFields::recordColumn($field),
                $definition['kind'] === RecordFields::KIND_TIMESTAMP && $value !== null ? Carbon::parse($value) : $value,
            );
        }

        $row->deleted_at = null;
        $row->updated_at = $at;
        $this->saveWithoutHistory($row);
        $this->syncAliases($row, $fields['aliases']);

        return $row;
    }

    /**
     * Remove a gym's exercise: the row is soft-deleted with its spellings. An id the gym never stored gets
     * a removed row too, so the feed still sends the removal.
     */
    public function remove(string $gymId, string $exerciseId, Carbon $at, ?Carbon $deletedAt = null): Exercise
    {
        $row = $this->rowFor($gymId, $exerciseId);

        $row->deleted_at = $deletedAt ?? $at;
        $row->updated_at = $at;
        $this->saveWithoutHistory($row);

        foreach ($row->aliases()->get() as $alias) {
            $alias->disableLogging();
            $alias->delete();
        }

        return $row;
    }

    /**
     * The feed's record for a gym row: `id`, then the row's non-null record fields under their record
     * names in the record's order, with `aliases` holding the gym's spellings. A removed row has none.
     * Reads the row's loaded aliases when they are loaded.
     *
     * @return array<string, mixed>|null
     */
    public function feedRecord(Exercise $row): ?array
    {
        if ($row->trashed()) {
            return null;
        }

        $aliases = $row->relationLoaded('aliases') ? $row->aliases->sortBy('id') : $row->aliases()->orderBy('id')->get();
        $record = ['id' => $row->canonical_name];

        foreach (RecordFields::SETTABLE as $field => $definition) {
            if ($definition['kind'] === RecordFields::KIND_ALIASES) {
                $record['aliases'] = $aliases->pluck('alias_name')->values()->all();

                continue;
            }

            $value = $row->getAttribute(RecordFields::recordColumn($field));
            if ($value === null) {
                continue;
            }

            $record[$field] = $definition['kind'] === RecordFields::KIND_TIMESTAMP
                ? $value->copy()->utc()->format('Y-m-d\TH:i:s.v\Z')
                : $value;
        }

        return $record;
    }

    private function rowFor(string $gymId, string $exerciseId): Exercise
    {
        return Exercise::withTrashed()
            ->where('gym_id', $gymId)
            ->where('canonical_name', $exerciseId)
            ->first()
            ?? new Exercise(['gym_id' => $gymId, 'canonical_name' => $exerciseId]);
    }

    /**
     * Make the row's spellings exactly the given names, in order.
     *
     * @param  list<string>  $aliasNames
     */
    private function syncAliases(Exercise $row, array $aliasNames): void
    {
        $current = $row->aliases()->orderBy('id')->get();

        if ($current->pluck('alias_name')->all() === $aliasNames) {
            return;
        }

        foreach ($current as $alias) {
            $alias->disableLogging();
            $alias->delete();
        }

        foreach ($aliasNames as $aliasName) {
            $alias = new ExerciseAlias(['user_id' => null, 'exercise_id' => $row->id, 'alias_name' => $aliasName]);
            $alias->disableLogging();
            $alias->save();
        }
    }

    private function saveWithoutHistory(Exercise $row): void
    {
        $row->disableLogging();
        $row->save();
        $row->enableLogging();
    }
}
