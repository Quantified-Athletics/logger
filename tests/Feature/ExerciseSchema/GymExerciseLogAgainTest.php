<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #80 S4, rewritten by #96 S2: an athlete who has logged on a gym exercise can add a web log to it ("Log
 * Now"). The form, its validation, the sets and the new log's `log_type` go by the gym row's resolved log
 * type, like any other exercise, whatever the athlete's logs on it hold; the gym row is never changed. An
 * athlete with no logs on the row can reach neither the form nor the store.
 */
class GymExerciseLogAgainTest extends TestCase
{
    use RefreshDatabase;

    private Exercise $gymExercise;

    private User $athlete;

    private User $otherAthlete;

    /** @var array<string, mixed> */
    private array $gymRowBefore;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);

        $this->travelTo(now()->subDays(10));
        $this->gymExercise = Exercise::create([
            'name' => 'Copenhagen Plank',
            'canonical_name' => 'copenhagen_plank',
            'gym_id' => 'the-cove',
        ]);
        $this->travelBack();

        $this->athlete = User::factory()->create();
        $this->otherAthlete = User::factory()->create();

        $this->logOn($this->gymExercise, $this->athlete, 'static-hold', now()->subDay(), ['reps' => 1, 'time' => 30]);
        $this->logOn($this->gymExercise, $this->athlete, 'barbell', now()->subDays(5), ['reps' => 8]);

        $this->gymRowBefore = Exercise::findOrFail($this->gymExercise->id)->getAttributes();
    }

    #[Test]
    public function the_log_now_form_opens_with_the_gym_rows_log_type(): void
    {
        $fields = $this->logNowFields($this->athlete);

        $this->assertArrayNotHasKey('time', $fields);
        $this->assertArrayHasKey('reps', $fields);
        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function storing_saves_a_log_by_the_gym_rows_log_type(): void
    {
        $this->actingAs($this->athlete)
            ->post(route('lift-logs.store'), $this->holdPayload(['reps' => 12, 'rounds' => 2]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success')
            ->assertRedirect();

        $newLog = $this->newestLog($this->athlete);
        $this->assertSame($this->gymExercise->id, $newLog->exercise_id);
        $this->assertSame('bodyweight-reps', $newLog->log_type);
        $this->assertSame([12, 12], $newLog->liftSets()->pluck('reps')->all());
        $this->assertSame(3, $this->gymExercise->liftLogs()->count());
        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function a_log_without_reps_is_refused_by_the_gym_rows_log_type(): void
    {
        $this->actingAs($this->athlete)
            ->post(route('lift-logs.store'), $this->holdPayload(['reps' => null, 'time' => 40]))
            ->assertSessionHasErrors('reps');

        $this->assertSame(2, $this->gymExercise->liftLogs()->count());
        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function no_log_of_the_athletes_decides_the_new_logs_type(): void
    {
        $this->logOn($this->gymExercise, $this->athlete, 'barbell', now()->subDays(8), ['reps' => 10]);

        $this->actingAs($this->athlete)
            ->post(route('lift-logs.store'), $this->holdPayload(['reps' => 8]))
            ->assertSessionHasNoErrors();

        $this->assertSame('bodyweight-reps', $this->newestLog($this->athlete)->log_type);
    }

    #[Test]
    public function a_gym_row_with_a_log_type_takes_its_own(): void
    {
        $typed = Exercise::factory()->create([
            'name' => 'Side Plank',
            'canonical_name' => 'side_plank_cove',
            'gym_id' => 'the-cove',
            'log_type' => 'barbell',
        ]);
        $this->logOn($typed, $this->athlete, 'static-hold', now()->subDay(), ['reps' => 1, 'time' => 30]);

        $this->assertArrayNotHasKey('time', $this->logNowFields($this->athlete, $typed));

        $this->actingAs($this->athlete)
            ->post(route('lift-logs.store'), $this->holdPayload(['weight' => 135, 'reps' => 5], $typed))
            ->assertSessionHasNoErrors();

        $newLog = $this->newestLog($this->athlete);
        $this->assertSame($typed->id, $newLog->exercise_id);
        $this->assertSame('barbell', $newLog->log_type);
        $this->assertEquals(135, $newLog->liftSets()->first()->weight);
        $this->assertSame('barbell', $typed->fresh()->log_type);
    }

    #[Test]
    public function another_athlete_reaches_neither_the_form_nor_the_store(): void
    {
        $this->actingAs($this->otherAthlete)
            ->get(route('lift-logs.create', ['exercise_id' => $this->gymExercise->id]))
            ->assertRedirect(route('mobile-entry.lifts'));

        $this->actingAs($this->otherAthlete)
            ->post(route('lift-logs.store'), $this->holdPayload(['time' => 40]))
            ->assertSessionHasErrors('exercise_id');

        $this->assertSame(0, $this->gymExercise->liftLogs()->where('user_id', $this->otherAthlete->id)->count());
        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function an_admin_with_no_logs_on_it_can_open_the_form(): void
    {
        Role::factory()->create(['name' => 'Admin']);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::where('name', 'Admin')->first());

        $this->actingAs($admin)
            ->get(route('lift-logs.create', ['exercise_id' => $this->gymExercise->id]))
            ->assertOk();

        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function a_standard_exercise_stays_loggable_with_standard_exercises_hidden(): void
    {
        $standard = Exercise::factory()->create(['name' => 'Bench Press', 'canonical_name' => 'bench_press']);
        $this->athlete->update(['show_global_exercises' => false]);

        $this->actingAs($this->athlete)
            ->post(route('lift-logs.store'), [
                'exercise_id' => $standard->id,
                'weight' => 100,
                'reps' => 5,
                'rounds' => 3,
                'logged_at' => '10:00',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $standard->liftLogs()->count());
    }

    /**
     * @param  array<string, mixed>  $set
     */
    private function logOn(Exercise $exercise, User $athlete, string $logType, \DateTimeInterface $loggedAt, array $set): LiftLog
    {
        $log = LiftLog::factory()->create([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'log_type' => $logType,
            'logged_at' => $loggedAt,
        ]);
        $log->liftSets()->create(array_merge(['weight' => 0], $set));

        return $log;
    }

    private function newestLog(User $athlete): LiftLog
    {
        return LiftLog::where('user_id', $athlete->id)->latest('id')->firstOrFail();
    }

    private function assertGymRowUnchanged(): void
    {
        $this->assertEquals($this->gymRowBefore, Exercise::findOrFail($this->gymExercise->id)->getAttributes());
    }

    /**
     * The "Log Now" form's numeric fields, keyed by name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function logNowFields(User $athlete, ?Exercise $exercise = null): array
    {
        $exercise ??= $this->gymExercise;

        $response = $this->actingAs($athlete)
            ->get(route('lift-logs.create', ['exercise_id' => $exercise->id]))
            ->assertOk();

        $form = collect($response->viewData('data')['components'])
            ->pluck('data.tabs')
            ->filter()
            ->flatten(1)
            ->pluck('components')
            ->flatten(1)
            ->firstWhere('type', 'form');

        $this->assertNotNull($form, 'The Log Now tab holds no form');

        return collect($form['data']['numericFields'])->keyBy('name')->all();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function holdPayload(array $overrides, ?Exercise $exercise = null): array
    {
        return array_merge([
            'exercise_id' => ($exercise ?? $this->gymExercise)->id,
            'reps' => 1,
            'rounds' => 1,
            'logged_at' => '10:00',
        ], $overrides);
    }
}
