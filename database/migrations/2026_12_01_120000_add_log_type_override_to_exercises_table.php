<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The record field `logType` becomes an override (#81 S1). `exercises.log_type_override` holds it, and
 * `exercises.log_type` goes on holding the resolved log type: the override when there is one, else the
 * one the rules derive. Every row's stored log type, any owner, soft-deleted rows included, is copied
 * into the override, so every row resolves to exactly the log type it had. A gym's row with no log type
 * (it means the standard's) stays without one.
 *
 * A lift log without a log type (a web-entered one) takes its exercise's, in chunks, so the small
 * production box isn't held up. Both updates go through the query builder: no model hook runs, no
 * activity is logged and no `updated_at` moves, so nothing new reaches the sync feed.
 */
return new class extends Migration
{
    private const LIFT_LOG_CHUNK = 1000;

    public function up(): void
    {
        Schema::table('exercises', function (Blueprint $table) {
            $table->string('log_type_override', 30)->nullable()->after('log_type');
        });

        DB::table('exercises')
            ->whereNotNull('log_type')
            ->where('log_type', '!=', '')
            ->update(['log_type_override' => DB::raw('log_type')]);

        $this->fillLiftLogLogTypes();
    }

    /**
     * Drops the override column; `exercises.log_type` was never changed. The lift logs keep the log
     * types they were given: they are the snapshot a web log should always have had.
     */
    public function down(): void
    {
        Schema::table('exercises', function (Blueprint $table) {
            $table->dropColumn('log_type_override');
        });
    }

    private function fillLiftLogLogTypes(): void
    {
        DB::table('lift_logs')
            ->whereNull('log_type')
            ->select('id', 'exercise_id')
            ->chunkById(self::LIFT_LOG_CHUNK, function ($liftLogs) {
                $logTypes = DB::table('exercises')
                    ->whereIn('id', $liftLogs->pluck('exercise_id')->unique()->values())
                    ->whereNotNull('log_type')
                    ->where('log_type', '!=', '')
                    ->pluck('log_type', 'id');

                $liftLogs
                    ->filter(fn (object $liftLog): bool => $logTypes->has($liftLog->exercise_id))
                    ->groupBy(fn (object $liftLog): string => $logTypes[$liftLog->exercise_id])
                    ->each(function ($group, string $logType) {
                        DB::table('lift_logs')->whereIn('id', $group->pluck('id'))->update(['log_type' => $logType]);
                    });
            });
    }
};
