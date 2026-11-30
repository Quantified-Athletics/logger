<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Drops `prism_exercise_overlay` (D2). Since 2026_11_30_130000 moved every overlay row into `exercises`, as rows
 * owned by their gym, nothing reads or writes the table. Before dropping it, every row is copied as JSON to the
 * local disk (`backups/prism_exercise_overlay-<time>.json`), so the old records stay at hand on the server.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('prism_exercise_overlay')) {
            return;
        }

        $rows = DB::table('prism_exercise_overlay')->orderBy('id')->get();

        if ($rows->isNotEmpty()) {
            Storage::disk('local')->put(
                'backups/prism_exercise_overlay-'.now()->format('Ymd-His').'.json',
                json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            );
        }

        Schema::drop('prism_exercise_overlay');
    }

    /**
     * Recreates the table's last structure, EMPTY: the dropped rows don't come back. They are in the JSON copy
     * `up()` wrote, and in `exercises` as gym rows.
     */
    public function down(): void
    {
        if (Schema::hasTable('prism_exercise_overlay')) {
            return;
        }

        Schema::create('prism_exercise_overlay', function (Blueprint $table) {
            $table->id();
            $table->string('gym_id');
            $table->string('exercise_id');
            $table->json('record')->nullable();
            $table->string('device_id', 36)->nullable();
            $table->timestamp('deleted_at', 6)->nullable();
            $table->timestamps(6);

            $table->foreign('gym_id')->references('id')->on('gyms')->cascadeOnDelete();
            $table->unique(['gym_id', 'exercise_id']);
            $table->index(['gym_id', 'updated_at']);
        });
    }
};
