<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An athlete comment's summary of thumbs and personalized swaps (#183), owned by Logger: Prism's comments
 * endpoint never writes it, and a coach comment's is null.
 *
 * Additive only: a nullable column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prism_program_comments', function (Blueprint $table): void {
            $table->json('summary')->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('prism_program_comments', function (Blueprint $table): void {
            $table->dropColumn('summary');
        });
    }
};
