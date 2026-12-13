<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use App\Services\ExerciseTypes\LogTypeTable;
use App\Services\PRRecalculationService;
use App\Sync\Services\SetFieldMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #96 S2: logger#90's review matrix, kept as a test. For every ordered pair of log types (the exercise's ×
 * the log's), a log of that type on an exercise of that type leaves the history pages, the exercise's logs
 * page and Log Now working. One case puts one log of every log type on one exercise on one day, so a history
 * page renders all the pairs for that exercise type at once. Log Now and the logs page build their form and
 * suggestion from the latest log, so the other puts each pair on its own exercise, with enough reps to reach
 * the progression suggestions' thresholds.
 */
class EveryLogTypeOnEveryExerciseTypeRendersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * One set, as Athlete would sync it, for each log type.
     *
     * @var array<string, array<string, mixed>>
     */
    private const WIRE_SETS = [
        'barbell' => ['weight' => 100, 'reps' => 5],
        'barbell-complex' => ['weight' => 95, 'reps' => 3],
        'dual-dumbbell' => ['weight' => 40, 'reps' => 8],
        'single-dumbbell' => ['weight' => 35, 'reps' => 10],
        'kettlebell' => ['kbWeight' => 53, 'reps' => 12],
        'ball' => ['ballWeight' => 20, 'reps' => 15],
        'machine' => ['weight' => 150, 'reps' => 10],
        'bodyweight' => ['reps' => 10],
        'bodyweight-reps' => ['reps' => 20],
        'added-weight' => ['addedWeight' => 25, 'reps' => 6],
        'banded' => ['bandColor' => 'red', 'reps' => 10],
        'cardio' => ['distance' => 500, 'distanceUnit' => 'm', 'time' => 120],
        'cardio-calories' => ['calories' => 15],
        'cardio-distance' => ['distance' => 1000, 'distanceUnit' => 'm', 'time' => 240],
        'static-hold' => ['duration' => 30],
        'timed-reps' => ['duration' => 60, 'reps' => 12],
        'sled' => ['weight' => 90, 'distance' => 20, 'distanceUnit' => 'm'],
        'weighted-carry' => ['weight' => 50, 'distance' => 40, 'distanceUnit' => 'm'],
        'weighted-carry-1-db' => ['weight' => 50, 'distance' => 40, 'distanceUnit' => 'm'],
        'weighted-carry-1-kb' => ['kbWeight' => 53, 'distance' => 40, 'distanceUnit' => 'm'],
        'weighted-carry-2-db' => ['weight' => 45, 'duration' => 60],
        'weighted-carry-2-kb' => ['kbWeight' => 35, 'distance' => 40, 'distanceUnit' => 'm'],
        'weighted-carry-ball' => ['ballWeight' => 30, 'distance' => 40, 'distanceUnit' => 'm'],
        'none' => [],
    ];

    /**
     * @return array<string, array{0: string}>
     */
    public static function exerciseLogTypes(): array
    {
        return collect(array_keys(self::WIRE_SETS))
            ->mapWithKeys(fn (string $logType): array => [$logType => [$logType]])
            ->all();
    }

    /**
     * The record field a log type with no factory row (`FactoryFactsForLogType`) needs for the rules to produce it (#132).
     *
     * @return array<string, mixed>
     */
    private static function factsNoFactoryRowReaches(string $logType): array
    {
        return $logType === 'barbell-complex' ? ['members' => ['back_squat', 'front_squat']] : [];
    }

    /**
     * No rule produces `added-weight`: an exercise written with it reads as bodyweight (#132).
     */
    private static function resolvedAs(string $logType): string
    {
        return $logType === 'added-weight' ? 'bodyweight-reps' : $logType;
    }

    #[Test]
    public function every_log_type_in_the_set_table_has_a_set_here(): void
    {
        $this->assertEqualsCanonicalizing(LogTypeTable::logTypes(), array_keys(self::WIRE_SETS));
    }

    #[Test]
    #[DataProvider('exerciseLogTypes')]
    public function a_log_of_every_type_on_an_exercise_of_this_type_breaks_no_page(string $exerciseLogType): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create([
            'name' => 'Matrix Lift',
            'user_id' => $athlete->id,
            'log_type' => $exerciseLogType,
            ...self::factsNoFactoryRowReaches($exerciseLogType),
        ]);
        $this->assertSame(self::resolvedAs($exerciseLogType), $exercise->fresh()->log_type);

        $day = now()->subDay()->setTime(9, 0);
        $mapper = app(SetFieldMapper::class);

        foreach (self::WIRE_SETS as $logType => $wireSet) {
            $log = LiftLog::create([
                'user_id' => $athlete->id,
                'exercise_id' => $exercise->id,
                'log_type' => $logType,
                'logged_at' => $day->copy(),
            ]);
            $log->liftSets()->create($mapper->mapToColumns($logType, $wireSet, 'lbs'));
            $day->addMinute();
        }

        app(PRRecalculationService::class)->recalculateAllPRsBatch(null, [$exercise->id]);

        foreach ([
            route('mobile-entry.lifts', ['date' => $day->toDateString()]),
            route('exercises.show-logs', $exercise),
            route('lift-logs.index'),
            route('lift-logs.create', ['exercise_id' => $exercise->id]),
        ] as $url) {
            $this->openPage($athlete, $url);
        }

        $this->assertSame(self::resolvedAs($exerciseLogType), $exercise->fresh()->log_type);
    }

    #[Test]
    #[DataProvider('exerciseLogTypes')]
    public function the_latest_log_of_any_type_breaks_neither_log_now_nor_the_logs_page(string $exerciseLogType): void
    {
        $athlete = User::factory()->create();
        $mapper = app(SetFieldMapper::class);

        foreach (self::WIRE_SETS as $logType => $wireSet) {
            $exercise = Exercise::factory()->create([
                'name' => "Latest {$logType}",
                'user_id' => $athlete->id,
                'log_type' => $exerciseLogType,
                ...self::factsNoFactoryRowReaches($exerciseLogType),
            ]);
            $log = LiftLog::create([
                'user_id' => $athlete->id,
                'exercise_id' => $exercise->id,
                'log_type' => $logType,
                'logged_at' => now()->subDay(),
            ]);
            $columns = $mapper->mapToColumns($logType, $wireSet, 'lbs');
            $log->liftSets()->create(isset($columns['reps']) ? [...$columns, 'reps' => 20] : $columns);

            $this->openPage($athlete, route('lift-logs.create', ['exercise_id' => $exercise->id]));
            $this->openPage($athlete, route('exercises.show-logs', $exercise));
        }
    }

    private function openPage(User $athlete, string $url): TestResponse
    {
        return $this->actingAs($athlete)->get($url)
            ->assertOk()
            ->assertDontSee('Unable to load the logging form');
    }
}
