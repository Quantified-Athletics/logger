<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Logger has no authored log type (#132 S3, M7d): `exercises.log_type_override` is dropped, and
 * `exercises.log_type` stays as the materialiser's computed index.
 *
 * The migration refuses, naming the rows, while any live exercise holds an override: nothing reads one
 * any more, so a live one would be a log type silently lost. The overrides left on soft-deleted rows are
 * cleared first; those rows keep their `log_type`. Every write goes through the query builder, so no
 * model hook runs, no activity is logged and no `updated_at` moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('exercises', 'log_type_override')) {
            return;
        }

        $this->refuseOnLiveOverrides();

        DB::table('exercises')
            ->whereNotNull('deleted_at')
            ->whereNotNull('log_type_override')
            ->update(['log_type_override' => null]);

        Schema::table('exercises', function (Blueprint $table) {
            $table->dropColumn('log_type_override');
        });
    }

    /**
     * Re-adds the column nullable and empty. The old values cannot be restored: they were cleared or
     * refused before the drop, and nothing reads the column.
     */
    public function down(): void
    {
        if (Schema::hasColumn('exercises', 'log_type_override')) {
            return;
        }

        Schema::table('exercises', function (Blueprint $table) {
            $table->string('log_type_override', 30)->nullable()->after('log_type');
        });
    }

    private function refuseOnLiveOverrides(): void
    {
        $liveOverrides = DB::table('exercises')
            ->whereNull('deleted_at')
            ->whereNotNull('log_type_override')
            ->where('log_type_override', '!=', '')
            ->orderBy('id')
            ->get(['id', 'canonical_name', 'name', 'user_id', 'gym_id', 'log_type_override']);

        if ($liveOverrides->isEmpty()) {
            return;
        }

        $rows = $liveOverrides
            ->map(fn (object $row): string => sprintf(
                '#%d %s (%s) holds %s',
                $row->id,
                $row->canonical_name ?? $row->name,
                $row->gym_id !== null ? "gym {$row->gym_id}" : ($row->user_id !== null ? "user {$row->user_id}" : 'standard'),
                $row->log_type_override,
            ))
            ->implode('; ');

        throw new RuntimeException(
            "Refusing to drop exercises.log_type_override: {$liveOverrides->count()} live exercise(s) still hold an override, "
            ."and nothing reads it any more. Clear them (re-author the record's facts) first: {$rows}."
        );
    }
};
