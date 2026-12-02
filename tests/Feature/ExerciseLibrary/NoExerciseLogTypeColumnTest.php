<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseFactsWriter;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PersonalRecord;
use App\Models\User;
use App\Services\OneRepMaxCalculatorService;
use App\Services\PRRecalculationService;
use App\Services\ProgressionModels\LinearProgression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #141 S2: nothing in `app/` queries `exercises.log_type` or writes a `log_type` to an exercise. An
 * exercise's log type is worked out when it is read (`Exercise::logType()`), so the stored column is
 * never what a query filters on, selects or orders by. `lift_logs.log_type`, the log type each log was
 * recorded with, stays and may be queried and written.
 */
class NoExerciseLogTypeColumnTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Query builder calls whose column argument is `log_type`, and any quoted `exercises.log_type`.
     *
     * @var list<string>
     */
    private const LOG_TYPE_QUERY_PATTERNS = [
        "/->(?:or)?(?:where|whereIn|whereNotIn|whereNull|whereNotNull|having|pluck|value|orderBy|orderByDesc|groupBy|select|addSelect)\\(\\s*['\"]log_type['\"]/i",
        "/->(?:select|addSelect|get|groupBy)\\(\\s*\\[[^\\]]*['\"]log_type['\"]/",
        "/['\"]exercises\\.log_type['\"]/",
    ];

    /**
     * The files in `app/` that query a `log_type` column, each for a reason that is not a query of
     * `exercises.log_type`. Any other file that does goes red here.
     *
     * @var array<string, string>
     */
    private const LOG_TYPE_QUERIES_THAT_ARE_NOT_EXERCISE_QUERIES = [
        'app/ExerciseLibrary/ExerciseLogTypeMaterialiser.php' => 'groups lift_logs.log_type; deleted in S4',
        'app/ExerciseLibrary/LogTypeReportService.php' => 'groups lift_logs.log_type; deleted in S4',
    ];

    /**
     * The files in `app/` that write a `log_type` key or property, each for a reason that is not a
     * write of `exercises.log_type`, or that S4 deletes. Any other file that does goes red here.
     *
     * @var array<string, string>
     */
    private const LOG_TYPE_WRITERS_THAT_ARE_NOT_EXERCISE_WRITES = [
        'app/ExerciseLibrary/ExerciseLogTypeMaterialiser.php' => 'the stored copy\'s writer; deleted in S4',
        'app/ExerciseLibrary/ExerciseLibraryOpsService.php' => 'a change row\'s log_type lines; removed in S4',
        'app/ExerciseLibrary/LogTypeReportService.php' => 'a report row reads the log type; deleted in S4',
        'app/ExerciseLibrary/LogTypeResolutionService.php' => 'an activity entry reads the log type; deleted in S4',
        'app/Sync/Actions/StoreSyncLogAction.php' => 'writes lift_logs.log_type',
        'app/Actions/LiftLogs/CreateLiftLogAction.php' => 'writes lift_logs.log_type',
        'app/Actions/LiftLogs/UpdateLiftLogAction.php' => 'writes lift_logs.log_type',
        'app/Console/Commands/CreateDemoUser.php' => 'a config table handed to ExerciseFactsWriter',
        'app/Services/ExerciseMergeService.php' => 'a merge snapshot reads the exercises\' log types',
        'app/Services/ExerciseTypes/ExerciseTypeFactory.php' => 'a cache entry reads the log type',
        'app/Services/ExerciseTypes/ExerciseTypeInterface.php' => 'a doc example',
        'app/Sync/Controllers/LogController.php' => 'validates lift logs\' log_type',
        'app/Sync/Requests/StoreSyncExerciseRequest.php' => 'validates the sent log_type, written as facts',
        'app/Http/Requests/UpdateStandardExerciseRequest.php' => 'accepts and ignores a sent log_type',
        'app/Http/Requests/UpdateGymExerciseRequest.php' => 'refuses a sent log_type',
    ];

    #[Test]
    public function nothing_in_app_queries_the_exercises_log_type_column(): void
    {
        $queriers = $this->filesMatching(self::LOG_TYPE_QUERY_PATTERNS);
        $allowed = array_keys(self::LOG_TYPE_QUERIES_THAT_ARE_NOT_EXERCISE_QUERIES);

        $this->assertSame([], array_values(array_diff($queriers, $allowed)), 'These files query exercises.log_type.');
    }

    #[Test]
    public function nothing_in_app_writes_a_log_type_to_an_exercise(): void
    {
        $writers = $this->filesMatching(["/'log_type'\\s*=>|->log_type\\s*=[^=>]|\\['log_type'\\]\\s*=[^=>]/"]);
        $allowed = array_keys(self::LOG_TYPE_WRITERS_THAT_ARE_NOT_EXERCISE_WRITES);

        $this->assertSame([], array_values(array_diff($writers, $allowed)), 'These files write a log_type to an exercise.');
    }

    #[Test]
    public function log_type_override_appears_nowhere_in_app(): void
    {
        $this->assertSame([], $this->filesMatching(['/log_type_override/']));
    }

    #[Test]
    public function a_log_type_no_facts_reach_is_dropped_and_the_rules_decide(): void
    {
        $user = User::factory()->create();
        $exercise = new Exercise(['name' => 'Complex', 'user_id' => $user->id]);
        app(ExerciseFactsWriter::class)->write($exercise, [], 'barbell-complex');
        $exercise->save();

        $this->assertSame('bodyweight', $exercise->refresh()->log_type);
    }

    #[Test]
    public function the_own_exercise_form_takes_no_override_field(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create(['name' => 'Curl', 'user_id' => $user->id, 'log_type' => 'single-dumbbell']);

        $this->actingAs($user)->put(route('exercises.update', $exercise), [
            'name' => 'Curl',
            'clear_log_type_override' => 'not a boolean',
        ])->assertSessionHasNoErrors();
    }

    #[Test]
    public function the_batch_rebuild_takes_the_family_from_the_computed_log_type_not_the_column(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['log_type' => 'barbell']);
        $this->logOn($exercise, $athlete, Carbon::parse('2026-11-01'), 100, 5);
        $this->staleColumn($exercise, 'banded');

        app(PRRecalculationService::class)->recalculateAllPRsBatch(null, [$exercise->id]);

        $this->assertGreaterThan(0, PersonalRecord::query()->where('exercise_id', $exercise->id)->count());
    }

    #[Test]
    public function the_batch_rebuild_builds_no_prs_for_a_computed_family_less_log_type_whatever_the_column_says(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['log_type' => 'banded']);
        $this->logOn($exercise, $athlete, Carbon::parse('2026-11-01'), 0, 5);
        $this->staleColumn($exercise, 'barbell');

        app(PRRecalculationService::class)->recalculateAllPRsBatch(null, [$exercise->id]);

        $this->assertSame(0, PersonalRecord::query()->where('exercise_id', $exercise->id)->count());
    }

    #[Test]
    public function linear_progression_suggests_for_a_weighted_exercise_whose_column_says_bodyweight(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['log_type' => 'barbell']);
        $this->logOn($exercise, $athlete, Carbon::now()->subDay(), 100, 5);
        $this->staleColumn($exercise, 'bodyweight');

        $this->assertNotNull(app(LinearProgression::class)->suggest($athlete->id, $exercise->id));
    }

    #[Test]
    public function linear_progression_suggests_nothing_for_a_bodyweight_exercise_whose_column_says_barbell(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['log_type' => 'bodyweight']);
        $this->logOn($exercise, $athlete, Carbon::now()->subDay(), 20, 5);
        $this->staleColumn($exercise, 'barbell');

        $this->assertSame('bodyweight', $exercise->fresh()->log_type);
        $this->assertNull(app(LinearProgression::class)->suggest($athlete->id, $exercise->id));
    }

    #[Test]
    public function linear_progression_suggests_nothing_for_an_exercise_that_does_not_exist(): void
    {
        $athlete = User::factory()->create();

        $this->assertNull((new LinearProgression(app(OneRepMaxCalculatorService::class)))->suggest($athlete->id, 999999));
    }

    /**
     * @param  list<string>  $patterns
     * @return list<string>
     */
    private function filesMatching(array $patterns): array
    {
        $files = [];
        foreach (File::allFiles(base_path('app')) as $file) {
            $contents = $file->getContents();
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $contents) === 1) {
                    $files[] = 'app/'.str_replace('\\', '/', $file->getRelativePathname());

                    break;
                }
            }
        }
        sort($files);

        return $files;
    }

    private function logOn(Exercise $exercise, User $athlete, Carbon $loggedAt, float $weight, int $reps): LiftLog
    {
        $log = LiftLog::factory()->create([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'logged_at' => $loggedAt,
        ]);
        LiftSet::factory()->create(['lift_log_id' => $log->id, 'weight' => $weight, 'reps' => $reps]);

        return $log;
    }

    /**
     * Make the stored column disagree with the rules, as a stale copy would.
     */
    private function staleColumn(Exercise $exercise, string $logType): void
    {
        Exercise::query()->whereKey($exercise->id)->toBase()->update(['log_type' => $logType]);
    }
}
