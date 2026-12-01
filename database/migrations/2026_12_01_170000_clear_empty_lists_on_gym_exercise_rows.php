<?php

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryHistoryService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\ExerciseLibrary\RecordFields;
use App\Models\Exercise;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * On a standard id, an empty list in a gym's record means the standard value, as null does (#106). A gym
 * row on the id of a live standard row, removed and retired ones included, has every list column that
 * holds an empty list set to null, so it no longer wipes the standard's list.
 *
 * Each row that changes is saved through the model: the activity log records it, its `log_type` is
 * re-materialised on its layered record (`ExerciseLogTypeMaterialiser`) and its `updated_at` moves, so the
 * gym feed sends the cleaned record. When the gym's own record (`feedRecord()`) changes, one `update`
 * change row is written, source `migration`, no reason and no user. A gym-only row (no live standard
 * row) keeps its empty lists: its record is its own. The rows are read in chunks and written in one
 * transaction; the migration says how many rows and fields it cleared. A second run clears nothing.
 */
return new class extends Migration
{
    private const CHUNK = 100;

    public ?OutputInterface $output = null;

    public function up(): void
    {
        $gymExercises = app(GymExerciseRecordService::class);
        $history = app(ExerciseLibraryHistoryService::class);
        $listColumns = $this->listColumns();
        $rowsCleared = 0;
        $fieldsCleared = 0;

        DB::transaction(function () use ($gymExercises, $history, $listColumns, &$rowsCleared, &$fieldsCleared) {
            $standardIds = Exercise::query()->standard()->whereNotNull('canonical_name')->pluck('canonical_name')->unique()->values();

            Exercise::withTrashed()
                ->whereNotNull('gym_id')
                ->whereIn('canonical_name', $standardIds)
                ->with('aliases')
                ->chunkById(self::CHUNK, function ($gymRows) use ($gymExercises, $history, $listColumns, &$rowsCleared, &$fieldsCleared) {
                    foreach ($gymRows as $gymRow) {
                        $emptyColumns = array_values(array_filter(
                            $listColumns,
                            fn (string $column): bool => $gymRow->getAttribute($column) === [],
                        ));
                        if ($emptyColumns === []) {
                            continue;
                        }

                        $before = $gymExercises->feedRecord($gymRow);
                        foreach ($emptyColumns as $column) {
                            $gymRow->setAttribute($column, null);
                        }
                        $gymRow->save();
                        $after = $gymExercises->feedRecord($gymRow);

                        if ($before !== null && $after !== $before) {
                            $history->write(
                                'update',
                                $gymRow->canonical_name,
                                $before,
                                $after,
                                null,
                                null,
                                ExerciseLibraryChangeSource::Migration,
                                null,
                                $gymRow->gym_id,
                            );
                        }

                        $rowsCleared++;
                        $fieldsCleared += count($emptyColumns);
                    }
                });
        });

        $this->output()->writeln("Gym exercise empty lists: cleared {$fieldsCleared} empty list field(s) on {$rowsCleared} gym exercise row(s) over standard ids.");
    }

    /**
     * Takes back the change rows this migration wrote: gym `update` rows from source `migration`, which no
     * other write uses. The cleared lists stay null: on a standard id an empty list and null now mean the
     * same, so putting the empty lists back would change nothing anything reads.
     */
    public function down(): void
    {
        DB::table('exercise_library_changes')
            ->whereNotNull('gym_id')
            ->where('op', 'update')
            ->where('source', ExerciseLibraryChangeSource::Migration->value)
            ->delete();
    }

    /**
     * @return list<string>
     */
    private function listColumns(): array
    {
        $columns = [];
        foreach (RecordFields::SETTABLE as $definition) {
            if ($definition['kind'] === RecordFields::KIND_LIST && $definition['column'] !== null) {
                $columns[] = $definition['column'];
            }
        }

        return $columns;
    }

    private function output(): OutputInterface
    {
        return $this->output ??= app()->runningUnitTests() ? new NullOutput : new ConsoleOutput;
    }
};
