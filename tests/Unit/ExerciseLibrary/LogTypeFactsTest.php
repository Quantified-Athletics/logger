<?php

namespace Tests\Unit\ExerciseLibrary;

use App\ExerciseLibrary\LogTypeFacts;
use App\ExerciseLibrary\LogTypeRegistry;
use App\ExerciseLibrary\LogTypeRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * M7b S1 (#128): one table from a log type to the facts that make the log type rules produce it. Every
 * row round-trips through `LogTypeRules`; a log type no facts reach has no row, so its caller keeps the
 * override.
 */
class LogTypeFactsTest extends TestCase
{
    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function table(): array
    {
        return [
            'barbell' => ['barbell', ['equipment' => ['barbell']]],
            'single-dumbbell' => ['single-dumbbell', ['equipment' => ['dumbbell']]],
            'dual-dumbbell' => ['dual-dumbbell', ['equipment' => ['dumbbells']]],
            'kettlebell' => ['kettlebell', ['equipment' => ['kettlebell']]],
            'machine' => ['machine', ['equipment' => ['machine']]],
            'ball' => ['ball', ['equipment' => ['d-ball']]],
            'banded' => ['banded', ['equipment' => ['band']]],
            'sled' => ['sled', ['equipment' => ['sled-push']]],
            'bodyweight' => ['bodyweight', []],
            'bodyweight-reps' => ['bodyweight-reps', ['kinds' => ['reps_only']]],
            'static-hold' => ['static-hold', ['motion' => 'isometric']],
            'timed-reps' => ['timed-reps', ['kinds' => ['timed']]],
            'weighted-carry' => ['weighted-carry', ['motion' => 'carry']],
            'weighted-carry-1-kb' => ['weighted-carry-1-kb', ['equipment' => ['kettlebell'], 'motion' => 'carry']],
            'weighted-carry-2-kb' => ['weighted-carry-2-kb', ['equipment' => ['kettlebells'], 'motion' => 'carry']],
            'weighted-carry-1-db' => ['weighted-carry-1-db', ['equipment' => ['dumbbell'], 'motion' => 'carry']],
            'weighted-carry-2-db' => ['weighted-carry-2-db', ['equipment' => ['dumbbells'], 'motion' => 'carry']],
            'weighted-carry-ball' => ['weighted-carry-ball', ['equipment' => ['d-ball'], 'motion' => 'carry']],
            'cardio' => ['cardio', ['equipment' => ['cardio-machine'], 'kinds' => ['cardio']]],
            'cardio-calories' => ['cardio-calories', ['equipment' => ['cardio-machine'], 'kinds' => ['cardio', 'calories']]],
            'cardio-distance' => ['cardio-distance', ['equipment' => ['open-space'], 'kinds' => ['cardio']]],
            'none' => ['none', ['kinds' => ['rest']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    #[Test]
    #[DataProvider('table')]
    public function each_log_type_maps_to_its_facts(string $logType, array $expected): void
    {
        $this->assertSame($expected, (new LogTypeFacts)->factsFor($logType));
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    #[Test]
    #[DataProvider('table')]
    public function each_row_round_trips_through_the_rules(string $logType, array $facts): void
    {
        $this->assertSame($logType, (new LogTypeRules)->resolve((new LogTypeFacts)->factsFor($logType)));
    }

    #[Test]
    public function every_log_type_in_the_registry_has_a_row_or_is_a_stated_exception(): void
    {
        $registry = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/'.LogTypeRegistry::REGISTRY_PATH), true);
        $ids = array_map(fn (array $logType): string => $logType['id'], $registry['logTypes']);

        $facts = new LogTypeFacts;
        $rules = new LogTypeRules;
        $withoutRow = [];
        foreach ($ids as $id) {
            $row = $facts->factsFor($id);
            if ($row === null) {
                $withoutRow[] = $id;

                continue;
            }

            $this->assertSame($id, $rules->resolve($row), "The facts for {$id} resolve to another log type.");
        }

        $this->assertSame(['barbell-complex', 'added-weight'], $withoutRow);
    }

    #[Test]
    public function barbell_complex_has_no_row_since_no_facts_reach_it_without_members(): void
    {
        $facts = new LogTypeFacts;

        $this->assertNull($facts->factsFor('barbell-complex'));
        $this->assertFalse($facts->hasFactsFor('barbell-complex'));
    }

    #[Test]
    public function added_weight_has_no_row_since_the_rules_fold_it_into_bodyweight(): void
    {
        $facts = new LogTypeFacts;

        $this->assertNull($facts->factsFor('added-weight'));
        $this->assertFalse($facts->hasFactsFor('added-weight'));
    }

    #[Test]
    public function a_log_type_outside_the_registry_has_no_row(): void
    {
        $facts = new LogTypeFacts;

        $this->assertNull($facts->factsFor('olympic-lift'));
        $this->assertNull($facts->factsFor(''));
        $this->assertFalse($facts->hasFactsFor('olympic-lift'));
        $this->assertTrue($facts->hasFactsFor('bodyweight'));
    }
}
