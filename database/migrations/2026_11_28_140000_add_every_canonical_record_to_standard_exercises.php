<?php

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\Models\Exercise;
use Illuminate\Database\Migrations\Migration;

/**
 * Adds every canonical record Logger still lacks (L1b, #56) by applying
 * `database/data/exercise-library/2026-12-library-all.json` (461 adds) through the same service as
 * `php artisan exercise-library:apply`, with history source `migration`. It runs after the migration
 * applying `2026-12-canonical.json`, which the file was generated against. Every op is checked before
 * anything is written: a file that can't apply throws and writes nothing. A database with no standard
 * exercises (a fresh install, a test database) is left alone. A second run changes nothing: an add whose
 * row already holds the same fields writes no row and no history.
 */
return new class extends Migration
{
    private const OPS_FILE = 'data/exercise-library/2026-12-library-all.json';

    public function up(): void
    {
        if (! Exercise::query()->whereNull('user_id')->exists()) {
            return;
        }

        $opsService = app(ExerciseLibraryOpsService::class);

        $opsService->apply(
            $opsService->readOpsFile(database_path(self::OPS_FILE)),
            source: ExerciseLibraryChangeSource::Migration,
        );
    }

    /**
     * Each add has its history row, but removing 461 standard exercises blind could take records
     * athletes have since logged against, so rolling back leaves them in place.
     */
    public function down(): void
    {
        //
    }
};
