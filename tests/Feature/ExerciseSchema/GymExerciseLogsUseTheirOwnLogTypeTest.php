<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #80 S3: a log on a gym exercise is shown and edited by its own `lift_logs.log_type`, not the gym row's,
 * and the gym row is never changed by it. Logs on standard and athlete-owned exercises are unchanged.
 */
class GymExerciseLogsUseTheirOwnLogTypeTest extends TestCase
{
    use RefreshDatabase;

    private Exercise $gymExercise;

    private User $athlete;

    private LiftLog $liftLog;

    /** @var array<string, mixed> */
    private array $gymRowBefore;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);

        $this->travelTo(now()->subDays(3));
        $this->gymExercise = Exercise::create([
            'name' => 'Copenhagen Plank',
            'canonical_name' => 'copenhagen_plank',
            'gym_id' => 'the-cove',
        ]);
        $this->travelBack();
        $this->gymRowBefore = Exercise::findOrFail($this->gymExercise->id)->getAttributes();

        $this->athlete = User::factory()->create();

        $this->liftLog = $this->syncHold($this->athlete, 'copenhagen_plank', 30);
    }

    #[Test]
    public function the_synced_hold_lands_on_the_gym_row_with_its_own_log_type(): void
    {
        $this->assertSame($this->gymExercise->id, $this->liftLog->exercise_id);
        $this->assertSame('static-hold', $this->liftLog->log_type);
        $this->assertSame('bodyweight', $this->gymRowBefore['log_type'], 'A thin gym row resolves to another log type than the hold.');
        $this->assertSame('bodyweight', $this->gymExercise->fresh()->log_type);
        $this->assertSame(30, $this->liftLog->liftSets()->first()->time);
        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function the_lifts_page_shows_it_as_a_hold(): void
    {
        $this->actingAs($this->athlete)
            ->get(route('mobile-entry.lifts', ['date' => $this->liftLog->logged_at->toDateString()]))
            ->assertOk()
            ->assertSee('30s hold');

        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function the_exercise_logs_page_shows_it_as_a_hold(): void
    {
        $this->actingAs($this->athlete)
            ->get(route('exercises.show-logs', $this->gymExercise))
            ->assertOk()
            ->assertSee('30s hold');

        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function the_edit_form_offers_the_time_field_with_the_logged_time(): void
    {
        $fields = $this->editFormFields($this->liftLog);

        $this->assertArrayHasKey('time', $fields);
        $this->assertEquals(30, $fields['time']['defaultValue']);

        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function saving_the_edit_keeps_the_logged_time(): void
    {
        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $this->liftLog), $this->editPayload(['time' => 30]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->liftLog->refresh();
        $this->assertSame('static-hold', $this->liftLog->log_type);
        $this->assertSame(30, $this->liftLog->liftSets()->first()->time);
        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function saving_the_edit_stores_the_edited_time(): void
    {
        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $this->liftLog), $this->editPayload(['time' => 45, 'rounds' => 2]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->liftLog->refresh();
        $this->assertSame('static-hold', $this->liftLog->log_type);
        $this->assertSame([45, 45], $this->liftLog->liftSets()->pluck('time')->all());
        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function a_hold_edit_without_a_time_is_refused(): void
    {
        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $this->liftLog), $this->editPayload(['weight' => 20]))
            ->assertSessionHasErrors('time');

        $this->assertSame(30, $this->liftLog->liftSets()->first()->time);
        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function a_gym_row_with_a_log_type_still_shows_and_edits_its_logs_by_their_own(): void
    {
        $gymWithType = Exercise::create([
            'name' => 'Side Plank',
            'canonical_name' => 'side_plank_cove',
            'gym_id' => 'the-cove',
            'log_type' => 'barbell',
        ]);
        $log = $this->syncHold($this->athlete, 'side_plank_cove', 40);
        $this->assertSame($gymWithType->id, $log->exercise_id);

        $this->assertArrayHasKey('time', $this->editFormFields($log));

        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $log), $this->editPayload(['time' => 50], $log))
            ->assertSessionHasNoErrors();

        $this->assertSame(50, $log->liftSets()->first()->time);
        $this->assertSame('static-hold', $log->fresh()->log_type);
        $this->assertSame('barbell', $gymWithType->fresh()->log_type);
    }

    #[Test]
    public function a_log_on_an_athletes_own_exercise_is_still_shown_by_the_exercise_log_type(): void
    {
        $own = Exercise::factory()->create(['user_id' => $this->athlete->id, 'log_type' => 'barbell', 'name' => 'Own Row']);
        $log = LiftLog::factory()->create([
            'user_id' => $this->athlete->id,
            'exercise_id' => $own->id,
            'log_type' => 'static-hold',
            'logged_at' => now()->subDay()->setTime(9, 0),
        ]);
        $log->liftSets()->create(['weight' => 100, 'reps' => 5, 'time' => 30]);

        $fields = $this->editFormFields($log);

        $this->assertArrayNotHasKey('time', $fields);
        $this->assertArrayHasKey('weight', $fields);
    }

    #[Test]
    public function the_exercise_a_gym_log_holds_carries_its_type_and_can_never_be_saved_or_deleted(): void
    {
        $exercise = LiftLog::with('exercise')->findOrFail($this->liftLog->id)->exercise;

        $this->assertSame('static-hold', $exercise->log_type);
        $this->assertFalse($exercise->isDirty());

        foreach (['save', 'delete'] as $write) {
            try {
                $exercise->{$write}();
                $this->fail("{$write} went through");
            } catch (\LogicException) {
            }
        }

        $this->assertGymRowUnchanged();
        $this->assertSame($this->gymExercise->id, LiftLog::findOrFail($this->liftLog->id)->exercise->id);
    }

    private function assertGymRowUnchanged(): void
    {
        $this->assertEquals($this->gymRowBefore, Exercise::findOrFail($this->gymExercise->id)->getAttributes());
    }

    /**
     * The edit form's numeric fields, keyed by name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function editFormFields(LiftLog $liftLog): array
    {
        $response = $this->actingAs($this->athlete)->get(route('lift-logs.edit', $liftLog))->assertOk();

        $form = collect($response->viewData('data')['components'])->firstWhere('type', 'form');

        return collect($form['data']['numericFields'])->keyBy('name')->all();
    }

    private function syncHold(User $athlete, string $canonicalName, int $seconds): LiftLog
    {
        $this->app['auth']->forgetGuards();

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$athlete->createToken('test-device')->plainTextToken,
            'X-Device-Id' => 'device-80',
        ])->postJson('/api/sync/logs', [
            'exercise_name' => 'Copenhagen Plank',
            'canonical_name' => $canonicalName,
            'date' => now()->subDay()->toDateString(),
            'log_type' => 'static-hold',
            'weight_unit' => 'lbs',
            'sets' => [['duration' => $seconds]],
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return LiftLog::findOrFail($response->json('log_id'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function editPayload(array $overrides, ?LiftLog $liftLog = null): array
    {
        $liftLog ??= $this->liftLog;

        return array_merge([
            'exercise_id' => $liftLog->exercise_id,
            'reps' => 1,
            'rounds' => 1,
            'comments' => 'Edited',
            'date' => $liftLog->logged_at->format('Y-m-d'),
            'logged_at' => '10:00',
        ], $overrides);
    }
}
