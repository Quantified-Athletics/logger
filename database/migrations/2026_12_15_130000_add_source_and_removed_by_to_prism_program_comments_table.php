<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who a Prism comment belongs to and who removed it (#181). `source` is `coach` for a comment written in Prism
 * and `athlete` for one made from an athlete's feedback; every existing row is a coach's. `removed_by_user_id`
 * is the user who removed the comment through Prism's comments endpoint, cleared again by an undo.
 *
 * Additive only: a defaulted column and a nullable foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prism_program_comments', function (Blueprint $table): void {
            $table->string('source', 16)->default('coach')->after('device_id');
            $table->foreignId('removed_by_user_id')->nullable()->after('source')
                ->constrained('users', 'id', 'prism_comments_removed_by_user_id_foreign')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('prism_program_comments', function (Blueprint $table): void {
            $table->dropForeign('prism_comments_removed_by_user_id_foreign');
            $table->dropColumn(['removed_by_user_id', 'source']);
        });
    }
};
