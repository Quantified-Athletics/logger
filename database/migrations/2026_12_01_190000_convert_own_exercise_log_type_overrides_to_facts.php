<?php

use App\ExerciseLibrary\LogTypeFacts;
use App\ExerciseLibrary\LogTypeRules;
use App\Models\Exercise;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\LogBatch;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Athletes' own exercises carry facts, not overrides (#128 S2, M7b). Every own row (a `user_id`), removed
 * ones included, that holds a `log_type_override` has the facts `LogTypeFacts` gives for it merged into its
 * own (a list gains the values it lacks, a motion is set only when the row has none: no fact is ever
 * removed) and its override cleared; its `log_type` already held the override's log type.
 *
 * A row is converted only when its merged facts resolve to the log type its override held; otherwise it
 * keeps its override and its facts as they were. So does a row whose log type has no facts
 * (`barbell-complex`, `added-weight`). Standard and gym rows are left alone.
 *
 * Each converted row is saved through the model, so its `updated_at` moves and the athlete's feed sends
 * the record with its facts; its log type doesn't change, so no PRs are rebuilt. The activity log records
 * each save under one fixed batch, which `down()` reads to put the override and the facts back. The rows
 * are read in chunks and written in one transaction; the migration prints how many rows it converted and
 * how many overrides it kept, by log type. A second run converts nothing.
 *
 * Edited in #141. Production ran this migration as it stood at commit fd5f2a0e, where it read the row's
 * record through `ExerciseLogTypeMaterialiser`, which #141 deletes along with the stored `exercises.log_type`
 * copy. It now builds that record itself (`record()`), so it still runs on a fresh database (which has no
 * own rows for it to convert) and on one with rows. Since #141 no save writes `log_type`, so a converted
 * row keeps the one it had, which was already its override's. `down()` is unchanged.
 */
return new class extends Migration
{
    private const CHUNK = 100;

    /**
     * The activity log batch every conversion is logged under; `down()` reads it.
     */
    private const ACTIVITY_BATCH = '5d0c1a28-1280-4b2a-9f3e-7a1c0f5e1280';

    private const FACT_COLUMNS = ['equipment', 'motion', 'kinds'];

    /**
     * The record fields the rules may read, each with its column: the list and string fields
     * (`RecordFields` as of #141).
     */
    private const RECORD_COLUMNS = [
        'name' => 'name', 'formerIds' => 'former_ids', 'equipment' => 'equipment',
        'primaryMuscles' => 'primary_muscles', 'coreMuscles' => 'core_muscles',
        'primaryMovements' => 'primary_movements', 'coreMovements' => 'core_movements', 'motion' => 'motion',
        'modalities' => 'modalities', 'kinds' => 'kinds', 'laterality' => 'laterality',
        'families' => 'families', 'category' => 'category', 'suggestionPeriod' => 'suggestion_period',
        'video' => 'video', 'historicReps' => 'historic_reps', 'modifier' => 'modifier',
        'members' => 'members', 'bucket' => 'bucket', 'tags' => 'tags',
    ];

    public ?OutputInterface $output = null;

    public function up(): void
    {
        $logTypeFacts = app(LogTypeFacts::class);
        $rules = app(LogTypeRules::class);
        $logBatch = app(LogBatch::class);
        $converted = [];
        $kept = [];

        $logBatch->setBatch(self::ACTIVITY_BATCH);

        try {
            DB::transaction(function () use ($logTypeFacts, $rules, &$converted, &$kept) {
                Exercise::withTrashed()
                    ->whereNotNull('user_id')
                    ->whereNotNull('log_type_override')
                    ->where('log_type_override', '!=', '')
                    ->chunkById(self::CHUNK, function ($ownRows) use ($logTypeFacts, $rules, &$converted, &$kept) {
                        foreach ($ownRows as $ownRow) {
                            $logType = $ownRow->log_type_override;
                            $facts = $logTypeFacts->factsFor($logType);

                            if ($facts === null || ! $this->convert($ownRow, $facts, $rules)) {
                                $kept[$logType] = ($kept[$logType] ?? 0) + 1;

                                continue;
                            }

                            $ownRow->save();
                            $converted[$logType] = ($converted[$logType] ?? 0) + 1;
                        }
                    });
            });
        } finally {
            $logBatch->endBatch();
        }

        $this->output()->writeln(sprintf(
            'Own exercise log type overrides: converted %d own exercise row(s)%s to facts; kept %d override(s)%s.',
            array_sum($converted),
            $this->byLogType($converted),
            array_sum($kept),
            $this->byLogType($kept),
        ));
    }

    /**
     * Puts the override and the facts back on every row this migration converted, from the activity it
     * logged, and takes that activity back. The save re-materialises `log_type` from the override, the
     * log type it already had.
     */
    public function down(): void
    {
        DB::transaction(function () {
            $activities = Activity::query()
                ->where('batch_uuid', self::ACTIVITY_BATCH)
                ->where('subject_type', (new Exercise)->getMorphClass())
                ->orderByDesc('id')
                ->get();

            foreach ($activities as $activity) {
                $ownRow = Exercise::withTrashed()->find($activity->subject_id);
                $old = $activity->properties['old'] ?? [];

                if ($ownRow !== null && isset($old['log_type_override'])) {
                    foreach (['log_type_override', ...self::FACT_COLUMNS] as $column) {
                        if (array_key_exists($column, $old)) {
                            $ownRow->setAttribute($column, $old[$column]);
                        }
                    }
                    $ownRow->save();
                }

                $activity->delete();
            }
        });
    }

    /**
     * Merges the facts into the row and clears its override, when the merged facts resolve to the log
     * type the override held; otherwise leaves the row as it was.
     *
     * @param  array{equipment?: list<string>, motion?: string, kinds?: list<string>}  $facts
     */
    private function convert(Exercise $ownRow, array $facts, LogTypeRules $rules): bool
    {
        $logType = $ownRow->log_type_override;
        $merged = $this->merged($ownRow, $facts);

        $record = [...$this->record($ownRow), ...$merged, 'logType' => null];
        if ($rules->resolve($record) !== $logType) {
            return false;
        }

        foreach ($merged as $column => $value) {
            $ownRow->setAttribute($column, $value);
        }
        $ownRow->log_type_override = null;

        return true;
    }

    /**
     * The row's record fields under their record names, as the rules read them.
     *
     * @return array<string, mixed>
     */
    private function record(Exercise $ownRow): array
    {
        $record = [];

        foreach (self::RECORD_COLUMNS as $field => $column) {
            $record[$field] = $ownRow->getAttribute($column);
        }

        return $record;
    }

    /**
     * The row's fact columns with the facts merged in, never removing one it has.
     *
     * @param  array{equipment?: list<string>, motion?: string, kinds?: list<string>}  $facts
     * @return array<string, mixed>
     */
    private function merged(Exercise $ownRow, array $facts): array
    {
        $merged = [];

        foreach (['equipment', 'kinds'] as $listColumn) {
            $has = is_array($ownRow->getAttribute($listColumn)) ? $ownRow->getAttribute($listColumn) : [];
            $adds = array_values(array_diff($facts[$listColumn] ?? [], $has));
            if ($adds !== []) {
                $merged[$listColumn] = [...$has, ...$adds];
            }
        }

        $motion = $ownRow->motion;
        if (isset($facts['motion']) && ! (is_string($motion) && $motion !== '')) {
            $merged['motion'] = $facts['motion'];
        }

        return $merged;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function byLogType(array $counts): string
    {
        if ($counts === []) {
            return '';
        }

        ksort($counts);

        return ' ('.implode(', ', array_map(
            fn (string $logType, int $count): string => "{$logType} {$count}",
            array_keys($counts),
            $counts,
        )).')';
    }

    private function output(): OutputInterface
    {
        return $this->output ??= app()->runningUnitTests() ? new NullOutput : new ConsoleOutput;
    }
};
