<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `exercises.log_type` is dropped (#141 S6, N1). An exercise's log type is worked out from its record
 * when it is read (`Exercise::logType()`, `ExerciseLogTypes`), so the stored copy has no reader and no
 * writer. `lift_logs.log_type`, the log type each log was recorded with, stays.
 *
 * Nothing is lost: the column held only what the rules give, which the owner checks on production before
 * this ships. It carries no index.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('exercises', 'log_type')) {
            return;
        }

        Schema::table('exercises', function (Blueprint $table) {
            $table->dropColumn('log_type');
        });
    }

    /**
     * Re-adds the column nullable and empty. Nothing reads it, so it isn't refilled.
     */
    public function down(): void
    {
        if (Schema::hasColumn('exercises', 'log_type')) {
            return;
        }

        Schema::table('exercises', function (Blueprint $table) {
            $table->string('log_type', 50)->nullable()->after('gym_id');
        });
    }
};
