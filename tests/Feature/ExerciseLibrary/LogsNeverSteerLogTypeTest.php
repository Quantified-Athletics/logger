<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\ExerciseLibrary\LogTypeRules;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PRComment;
use App\Models\PRHighFive;
use App\Models\PersonalRecord;
use App\Models\User;
use App\Services\PRRecalculationService;
use App\Sync\Models\Gym;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #96 S1: an exercise's log type comes only from its override or its record, never from its lift logs.
 * A save that would move an exercise with lift logs into another PR family takes the new log type, with
 * no override written; a lift log never changes its exercise. When a save changes an existing
 * exercise's `log_type`, its PRs are rebuilt for every athlete with logs on it, once per changed
 * exercise after the save commits, and a command saving many rows rebuilds once. The rebuild takes the
 * live path, a transaction per athlete with old PRs soft-deleted, so high-fives and comments stay. The log type report
 * (`--drift`) lists the logs in another PR family than their exercise, and every gym row with an
 * override.
 */
class LogsNeverSteerLogTypeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
    }

    private function ops(): ExerciseLibraryOpsService
    {
        return app(ExerciseLibraryOpsService::class);
    }

    /**
     * @param  array<string, mixed>  $set
     */
    private function standard(string $id, array $set): Exercise
    {
        $this->ops()->apply(
            ['ops' => [['op' => 'add', 'id' => $id, 'set' => ['name' => ucwords(str_replace('_', ' ', $id)), ...$set], 'reason' => 'new']]],
            false,
            ExerciseLibraryChangeSource::Command,
        );

        return Exercise::query()->standard()->where('canonical_name', $id)->sole();
    }

    /**
     * Save a gym's whole record, as Prism's exercise push does.
     *
     * @param  array<string, mixed>  $record
     */
    private function saveGym(string $id, array $record): Exercise
    {
        $records = app(GymExerciseRecordService::class);
        $standardRecord = $records->standardRecordsFor([$id])[$id] ?? null;

        return $records->save('flagship', $id, ['id' => $id, ...$record], $standardRecord, Carbon::now())->refresh();
    }

    private function athletesOwn(User $athlete, string $canonicalName, array $equipment): Exercise
    {
        return Exercise::create([
            'name' => ucwords(str_replace('_', ' ', $canonicalName)),
            'canonical_name' => $canonicalName,
            'user_id' => $athlete->id,
            'equipment' => $equipment,
        ]);
    }

    /**
     * A log with weighted sets, of the given log type.
     *
     * @param  list<array{0: float, 1: int}>  $sets  weight and reps
     */
    private function logOn(Exercise $exercise, User $athlete, ?string $logType, string $loggedAt, array $sets = [[50, 10]]): LiftLog
    {
        $log = LiftLog::create([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'log_type' => $logType,
            'logged_at' => Carbon::parse($loggedAt),
        ]);

        foreach ($sets as [$weight, $reps]) {
            LiftSet::create(['lift_log_id' => $log->id, 'weight' => $weight, 'reps' => $reps, 'unit' => 'lbs']);
        }

        return $log;
    }

    /**
     * @return list<string>
     */
    private function prTypes(Exercise $exercise, User $athlete): array
    {
        return PersonalRecord::query()
            ->where('exercise_id', $exercise->id)
            ->where('user_id', $athlete->id)
            ->pluck('pr_type')
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function prRows(Exercise $exercise): array
    {
        return PersonalRecord::query()
            ->where('exercise_id', $exercise->id)
            ->orderBy('id')
            ->get()
            ->map(fn (PersonalRecord $record): array => $record->only(['id', 'user_id', 'lift_log_id', 'pr_type', 'value', 'previous_pr_id']))
            ->all();
    }

    #[Test]
    public function a_thin_gym_exercise_with_a_bodyweight_log_given_dumbbells_resolves_dual_dumbbell_with_no_override(): void
    {
        $row = $this->saveGym('gym_db_press', ['name' => 'DB Press', 'equipment' => []]);
        $this->assertSame('bodyweight', $row->log_type);
        $this->logOn($row, User::factory()->create(), 'bodyweight', '2026-11-01 09:00:00');

        $row = $this->saveGym('gym_db_press', ['name' => 'DB Press', 'equipment' => ['dumbbells']]);

        $this->assertSame('dual-dumbbell', $row->log_type);
        $this->assertNull($row->log_type_override);
    }

    #[Test]
    public function a_standard_exercise_with_a_bodyweight_log_given_dumbbells_through_an_update_op_resolves_dual_dumbbell(): void
    {
        $row = $this->standard('db_press', ['equipment' => []]);
        $this->assertSame('bodyweight', $row->log_type);
        $this->logOn($row, User::factory()->create(), 'bodyweight', '2026-11-01 09:00:00');

        $this->ops()->apply(
            ['ops' => [['op' => 'update', 'id' => 'db_press', 'set' => ['equipment' => ['dumbbells']], 'reason' => 'dumbbells']]],
            false,
            ExerciseLibraryChangeSource::Command,
        );

        $row->refresh();
        $this->assertSame('dual-dumbbell', $row->log_type);
        $this->assertNull($row->log_type_override);
    }

    #[Test]
    public function an_athletes_own_exercise_with_a_bodyweight_log_given_dumbbells_resolves_dual_dumbbell(): void
    {
        $athlete = User::factory()->create();
        $row = $this->athletesOwn($athlete, 'my_db_press', []);
        $this->assertSame('bodyweight', $row->log_type);
        $this->logOn($row, $athlete, 'bodyweight', '2026-11-01 09:00:00');

        $row->update(['equipment' => ['dumbbells']]);

        $row->refresh();
        $this->assertSame('dual-dumbbell', $row->log_type);
        $this->assertNull($row->log_type_override);
    }

    #[Test]
    public function a_gym_type_change_rebuilds_its_prs_in_the_new_family_for_every_athlete_and_leaves_other_exercises_alone(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $row = $this->saveGym('gym_db_press', ['name' => 'DB Press', 'equipment' => []]);
        $this->logOn($row, $first, 'bodyweight', '2026-11-01 09:00:00', [[40, 10]]);
        $this->logOn($row, $first, 'bodyweight', '2026-11-02 09:00:00', [[50, 10]]);
        $this->logOn($row, $second, 'bodyweight', '2026-11-03 09:00:00', [[30, 8]]);
        $other = $this->standard('back_squat', ['equipment' => ['barbell']]);
        $this->logOn($other, $first, 'barbell', '2026-11-01 10:00:00', [[100, 5]]);
        $this->logOn($other, $first, 'barbell', '2026-11-02 10:00:00', [[110, 5]]);
        app(PRRecalculationService::class)->recalculateAllPRsBatch();
        $this->assertNotContains('one_rm', $this->prTypes($row, $first));
        $otherBefore = $this->prRows($other);
        $this->assertNotSame([], $otherBefore);

        $this->saveGym('gym_db_press', ['name' => 'DB Press', 'equipment' => ['dumbbells']]);

        $this->assertContains('one_rm', $this->prTypes($row, $first));
        $this->assertContains('one_rm', $this->prTypes($row, $second));
        $this->assertNotContains('bodyweight_volume', $this->prTypes($row, $first));
        $this->assertSame($otherBefore, $this->prRows($other));
    }

    #[Test]
    public function a_standard_type_change_through_an_update_op_rebuilds_its_prs_in_the_new_family(): void
    {
        $athlete = User::factory()->create();
        $row = $this->standard('db_press', ['equipment' => []]);
        $this->logOn($row, $athlete, 'bodyweight', '2026-11-01 09:00:00');
        $other = $this->standard('back_squat', ['equipment' => ['barbell']]);
        $this->logOn($other, $athlete, 'barbell', '2026-11-01 10:00:00', [[100, 5]]);
        app(PRRecalculationService::class)->recalculateAllPRsBatch();
        $this->assertNotContains('one_rm', $this->prTypes($row, $athlete));
        $otherBefore = $this->prRows($other);

        $this->ops()->apply(
            ['ops' => [['op' => 'update', 'id' => 'db_press', 'set' => ['equipment' => ['dumbbells']], 'reason' => 'dumbbells']]],
            false,
            ExerciseLibraryChangeSource::Command,
        );

        $this->assertContains('one_rm', $this->prTypes($row, $athlete));
        $this->assertSame($otherBefore, $this->prRows($other));
    }

    #[Test]
    public function an_athletes_own_type_change_rebuilds_its_prs_in_the_new_family(): void
    {
        $athlete = User::factory()->create();
        $row = $this->athletesOwn($athlete, 'my_db_press', []);
        $this->logOn($row, $athlete, 'bodyweight', '2026-11-01 09:00:00');
        app(PRRecalculationService::class)->recalculateAllPRsBatch();
        $this->assertNotContains('one_rm', $this->prTypes($row, $athlete));

        $row->update(['equipment' => ['dumbbells']]);

        $this->assertContains('one_rm', $this->prTypes($row, $athlete));
    }

    #[Test]
    public function a_type_change_keeps_the_high_fives_and_comments_on_the_old_prs_and_soft_deletes_them(): void
    {
        $athlete = User::factory()->create();
        $friend = User::factory()->create();
        $row = $this->athletesOwn($athlete, 'my_db_press', []);
        $this->logOn($row, $athlete, 'bodyweight', '2026-11-01 09:00:00', [[40, 10]]);
        $this->logOn($row, $athlete, 'bodyweight', '2026-11-02 09:00:00', [[50, 12]]);
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($athlete->id, $row->id);
        $record = PersonalRecord::query()->where('exercise_id', $row->id)->firstOrFail();
        $highFive = PRHighFive::create(['user_id' => $friend->id, 'personal_record_id' => $record->id]);
        $comment = PRComment::create(['user_id' => $friend->id, 'personal_record_id' => $record->id, 'comment' => 'Strong']);

        $row->update(['equipment' => ['dumbbells']]);

        $this->assertContains('one_rm', $this->prTypes($row, $athlete));
        $this->assertTrue(PersonalRecord::withTrashed()->findOrFail($record->id)->trashed());
        $this->assertTrue(PRHighFive::query()->whereKey($highFive->id)->exists());
        $this->assertTrue(PRComment::query()->whereKey($comment->id)->exists());
    }

    #[Test]
    public function a_type_change_rebuilds_each_athletes_prs_inside_its_own_transaction(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $row = $this->saveGym('gym_db_press', ['name' => 'DB Press', 'equipment' => []]);
        $this->logOn($row, $first, 'bodyweight', '2026-11-01 09:00:00', [[40, 10]]);
        $this->logOn($row, $second, 'bodyweight', '2026-11-02 09:00:00', [[30, 8]]);
        app(PRRecalculationService::class)->recalculateAllPRsBatch();

        $baseLevel = DB::transactionLevel();
        $transaction = 0;
        $writes = [];
        Event::listen(TransactionBeginning::class, function () use ($baseLevel, &$transaction): void {
            if (DB::transactionLevel() === $baseLevel + 1) {
                $transaction++;
            }
        });
        DB::listen(function (QueryExecuted $query) use (&$transaction, &$writes): void {
            if (preg_match('/^\s*(insert into|update|delete from)\s+"personal_records"/i', $query->sql) === 1) {
                $writes[] = ['transaction' => $transaction, 'level' => DB::transactionLevel(), 'sql' => $query->sql];
            }
        });

        $this->saveGym('gym_db_press', ['name' => 'DB Press', 'equipment' => ['dumbbells']]);

        $this->assertNotSame([], $writes);
        foreach ($writes as $write) {
            $this->assertGreaterThan($baseLevel, $write['level'], 'A PR write ran outside a transaction: '.$write['sql']);
        }
        $softDeletes = array_filter($writes, fn (array $write): bool => str_contains($write['sql'], '"deleted_at"'));
        $this->assertCount(2, array_unique(array_column($softDeletes, 'transaction')), 'Each athlete is rebuilt in its own transaction.');
        $this->assertContains('one_rm', $this->prTypes($row, $first));
        $this->assertContains('one_rm', $this->prTypes($row, $second));
    }

    #[Test]
    public function a_save_that_leaves_the_log_type_alone_rebuilds_no_prs(): void
    {
        $athlete = User::factory()->create();
        $row = $this->athletesOwn($athlete, 'my_db_press', ['dumbbells']);
        $this->logOn($row, $athlete, 'dual-dumbbell', '2026-11-01 09:00:00');

        $recalculation = Mockery::mock(PRRecalculationService::class);
        $recalculation->shouldNotReceive('recalculateAllPRsForExercise');
        $recalculation->shouldNotReceive('recalculateAllPRsBatch');
        $this->app->instance(PRRecalculationService::class, $recalculation);

        $row->update(['description' => 'Seated']);
        $this->athletesOwn($athlete, 'my_new_press', ['barbell']);
    }

    #[Test]
    public function a_synced_log_in_another_pr_family_leaves_a_standard_exercise_unchanged(): void
    {
        $athlete = User::factory()->create();
        $row = $this->standard('db_press', ['equipment' => []]);
        $before = $row->fresh()->only(['log_type', 'log_type_override']);

        $this->pushLog($athlete, 'Db Press', 'db_press', 'dual-dumbbell');

        $this->assertSame($before, $row->fresh()->only(['log_type', 'log_type_override']));
        $this->assertSame(['log_type' => 'bodyweight', 'log_type_override' => null], $before);
    }

    #[Test]
    public function a_synced_log_in_another_pr_family_leaves_a_gym_exercise_unchanged(): void
    {
        $athlete = User::factory()->create();
        $row = $this->saveGym('gym_db_press', ['name' => 'Gym DB Press', 'equipment' => []]);
        $before = $row->fresh()->only(['log_type', 'log_type_override']);

        $response = $this->pushLog($athlete, 'Gym DB Press', 'gym_db_press', 'dual-dumbbell');

        $this->assertSame($row->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame($before, $row->fresh()->only(['log_type', 'log_type_override']));
        $this->assertSame(['log_type' => 'bodyweight', 'log_type_override' => null], $before);
    }

    #[Test]
    public function a_synced_log_in_another_pr_family_leaves_an_athletes_own_exercise_unchanged(): void
    {
        $athlete = User::factory()->create();
        $row = $this->athletesOwn($athlete, 'my_db_press', []);

        $response = $this->pushLog($athlete, 'My Db Press', 'my_db_press', 'dual-dumbbell');

        $this->assertSame($row->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame(['log_type' => 'bodyweight', 'log_type_override' => null], $row->fresh()->only(['log_type', 'log_type_override']));
    }

    #[Test]
    public function resolve_log_types_over_three_changed_exercises_rebuilds_their_prs_once_and_not_the_unchanged_ones(): void
    {
        $athlete = User::factory()->create();
        $press = $this->standard('press', ['equipment' => ['barbell'], 'motion' => 'push']);
        $backSquat = $this->standard('back_squat', ['equipment' => ['barbell'], 'motion' => 'squat']);
        $boxSquat = $this->standard('box_squat', ['equipment' => ['barbell'], 'motion' => 'squat']);
        $swing = $this->standard('kb_swing', ['equipment' => ['kettlebell'], 'motion' => 'hinge']);
        foreach ([$press, $backSquat, $swing] as $exercise) {
            $this->logOn($exercise, $athlete, 'barbell', '2026-11-01 09:00:00');
        }
        $this->app->instance(LogTypeRules::class, new LogTypeRules([
            ['logType' => 'static-hold', 'when' => [['field' => 'motion', 'has' => 'squat']]],
            ['logType' => 'kettlebell', 'when' => [['field' => 'equipment', 'has' => 'barbell'], ['field' => 'motion', 'has' => 'push']]],
            ...(new LogTypeRules)->rules(),
        ]));

        $second = User::factory()->create();
        $this->logOn($backSquat, $second, 'barbell', '2026-11-02 09:00:00');

        $recalculation = Mockery::mock(PRRecalculationService::class);
        $recalculation->shouldNotReceive('recalculateAllPRsBatch');
        $recalculation->shouldReceive('recalculateAllPRsForExercise')->once()->with($athlete->id, $press->id);
        $recalculation->shouldReceive('recalculateAllPRsForExercise')->once()->with($athlete->id, $backSquat->id);
        $recalculation->shouldReceive('recalculateAllPRsForExercise')->once()->with($second->id, $backSquat->id);
        $this->app->instance(PRRecalculationService::class, $recalculation);

        $this->assertSame(0, Artisan::call('exercise-library:resolve-log-types', ['--no-interaction' => true]));

        $this->assertSame('static-hold', $backSquat->fresh()->log_type);
        $this->assertNull($backSquat->fresh()->log_type_override);
    }

    #[Test]
    public function resolve_log_types_check_rebuilds_no_prs(): void
    {
        $athlete = User::factory()->create();
        $backSquat = $this->standard('back_squat', ['equipment' => ['barbell'], 'motion' => 'squat']);
        $this->logOn($backSquat, $athlete, 'barbell', '2026-11-01 09:00:00');
        $this->app->instance(LogTypeRules::class, new LogTypeRules([
            ['logType' => 'static-hold', 'when' => [['field' => 'motion', 'has' => 'squat']]],
            ...(new LogTypeRules)->rules(),
        ]));

        $recalculation = Mockery::mock(PRRecalculationService::class);
        $recalculation->shouldNotReceive('recalculateAllPRsForExercise');
        $recalculation->shouldNotReceive('recalculateAllPRsBatch');
        $this->app->instance(PRRecalculationService::class, $recalculation);

        $this->assertSame(0, Artisan::call('exercise-library:resolve-log-types', ['--check' => true, '--no-interaction' => true]));
        $this->assertSame('barbell', $backSquat->fresh()->log_type);

        $this->assertSame(0, Artisan::call('exercise-library:resolve-log-types', ['--check' => true, '--no-interaction' => true]));
    }

    #[Test]
    public function the_drift_report_lists_logs_in_another_pr_family_and_gym_overrides(): void
    {
        $athlete = User::factory()->create();
        $standard = $this->standard('db_press', ['equipment' => []]);
        $this->logOn($standard, $athlete, 'dual-dumbbell', '2026-11-01 09:00:00');
        $this->logOn($standard, $athlete, 'dual-dumbbell', '2026-11-02 09:00:00');
        $this->logOn($standard, $athlete, 'bodyweight-reps', '2026-11-03 09:00:00');
        $this->logOn($standard, $athlete, 'static-hold', '2026-11-04 09:00:00');
        $fits = $this->standard('back_squat', ['equipment' => ['barbell']]);
        $this->logOn($fits, $athlete, 'barbell', '2026-11-01 09:00:00');
        $this->logOn($fits, $athlete, 'kettlebell', '2026-11-02 09:00:00');
        $gymOverride = $this->saveGym('gym_row', ['name' => 'Gym Row', 'equipment' => [], 'logType' => 'dual-dumbbell']);
        $this->saveGym('gym_plank', ['name' => 'Gym Plank', 'equipment' => []]);

        $this->assertSame(0, Artisan::call('exercise-library:log-types', ['--drift' => true, '--json' => true, '--no-interaction' => true]));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([[
            'exercise_id' => $standard->id,
            'canonical_name' => 'db_press',
            'owner' => 'standard',
            'log_type' => 'bodyweight',
            'lift_logs' => 4,
            'other_family_lift_logs' => 3,
            'other_family_log_types' => ['dual-dumbbell', 'static-hold'],
        ]], $report['drifted_logs']);
        $this->assertSame([[
            'exercise_id' => $gymOverride->id,
            'gym' => 'flagship',
            'canonical_name' => 'gym_row',
            'override' => 'dual-dumbbell',
            'removed' => false,
        ]], $report['gym_overrides']);

        $this->artisan('exercise-library:log-types', ['--drift' => true, '--no-interaction' => true])
            ->expectsOutputToContain('db_press')
            ->expectsOutputToContain('gym_row')
            ->expectsOutputToContain('Exercises with logs in another PR family: 1')
            ->expectsOutputToContain('Gym rows with an override: 1')
            ->assertExitCode(0);
    }

    private function pushLog(User $athlete, string $name, string $canonicalName, string $logType): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders([
            'Authorization' => 'Bearer '.$athlete->createToken('test-device')->plainTextToken,
            'X-Device-Id' => 'device-96',
        ])->postJson('/api/sync/logs', [
            'exercise_name' => $name,
            'canonical_name' => $canonicalName,
            'date' => '2026-11-29',
            'log_type' => $logType,
            'weight_unit' => 'lbs',
            'sets' => [['weight' => 40, 'reps' => 8]],
        ])->assertOk();
    }
}
