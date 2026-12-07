<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #160 S2: a gym row's `clears` (`docs/cue.md` §15.7 Y2a), the record fields whose standard value the gym
 * removes, as a nullable JSON list. Additive only: every existing row clears nothing.
 *
 * `down()` drops the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exercises', function (Blueprint $table) {
            $table->json('cleared_fields')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('exercises', function (Blueprint $table) {
            $table->dropColumn('cleared_fields');
        });
    }
};
