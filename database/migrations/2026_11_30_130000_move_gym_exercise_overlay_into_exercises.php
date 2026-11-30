<?php

use App\ExerciseLibrary\GymExerciseRecordService;
use App\ExerciseLibrary\GymRecordDiff;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A gym's exercises become rows of `exercises` owned by the gym (#74 S2). Every `prism_exercise_overlay`
 * row, live and removed, is copied through `GymExerciseRecordService`, the same code as Prism's push: a
 * record on a standard id keeps only what differs from the standard record, a gym-only record is kept
 * whole, as stored, with no clean-up. Every moved row's `updated_at` is the migration's time, so every
 * Prism device takes the moved rows from the feed in place of the whole records it holds; a removed row
 * keeps its `deleted_at`.
 *
 * `exercises.name` becomes nullable first: a gym's row on a standard id has no name unless the gym
 * renamed it. The migration runs outside a transaction: SQLite changes a column by rebuilding the table,
 * and only outside a transaction can it switch foreign keys off for that, so `exercise_aliases` rows
 * don't cascade away with the old table. The rows themselves move inside one transaction.
 *
 * Every overlay record is checked before anything is written: a key that is not a record field stops
 * the migration with nothing moved. The overlay table stays, unread, until a later PR drops it.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $overlayRows = DB::table('prism_exercise_overlay')->orderBy('id')->get();

        $this->refuseUnknownKeys($overlayRows);

        $this->makeNameNullable(true);

        $gymExercises = app(GymExerciseRecordService::class);
        $migratedAt = Carbon::now();

        DB::transaction(function () use ($overlayRows, $gymExercises, $migratedAt) {
            $standardRecords = $gymExercises->standardRecordsFor($overlayRows->pluck('exercise_id')->all());

            foreach ($overlayRows as $overlayRow) {
                $record = $this->record($overlayRow);

                if ($record !== null) {
                    $gymExercises->save(
                        $overlayRow->gym_id,
                        $overlayRow->exercise_id,
                        $record,
                        $standardRecords[$overlayRow->exercise_id] ?? null,
                        $migratedAt,
                    );
                }

                if ($overlayRow->deleted_at !== null) {
                    $gymExercises->remove($overlayRow->gym_id, $overlayRow->exercise_id, $migratedAt, Carbon::parse($overlayRow->deleted_at));
                }
            }
        });
    }

    /**
     * Hard-deletes every gym row and its spellings, then makes `name` NOT NULL again. The overlay table
     * was never changed, so it still holds every record.
     */
    public function down(): void
    {
        $gymRowIds = Exercise::withTrashed()->whereNotNull('gym_id')->pluck('id');

        foreach ($gymRowIds->chunk(500) as $ids) {
            ExerciseAlias::withTrashed()->whereIn('exercise_id', $ids)->forceDelete();
            Exercise::withTrashed()->whereIn('id', $ids)->forceDelete();
        }

        $this->makeNameNullable(false);
    }

    /**
     * Changes `exercises.name` only when it isn't so already, so a second run rebuilds nothing.
     */
    private function makeNameNullable(bool $nullable): void
    {
        $name = collect(Schema::getColumns('exercises'))->firstWhere('name', 'name');
        if ($name !== null && (bool) $name['nullable'] === $nullable) {
            return;
        }

        Schema::table('exercises', function (Blueprint $table) use ($nullable) {
            $table->string('name')->nullable($nullable)->change();
        });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $overlayRows
     */
    private function refuseUnknownKeys($overlayRows): void
    {
        $refusals = [];
        foreach ($overlayRows as $overlayRow) {
            $record = $this->record($overlayRow);
            $unknownKeys = $record === null ? [] : GymRecordDiff::unknownKeys($record);
            if ($unknownKeys !== []) {
                $refusals[] = "{$overlayRow->gym_id}/{$overlayRow->exercise_id}: ".implode(', ', $unknownKeys);
            }
        }

        if ($refusals !== []) {
            throw new RuntimeException("prism_exercise_overlay records hold keys that are not exercise record fields; nothing was moved.\n".implode("\n", $refusals));
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function record(object $overlayRow): ?array
    {
        if ($overlayRow->record === null) {
            return null;
        }

        $record = json_decode($overlayRow->record, true);

        return is_array($record) ? $record : null;
    }
};
