<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Workouts are retired from Logger (#148 S3), so their tables go: `lift_logs.workout_id` with its foreign key,
 * then `workout_exercises`, `exercise_matching_aliases` and `workouts`, in an order MySQL accepts. No code reads
 * them any more. A lift log logged from a workout stays and only loses the link.
 *
 * The owner decided the drop and holds backups of the data, so nothing is exported here. The migrations that
 * created these tables stay as history.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('lift_logs', 'workout_id')) {
            Schema::table('lift_logs', function (Blueprint $table) {
                $table->dropForeign(['workout_id']);
                $table->dropColumn('workout_id');
            });
        }

        Schema::dropIfExists('workout_exercises');
        Schema::dropIfExists('exercise_matching_aliases');
        Schema::dropIfExists('workouts');
    }

    /**
     * Recreates the tables and the column empty, with the structure the schema had before the drop. The data
     * is not restored.
     *
     * The foreign keys of `workouts` and `workout_exercises` are named after the `workout_templates` tables they
     * were renamed from. The default `workouts_user_id_foreign` is taken on MySQL: `lift_logs` was the first
     * `workouts` table and kept its constraint names through the rename.
     */
    public function down(): void
    {
        if (! Schema::hasTable('workouts')) {
            Schema::create('workouts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained(indexName: 'workout_templates_user_id_foreign')->onDelete('cascade');
                $table->string('name');
                $table->text('description')->nullable();
                $table->text('notes')->nullable();
                $table->text('wod_syntax')->nullable();
                $table->boolean('is_public')->default(false);
                $table->json('tags')->nullable();
                $table->integer('times_used')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('exercise_matching_aliases')) {
            Schema::create('exercise_matching_aliases', function (Blueprint $table) {
                $table->id();
                $table->foreignId('exercise_id')->constrained()->onDelete('cascade');
                $table->string('alias');
                $table->timestamps();

                $table->unique(['exercise_id', 'alias']);
                $table->index('alias');
            });
        }

        if (! Schema::hasTable('workout_exercises')) {
            Schema::create('workout_exercises', function (Blueprint $table) {
                $table->id();
                $table->foreignId('workout_id')->constrained('workouts', indexName: 'workout_template_exercises_workout_template_id_foreign')->onDelete('cascade');
                $table->foreignId('exercise_id')->constrained(indexName: 'workout_template_exercises_exercise_id_foreign')->onDelete('cascade');
                $table->integer('order');
                $table->string('scheme')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('lift_logs', 'workout_id')) {
            Schema::table('lift_logs', function (Blueprint $table) {
                $table->foreignId('workout_id')->nullable()->after('user_id')->constrained('workouts')->onDelete('set null');
            });
        }
    }
};
