<?php

namespace Tests\Feature;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #148 S1: lift logging, the exercise pages, the merges, the demo user and the menu no longer know about
 * workouts, so the workout feature can be deleted without breaking them. A lift log ignores a `workout_id`
 * it is sent, and a `redirect_to` that named a workout page falls back to the action's default.
 */
class LiftLoggingKnowsNoWorkoutsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Exercise $exercise;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->exercise = Exercise::factory()->create(['user_id' => $this->user->id]);
        $this->actingAs($this->user);
    }

    #[Test]
    public function a_logged_lift_ignores_the_workout_it_is_sent(): void
    {
        $this->post(route('lift-logs.store'), [
            'exercise_id' => $this->exercise->id,
            'weight' => 135,
            'reps' => 8,
            'rounds' => 3,
            'date' => Carbon::today()->toDateString(),
            'logged_at' => '14:30',
            'workout_id' => 999999,
        ])->assertRedirect();

        $liftLog = LiftLog::query()->sole();

        $this->assertNull($liftLog->getAttributes()['workout_id'] ?? null);
    }

    #[Test]
    public function a_workouts_redirect_falls_back_to_the_exercise_logs(): void
    {
        $response = $this->post(route('lift-logs.store'), [
            'exercise_id' => $this->exercise->id,
            'weight' => 135,
            'reps' => 8,
            'rounds' => 3,
            'date' => Carbon::today()->toDateString(),
            'logged_at' => '14:30',
            'redirect_to' => 'workouts',
        ]);

        $response->assertRedirect(route('exercises.show-logs', ['exercise' => $this->exercise->id]));
    }

    #[Test]
    public function the_create_page_from_a_workout_link_goes_back_to_logging_and_carries_no_workout(): void
    {
        $date = Carbon::today()->toDateString();

        $response = $this->get(route('lift-logs.create', [
            'exercise_id' => $this->exercise->id,
            'date' => $date,
            'redirect_to' => 'simple-workout',
            'workout_id' => 42,
        ]));

        $response->assertOk();
        $response->assertSee(route('mobile-entry.lifts', ['date' => $date]), false);
        $response->assertDontSee('workout_id', false);
    }

    #[Test]
    public function the_lift_log_model_has_no_workout(): void
    {
        $liftLog = new LiftLog();

        $this->assertNotContains('workout_id', $liftLog->getFillable());
        $this->assertFalse(method_exists($liftLog, 'workout'));
        $this->assertNotContains('workout_id', $liftLog->getActivitylogOptions()->logAttributes);
    }

    #[Test]
    public function the_menu_has_no_workouts(): void
    {
        $encoded = json_encode(config('menu'));

        $this->assertStringNotContainsString('workouts', $encoded);
        $this->assertStringNotContainsString('Workouts', $encoded);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function untangledFiles(): array
    {
        return [
            'the lift log action' => ['app/Actions/LiftLogs/CreateLiftLogAction.php'],
            'the lift log controller' => ['app/Http/Controllers/LiftLogController.php'],
            'the lift log form' => ['app/Services/Factories/LiftLogFormFactory.php'],
            'the redirects' => ['app/Services/RedirectService.php'],
            'the exercise page' => ['app/Services/ExercisePageService.php'],
            'the redirect config' => ['config/redirects.php'],
            'the lift log model' => ['app/Models/LiftLog.php'],
            'the standard merge' => ['app/Services/ExerciseMergeService.php'],
            'the gym edit merge' => ['app/Actions/Exercises/MergeGymEditIntoStandardAction.php'],
            'the gym exercise merge' => ['app/Actions/Exercises/MergeGymExerciseIntoStandardAction.php'],
            'the demo user' => ['app/Console/Commands/CreateDemoUser.php'],
            'the menu' => ['config/menu.php'],
        ];
    }

    #[Test]
    #[DataProvider('untangledFiles')]
    public function the_file_refers_to_no_workout(string $path): void
    {
        $source = file_get_contents(base_path($path));

        $this->assertDoesNotMatchRegularExpression(
            '/\bWorkout\b|Workout(Exercise)|Exercise(Matching)Alias|workout_id|work(outs)\.|simple-workout|\'workouts\'|createWorkouts/',
            $source,
        );
    }

    #[Test]
    public function the_wording_does_not_point_users_at_workouts(): void
    {
        $this->assertStringNotContainsStringIgnoringCase('workout', file_get_contents(resource_path('views/mobile-entry/components/welcome-overlay.blade.php')));
        $this->assertStringNotContainsStringIgnoringCase('workout', file_get_contents(app_path('Services/MobileEntry/ComponentAssembler.php')));

        foreach (['success.exercise_added', 'success.bulk_deleted_single', 'success.bulk_deleted_multiple', 'form_guidance.how_to_log'] as $key) {
            $this->assertStringNotContainsStringIgnoringCase('workout', (string) config("mobile_entry_messages.{$key}"), $key);
        }
    }
}
