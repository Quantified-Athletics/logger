<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Athlete feedback, one row per device, day and track (#179). Additive; no other table changes. Index and
 * constraint names are explicit so they fit MySQL's 64 characters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('athlete_feedback', function (Blueprint $table) {
            $table->id();
            $table->string('device_id', 64);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('gym_id')->nullable();
            $table->string('program_uuid', 64)->nullable();
            $table->string('workout_id', 16)->nullable();
            $table->string('workout_uuid', 36)->nullable();
            $table->date('date');
            $table->string('track', 32);
            $table->text('comment')->nullable();
            $table->json('reactions')->nullable();
            $table->json('context')->nullable();
            $table->timestamps();

            $table->foreign('user_id', 'athlete_feedback_user_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('gym_id', 'athlete_feedback_gym_fk')->references('id')->on('gyms')->nullOnDelete();
            $table->unique(['device_id', 'date', 'track'], 'athlete_feedback_device_date_track_unique');
            $table->index('user_id', 'athlete_feedback_user_index');
            $table->index(['gym_id', 'program_uuid', 'workout_uuid'], 'athlete_feedback_gym_program_workout_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('athlete_feedback');
    }
};
