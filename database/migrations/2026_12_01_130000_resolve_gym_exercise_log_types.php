<?php

use App\ExerciseLibrary\LogTypeRules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every gym row's `log_type` is resolved (#83 S3), removed ones included. Before #83 a gym row's `log_type` was only the
 * mirror of its override, so null unless the gym stored one. Each row's log type is what the log type rules
 * (`LogTypeRules`) give on its layered record: its own fields over those of the live standard row on its
 * `canonical_name`, a null or an empty list meaning the standard's value; a gym row with no live standard row
 * resolves on its own record. The rows are read in chunks so the small production box isn't held up.
 *
 * A row is written only when its log type changes, quietly and without touching `updated_at`: no model
 * hook runs, no activity is logged and nothing new reaches the sync feed. No column changes. A removed
 * gym row stays removed.
 *
 * Edited in #141. Production ran this migration as it stood at commit 21ce816c, through
 * `ExerciseLogTypeMaterialiser`, which #141 deletes along with the stored `exercises.log_type` copy. It now
 * inlines the layering and reads the rules directly, with the query builder, so it still runs on a fresh
 * database (which has no gym rows for it to change) and on one with rows. Since #132 a row's override no
 * longer decides its log type, so this edit doesn't read it, though the materialiser production ran did.
 * `down()` is unchanged.
 */
return new class extends Migration
{
    private const CHUNK = 100;

    /**
     * The record fields the rules may read, each with its column: the list fields, then the string fields
     * (`RecordFields` as of #141).
     */
    private const LIST_COLUMNS = [
        'formerIds' => 'former_ids', 'equipment' => 'equipment', 'primaryMuscles' => 'primary_muscles',
        'coreMuscles' => 'core_muscles', 'primaryMovements' => 'primary_movements',
        'coreMovements' => 'core_movements', 'modalities' => 'modalities', 'kinds' => 'kinds',
        'families' => 'families', 'historicReps' => 'historic_reps', 'members' => 'members', 'tags' => 'tags',
    ];

    private const STRING_COLUMNS = [
        'name' => 'name', 'motion' => 'motion', 'laterality' => 'laterality', 'category' => 'category',
        'suggestionPeriod' => 'suggestion_period', 'video' => 'video', 'modifier' => 'modifier',
        'bucket' => 'bucket',
    ];

    public function up(): void
    {
        $rules = app(LogTypeRules::class);

        DB::table('exercises')
            ->whereNotNull('gym_id')
            ->chunkById(self::CHUNK, function ($gymRows) use ($rules) {
                $standardRecords = $this->standardRecordsUnder($gymRows);

                foreach ($gymRows as $gymRow) {
                    $record = $this->record($gymRow);
                    $standardRecord = is_string($gymRow->canonical_name) ? ($standardRecords[$gymRow->canonical_name] ?? null) : null;
                    $logType = $rules->resolve($this->layered($record, $standardRecord));

                    if ($logType === $gymRow->log_type) {
                        continue;
                    }

                    DB::table('exercises')->where('id', $gymRow->id)->update(['log_type' => $logType]);
                }
            });
    }

    /**
     * Puts every gym row's `log_type` back to its override, the mirror it held before #83. An override
     * the PR family guard wrote stays.
     */
    public function down(): void
    {
        DB::table('exercises')
            ->whereNotNull('gym_id')
            ->update(['log_type' => DB::raw('log_type_override')]);
    }

    /**
     * The live standard rows' records under the given gym rows, by `canonical_name`.
     *
     * @param  iterable<object>  $gymRows
     * @return array<string, array<string, mixed>>
     */
    private function standardRecordsUnder(iterable $gymRows): array
    {
        $canonicalNames = [];
        foreach ($gymRows as $gymRow) {
            if (is_string($gymRow->canonical_name) && $gymRow->canonical_name !== '') {
                $canonicalNames[$gymRow->canonical_name] = true;
            }
        }

        if ($canonicalNames === []) {
            return [];
        }

        $records = [];
        DB::table('exercises')
            ->whereNull('user_id')
            ->whereNull('gym_id')
            ->whereNull('deleted_at')
            ->whereIn('canonical_name', array_keys($canonicalNames))
            ->get()
            ->each(function (object $standard) use (&$records): void {
                $records[$standard->canonical_name] = $this->record($standard);
            });

        return $records;
    }

    /**
     * The row's record fields under their record names, as the rules read them.
     *
     * @return array<string, mixed>
     */
    private function record(object $row): array
    {
        $record = [];

        foreach (self::LIST_COLUMNS as $field => $column) {
            $value = $row->{$column} ?? null;
            $record[$field] = is_string($value) ? json_decode($value, true) : $value;
        }

        foreach (self::STRING_COLUMNS as $field => $column) {
            $record[$field] = $row->{$column} ?? null;
        }

        return $record;
    }

    /**
     * The gym's record over the standard's: a null, or an empty list, means the standard's value.
     *
     * @param  array<string, mixed>  $gymRecord
     * @param  array<string, mixed>|null  $standardRecord
     * @return array<string, mixed>
     */
    private function layered(array $gymRecord, ?array $standardRecord): array
    {
        if ($standardRecord === null) {
            return $gymRecord;
        }

        $layered = $standardRecord;
        foreach ($gymRecord as $field => $value) {
            $meansTheStandardValue = $value === null || ($value === [] && array_key_exists($field, self::LIST_COLUMNS));
            if (! $meansTheStandardValue) {
                $layered[$field] = $value;
            }
        }

        return $layered;
    }
};
