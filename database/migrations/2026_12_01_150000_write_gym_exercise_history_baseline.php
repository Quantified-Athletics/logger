<?php

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryHistoryService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A history baseline for the gym rows that exist before gym writes recorded history (#91 S3): one `add`
 * change row per live gym row, `before` null, `after` its `feedRecord()`, source `migration`, no reason
 * and no user. Each gym row's history then starts complete. A removed gym row gets none. A gym row that
 * already has history (a write since #91 S2) gets no second start, so a second run writes nothing.
 *
 * Only `exercise_library_changes` is written; no gym row, alias or activity entry changes. The rows are
 * read in chunks and written in one transaction. The migration says how many rows it wrote.
 */
return new class extends Migration
{
    private const CHUNK = 100;

    public ?OutputInterface $output = null;

    public function up(): void
    {
        $gymExercises = app(GymExerciseRecordService::class);
        $history = app(ExerciseLibraryHistoryService::class);
        $written = 0;

        DB::transaction(function () use ($gymExercises, $history, &$written) {
            $alreadyRecorded = ExerciseLibraryChange::query()
                ->whereNotNull('gym_id')
                ->get(['gym_id', 'canonical_name'])
                ->mapWithKeys(fn (ExerciseLibraryChange $change) => ["{$change->gym_id}/{$change->canonical_name}" => true])
                ->all();

            Exercise::query()
                ->whereNotNull('gym_id')
                ->with('aliases')
                ->chunkById(self::CHUNK, function ($gymRows) use ($gymExercises, $history, $alreadyRecorded, &$written) {
                    foreach ($gymRows as $gymRow) {
                        if (isset($alreadyRecorded["{$gymRow->gym_id}/{$gymRow->canonical_name}"])) {
                            continue;
                        }

                        $history->write(
                            'add',
                            $gymRow->canonical_name,
                            null,
                            $gymExercises->feedRecord($gymRow),
                            null,
                            null,
                            ExerciseLibraryChangeSource::Migration,
                            null,
                            $gymRow->gym_id,
                        );
                        $written++;
                    }
                });
        });

        $this->output()->writeln("Gym exercise history baseline: wrote {$written} gym exercise add row(s).");
    }

    /**
     * Takes back the rows this migration wrote: gym changes from source `migration`. No other gym write
     * uses that source. Standard history and every other gym change stay.
     */
    public function down(): void
    {
        DB::table('exercise_library_changes')
            ->whereNotNull('gym_id')
            ->where('source', ExerciseLibraryChangeSource::Migration->value)
            ->delete();
    }

    private function output(): OutputInterface
    {
        return $this->output ??= app()->runningUnitTests() ? new NullOutput : new ConsoleOutput;
    }
};
