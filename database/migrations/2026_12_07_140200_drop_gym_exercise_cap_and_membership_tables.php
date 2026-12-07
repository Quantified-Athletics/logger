<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #160 S5 (decision 7): the gym tables `prism_exercise_caps` and `prism_exercise_family_members` are
 * dropped. `2026_12_07_130000_move_exercise_limits_into_records` moved their live rows into each gym's
 * exercise records before this runs; the limits endpoint and the changes feed no longer read or write them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('prism_exercise_caps');
        Schema::dropIfExists('prism_exercise_family_members');
    }

    /**
     * Re-creates both tables empty, as `2026_11_05_100100` and `2026_11_05_100200` made them.
     */
    public function down(): void
    {
        if (! Schema::hasTable('prism_exercise_family_members')) {
            Schema::create('prism_exercise_family_members', function (Blueprint $table) {
                $table->id();
                $table->string('gym_id');
                $table->string('exercise_id');
                $table->string('family_id')->collation(Schema::getConnection()->getDriverName() === 'mysql' ? 'utf8mb4_bin' : 'binary');
                $table->boolean('is_member');
                $table->string('device_id', 36)->nullable();
                $table->timestamp('deleted_at', 6)->nullable();
                $table->timestamps(6);

                $table->foreign('gym_id')->references('id')->on('gyms')->cascadeOnDelete();
                $table->unique(['gym_id', 'exercise_id', 'family_id'], 'prism_family_members_gym_exercise_family_unique');
                $table->index(['gym_id', 'updated_at']);
            });
        }

        if (! Schema::hasTable('prism_exercise_caps')) {
            Schema::create('prism_exercise_caps', function (Blueprint $table) {
                $table->id();
                $table->string('gym_id');
                $table->string('exercise_id');
                $table->unsignedInteger('cap_count')->nullable();
                $table->string('cap_period')->nullable();
                $table->string('device_id', 36)->nullable();
                $table->timestamp('deleted_at', 6)->nullable();
                $table->timestamps(6);

                $table->foreign('gym_id')->references('id')->on('gyms')->cascadeOnDelete();
                $table->unique(['gym_id', 'exercise_id']);
                $table->index(['gym_id', 'updated_at']);
            });
        }
    }
};
