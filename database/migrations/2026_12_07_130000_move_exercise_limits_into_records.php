<?php

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryHistoryService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * #160 S4: the Cue 3.0 limits move onto the records, as Cue 4.0 limit fields.
 *
 * 1. Every exercise row's `max_per_week`, `repeat_cooldown` and `suggestion_count`/`suggestion_period`
 *    become `weekly_limit`, `min_weeks_between` and `suggestable` (decision 5): `max_per_week` 1 is a
 *    weekly limit of 1, 5 or 7 is "not suggestable", any other value is nothing; a cooldown of n weeks is
 *    `min_weeks_between` n; a suggestion count of n a week is a weekly limit of n (a program, a program
 *    limit), and a count of 0 is "not suggestable". Two weekly limits keep the smaller. A new column that
 *    already holds a value keeps it. Standard rows are converted first; a gym row on a standard id then
 *    keeps only what differs from the converted standard record.
 * 2. Each gym's live `prism_exercise_caps` and `prism_exercise_family_members` rows move into that gym's
 *    record for the exercise (decision 6): a cap count of 0 is "not suggestable", n a week `weekly_limit` n,
 *    n a program `program_limit` n, and a cap with no count clears both limits. Membership rows make
 *    `families` the record's current families minus the `false` rows plus the `true` rows; none left
 *    clears `families`. On a standard id the gym's row holds a diff, so a value equal to the standard's is
 *    not stored, and a field is cleared only when the standard holds it; a gym with no row gets one, and a
 *    removed row comes back holding only these fields, or stays removed when there are none to hold. A gym-only record takes them in its own row and
 *    clears nothing. A row under a merged-away id (`formerIds`) applies to the record it merged into; a
 *    row for an id no live record has, or with an unknown period, is skipped with a printed line.
 *    Tombstones are skipped. A count is printed per gym.
 *
 * A changed live standard record gets an `update` change row and a changed gym record an `add` or
 * `update` one, source `migration`, so a library pull since an older version takes them; gym rows are
 * saved through the model, so their `updated_at` moves and Prism's changes feed sends them. A count above
 * 99 is held at 99. The old columns and tables are only read: #160 S5 drops them. A second run changes
 * nothing.
 */
return new class extends Migration
{
    public ?OutputInterface $output = null;

    private const REASON = '#160: Cue 3.0 limits moved to the Cue 4.0 limit fields';

    private const MAX = 99;

    /**
     * The record field of each column this migration writes.
     */
    private const FIELDS = [
        'weekly_limit' => 'weeklyLimit',
        'program_limit' => 'programLimit',
        'min_weeks_between' => 'minWeeksBetween',
        'suggestable' => 'suggestable',
        'families' => 'families',
    ];

    private ExerciseLibraryHistoryService $history;

    private GymExerciseRecordService $gymExercises;

    /**
     * Each gym's live records on ids no live standard record has, read once per gym.
     *
     * @var array<string, Collection<string, Exercise>>
     */
    private array $gymOnlyRecords = [];

    public function up(): void
    {
        $this->history = app(ExerciseLibraryHistoryService::class);
        $this->gymExercises = app(GymExerciseRecordService::class);

        DB::transaction(function () {
            $this->convertOldColumns();
            $this->moveGymRows();
        });
    }

    /**
     * Takes back the change rows this migration wrote. The limit values stay: the migration that added
     * the columns drops them on its own `down()`.
     */
    public function down(): void
    {
        DB::table('exercise_library_changes')
            ->where('source', ExerciseLibraryChangeSource::Migration->value)
            ->where('reason', self::REASON)
            ->delete();
    }

    private function convertOldColumns(): void
    {
        $oldRows = DB::table('exercises')
            ->where(fn ($query) => $query->whereNotNull('max_per_week')->orWhereNotNull('repeat_cooldown')->orWhereNotNull('suggestion_count'))
            ->orderBy('id')
            ->get(['id', 'gym_id', 'max_per_week', 'repeat_cooldown', 'suggestion_count', 'suggestion_period']);

        [$gymRows, $otherRows] = $oldRows->partition(fn (object $oldRow): bool => $oldRow->gym_id !== null);

        $converted = $this->convertRows($otherRows, collect());
        $converted += $this->convertRows($gymRows, $this->liveStandards());

        $this->output()->writeln("Exercise limits: converted the Cue 3.0 limits of {$converted} exercise row(s).");
    }

    /**
     * Converts the rows, a gym row on a standard id keeping only what differs from the standard record,
     * and says how many changed.
     *
     * @param  Collection<int, object>  $oldRows
     * @param  Collection<string, Exercise>  $standards
     */
    private function convertRows(Collection $oldRows, Collection $standards): int
    {
        $converted = 0;

        foreach ($oldRows as $oldRow) {
            $exercise = Exercise::withTrashed()->findOrFail($oldRow->id);
            $standard = $exercise->gym_id !== null ? $standards->get($exercise->canonical_name) : null;
            $before = $this->recordOf($exercise);

            foreach ($this->newLimits($oldRow) as $column => $value) {
                if ($exercise->getAttribute($column) !== null) {
                    continue;
                }

                if ($standard !== null && $this->sameAsStandard($standard, $column, $value)) {
                    continue;
                }

                $exercise->setAttribute($column, $value);
            }

            if (! $exercise->isDirty()) {
                continue;
            }

            $exercise->save();
            $converted++;
            $this->writeChange($exercise, $before);
        }

        return $converted;
    }

    /**
     * Decision 5 for one row.
     *
     * @return array<string, int|bool>
     */
    private function newLimits(object $oldRow): array
    {
        $limits = [];
        $weekly = [];
        $maxPerWeek = $oldRow->max_per_week === null ? null : (int) $oldRow->max_per_week;
        $suggestionCount = $oldRow->suggestion_count === null ? null : (int) $oldRow->suggestion_count;

        if ($maxPerWeek === 1) {
            $weekly[] = 1;
        }
        if ($maxPerWeek === 5 || $maxPerWeek === 7) {
            $limits['suggestable'] = false;
        }
        if ($oldRow->repeat_cooldown !== null) {
            $limits['min_weeks_between'] = min((int) $oldRow->repeat_cooldown, self::MAX);
        }
        if ($suggestionCount !== null && in_array($oldRow->suggestion_period, ['week', 'program'], true)) {
            if ($suggestionCount === 0) {
                $limits['suggestable'] = false;
            } elseif ($oldRow->suggestion_period === 'week') {
                $weekly[] = min($suggestionCount, self::MAX);
            } else {
                $limits['program_limit'] = min($suggestionCount, self::MAX);
            }
        }
        if ($weekly !== []) {
            $limits['weekly_limit'] = min($weekly);
        }

        return $limits;
    }

    private function moveGymRows(): void
    {
        $caps = DB::table('prism_exercise_caps')->whereNull('deleted_at')->orderBy('id')->get();
        $members = DB::table('prism_exercise_family_members')->whereNull('deleted_at')->orderBy('id')->get();
        $standards = $this->liveStandards();
        $standardIdsByFormerId = $this->idsByFormerId($standards);

        /** @var array<string, array<string, array{caps: list<object>, members: list<object>}>> $moves */
        $moves = [];
        $moved = [];

        foreach ([['prism_exercise_caps', 'caps', $caps], ['prism_exercise_family_members', 'members', $members]] as [$table, $kind, $rows]) {
            foreach ($rows as $row) {
                $moved[$row->gym_id] ??= 0;

                if ($kind === 'caps' && $row->cap_count !== null && (int) $row->cap_count > 0 && ! in_array($row->cap_period, ['week', 'program'], true)) {
                    $this->skip($table, $row, 'its period is neither week nor program');

                    continue;
                }

                $recordId = $this->recordIdFor($row->gym_id, $row->exercise_id, $standards, $standardIdsByFormerId);
                if ($recordId === null) {
                    $this->skip($table, $row, 'no record has this id');

                    continue;
                }

                $moves[$row->gym_id][$recordId][$kind][] = $row;
                $moved[$row->gym_id]++;
            }
        }

        foreach ($moves as $gymId => $records) {
            foreach ($records as $recordId => $rows) {
                $this->moveIntoGymRecord((string) $gymId, (string) $recordId, $standards->get($recordId), $rows['caps'] ?? [], $rows['members'] ?? []);
            }
        }

        ksort($moved);
        foreach ($moved as $gymId => $count) {
            $this->output()->writeln("Exercise limits: {$gymId}: moved {$count} row(s) into its records.");
        }
    }

    /**
     * @param  list<object>  $caps
     * @param  list<object>  $members
     */
    private function moveIntoGymRecord(string $gymId, string $recordId, ?Exercise $standard, array $caps, array $members): void
    {
        $gymRow = Exercise::withTrashed()->where('gym_id', $gymId)->where('canonical_name', $recordId)->first();
        $before = $gymRow === null ? null : $this->gymExercises->feedRecord($gymRow);
        $isNewOrRemoved = $gymRow === null || $gymRow->trashed();

        if ($gymRow === null) {
            $gymRow = new Exercise(['gym_id' => $gymId, 'canonical_name' => $recordId]);
        } elseif ($gymRow->trashed()) {
            foreach (['name', 'description', ...Exercise::RECORD_FIELD_COLUMNS] as $column) {
                $gymRow->setAttribute($column, null);
            }
            $gymRow->deleted_at = null;
            $gymRow->retired_at = null;
        }

        $clears = $gymRow->cleared_fields ?? [];
        $sets = [];
        $newClears = [];

        foreach ($caps as $cap) {
            if ($cap->cap_count === null) {
                unset($sets['weekly_limit'], $sets['program_limit']);
                $newClears['weekly_limit'] = true;
                $newClears['program_limit'] = true;
            } elseif ((int) $cap->cap_count === 0) {
                $sets['suggestable'] = false;
            } else {
                $column = $cap->cap_period === 'week' ? 'weekly_limit' : 'program_limit';
                $sets[$column] = min((int) $cap->cap_count, self::MAX);
                unset($newClears[$column]);
            }
        }

        if ($members !== []) {
            $families = $this->currentFamilies($gymRow, $standard, $clears);
            foreach ($members as $member) {
                $families = (bool) $member->is_member
                    ? (in_array($member->family_id, $families, true) ? $families : [...$families, $member->family_id])
                    : array_values(array_filter($families, fn (string $familyId): bool => $familyId !== $member->family_id));
            }

            if ($families === []) {
                $newClears['families'] = true;
            } else {
                $sets['families'] = $families;
                unset($newClears['families']);
            }
        }

        foreach (array_keys($newClears) as $column) {
            $gymRow->setAttribute($column, null);
            if ($standard !== null && $this->standardHolds($standard, $column)) {
                $clears[] = self::FIELDS[$column];
            }
        }

        $clears = array_values(array_unique($clears));
        sort($clears);

        foreach ($sets as $column => $value) {
            $isCleared = in_array(self::FIELDS[$column], $clears, true);
            $gymRow->setAttribute($column, $standard !== null && ! $isCleared && $this->sameAsStandard($standard, $column, $value) ? null : $value);
        }

        $gymRow->cleared_fields = $standard === null || $clears === [] ? null : $clears;

        if ($isNewOrRemoved && ! $this->holdsAnything($gymRow)) {
            return;
        }

        if (! $gymRow->isDirty()) {
            return;
        }

        $gymRow->save();
        $this->writeChange($gymRow, $before);
    }

    /**
     * The families the gym's record reads now: its own when it holds some, none when it clears them, else
     * the standard's.
     *
     * @param  list<string>  $clears
     * @return list<string>
     */
    private function currentFamilies(Exercise $gymRow, ?Exercise $standard, array $clears): array
    {
        if (! empty($gymRow->families)) {
            return array_values($gymRow->families);
        }

        if ($standard === null || in_array('families', $clears, true)) {
            return [];
        }

        return array_values($standard->families ?? []);
    }

    private function sameAsStandard(Exercise $standard, string $column, mixed $value): bool
    {
        return $standard->getAttribute($column) === $value;
    }

    private function standardHolds(Exercise $standard, string $column): bool
    {
        $value = $standard->getAttribute($column);

        return $value !== null && $value !== [];
    }

    private function holdsAnything(Exercise $gymRow): bool
    {
        foreach (array_keys(self::FIELDS) as $column) {
            if ($gymRow->getAttribute($column) !== null) {
                return true;
            }
        }

        return ! empty($gymRow->cleared_fields);
    }

    /**
     * The record a row's change row reads: a live standard record or a gym's feed record; null for any
     * other row, which writes no change row.
     *
     * @return array<string, mixed>|null
     */
    private function recordOf(Exercise $exercise): ?array
    {
        if ($exercise->gym_id !== null) {
            return $this->gymExercises->feedRecord($exercise);
        }

        if ($exercise->user_id === null && ! $exercise->trashed()) {
            return $this->history->record($exercise);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $before
     */
    private function writeChange(Exercise $exercise, ?array $before): void
    {
        if ($exercise->user_id !== null || ($exercise->gym_id === null && $exercise->trashed())) {
            return;
        }

        $exercise->unsetRelation('aliases');
        $after = $this->recordOf($exercise);
        if ($after === null || $after === $before) {
            return;
        }

        $isGymChange = $exercise->gym_id !== null;
        $op = $isGymChange && $before === null ? 'add' : 'update';

        $this->history->write($op, $exercise->canonical_name, $before, $after, null, self::REASON, ExerciseLibraryChangeSource::Migration, null, $exercise->gym_id);
    }

    /**
     * @return Collection<string, Exercise>
     */
    private function liveStandards(): Collection
    {
        return Exercise::query()->standard()->whereNotNull('canonical_name')->get()->keyBy('canonical_name');
    }

    /**
     * @param  Collection<string, Exercise>  $records
     * @return array<string, string>
     */
    private function idsByFormerId(Collection $records): array
    {
        $ids = [];
        foreach ($records as $record) {
            foreach ($record->former_ids ?? [] as $formerId) {
                if (is_string($formerId)) {
                    $ids[$formerId] ??= $record->canonical_name;
                }
            }
        }

        return $ids;
    }

    /**
     * The id of the live record a gym's row applies to: a standard record, the gym's own record, or the
     * one either merged the id into. Null when no live record has it.
     *
     * @param  Collection<string, Exercise>  $standards
     * @param  array<string, string>  $standardIdsByFormerId
     */
    private function recordIdFor(string $gymId, string $exerciseId, Collection $standards, array $standardIdsByFormerId): ?string
    {
        if ($standards->has($exerciseId)) {
            return $exerciseId;
        }

        $gymOnly = $this->gymOnlyRecords($gymId, $standards);
        if ($gymOnly->has($exerciseId)) {
            return $exerciseId;
        }

        return $standardIdsByFormerId[$exerciseId] ?? $this->idsByFormerId($gymOnly)[$exerciseId] ?? null;
    }

    /**
     * The gym's live records on ids no live standard record has.
     *
     * @param  Collection<string, Exercise>  $standards
     * @return Collection<string, Exercise>
     */
    private function gymOnlyRecords(string $gymId, Collection $standards): Collection
    {
        return $this->gymOnlyRecords[$gymId] ??= Exercise::query()
            ->where('gym_id', $gymId)
            ->whereNull('retired_at')
            ->get()
            ->reject(fn (Exercise $row): bool => $standards->has($row->canonical_name))
            ->keyBy('canonical_name');
    }

    private function skip(string $table, object $row, string $why): void
    {
        $this->output()->writeln("Exercise limits: skipped {$table} row {$row->id} ({$row->gym_id}/{$row->exercise_id}): {$why}.");
    }

    private function output(): OutputInterface
    {
        return $this->output ??= app()->runningUnitTests() ? new NullOutput : new ConsoleOutput;
    }
};
