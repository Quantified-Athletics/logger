<?php

namespace App\ExerciseLibrary;

/**
 * The equipment choice Logger's web forms offer for an athlete's own exercise, where they once offered a
 * log type (#128 S3, M7b). Each choice is the implement it puts in the exercise's `equipment`, the facts
 * `LogTypeFacts` gives for its log type; the rules derive the log type from them.
 *
 * A choice swaps only the implements: the other equipment an exercise holds (a bench, a rack, an
 * either-or group) is kept, so its other facts still count. Bodyweight takes every implement away.
 *
 * Pure: it touches no database or model.
 */
class EquipmentChoices
{
    public const BODYWEIGHT = 'bodyweight';

    /**
     * Every choice, in the form's order: its label and the implement it puts in `equipment`.
     *
     * @var array<string, array{label: string, implement: string|null}>
     */
    private const CHOICES = [
        'barbell' => ['label' => 'Barbell', 'implement' => 'barbell'],
        'dumbbells' => ['label' => 'Dumbbells', 'implement' => 'dumbbells'],
        'dumbbell' => ['label' => 'Dumbbell (1)', 'implement' => 'dumbbell'],
        'kettlebell' => ['label' => 'Kettlebell', 'implement' => 'kettlebell'],
        'kettlebells' => ['label' => 'Kettlebells', 'implement' => 'kettlebells'],
        self::BODYWEIGHT => ['label' => 'Bodyweight', 'implement' => null],
        'machine' => ['label' => 'Machine', 'implement' => 'machine'],
        'band' => ['label' => 'Band', 'implement' => 'band'],
    ];

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys(self::CHOICES);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function options(): array
    {
        $options = [];

        foreach (self::CHOICES as $key => $choice) {
            $options[] = ['value' => $key, 'label' => $choice['label']];
        }

        return $options;
    }

    /**
     * The equipment with the choice's implement in place of the ones it held; null when nothing is left.
     *
     * @param  array<int, mixed>|null  $equipment
     * @return list<mixed>|null
     */
    public function equipmentWith(string $choice, ?array $equipment): ?array
    {
        $implements = $this->implements();
        $kept = array_values(array_filter(
            $equipment ?? [],
            fn (mixed $item): bool => ! (is_string($item) && in_array($item, $implements, true)),
        ));

        $implement = self::CHOICES[$choice]['implement'] ?? null;
        if ($implement !== null) {
            $kept[] = $implement;
        }

        return $kept === [] ? null : $kept;
    }

    /**
     * The choice an exercise's equipment shows as: its first implement's, else bodyweight.
     *
     * @param  array<int, mixed>|null  $equipment
     */
    public function choiceFor(?array $equipment): string
    {
        foreach ($equipment ?? [] as $item) {
            foreach (self::CHOICES as $key => $choice) {
                if ($item === $choice['implement']) {
                    return $key;
                }
            }
        }

        return self::BODYWEIGHT;
    }

    /**
     * @return list<string>
     */
    private function implements(): array
    {
        return array_values(array_filter(array_column(self::CHOICES, 'implement')));
    }
}
