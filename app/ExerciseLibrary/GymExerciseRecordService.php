<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A gym's exercises as rows of `exercises` owned by the gym (`gym_id`), keyed by Prism's exercise id in
 * `canonical_name`. A row on a standard id holds only what differs from the standard record
 * (`GymRecordDiff`); every other record column is null, meaning "the standard value". A gym-only row
 * holds its whole record. The gym's spellings are
 * `exercise_aliases` rows on the gym row. A row on a standard id may also clear standard fields: its
 * `clears` (#160, Cue Y2a) is stored in `cleared_fields` and sent after the record fields.
 *
 * Every save and removal that changes the gym's own record (`feedRecord()`) writes one
 * `exercise_library_changes` row with the gym's id, in the same transaction (#91), and the row and its
 * spellings get activity log entries. A write given no source writes no change row: only the migration
 * that first moved the gym rows in (#74), which runs before the change table could hold a gym.
 */
class GymExerciseRecordService
{
    public function __construct(
        private ExerciseLibraryExportService $exportService,
        private ExerciseLibraryHistoryService $history,
    ) {}

    /**
     * The standard records among the given ids, keyed by id, in one query.
     *
     * @param  list<string>  $exerciseIds
     * @return array<string, array<string, mixed>>
     */
    public function standardRecordsFor(array $exerciseIds): array
    {
        $records = [];
        foreach ($this->exportService->standardRecords(array_values(array_unique($exerciseIds))) as $record) {
            $records[$record['id']] = $record;
        }

        return $records;
    }

    /**
     * Store a gym's whole record: as its diff on a standard id, whole otherwise. A removed or retired row
     * comes back, a retired one with its lift logs (#97).
     * When the gym's own record changes, an `add` (the row was new or removed) or `update` change row is
     * written from `$source`, `$user` and `$reason`.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>|null  $standardRecord
     */
    public function save(
        string $gymId,
        string $exerciseId,
        array $record,
        ?array $standardRecord,
        Carbon $at,
        ?ExerciseLibraryChangeSource $source = null,
        ?User $user = null,
        ?string $reason = null,
    ): Exercise {
        return DB::transaction(function () use ($gymId, $exerciseId, $record, $standardRecord, $at, $source, $user, $reason): Exercise {
            $row = $this->rowFor($gymId, $exerciseId);
            $before = $row->exists ? $this->feedRecord($row) : null;
            $isRestore = $row->trashed();

            $this->store($row, GymRecordDiff::of($record, $standardRecord), $at);

            if ($isRestore) {
                activity()->performedOn($row)->event('restored')->log('restored');
            }

            $row->unsetRelation('aliases');
            $after = $this->feedRecord($row);

            if ($source !== null && $after !== $before) {
                $this->history->write($before === null ? 'add' : 'update', $exerciseId, $before, $after, null, $this->presentOrNull($reason), $source, $user, $gymId);
            }

            return $row;
        });
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function store(Exercise $row, array $fields, Carbon $at): void
    {
        foreach (RecordFields::SETTABLE as $field => $definition) {
            if ($definition['column'] === null) {
                continue;
            }

            $value = $fields[$field] ?? null;
            if ($definition['kind'] === RecordFields::KIND_MAP && $this->holdsTheSameEntries($row->getAttribute($definition['column']), $value)) {
                continue;
            }

            $row->setAttribute(
                $definition['column'],
                $definition['kind'] === RecordFields::KIND_TIMESTAMP && $value !== null ? Carbon::parse($value) : $value,
            );
        }

        $row->cleared_fields = $fields[RecordFields::CLEARS] ?? null;
        $row->deleted_at = null;
        $row->retired_at = null;
        $row->updated_at = $at;
        $row->save();
        $this->syncAliases($row, $fields['aliases']);
    }

    /**
     * Remove a gym's exercise: the row is soft-deleted with its spellings. An id the gym never stored gets
     * a removed row too, so the feed still sends the removal. The row is soft-deleted by a plain save, to
     * keep the given times, so removing a live row writes its `deleted` activity entry itself, and a
     * `remove` change row whose `before` and `after` are the removed record. Removing a row that was not
     * live changes no record and writes no change row and no `deleted` entry.
     */
    public function remove(
        string $gymId,
        string $exerciseId,
        Carbon $at,
        ?Carbon $deletedAt = null,
        ?ExerciseLibraryChangeSource $source = null,
        ?User $user = null,
        ?string $reason = null,
    ): Exercise {
        return DB::transaction(function () use ($gymId, $exerciseId, $at, $deletedAt, $source, $user, $reason): Exercise {
            $row = $this->rowFor($gymId, $exerciseId);
            $before = $row->exists ? $this->feedRecord($row) : null;

            $row->deleted_at = $deletedAt ?? $at;
            $row->updated_at = $at;
            $row->save();

            foreach ($row->aliases()->get() as $alias) {
                $alias->delete();
            }

            if ($before !== null) {
                activity()
                    ->performedOn($row)
                    ->event('deleted')
                    ->withProperties(['attributes' => ['deleted_at' => $row->deleted_at->toIso8601String()]])
                    ->log('deleted');
            }

            if ($source !== null && $before !== null) {
                $this->history->write('remove', $exerciseId, $before, $before, null, $this->presentOrNull($reason), $source, $user, $gymId);
            }

            return $row;
        });
    }

    /**
     * Retire a gym's exercise that athletes have logged on, instead of removing it (#97): the row stays
     * live with its spellings for its logs, `retired_at` is set and `updated_at` touched, so the feed sends
     * the id as removed on Prism's next pull. Retiring a live row writes a `remove` change row whose
     * `before` and `after` are the retired record, as `remove()` does. A row that is not live, or is already
     * retired, is left as it is and writes nothing.
     */
    public function retire(
        string $gymId,
        string $exerciseId,
        Carbon $at,
        ?ExerciseLibraryChangeSource $source = null,
        ?User $user = null,
    ): Exercise {
        return DB::transaction(function () use ($gymId, $exerciseId, $at, $source, $user): Exercise {
            $row = $this->rowFor($gymId, $exerciseId);
            if (! $row->exists || $row->trashed() || $row->retired_at !== null) {
                return $row;
            }

            $before = $this->feedRecord($row);

            $row->retired_at = $at;
            $row->updated_at = $at;
            $row->save();

            if ($source !== null && $before !== null) {
                $this->history->write('remove', $exerciseId, $before, $before, null, null, $source, $user, $gymId);
            }

            return $row;
        });
    }

    /**
     * Remove one of a gym row's spellings outside a save, as the `aliases:remove` command does. The gym's
     * own record changes, so an `update` change row is written from `$source`, with no user or reason. A
     * row the feed doesn't send, such as a retired one, writes no change row.
     */
    public function removeSpelling(Exercise $row, ExerciseAlias $alias, ExerciseLibraryChangeSource $source): void
    {
        DB::transaction(function () use ($row, $alias, $source): void {
            $row->unsetRelation('aliases');
            $before = $this->feedRecord($row);

            $alias->delete();

            if ($before !== null) {
                $this->history->write('update', $row->canonical_name, $before, $this->feedRecord($row), null, null, $source, null, $row->gym_id);
            }
        });
    }

    /**
     * The feed's record for a gym row: `id`, then the row's non-null record fields under their record
     * names in the record's order, with `aliases` holding the gym's spellings. A removed or retired row
     * has none. Reads the row's loaded aliases when they are loaded.
     *
     * On an id a live standard exercise has, an empty list means the standard value (#106). A gym-only
     * row that a standard appears on later keeps the `[]` it stored, so a reader that sends the record
     * on (Prism's feed, the library pull's gym part) passes `$overStandard` from `idsOverLiveStandard()`,
     * and the list fields stored as empty are left out (#108). A gym-only row keeps its `[]`.
     *
     * @return array<string, mixed>|null
     */
    public function feedRecord(Exercise $row, bool $overStandard = false): ?array
    {
        if ($row->trashed() || $row->retired_at !== null) {
            return null;
        }

        $record = $this->storedRecord($row);

        return $overStandard ? self::withoutEmptyLists($record) : $record;
    }

    /**
     * The ids of the given gym rows that hold an empty list on an id a live standard exercise has, as
     * keys, in at most one query: rows holding no empty list are never looked up.
     *
     * @param  iterable<Exercise>  $rows
     * @return array<string, true>
     */
    public function idsOverLiveStandard(iterable $rows): array
    {
        $candidates = [];
        foreach ($rows as $row) {
            foreach (RecordFields::SETTABLE as $definition) {
                if ($definition['kind'] === RecordFields::KIND_LIST && $definition['column'] !== null && $row->getAttribute($definition['column']) === []) {
                    $candidates[$row->canonical_name] = true;

                    break;
                }
            }
        }

        if ($candidates === []) {
            return [];
        }

        return array_fill_keys(
            Exercise::query()->standard()->whereIn('canonical_name', array_keys($candidates))->pluck('canonical_name')->all(),
            true,
        );
    }

    /**
     * The record without its list fields that hold an empty list.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public static function withoutEmptyLists(array $record): array
    {
        return array_filter(
            $record,
            fn (mixed $value, string $field): bool => $value !== [] || (RecordFields::SETTABLE[$field]['kind'] ?? null) !== RecordFields::KIND_LIST,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * The record a gym row holds, in the feed's shape, whether or not the feed sends it: what a retired
     * row's logs still read (#97). The row's `clears` follows the record fields when it names any.
     *
     * @return array<string, mixed>
     */
    public function storedRecord(Exercise $row): array
    {
        $aliases = $row->relationLoaded('aliases') ? $row->aliases->sortBy('id') : $row->aliases()->orderBy('id')->get();
        $record = ['id' => $row->canonical_name];

        foreach (RecordFields::SETTABLE as $field => $definition) {
            if ($definition['kind'] === RecordFields::KIND_ALIASES) {
                $record['aliases'] = $aliases->pluck('alias_name')->values()->all();

                continue;
            }

            $value = $row->getAttribute($definition['column']);
            if ($value === null) {
                continue;
            }

            $record[$field] = $definition['kind'] === RecordFields::KIND_TIMESTAMP
                ? $value->copy()->utc()->format('Y-m-d\TH:i:s.v\Z')
                : $value;
        }

        if (! empty($row->cleared_fields)) {
            $record[RecordFields::CLEARS] = $row->cleared_fields;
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
            $alias->delete();
        }

        foreach ($aliasNames as $aliasName) {
            ExerciseAlias::create(['user_id' => null, 'exercise_id' => $row->id, 'alias_name' => $aliasName]);
        }
    }

    /**
     * Whether a map column already holds the wanted entries in some order. MySQL returns a JSON object's
     * keys in its own order, so a reordered map is no change and the stored one is left as it is.
     */
    private function holdsTheSameEntries(mixed $current, mixed $wanted): bool
    {
        if (! is_array($current) || ! is_array($wanted)) {
            return false;
        }

        ksort($current);
        ksort($wanted);

        return $current === $wanted;
    }

    private function presentOrNull(?string $reason): ?string
    {
        return $reason === null || trim($reason) === '' ? null : $reason;
    }
}
