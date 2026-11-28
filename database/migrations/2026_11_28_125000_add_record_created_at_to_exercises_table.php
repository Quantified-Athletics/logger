<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shared record's `createdAt` (#47): the date the exercise joined the library, carried by every
 * app. Logger's `created_at` is its own row timestamp, so the record field gets `record_created_at`,
 * the one exception to the snake_case rule. UTC, to the millisecond, as the record carries it.
 * Additive and nullable. It runs before the data migration that applies the exercise library.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exercises', function (Blueprint $table) {
            $table->dateTime('record_created_at', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('exercises', function (Blueprint $table) {
            $table->dropColumn('record_created_at');
        });
    }
};
