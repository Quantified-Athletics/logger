<?php

namespace Tests\Feature\Sync;

use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\LiftLog;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #80 S1: a synced log whose exercise is a gym's own exercise (a gym row whose canonical_name no
 * standard exercise holds) lands on that gym row instead of on a new exercise of the athlete's own. An
 * athlete who already has a copy keeps logging on it, a gym's edit of a standard id resolves to the
 * standard row, and an id or name two gyms hold falls through to the athlete's own exercise. A log's
 * sets are checked by the log type it was sent with, never its exercise's (#96).
 */
class LogSyncResolvesGymExerciseTest extends TestCase
{
    use RefreshDatabase;

    private User $athlete;

    private Exercise $faceFull;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);

        $this->faceFull = Exercise::create([
            'name' => 'Face Pull',
            'canonical_name' => 'face_pull',
            'gym_id' => 'the-cove',
        ]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $this->faceFull->id, 'alias_name' => 'Rope Face Pull']);

        $this->athlete = User::factory()->create();
    }

    #[Test]
    public function a_canonical_name_one_gym_holds_lands_on_that_gym_row(): void
    {
        $response = $this->pushLog($this->athlete, 'Face Pulls', 'face_pull');

        $this->assertSame($this->faceFull->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame(1, Exercise::withTrashed()->count(), 'No exercise is created.');
    }

    #[Test]
    public function a_batch_log_on_a_canonical_name_one_gym_holds_lands_on_that_gym_row(): void
    {
        $response = $this->pushBatch($this->athlete, [
            $this->logPayload('Face Pulls', 'face_pull'),
            $this->logPayload('Rope Face Pull', 'rope_face_pull_x'),
        ]);

        $this->assertSame(['ok', 'ok'], collect($response->json('results'))->pluck('status')->all());
        foreach ($response->json('results') as $result) {
            $this->assertSame($this->faceFull->id, LiftLog::findOrFail($result['log_id'])->exercise_id);
        }
        $this->assertSame(1, Exercise::withTrashed()->count(), 'No exercise is created.');
    }

    #[Test]
    public function an_athlete_who_already_has_their_own_copy_keeps_logging_on_it(): void
    {
        $own = Exercise::factory()->create([
            'name' => 'Face Pull',
            'canonical_name' => 'face_pull',
            'log_type' => 'barbell',
            'user_id' => $this->athlete->id,
        ]);

        $response = $this->pushLog($this->athlete, 'Face Pull', 'face_pull');

        $this->assertSame($own->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame(2, Exercise::withTrashed()->count());
    }

    #[Test]
    public function an_athlete_whose_own_copy_is_soft_deleted_gets_it_restored(): void
    {
        $own = Exercise::factory()->create([
            'name' => 'Face Pull',
            'canonical_name' => 'face_pull',
            'log_type' => 'barbell',
            'user_id' => $this->athlete->id,
        ]);
        $own->delete();

        $response = $this->pushLog($this->athlete, 'Face Pull', 'face_pull');

        $this->assertFalse($own->fresh()->trashed());
        $this->assertSame($own->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
    }

    #[Test]
    public function a_name_one_gym_holds_lands_on_that_gym_row(): void
    {
        $response = $this->pushLog($this->athlete, 'face pull', 'some_other_slug');

        $this->assertSame($this->faceFull->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame(1, Exercise::withTrashed()->count(), 'No exercise is created.');
    }

    #[Test]
    public function a_gym_alias_lands_on_that_gym_row(): void
    {
        $response = $this->pushLog($this->athlete, 'ROPE FACE PULL', 'rope_face_pull_x');

        $this->assertSame($this->faceFull->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame(1, Exercise::withTrashed()->count(), 'No exercise is created.');
    }

    #[Test]
    public function a_standard_id_a_gym_has_edited_lands_on_the_standard_row(): void
    {
        $standard = Exercise::factory()->create(['name' => 'Back Squat', 'canonical_name' => 'back_squat', 'log_type' => 'barbell']);
        Exercise::create(['name' => 'Flagship Back Squat', 'canonical_name' => 'back_squat', 'gym_id' => 'flagship']);

        $response = $this->pushLog($this->athlete, 'Flagship Back Squat', 'back_squat');

        $this->assertSame($standard->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
    }

    #[Test]
    public function the_name_of_a_gym_edit_of_a_standard_exercise_is_not_a_gym_only_match(): void
    {
        $standard = Exercise::factory()->create(['name' => 'Back Squat', 'canonical_name' => 'back_squat', 'log_type' => 'barbell']);
        $gymEdit = Exercise::create(['name' => 'Flagship Squat', 'canonical_name' => 'back_squat', 'gym_id' => 'flagship']);

        $response = $this->pushLog($this->athlete, 'Flagship Squat', 'flagship_squat');

        $exerciseId = LiftLog::findOrFail($response->json('log_id'))->exercise_id;
        $this->assertNotSame($gymEdit->id, $exerciseId);
        $this->assertNotSame($standard->id, $exerciseId);
        $this->assertSame($this->athlete->id, Exercise::findOrFail($exerciseId)->user_id);
    }

    #[Test]
    public function an_id_two_gyms_hold_falls_through_to_the_athletes_own_exercise(): void
    {
        Exercise::create(['name' => 'Single Arm Row', 'canonical_name' => 'single_arm_row', 'gym_id' => 'flagship']);
        Exercise::create(['name' => 'One Arm Row', 'canonical_name' => 'single_arm_row', 'gym_id' => 'the-cove']);

        $response = $this->pushLog($this->athlete, 'SA Row', 'single_arm_row');

        $exercise = Exercise::findOrFail(LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame($this->athlete->id, $exercise->user_id);
        $this->assertNull($exercise->gym_id);
        $this->assertSame('single_arm_row', $exercise->canonical_name);
    }

    #[Test]
    public function a_name_two_gyms_hold_falls_through_to_the_athletes_own_exercise(): void
    {
        Exercise::create(['name' => 'Sled Drag', 'canonical_name' => 'sled_drag_a', 'gym_id' => 'flagship']);
        Exercise::create(['name' => 'Sled Drag', 'canonical_name' => 'sled_drag_b', 'gym_id' => 'the-cove']);

        $response = $this->pushLog($this->athlete, 'Sled Drag', 'sled_drag');

        $exercise = Exercise::findOrFail(LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame($this->athlete->id, $exercise->user_id);
        $this->assertSame('sled_drag', $exercise->canonical_name);
    }

    #[Test]
    public function a_soft_deleted_gym_row_is_not_matched(): void
    {
        $this->faceFull->delete();

        $response = $this->pushLog($this->athlete, 'Face Pull', 'face_pull');

        $exercise = Exercise::findOrFail(LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame($this->athlete->id, $exercise->user_id);
        $this->assertNotSame($this->faceFull->id, $exercise->id);
    }

    #[Test]
    public function the_gym_row_and_its_aliases_are_unchanged_by_the_log(): void
    {
        $this->travelTo(now()->subDay());
        $before = Exercise::findOrFail($this->faceFull->id)->getAttributes();
        $this->travelBack();

        $response = $this->pushLog($this->athlete, 'Face Pulls Heavy', 'face_pull', 'static-hold');

        $log = LiftLog::findOrFail($response->json('log_id'));
        $this->assertSame($this->faceFull->id, $log->exercise_id);
        $this->assertSame('static-hold', $log->log_type, 'The log keeps the log type it was sent with.');
        $this->assertEquals($before, Exercise::findOrFail($this->faceFull->id)->getAttributes());
        $this->assertNotSame('static-hold', $this->faceFull->fresh()->log_type);
        $this->assertSame(['Rope Face Pull'], $this->faceFull->aliases()->pluck('alias_name')->all());
        $this->assertSame(1, ExerciseAlias::withTrashed()->count());
    }

    #[Test]
    public function a_reps_and_weight_log_on_a_gym_only_carry_row_is_stored_and_leaves_the_row_unchanged(): void
    {
        $this->travelTo(now()->subDay());
        $carry = Exercise::create([
            'name' => 'Cove Carry',
            'canonical_name' => 'cove_carry',
            'gym_id' => 'the-cove',
            'equipment' => ['kettlebells'],
            'motion' => 'carry',
        ]);
        $this->travelBack();
        $this->assertSame('load_output', $carry->fresh()->strategyTypeName());
        $before = Exercise::findOrFail($carry->id)->getAttributes();

        $response = $this->pushLog($this->athlete, 'Cove Carry', 'cove_carry');

        $log = LiftLog::findOrFail($response->json('log_id'));
        $this->assertSame($carry->id, $log->exercise_id);
        $this->assertSame('barbell', $log->log_type);
        $this->assertSame(1, $log->liftSets()->count());
        $this->assertEquals($before, Exercise::findOrFail($carry->id)->getAttributes());
    }

    #[Test]
    public function a_standard_carry_row_stores_a_reps_and_weight_log_as_sent(): void
    {
        $carry = Exercise::factory()->create(['name' => 'Farmer Carry', 'canonical_name' => 'farmer_carry', 'log_type' => 'weighted-carry']);

        $this->withHeaders($this->headersFor($this->athlete))
            ->postJson('/api/sync/logs', $this->logPayload('Farmer Carry', 'farmer_carry'))
            ->assertOk();

        $log = LiftLog::sole();
        $this->assertSame($carry->id, $log->exercise_id);
        $this->assertSame('barbell', $log->log_type);
        $this->assertSame('weighted-carry', $carry->fresh()->log_type);
    }

    #[Test]
    public function an_athletes_own_carry_row_matched_by_name_stores_a_reps_and_weight_log_as_sent(): void
    {
        $carry = Exercise::factory()->create(['name' => 'My Carry', 'canonical_name' => 'my_carry',
            'user_id' => $this->athlete->id, 'log_type' => 'weighted-carry']);

        $this->withHeaders($this->headersFor($this->athlete))
            ->postJson('/api/sync/logs', $this->logPayload('My Carry', 'athlete_app_carry'))
            ->assertOk();

        $log = LiftLog::sole();
        $this->assertSame($carry->id, $log->exercise_id);
        $this->assertSame('barbell', $log->log_type);
        $this->assertSame('weighted-carry', $carry->fresh()->log_type);
    }

    /**
     * @return array<string, mixed>
     */
    private function logPayload(string $name, ?string $canonicalName, string $logType = 'barbell'): array
    {
        return [
            'exercise_name' => $name,
            'canonical_name' => $canonicalName,
            'date' => '2026-11-29',
            'log_type' => $logType,
            'weight_unit' => 'lbs',
            'sets' => $logType === 'static-hold' ? [['duration' => 30]] : [['weight' => 100, 'reps' => 5]],
        ];
    }

    private function pushLog(User $athlete, string $name, ?string $canonicalName, string $logType = 'barbell'): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($this->headersFor($athlete))
            ->postJson('/api/sync/logs', $this->logPayload($name, $canonicalName, $logType))
            ->assertOk();
    }

    /**
     * @param  array<int, array<string, mixed>>  $logs
     */
    private function pushBatch(User $athlete, array $logs): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($this->headersFor($athlete))
            ->postJson('/api/sync/logs/batch', ['logs' => $logs])
            ->assertOk();
    }

    /**
     * @return array<string, string>
     */
    private function headersFor(User $athlete): array
    {
        return [
            'Authorization' => 'Bearer '.$athlete->createToken('test-device')->plainTextToken,
            'X-Device-Id' => 'device-80',
        ];
    }
}
