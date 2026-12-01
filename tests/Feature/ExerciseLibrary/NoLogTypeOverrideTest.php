<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseFactsWriter;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\ExerciseLibrary\LogTypeReportService;
use App\Models\Exercise;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #132 S2: nothing reads or writes `log_type_override`, so an exercise's log type is always the rules'
 * answer on its record (a gym row's on its layered record), and `exercises.log_type` is written only by
 * `ExerciseLogTypeMaterialiser`.
 */
class NoLogTypeOverrideTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The files in `app/` that write a `log_type` key or property, each for a reason that is not a
     * write of `exercises.log_type`. Any other file that does goes red here.
     *
     * @var array<string, string>
     */
    private const LOG_TYPE_WRITERS_THAT_ARE_NOT_EXERCISE_WRITES = [
        'app/ExerciseLibrary/ExerciseLogTypeMaterialiser.php' => 'the one writer of exercises.log_type',
        'app/Models/Exercise.php' => 'the cast',
        'app/ExerciseLibrary/ExerciseLibraryOpsService.php' => 'an activity entry reads the log type the save resolved',
        'app/Sync/Actions/StoreSyncLogAction.php' => 'writes lift_logs.log_type',
        'app/Actions/LiftLogs/CreateLiftLogAction.php' => 'writes lift_logs.log_type',
        'app/Actions/LiftLogs/UpdateLiftLogAction.php' => 'writes lift_logs.log_type',
        'app/Console/Commands/CreateDemoUser.php' => 'a config table handed to ExerciseFactsWriter',
        'app/ExerciseLibrary/LogTypeReportService.php' => 'a report row reads the log type',
        'app/ExerciseLibrary/LogTypeResolutionService.php' => 'an activity entry reads the log type',
        'app/Services/ExerciseMergeService.php' => 'a merge snapshot reads the exercises\' log types',
        'app/Services/ExerciseTypes/ExerciseTypeFactory.php' => 'a cache entry reads the log type',
        'app/Services/ExerciseTypes/BaseExerciseType.php' => 'an unsaved display mock, never saved',
        'app/Services/ExerciseTypes/ExerciseTypeInterface.php' => 'a doc example',
        'app/Sync/Controllers/LogController.php' => 'validates lift logs\' log_type',
        'app/Sync/Requests/StoreSyncExerciseRequest.php' => 'validates the sent log_type, written as facts',
        'app/Http/Requests/UpdateStandardExerciseRequest.php' => 'accepts and ignores a sent log_type',
        'app/Http/Requests/UpdateGymExerciseRequest.php' => 'refuses a sent log_type',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
    }

    #[Test]
    public function log_type_override_appears_nowhere_in_app(): void
    {
        $mentions = [];
        foreach (File::allFiles(base_path('app')) as $file) {
            if (str_contains($file->getContents(), 'log_type_override')) {
                $mentions[] = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
            }
        }

        $this->assertSame([], $mentions);
    }

    #[Test]
    public function only_the_materialiser_writes_an_exercise_log_type(): void
    {
        $writers = [];
        foreach (File::allFiles(base_path('app')) as $file) {
            if (preg_match("/'log_type'\\s*=>|->log_type\\s*=[^=>]|\\['log_type'\\]\\s*=[^=>]/", $file->getContents()) === 1) {
                $writers[] = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
            }
        }
        sort($writers);
        $allowed = array_keys(self::LOG_TYPE_WRITERS_THAT_ARE_NOT_EXERCISE_WRITES);
        sort($allowed);

        $this->assertSame([], array_values(array_diff($writers, $allowed)), 'Only ExerciseLogTypeMaterialiser writes exercises.log_type.');
    }

    #[Test]
    public function a_log_type_a_writer_sets_never_beats_the_rules(): void
    {
        $exercise = Exercise::create(['name' => 'Back Squat', 'equipment' => ['barbell'], 'log_type' => 'kettlebell']);

        $this->assertSame('barbell', $exercise->refresh()->log_type);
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
    public function every_resolved_log_type_equals_the_rules_on_a_fixture_library(): void
    {
        $this->standard('back_squat', ['equipment' => ['barbell']]);
        $this->standard('farmer_carry', ['equipment' => ['dumbbells'], 'motion' => 'carry']);
        $this->standard('plank', ['motion' => 'isometric']);
        Exercise::query()->standard()->where('canonical_name', 'plank')->toBase()->update(['log_type_override' => 'barbell']);
        Exercise::query()->standard()->where('canonical_name', 'plank')->sole()->save();

        $records = app(GymExerciseRecordService::class);
        $now = Carbon::now();
        $records->save('flagship', 'back_squat', ['id' => 'back_squat', 'equipment' => ['safety-squat-bar']], $records->standardRecordsFor(['back_squat'])['back_squat'], $now);
        $records->save('flagship', 'farmer_carry', ['id' => 'farmer_carry'], $records->standardRecordsFor(['farmer_carry'])['farmer_carry'], $now);
        $records->save('flagship', 'plank', ['id' => 'plank'], $records->standardRecordsFor(['plank'])['plank'], $now);
        $records->save('flagship', 'gym_rower', ['id' => 'gym_rower', 'name' => 'Gym Rower', 'equipment' => ['rower'], 'motion' => 'cyclical'], null, $now);

        $logTypes = Exercise::query()->orderBy('gym_id')->orderBy('canonical_name')->get()
            ->mapWithKeys(fn (Exercise $exercise): array => [($exercise->gym_id ?? 'standard').'/'.$exercise->canonical_name => $exercise->log_type])
            ->all();

        $this->assertSame([
            'standard/back_squat' => 'barbell',
            'standard/farmer_carry' => 'weighted-carry-2-db',
            'standard/plank' => 'static-hold',
            'flagship/back_squat' => 'barbell',
            'flagship/farmer_carry' => 'weighted-carry-2-db',
            'flagship/gym_rower' => 'cardio',
            'flagship/plank' => 'static-hold',
        ], $logTypes);
    }

    #[Test]
    public function the_log_type_report_shows_no_override(): void
    {
        $this->standard('back_squat', ['equipment' => ['barbell']]);

        $report = app(LogTypeReportService::class)->report();

        $this->assertArrayNotHasKey('override', $report['rows'][0]);
        $this->assertArrayNotHasKey('gym_overrides', app(LogTypeReportService::class)->driftReport());
    }

    #[Test]
    public function the_log_types_command_writes_no_migration_ops(): void
    {
        $this->assertArrayNotHasKey('ops', Artisan::all()['exercise-library:log-types']->getDefinition()->getOptions());
    }

    #[Test]
    public function the_own_exercise_form_takes_no_override_field(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::create(['name' => 'Curl', 'user_id' => $user->id, 'equipment' => ['dumbbell']]);

        $this->actingAs($user)->put(route('exercises.update', $exercise), [
            'name' => 'Curl',
            'clear_log_type_override' => 'not a boolean',
        ])->assertSessionHasNoErrors();
    }

    /**
     * @param  array<string, mixed>  $set
     */
    private function standard(string $id, array $set): void
    {
        app(ExerciseLibraryOpsService::class)->apply(
            ['ops' => [['op' => 'add', 'id' => $id, 'set' => ['name' => ucwords(str_replace('_', ' ', $id)), ...$set], 'reason' => 'new']]],
            false,
            ExerciseLibraryChangeSource::Command,
        );
    }
}
