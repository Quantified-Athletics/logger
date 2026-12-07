<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #160 S3 (decision 3): a gym family's limits become `weekly_limit`, `program_limit` and
 * `min_weeks_between`, nullable, null meaning "no limit". Every row, tombstones included, is converted from
 * `cap_count`/`cap_period`: a count with period `week` becomes `weekly_limit`, with `program`
 * `program_limit`; a count of 0 becomes no limit ("never suggested" moved to the record's `suggestable`).
 * A count above 99, which Cue's limits can't hold, is held at 99. `updated_at` is left alone, so no device
 * pulls the rows again for this.
 *
 * `cap_count`/`cap_period` stay until #160 S5 drops them. `down()` drops the three new columns.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private array $columns = ['weekly_limit', 'program_limit', 'min_weeks_between'];

    public function up(): void
    {
        Schema::table('prism_exercise_families', function (Blueprint $table) {
            $table->unsignedTinyInteger('weekly_limit')->nullable();
            $table->unsignedTinyInteger('program_limit')->nullable();
            $table->unsignedTinyInteger('min_weeks_between')->nullable();
        });

        $limit = DB::raw('CASE WHEN cap_count > 99 THEN 99 ELSE cap_count END');

        DB::table('prism_exercise_families')
            ->where('cap_period', 'week')
            ->where('cap_count', '>', 0)
            ->update(['weekly_limit' => $limit]);

        DB::table('prism_exercise_families')
            ->where('cap_period', 'program')
            ->where('cap_count', '>', 0)
            ->update(['program_limit' => $limit]);
    }

    public function down(): void
    {
        Schema::table('prism_exercise_families', function (Blueprint $table) {
            $table->dropColumn($this->columns);
        });
    }
};
