<?php

namespace App\ExerciseLibrary;

/**
 * One table from a log type to the record facts (`equipment`, `motion`, `kinds`, in the Cue record
 * shape) that make the log type rules (`LogTypeRules`) produce it (M7b, #128). A writer that is handed
 * a log type stores these facts instead of an override, and the materialiser derives the log type.
 *
 * Pure: it touches no database or model. Every row round-trips through the rules. Two log types have no
 * row, and a caller handed one keeps it as the override: `barbell-complex`, which no facts reach without
 * `members`, and `added-weight`, which the rules fold into bodyweight. A log type outside the registry
 * has no row either.
 */
class LogTypeFacts
{
    /**
     * @var array<string, array{equipment?: list<string>, motion?: string, kinds?: list<string>}>
     */
    private const TABLE = [
        'barbell' => ['equipment' => ['barbell']],
        'single-dumbbell' => ['equipment' => ['dumbbell']],
        'dual-dumbbell' => ['equipment' => ['dumbbells']],
        'kettlebell' => ['equipment' => ['kettlebell']],
        'machine' => ['equipment' => ['machine']],
        'ball' => ['equipment' => ['d-ball']],
        'banded' => ['equipment' => ['band']],
        'sled' => ['equipment' => ['sled-push']],
        'bodyweight' => [],
        'bodyweight-reps' => ['kinds' => ['reps_only']],
        'static-hold' => ['motion' => 'isometric'],
        'timed-reps' => ['kinds' => ['timed']],
        'weighted-carry' => ['motion' => 'carry'],
        'weighted-carry-1-kb' => ['equipment' => ['kettlebell'], 'motion' => 'carry'],
        'weighted-carry-2-kb' => ['equipment' => ['kettlebells'], 'motion' => 'carry'],
        'weighted-carry-1-db' => ['equipment' => ['dumbbell'], 'motion' => 'carry'],
        'weighted-carry-2-db' => ['equipment' => ['dumbbells'], 'motion' => 'carry'],
        'weighted-carry-ball' => ['equipment' => ['d-ball'], 'motion' => 'carry'],
        'cardio' => ['equipment' => ['cardio-machine'], 'kinds' => ['cardio']],
        'cardio-calories' => ['equipment' => ['cardio-machine'], 'kinds' => ['cardio', 'calories']],
        'cardio-distance' => ['equipment' => ['open-space'], 'kinds' => ['cardio']],
        'none' => ['kinds' => ['rest']],
    ];

    /**
     * The facts that make the rules produce the log type; null when no facts do, so the caller keeps
     * the log type as the override.
     *
     * @return array{equipment?: list<string>, motion?: string, kinds?: list<string>}|null
     */
    public function factsFor(string $logType): ?array
    {
        return self::TABLE[$logType] ?? null;
    }

    public function hasFactsFor(string $logType): bool
    {
        return array_key_exists($logType, self::TABLE);
    }
}
