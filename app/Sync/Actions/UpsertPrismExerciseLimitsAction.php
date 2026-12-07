<?php

namespace App\Sync\Actions;

use App\Sync\Models\PrismExerciseFamily;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class UpsertPrismExerciseLimitsAction
{
    /**
     * Upsert and remove a gym's exercise families in one transaction. A live row is the gym's whole family,
     * a null limit meaning "no limit". Every touched row shares the returned timestamp as its updated_at (and
     * deleted_at for removals); a removal keeps the row's stored name and limits.
     *
     * @param  list<array{family_id: string, name: string, weekly_limit: ?int, program_limit: ?int, min_weeks_between: ?int}>  $upserts
     * @param  list<array{family_id: string}>  $removals
     */
    public function execute(string $gymId, array $upserts, array $removals, ?string $deviceId): Carbon
    {
        $now = Carbon::now();
        $timestamp = $now->format('Y-m-d H:i:s.u');

        DB::transaction(function () use ($gymId, $upserts, $removals, $deviceId, $timestamp): void {
            PrismExerciseFamily::upsert(
                array_map(fn (array $row): array => [
                    'gym_id' => $gymId,
                    'family_id' => $row['family_id'],
                    'name' => $row['name'],
                    'weekly_limit' => $row['weekly_limit'],
                    'program_limit' => $row['program_limit'],
                    'min_weeks_between' => $row['min_weeks_between'],
                    'device_id' => $deviceId,
                    'deleted_at' => null,
                    'updated_at' => $timestamp,
                ], $upserts),
                ['gym_id', 'family_id'],
                ['name', 'weekly_limit', 'program_limit', 'min_weeks_between', 'device_id', 'deleted_at', 'updated_at'],
            );

            PrismExerciseFamily::upsert(
                array_map(fn (array $row): array => [
                    'gym_id' => $gymId,
                    'family_id' => $row['family_id'],
                    'name' => '',
                    'weekly_limit' => null,
                    'program_limit' => null,
                    'min_weeks_between' => null,
                    'device_id' => $deviceId,
                    'deleted_at' => $timestamp,
                    'updated_at' => $timestamp,
                ], $removals),
                ['gym_id', 'family_id'],
                ['device_id', 'deleted_at', 'updated_at'],
            );
        });

        return $now;
    }
}
