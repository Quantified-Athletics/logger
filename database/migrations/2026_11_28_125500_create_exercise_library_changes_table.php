<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The standard exercise library's append-only change history (#53). Each row is one applied op; its
 * `id` is the library version. `before` and `after` hold the shared record (camelCase, with `id`). A new
 * table, so additive: nothing existing reads it.
 *
 * It is dated before the #42 alignment migration on purpose: that one applies its ops through
 * `ExerciseLibraryOpsService`, which writes this table, so the table has to exist when it runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exercise_library_changes', function (Blueprint $table) {
            $table->id();
            $table->string('canonical_name');
            $table->string('op', 16);
            $table->json('before')->nullable();
            $table->json('after');
            $table->string('into')->nullable();
            $table->text('reason');
            $table->string('source', 16);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exercise_library_changes');
    }
};
