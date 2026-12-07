<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #160 S5 (decision 7): a gym family's `cap_count` and `cap_period` are dropped.
 * `2026_12_07_120000_add_limits_to_prism_exercise_families_table` converted them into `weekly_limit` and
 * `program_limit`, and nothing reads them since. They carry no index.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('prism_exercise_families', 'cap_count')) {
            return;
        }

        Schema::table('prism_exercise_families', function (Blueprint $table) {
            $table->dropColumn(['cap_count', 'cap_period']);
        });
    }

    /**
     * Re-adds the columns nullable and empty, as the families table first made them.
     */
    public function down(): void
    {
        if (Schema::hasColumn('prism_exercise_families', 'cap_count')) {
            return;
        }

        Schema::table('prism_exercise_families', function (Blueprint $table) {
            $table->unsignedInteger('cap_count')->nullable();
            $table->string('cap_period')->nullable();
        });
    }
};
