<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The append-only history of Prism days (#174): one row per recorded revision of a cell. Additive; no other
 * table changes. Index names are explicit so they fit MySQL's 64 characters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prism_cell_revisions', function (Blueprint $table) {
            $table->id();
            $table->string('gym_id');
            $table->string('program_uuid');
            $table->string('cell_id', 16);
            $table->string('workout_uuid', 36)->nullable();
            $table->string('kind', 16);
            $table->longText('text');
            $table->string('fingerprint', 16);
            $table->string('prior_fingerprint', 16)->nullable();
            $table->string('commit_id', 36)->nullable();
            $table->timestamp('committed_at', 6)->nullable();
            $table->string('source', 32)->nullable();
            $table->string('base', 16)->nullable();
            $table->string('expected', 16)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('device_id', 36)->nullable();
            $table->timestamp('created_at', 6)->useCurrent();

            $table->foreign('gym_id', 'prism_cell_revisions_gym_fk')->references('id')->on('gyms')->cascadeOnDelete();
            $table->foreign('user_id', 'prism_cell_revisions_user_fk')->references('id')->on('users')->nullOnDelete();
            $table->unique(['gym_id', 'program_uuid', 'cell_id', 'commit_id'], 'prism_cell_revisions_commit_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prism_cell_revisions');
    }
};
