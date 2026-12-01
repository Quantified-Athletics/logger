<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;

/**
 * Every gym's exercises that aren't soft-deleted, retired ones included, for the gym exercises page
 * (#100). Each entry shows the gym's name for the exercise, or the standard exercise's name for an
 * unnamed edit. It is an edit when a live standard exercise holds its `canonical_name`, else gym-only, and
 * the entry counts its lift logs. Entries are ordered by gym name, then by the name shown. The standard
 * names and log counts come from one query each.
 */
class GymExerciseListService
{
    /**
     * @return list<array{exercise: Exercise, name: string, gym: string, isEdit: bool, retired: bool, logCount: int}>
     */
    public function entries(): array
    {
        $gymRows = Exercise::query()
            ->whereNotNull('gym_id')
            ->with('gym')
            ->withCount('liftLogs')
            ->get();

        $standardNames = Exercise::query()
            ->standard()
            ->whereIn('canonical_name', $gymRows->pluck('canonical_name')->unique()->values()->all())
            ->pluck('name', 'canonical_name')
            ->all();

        return $gymRows
            ->map(fn (Exercise $row): array => [
                'exercise' => $row,
                'name' => (string) ($row->name ?? $standardNames[$row->canonical_name] ?? $row->canonical_name),
                'gym' => (string) ($row->gym?->name ?? $row->gym_id),
                'isEdit' => array_key_exists($row->canonical_name, $standardNames),
                'retired' => $row->retired_at !== null,
                'logCount' => (int) $row->lift_logs_count,
            ])
            ->sort(fn (array $a, array $b): int => strcasecmp($a['gym'], $b['gym'])
                ?: strcasecmp($a['name'], $b['name'])
                ?: $a['exercise']->id <=> $b['exercise']->id)
            ->values()
            ->all();
    }
}
