<?php

namespace Tests\Feature\ExerciseLibrary;

use App\Events\LiftLogCompleted;
use App\ExerciseLibrary\ExerciseLogTypeMaterialiser;
use App\ExerciseLibrary\ExerciseLogTypes;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PersonalRecord;
use App\Models\User;
use App\Services\PRDetectionService;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * #141 S4: the machinery that kept the stored `exercises.log_type` copy current is gone. A save writes no
 * log type, a standard row's save re-saves none of its gym rows, an edit rebuilds no PRs at once (the
 * scheduled `prs:follow-exercises` does, on its next run), and the report, the resolve command, the
 * global-exercise persister and the one-log PR check no longer exist.
 */
class StoredLogTypeMachineryGoneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00'));
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function deletedCommands(): array
    {
        return [
            'the log type report' => ['exercise-library:log-types'],
            'the resolve command' => ['exercise-library:resolve-log-types'],
            'the global-exercise persister' => ['exercises:persist-global'],
        ];
    }

    #[Test]
    #[DataProvider('deletedCommands')]
    public function the_command_is_gone(string $command): void
    {
        $this->assertArrayNotHasKey($command, Artisan::all());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function deletedClasses(): array
    {
        return [
            'the PR rebuild hook' => ['App\\ExerciseLibrary\\LogTypeChangePrRebuilder'],
            'the resolution service' => ['App\\ExerciseLibrary\\LogTypeResolutionService'],
            'the report service' => ['App\\ExerciseLibrary\\LogTypeReportService'],
            'the resolve command' => ['App\\Console\\Commands\\ResolveExerciseLogTypes'],
            'the report command' => ['App\\Console\\Commands\\ReportExerciseLogTypes'],
            'the persister' => ['App\\Console\\Commands\\PersistGlobalExercises'],
        ];
    }

    #[Test]
    #[DataProvider('deletedClasses')]
    public function the_class_is_gone(string $class): void
    {
        $this->assertFalse(class_exists($class));
    }

    #[Test]
    public function the_one_log_pr_check_is_gone(): void
    {
        $this->assertFalse(method_exists(PRDetectionService::class, 'detectPRsWithDetails'));
    }

    #[Test]
    public function the_materialiser_keeps_nothing_but_what_the_shipped_migrations_call(): void
    {
        foreach (['reresolveGymRowsOn', 'logTypesTheLogsFit', 'factsThatResolveTo', 'resolvableRecord'] as $method) {
            $this->assertFalse(method_exists(ExerciseLogTypeMaterialiser::class, $method), "{$method} is gone");
        }
    }

    #[Test]
    public function a_save_writes_no_log_type_to_the_row(): void
    {
        $exercise = new Exercise;
        $exercise->forceFill(['name' => 'Back Squat', 'equipment' => ['barbell']])->save();

        $this->assertObjectNotHasProperty('log_type', DB::table('exercises')->where('id', $exercise->id)->first());
        $this->assertSame('barbell', $exercise->fresh()->log_type);
    }

    #[Test]
    public function a_standard_rows_save_resaves_none_of_its_gym_rows(): void
    {
        $standard = $this->exercise(['canonical_name' => 'bench_press', 'equipment' => ['barbell']]);
        $gymRow = $this->exercise(['canonical_name' => 'bench_press', 'gym_id' => 'flagship', 'name' => null]);
        $gymRowUpdatedAt = DB::table('exercises')->where('id', $gymRow->id)->value('updated_at');
        $gymRowActivities = $this->activityCount($gymRow);

        Carbon::setTestNow(Carbon::now()->addMinutes(5));
        $standard->update(['equipment' => ['dumbbells']]);

        $this->assertSame($gymRowUpdatedAt, DB::table('exercises')->where('id', $gymRow->id)->value('updated_at'));
        $this->assertSame($gymRowActivities, $this->activityCount($gymRow));
        $this->assertSame('dual-dumbbell', Exercise::find($gymRow->id)->log_type, 'it still reads its standard row');
    }

    #[Test]
    public function an_edit_moves_no_prs_until_the_scheduled_run(): void
    {
        $athlete = User::factory()->create();
        $exercise = $this->exercise(['equipment' => ['barbell']]);
        foreach ([[100, 2], [110, 1]] as [$weight, $daysAgo]) {
            $log = LiftLog::factory()->create([
                'user_id' => $athlete->id,
                'exercise_id' => $exercise->id,
                'logged_at' => Carbon::now()->subDays($daysAgo)->setTime(9, 0),
            ]);
            LiftSet::create(['lift_log_id' => $log->id, 'weight' => $weight, 'reps' => 5, 'unit' => 'lbs']);
            LiftLogCompleted::dispatch($log->fresh(), false);
        }
        $this->artisan('prs:follow-exercises', ['--no-interaction' => true])->assertSuccessful();
        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $exercise->id)->exists());

        Carbon::setTestNow(Carbon::now()->addMinutes(5));
        $exercise->update(['equipment' => ['band']]);

        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $exercise->id)->exists(), 'the save rebuilds nothing');

        app()->forgetInstance(ExerciseLogTypes::class);
        $this->artisan('prs:follow-exercises', ['--no-interaction' => true])->assertSuccessful();

        $this->assertFalse(PersonalRecord::query()->where('exercise_id', $exercise->id)->exists(), 'the run moves them');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function exercise(array $attributes): Exercise
    {
        $exercise = new Exercise;
        $exercise->forceFill(['name' => fake()->unique()->words(3, true), ...$attributes]);
        $exercise->save();

        return $exercise;
    }

    private function activityCount(Exercise $exercise): int
    {
        return Activity::query()
            ->where('subject_type', $exercise->getMorphClass())
            ->where('subject_id', $exercise->id)
            ->count();
    }
}
