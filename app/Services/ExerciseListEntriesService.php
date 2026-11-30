<?php

namespace App\Services;

use App\Models\Exercise;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The admin exercise list's entries: each exercise with the name it shows and its owner label. A
 * standard row says "Everyone", a user's row "You" or the owner's name, and a gym's row the gym's name. A
 * gym row shows the gym's name for the exercise, or the standard exercise's name when the gym didn't
 * rename it; those standard names come from one query. Gym rows are placed among the other rows by the
 * names they show, and the other rows keep the order they came in.
 */
class ExerciseListEntriesService
{
    /**
     * @param  Collection<int, Exercise>  $exercises  in the list's order, gym rows with their `gym` loaded
     * @return list<array{exercise: Exercise, name: string, label: string}>
     */
    public function entries(Collection $exercises, User $viewer): array
    {
        [$gymRows, $otherRows] = $exercises->partition(fn (Exercise $exercise): bool => $exercise->isGymOwned());

        $entries = $otherRows->map(fn (Exercise $exercise): array => [
            'exercise' => $exercise,
            'name' => (string) $exercise->name,
            'label' => $this->label($exercise, $viewer),
        ])->values()->all();

        if ($gymRows->isEmpty()) {
            return $entries;
        }

        $standardNames = $this->standardNames($gymRows);
        $gymEntries = $gymRows->map(fn (Exercise $exercise): array => [
            'exercise' => $exercise,
            'name' => $exercise->name ?? $standardNames[$exercise->canonical_name] ?? $exercise->canonical_name,
            'label' => $exercise->gym?->name ?? $exercise->gym_id,
        ])->sort(fn (array $a, array $b): int => $this->compareNames($a['name'], $b['name']) ?: strcmp($a['label'], $b['label']))
            ->values()
            ->all();

        return $this->mergeGymEntries($entries, $gymEntries);
    }

    private function label(Exercise $exercise, User $viewer): string
    {
        if ($exercise->isGlobal()) {
            return 'Everyone';
        }

        return $exercise->user_id === $viewer->id ? 'You' : $exercise->user->name;
    }

    /**
     * The standard names of the unnamed gym rows' exercises, keyed by id.
     *
     * @param  Collection<int, Exercise>  $gymRows
     * @return array<string, string>
     */
    private function standardNames(Collection $gymRows): array
    {
        $unnamedIds = $gymRows->whereNull('name')->pluck('canonical_name')->unique()->values()->all();
        if ($unnamedIds === []) {
            return [];
        }

        return Exercise::standard()->whereIn('canonical_name', $unnamedIds)->pluck('name', 'canonical_name')->all();
    }

    /**
     * Each gym entry goes before the first entry after a user's rows whose name sorts after it; a user's
     * rows stay first, as the list puts them.
     *
     * @param  list<array{exercise: Exercise, name: string, label: string}>  $entries
     * @param  list<array{exercise: Exercise, name: string, label: string}>  $gymEntries
     * @return list<array{exercise: Exercise, name: string, label: string}>
     */
    private function mergeGymEntries(array $entries, array $gymEntries): array
    {
        $merged = [];
        $gymIndex = 0;

        foreach ($entries as $entry) {
            if (! $entry['exercise']->isUserOwned()) {
                while ($gymIndex < count($gymEntries) && $this->compareNames($gymEntries[$gymIndex]['name'], $entry['name']) < 0) {
                    $merged[] = $gymEntries[$gymIndex++];
                }
            }

            $merged[] = $entry;
        }

        return [...$merged, ...array_slice($gymEntries, $gymIndex)];
    }

    private function compareNames(string $a, string $b): int
    {
        return strcasecmp($a, $b);
    }
}
