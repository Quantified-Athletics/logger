<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The first name an athlete reports with their feedback (#186): `athlete_feedback.reported_name`, copied onto the
 * feedback's athlete comment as `prism_program_comments.reported_name`; and `athlete_feedback.emailed_at`, when
 * the feedback email last went out.
 *
 * Additive only: nullable columns, older rows stay null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('athlete_feedback', function (Blueprint $table): void {
            $table->string('reported_name', 60)->nullable()->after('user_id');
            $table->timestamp('emailed_at')->nullable()->after('context');
        });

        Schema::table('prism_program_comments', function (Blueprint $table): void {
            $table->string('reported_name', 60)->nullable()->after('author_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('prism_program_comments', function (Blueprint $table): void {
            $table->dropColumn('reported_name');
        });

        Schema::table('athlete_feedback', function (Blueprint $table): void {
            $table->dropColumn(['reported_name', 'emailed_at']);
        });
    }
};
