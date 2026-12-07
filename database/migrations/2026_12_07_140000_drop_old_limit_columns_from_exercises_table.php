<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #160 S5 (decision 7): the Cue 3.0 limit columns `max_per_week`, `repeat_cooldown`, `suggestion_count`
 * and `suggestion_period` are dropped. `2026_12_07_130000_move_exercise_limits_into_records` moved their
 * values into `weekly_limit`, `min_weeks_between` and `suggestable` before this runs, and nothing reads
 * them since. They carry no index.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private array $columns = ['max_per_week', 'repeat_cooldown', 'suggestion_count', 'suggestion_period'];

    public function up(): void
    {
        $present = array_values(array_filter($this->columns, fn (string $column): bool => Schema::hasColumn('exercises', $column)));

        if ($present === []) {
            return;
        }

        Schema::table('exercises', function (Blueprint $table) use ($present) {
            $table->dropColumn($present);
        });
    }

    /**
     * Re-adds the columns nullable and empty, as `2026_11_28_120000_add_record_fields_to_exercises_table`
     * made them.
     */
    public function down(): void
    {
        if (Schema::hasColumn('exercises', 'max_per_week')) {
            return;
        }

        Schema::table('exercises', function (Blueprint $table) {
            $table->unsignedInteger('max_per_week')->nullable();
            $table->unsignedInteger('repeat_cooldown')->nullable();
            $table->unsignedInteger('suggestion_count')->nullable();
            $table->string('suggestion_period', 50)->nullable();
        });
    }
};
