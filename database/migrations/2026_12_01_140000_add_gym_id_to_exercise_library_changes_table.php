<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The change history takes a gym's changes (#91 S1). `gym_id` names the gym whose own exercise record
 * changed; it is null on every standard-library row, which is every row that exists today. `reason`
 * becomes nullable because a gym change may have none; a standard change still needs one, which
 * `ExerciseLibraryHistoryService::write()` enforces. Additive: no existing row changes.
 *
 * `gym_id` has no foreign key on purpose: the history is append-only, and a cascade from `gyms` would
 * delete rows from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exercise_library_changes', function (Blueprint $table) {
            $table->string('gym_id')->nullable()->after('canonical_name')->index();
        });

        Schema::table('exercise_library_changes', function (Blueprint $table) {
            $table->text('reason')->nullable()->change();
        });
    }

    /**
     * Gives back the standard-only table. The gym rows go first: without `gym_id` they would read as
     * standard history, and their reason may be null. Standard rows always have a reason, so `reason`
     * can be made required again.
     */
    public function down(): void
    {
        DB::table('exercise_library_changes')->whereNotNull('gym_id')->delete();

        Schema::table('exercise_library_changes', function (Blueprint $table) {
            $table->text('reason')->nullable(false)->change();
        });

        Schema::table('exercise_library_changes', function (Blueprint $table) {
            $table->dropIndex(['gym_id']);
        });

        Schema::table('exercise_library_changes', function (Blueprint $table) {
            $table->dropColumn('gym_id');
        });
    }
};
