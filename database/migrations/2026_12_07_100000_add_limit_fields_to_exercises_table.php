<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #160 S1: the limit fields of Cue 4.0 (`docs/cue.md` §15.2), one nullable column each, named by the
 * snake_case rule: `weekly_limit`, `program_limit`, `min_weeks_between` and `suggestable`. Additive only:
 * every existing row reads them as absent. The Cue 3.0 limit columns stay until #160 S4 has moved their
 * values over and S5 drops them.
 *
 * `down()` drops the four columns.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private array $columns = ['weekly_limit', 'program_limit', 'min_weeks_between', 'suggestable'];

    public function up(): void
    {
        Schema::table('exercises', function (Blueprint $table) {
            $table->unsignedTinyInteger('weekly_limit')->nullable();
            $table->unsignedTinyInteger('program_limit')->nullable();
            $table->unsignedTinyInteger('min_weeks_between')->nullable();
            $table->boolean('suggestable')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('exercises', function (Blueprint $table) {
            $table->dropColumn($this->columns);
        });
    }
};
