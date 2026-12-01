<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkoutExercise;
use App\Services\ExerciseMatchingService;
use App\Services\MobileEntry\ExerciseCreationService;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #74 review: no path that picks, matches or creates an exercise takes a gym row, for an admin either, and a
 * gym row changes nothing about how a user's own exercise is created. Since #80 a synced log can land on a
 * gym row, so the pages that read existing logs let gym rows through, and a new web log can go on a gym row
 * only when it is available to the user: to an admin, or to an athlete who has logged on it.
 */
class GymRowsStayOutOfLoggingTest extends TestCase
{
    use RefreshDatabase;

    private Exercise $standard;

    private Exercise $unnamedGymEdit;

    private Exercise $gymOnly;

    private User $admin;

    private User $athlete;

    protected function setUp(): void
    {
        parent::setUp();

        Role::factory()->create(['name' => 'Admin']);
        Gym::firstOrCreate(['id' => 'flagship'], ['name' => 'Flagship']);

        $this->standard = Exercise::factory()->create(['canonical_name' => 'back_squat', 'name' => 'Back Squat']);
        $this->unnamedGymEdit = Exercise::factory()->create(['canonical_name' => 'back_squat', 'name' => null, 'gym_id' => 'flagship']);
        $this->gymOnly = Exercise::factory()->create(['canonical_name' => 'sled_drag', 'name' => 'Sled Drag', 'gym_id' => 'flagship']);

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('name', 'Admin')->first());
        $this->athlete = User::factory()->create();
    }

    #[Test]
    public function matching_a_workout_line_for_an_admin_skips_gym_rows(): void
    {
        $matching = app(ExerciseMatchingService::class);

        $this->assertTrue($matching->findBestMatch('Back Squat', $this->admin->id)->is($this->standard));
        $this->assertNull($matching->findBestMatch('Sled Drag', $this->admin->id));
    }

    #[Test]
    public function an_admin_creating_an_exercise_by_a_gym_rows_name_gets_their_own(): void
    {
        $result = app(ExerciseCreationService::class)->createOrFindExercise($this->admin->id, 'Sled Drag', null);

        $created = Exercise::findOrFail($result['routeParams']['exercise_id']);
        $this->assertSame($this->admin->id, $created->user_id);
        $this->assertSame('sled_drag', $created->canonical_name);
    }

    #[Test]
    public function an_admin_linking_a_new_exercise_by_a_gym_rows_name_gets_their_own(): void
    {
        $this->actingAs($this->admin)
            ->post(route('exercise-aliases.create-and-link'), ['exercise_name' => 'Sled Drag', 'alias_name' => 'Drag'])
            ->assertRedirect();

        $created = Exercise::where('user_id', $this->admin->id)->sole();
        $this->assertSame('sled_drag', $created->canonical_name);
    }

    #[Test]
    public function an_athlete_adding_a_gym_rows_name_to_a_workout_gets_their_own_exercise(): void
    {
        $this->actingAs($this->athlete)
            ->post(route('simple-workouts.create-exercise-new'), ['exercise_name' => 'Sled Drag'])
            ->assertRedirect();

        $exercise = WorkoutExercise::query()->sole()->exercise;
        $this->assertSame($this->athlete->id, $exercise->user_id);
        $this->assertSame('sled_drag', $exercise->canonical_name);
    }

    #[Test]
    public function an_admin_cannot_add_a_gym_row_to_a_workout_by_its_id(): void
    {
        $this->actingAs($this->admin)
            ->get(route('simple-workouts.add-exercise-new', ['exercise' => $this->gymOnly->id]));

        $this->assertSame(0, WorkoutExercise::count());
    }

    #[Test]
    public function the_workout_name_suggestions_hold_no_gym_row(): void
    {
        $this->gymOnly->update(['name' => 'Flagship Only Drag']);

        $response = $this->actingAs($this->admin)->get(route('workouts.create'))->assertOk();

        $names = $response->viewData('data')['exerciseNames']->all();
        $this->assertSame(['Back Squat'], $names);
    }

    #[Test]
    public function an_admin_can_open_the_log_form_of_a_gym_row_and_read_its_log_page(): void
    {
        $this->actingAs($this->admin)
            ->get(route('lift-logs.create', ['exercise_id' => $this->gymOnly->id]))
            ->assertOk();

        $this->actingAs($this->admin)
            ->get(route('exercises.show-logs', $this->gymOnly))
            ->assertOk();
    }

    #[Test]
    public function an_athlete_with_no_logs_on_a_gym_row_cannot_log_a_lift_on_it(): void
    {
        $this->actingAs($this->athlete)
            ->post(route('lift-logs.store'), [
                'exercise_id' => $this->gymOnly->id,
                'weight' => 100,
                'reps' => 5,
                'rounds' => 3,
                'logged_at' => '10:00',
            ])
            ->assertSessionHasErrors('exercise_id');

        $this->assertSame(0, $this->gymOnly->liftLogs()->count());
    }

    #[Test]
    public function a_gym_row_never_suffixes_a_users_canonical_name(): void
    {
        $own = Exercise::create(['name' => 'Sled Drag', 'user_id' => $this->athlete->id]);

        $this->assertSame('sled_drag', $own->canonical_name);
    }

    #[Test]
    public function a_users_deleted_exercise_keeps_its_canonical_name_from_their_next_one(): void
    {
        $deleted = Exercise::create(['name' => 'Wall Sit', 'user_id' => $this->athlete->id]);
        $deleted->update(['name' => 'Old Wall Sit']);
        $deleted->delete();

        $next = Exercise::create(['name' => 'Wall Sit', 'user_id' => $this->athlete->id]);
        $this->assertSame('wall_sit_1', $next->canonical_name);

        $next->forceDelete();
        $anotherUsers = Exercise::create(['name' => 'Wall Sit', 'user_id' => $this->admin->id]);
        $this->assertSame('wall_sit', $anotherUsers->canonical_name, "Another user's deleted exercise holds nothing.");
    }

    #[Test]
    public function the_mobile_and_link_forms_skip_a_deleted_exercises_canonical_name(): void
    {
        foreach (['Wall Sit', 'Box Step'] as $name) {
            $deleted = Exercise::create(['name' => $name, 'user_id' => $this->athlete->id]);
            $deleted->update(['name' => "Old {$name}"]);
            $deleted->delete();
        }

        $result = app(ExerciseCreationService::class)->createOrFindExercise($this->athlete->id, 'Wall Sit', null);
        $this->assertSame('wall_sit_1', Exercise::findOrFail($result['routeParams']['exercise_id'])->canonical_name);

        $this->actingAs($this->athlete)
            ->post(route('exercise-aliases.create-and-link'), ['exercise_name' => 'Box Step', 'alias_name' => 'Step'])
            ->assertRedirect();
        $this->assertSame('box_step_1', Exercise::where('name', 'Box Step')->sole()->canonical_name);
    }
}
