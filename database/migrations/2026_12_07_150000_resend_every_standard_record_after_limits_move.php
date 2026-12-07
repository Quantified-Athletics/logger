<?php

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryExportService;
use App\ExerciseLibrary\ExerciseLibraryHistoryService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * #162: the exercise-limits migrations (#160) changed standard records without a change row for each:
 * the old limit fields left every record when their columns dropped, and some records took limits the
 * history never recorded. A library pull since a version sends only records with a change row after it,
 * so this writes one `update` row per live standard record, `before` null and `after` the record as the
 * export gives it now, source `migration`. A device's next pull then takes every standard record whole.
 * A database with no standard records writes nothing.
 */
return new class extends Migration
{
    private const REASON = 'Exercise limits moved onto the record (Cue 4.0); every record re-sent';

    public function up(): void
    {
        $records = app(ExerciseLibraryExportService::class)->standardRecords();
        $history = app(ExerciseLibraryHistoryService::class);

        DB::transaction(function () use ($records, $history) {
            foreach ($records as $record) {
                if (! is_string($record['id'] ?? null) || $record['id'] === '') {
                    continue;
                }

                $history->write('update', $record['id'], null, $record, null, self::REASON, ExerciseLibraryChangeSource::Migration, null);
            }
        });
    }

    /**
     * Takes back exactly the change rows this migration wrote.
     */
    public function down(): void
    {
        DB::table('exercise_library_changes')
            ->where('source', ExerciseLibraryChangeSource::Migration->value)
            ->where('reason', self::REASON)
            ->delete();
    }
};
