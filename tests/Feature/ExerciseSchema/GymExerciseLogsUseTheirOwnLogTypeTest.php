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
 * #80 S3, rewritten by #96 S2: a log on a gym exercise keeps its own `lift_logs.log_type` as a record, and
 * is shown and edited by the gym row's resolved log type, like a log on any other exercise. A set that
 * doesn't hold that type's fields is shown by the fields it has, and an edit keeps every set field the
 * form doesn't show. The gym row is never changed by a log.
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
    public function the_lifts_page_shows_the_holds_time(): void
    {
        $this->actingAs($this->athlete)
            ->get(route('mobile-entry.lifts', ['date' => $this->liftLog->logged_at->toDateString()]))
            ->assertOk()
            ->assertSee('30s')
            ->assertDontSee('30s hold');

        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function the_exercise_logs_page_shows_the_holds_time(): void
    {
        $this->actingAs($this->athlete)
            ->get(route('exercises.show-logs', $this->gymExercise))
            ->assertOk()
            ->assertSee('30s')
            ->assertDontSee('30s hold');

        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function the_edit_form_offers_the_gym_rows_bodyweight_fields(): void
    {
        $fields = $this->editFormFields($this->liftLog);

        $this->assertArrayNotHasKey('time', $fields);
        $this->assertArrayHasKey('reps', $fields);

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
    public function editing_a_hold_through_the_bodyweight_form_changing_only_reps_keeps_its_time(): void
    {
        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $this->liftLog), $this->editPayload(['reps' => 4]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->liftLog->refresh();
        $set = $this->liftLog->liftSets()->sole();
        $this->assertSame('static-hold', $this->liftLog->log_type);
        $this->assertSame(30, $set->time);
        $this->assertSame(4, $set->reps);
        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function a_time_the_form_does_not_show_is_kept_set_by_set_and_added_sets_copy_the_last(): void
    {
        $this->liftLog->liftSets()->create(['weight' => 0, 'unit' => 'lbs', 'reps' => 1, 'time' => 50]);

        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $this->liftLog), $this->editPayload(['time' => 45, 'rounds' => 3]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->liftLog->refresh();
        $this->assertSame('static-hold', $this->liftLog->log_type);
        $this->assertSame([30, 50, 50], $this->liftLog->liftSets()->orderBy('id')->pluck('time')->all());
        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function a_weight_hidden_by_the_athletes_setting_keeps_its_value_and_its_own_unit(): void
    {
        $athlete = User::factory()->create(['show_extra_weight' => false, 'weight_unit' => 'lbs']);
        $own = Exercise::factory()->create(['user_id' => $athlete->id, 'log_type' => 'bodyweight', 'name' => 'Own Dips']);
        $log = LiftLog::factory()->create([
            'user_id' => $athlete->id,
            'exercise_id' => $own->id,
            'log_type' => 'bodyweight',
            'logged_at' => now()->subDay()->setTime(9, 0),
        ]);
        $log->liftSets()->create(['weight' => 10, 'unit' => 'kg', 'reps' => 8]);
        $this->assertArrayNotHasKey('weight', $this->editFormFields($log, $athlete));

        $this->actingAs($athlete)
            ->put(route('lift-logs.update', $log), $this->editPayload(['reps' => 12, 'rounds' => 2], $log))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $sets = $log->liftSets()->orderBy('id')->get();
        $this->assertCount(2, $sets);
        foreach ($sets as $set) {
            $this->assertEquals(10, $set->weight);
            $this->assertSame('kg', $set->unit);
            $this->assertSame(12, $set->reps);
        }
    }

    #[Test]
    public function a_shown_weight_is_updated_in_the_athletes_unit(): void
    {
        $athlete = User::factory()->create(['show_extra_weight' => true, 'weight_unit' => 'lbs']);
        $own = Exercise::factory()->create(['user_id' => $athlete->id, 'log_type' => 'bodyweight', 'name' => 'Own Dips']);
        $log = LiftLog::factory()->create([
            'user_id' => $athlete->id,
            'exercise_id' => $own->id,
            'log_type' => 'bodyweight',
            'logged_at' => now()->subDay()->setTime(9, 0),
        ]);
        $log->liftSets()->create(['weight' => 10, 'unit' => 'kg', 'reps' => 8]);

        $this->actingAs($athlete)
            ->put(route('lift-logs.update', $log), $this->editPayload(['weight' => 25, 'reps' => 8], $log))
            ->assertSessionHasNoErrors();

        $set = $log->liftSets()->sole();
        $this->assertEquals(25, $set->weight);
        $this->assertSame('lbs', $set->unit);
    }

    #[Test]
    public function the_cardio_forms_reps_field_updates_the_distance_and_keeps_the_hidden_calories(): void
    {
        $athlete = User::factory()->create();
        $own = Exercise::factory()->create(['user_id' => $athlete->id, 'log_type' => 'cardio-distance', 'name' => 'Own Row Erg']);
        $log = LiftLog::factory()->create([
            'user_id' => $athlete->id,
            'exercise_id' => $own->id,
            'log_type' => 'cardio-distance',
            'logged_at' => now()->subDay()->setTime(9, 0),
        ]);
        $log->liftSets()->create(['weight' => 0, 'unit' => 'lbs', 'reps' => null, 'distance' => 500, 'distance_unit' => 'm', 'calories' => 20]);

        $this->actingAs($athlete)
            ->put(route('lift-logs.update', $log), $this->editPayload(['reps' => 800], $log))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $set = $log->liftSets()->sole();
        $this->assertEquals(800, $set->distance);
        $this->assertSame('m', $set->distance_unit);
        $this->assertNull($set->reps);
        $this->assertSame(20, $set->calories);
    }

    #[Test]
    public function an_edit_is_checked_against_the_gym_rows_log_type(): void
    {
        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $this->liftLog), $this->editPayload(['reps' => null, 'time' => 45]))
            ->assertSessionHasErrors('reps');

        $this->assertSame(30, $this->liftLog->liftSets()->first()->time);
        $this->assertGymRowUnchanged();
    }

    #[Test]
    public function a_gym_row_with_a_log_type_shows_and_edits_its_logs_by_its_own(): void
    {
        $gymWithType = Exercise::create([
            'name' => 'Side Plank',
            'canonical_name' => 'side_plank_cove',
            'gym_id' => 'the-cove',
            'log_type' => 'barbell',
        ]);
        $log = $this->syncHold($this->athlete, 'side_plank_cove', 40);
        $this->assertSame($gymWithType->id, $log->exercise_id);

        $fields = $this->editFormFields($log);
        $this->assertArrayNotHasKey('time', $fields);
        $this->assertArrayHasKey('weight', $fields);

        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $log), $this->editPayload(['weight' => 135, 'reps' => 5], $log))
            ->assertSessionHasNoErrors();

        $this->assertEquals(135, $log->liftSets()->first()->weight);
        $this->assertSame(5, $log->liftSets()->first()->reps);
        $this->assertSame('static-hold', $log->fresh()->log_type, 'An edit keeps the log type the log was entered with.');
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
    public function the_exercise_a_gym_log_holds_is_the_gym_row_with_its_own_log_type(): void
    {
        foreach ([
            LiftLog::with('exercise')->findOrFail($this->liftLog->id)->exercise,
            LiftLog::findOrFail($this->liftLog->id)->exercise,
        ] as $exercise) {
            $this->assertSame($this->gymExercise->id, $exercise->id);
            $this->assertSame('bodyweight', $exercise->log_type);
            $this->assertFalse($exercise->isDirty());
        }

        $this->assertGymRowUnchanged();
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
    private function editFormFields(LiftLog $liftLog, ?User $athlete = null): array
    {
        $response = $this->actingAs($athlete ?? $this->athlete)->get(route('lift-logs.edit', $liftLog))->assertOk();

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
