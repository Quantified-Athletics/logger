<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drops what exercise intelligence and the old exercise type left behind (D1): the
 * exercise_intelligence table and exercises.exercise_type with its index. Nothing has read or
 * written either since the release of 2026-11-30, which retired exercise intelligence and moved
 * every decision exercise_type made to log_type. Each drop is guarded, so a database without
 * them migrates cleanly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('exercise_intelligence');

        if (Schema::hasColumn('exercises', 'exercise_type')) {
            if (Schema::hasIndex('exercises', 'idx_exercises_exercise_type')) {
                Schema::table('exercises', function (Blueprint $table) {
                    $table->dropIndex('idx_exercises_exercise_type');
                });
            }

            Schema::table('exercises', function (Blueprint $table) {
                $table->dropColumn('exercise_type');
            });
        }
    }

    /**
     * Recreates the table's last structure and the column with its index, both EMPTY: the dropped
     * data cannot come back. Restore exercise_intelligence from a backup if it is needed.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('exercises', 'exercise_type')) {
            Schema::table('exercises', function (Blueprint $table) {
                $table->string('exercise_type', 50)->nullable()->after('description');
                $table->index('exercise_type', 'idx_exercises_exercise_type');
            });
        }

        if (! Schema::hasTable('exercise_intelligence')) {
            Schema::create('exercise_intelligence', function (Blueprint $table) {
                $table->id();
                $table->foreignId('exercise_id')->constrained('exercises')->onDelete('cascade');
                $table->string('canonical_name')->nullable();
                $table->json('muscle_data');
                $table->string('primary_mover', 100);
                $table->string('largest_muscle', 100);
                $table->enum('movement_archetype', ['push', 'pull', 'squat', 'hinge', 'carry', 'core']);
                $table->enum('category', ['strength', 'cardio', 'mobility', 'plyometric', 'flexibility']);
                $table->tinyInteger('difficulty_level')->unsigned()->check('difficulty_level >= 1 AND difficulty_level <= 5');
                $table->integer('recovery_hours')->unsigned()->default(48);
                $table->timestamps();
                $table->softDeletes();

                $table->unique('exercise_id', 'unique_exercise_intelligence');
                $table->index('movement_archetype', 'idx_movement_archetype');
                $table->index('category', 'idx_category');
                $table->index('difficulty_level', 'idx_difficulty');
                $table->index('canonical_name');
            });
        }
    }
};
