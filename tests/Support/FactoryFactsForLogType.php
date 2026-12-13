<?php

namespace Tests\Support;

use App\ExerciseLibrary\ExerciseLogTypes;
use App\ExerciseLibrary\LogTypeRules;
use App\Models\Exercise;

/**
 * The exercise factory's table from a log type to record facts (`equipment`, `motion`, `kinds`) that make
 * the log type rules produce it (#154 decision 6). It lives under `tests/`: Logger's app keeps no table
 * from a log type back to facts. Since Cue 0.33.0 a record with no facts is bodyweight-reps, so bodyweight
 * takes a load through a plate, the shortest facts the rules read as loadable. Two log types have no row: `barbell-complex`, which no facts reach
 * without `members`, and `added-weight`, which the rules fold into bodyweight.
 */
class FactoryFactsForLogType
{
    /**
     * @var array<string, array{equipment?: list<string>, motion?: string, kinds?: list<string>}>
     */
    public const TABLE = [
        'barbell' => ['equipment' => ['barbell']],
        'single-dumbbell' => ['equipment' => ['dumbbell']],
        'dual-dumbbell' => ['equipment' => ['dumbbells']],
        'kettlebell' => ['equipment' => ['kettlebell']],
        'machine' => ['equipment' => ['machine']],
        'ball' => ['equipment' => ['d-ball']],
        'banded' => ['equipment' => ['band']],
        'sled' => ['equipment' => ['sled-push']],
        'bodyweight' => ['equipment' => ['plate']],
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
     * The exercise's fact columns with the log type's facts merged in, never removing one it has (a list
     * gains the values it lacks, a motion is set only when the row has none); null when the log type has
     * no row or the merged facts resolve to another log type.
     *
     * @return array<string, mixed>|null
     */
    public static function factsThatResolveTo(Exercise $exercise, string $logType): ?array
    {
        $facts = self::TABLE[$logType] ?? null;
        if ($facts === null) {
            return null;
        }

        $merged = [];
        foreach (['equipment', 'kinds'] as $listColumn) {
            $has = is_array($exercise->getAttribute($listColumn)) ? $exercise->getAttribute($listColumn) : [];
            $adds = array_values(array_filter($facts[$listColumn] ?? [], fn (string $value): bool => ! in_array($value, $has, true)));
            if ($adds !== []) {
                $merged[$listColumn] = [...$has, ...$adds];
            }
        }

        $motion = $exercise->motion;
        if (isset($facts['motion']) && ! (is_string($motion) && $motion !== '')) {
            $merged['motion'] = $facts['motion'];
        }

        $record = [...app(ExerciseLogTypes::class)->record($exercise), ...$merged];

        return app(LogTypeRules::class)->resolve($record) === $logType ? $merged : null;
    }
}
