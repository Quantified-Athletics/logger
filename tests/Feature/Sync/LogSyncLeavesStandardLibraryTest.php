<?php

namespace Tests\Feature\Sync;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #66: a synced log never changes or adds a standard exercise. A name Logger doesn't know becomes the
 * athlete's own exercise.
 */
class LogSyncLeavesStandardLibraryTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_log_whose_name_differs_from_a_matched_standard_exercise_leaves_it_unchanged(): void
    {
        $this->travelTo(now()->subDay());
        $standard = Exercise::factory()->create(['name' => 'Bench Press', 'canonical_name' => 'bench_press', 'log_type' => 'barbell']);
        $before = $standard->fresh();
        $this->travelBack();

        $response = $this->pushLog(User::factory()->create(), 'Flat Bench', 'bench_press', 'barbell-complex');

        $after = $standard->fresh();
        $this->assertSame('Bench Press', $after->name);
        $this->assertSame('barbell', $after->log_type);
        $this->assertEquals($before->updated_at, $after->updated_at);
        $this->assertSame($standard->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function an_unknown_name_becomes_the_athletes_own_exercise(): void
    {
        $athlete = User::factory()->create();

        $response = $this->pushLog($athlete, 'Copenhagen Plank', 'copenhagen_plank', 'static-hold');

        $exercise = Exercise::query()->where('canonical_name', 'copenhagen_plank')->sole();
        $this->assertSame($athlete->id, $exercise->user_id);
        $this->assertSame('Copenhagen Plank', $exercise->name);
        $this->assertSame('bodyweight-reps', $exercise->log_type, 'No facts until POST /exercises writes them (#154).');
        $this->assertSame(0, Exercise::query()->whereNull('user_id')->count());
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
        $this->assertSame($exercise->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
    }

    #[Test]
    public function the_same_unknown_name_from_a_second_athlete_gets_its_own_exercise(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->pushLog($first, 'Copenhagen Plank', 'copenhagen_plank', 'static-hold');
        $firstExercise = Exercise::query()->where('user_id', $first->id)->sole();

        $response = $this->pushLog($second, 'Copenhagen Planks', 'copenhagen_plank', 'bodyweight');

        $secondExercise = Exercise::query()->where('user_id', $second->id)->sole();
        $this->assertNotEquals($firstExercise->id, $secondExercise->id);
        $this->assertSame($secondExercise->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame('Copenhagen Plank', $firstExercise->fresh()->name);
        $this->assertSame('bodyweight-reps', $firstExercise->fresh()->log_type, 'No facts until POST /exercises writes them (#154).');
        $this->assertSame($first->id, $firstExercise->fresh()->user_id);
    }

    #[Test]
    public function an_unknown_name_another_user_has_as_a_private_exercise_stays_private(): void
    {
        $other = User::factory()->create();
        $private = Exercise::factory()->create([
            'name' => 'Zercher Squat',
            'canonical_name' => 'zercher_squat',
            'log_type' => 'barbell',
            'user_id' => $other->id,
        ]);
        $athlete = User::factory()->create();

        $response = $this->pushLog($athlete, 'Zercher Squat', 'zercher_squat', 'barbell');

        $this->assertSame($other->id, $private->fresh()->user_id);
        $own = Exercise::query()->where('user_id', $athlete->id)->sole();
        $this->assertSame('zercher_squat', $own->canonical_name);
        $this->assertSame($own->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame(0, Exercise::query()->whereNull('user_id')->count());
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function the_athletes_own_soft_deleted_exercise_is_restored_and_used(): void
    {
        $athlete = User::factory()->create();
        $own = Exercise::factory()->create([
            'name' => 'Zercher Squat',
            'canonical_name' => 'zercher_squat',
            'log_type' => 'barbell',
            'user_id' => $athlete->id,
        ]);
        $own->delete();

        $response = $this->pushLog($athlete, 'Zercher Squat', 'zercher_squat', 'barbell');

        $this->assertFalse($own->fresh()->trashed());
        $this->assertSame($own->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame(1, Exercise::withTrashed()->count());
    }

    #[Test]
    public function the_athletes_new_exercise_reaches_the_changes_answer(): void
    {
        $athlete = User::factory()->create();
        $this->pushLog($athlete, 'Copenhagen Plank', 'copenhagen_plank', 'static-hold');

        $response = $this->withHeaders($this->headersFor($athlete))->getJson('/api/sync/changes')->assertOk();

        $this->assertSame(
            [['id' => 'copenhagen_plank', 'name' => 'Copenhagen Plank', 'logType' => 'bodyweight-reps']],
            collect($response->json('userExercises'))->map(fn (array $exercise): array => [
                'id' => $exercise['id'],
                'name' => $exercise['name'],
                'logType' => $exercise['logType'],
            ])->all(),
        );
    }

    #[Test]
    public function a_new_canonical_name_under_a_name_the_athlete_already_has_uses_that_exercise(): void
    {
        $athlete = User::factory()->create();
        $own = Exercise::factory()->create([
            'name' => 'Zercher Squat',
            'canonical_name' => 'zercher_squat_1',
            'log_type' => 'barbell',
            'user_id' => $athlete->id,
        ]);
        $own->delete();

        $response = $this->pushLog($athlete, 'Zercher Squat', 'zercher_squat', 'barbell');

        $this->assertFalse($own->fresh()->trashed());
        $this->assertSame('zercher_squat_1', $own->fresh()->canonical_name);
        $this->assertSame($own->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame(1, Exercise::withTrashed()->count());
    }

    #[Test]
    public function a_rename_to_a_name_the_athlete_already_has_keeps_the_old_name(): void
    {
        $athlete = User::factory()->create();
        $matched = Exercise::factory()->create([
            'name' => 'Zercher Squat',
            'canonical_name' => 'zercher_squat',
            'log_type' => 'barbell',
            'user_id' => $athlete->id,
        ]);
        Exercise::factory()->create([
            'name' => 'Front Zercher',
            'canonical_name' => 'front_zercher',
            'log_type' => 'barbell',
            'user_id' => $athlete->id,
        ]);

        $response = $this->pushLog($athlete, 'Front Zercher', 'zercher_squat', 'barbell');

        $this->assertSame('Zercher Squat', $matched->fresh()->name);
        $this->assertSame($matched->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
    }

    private function pushLog(User $athlete, string $name, string $canonicalName, string $logType): TestResponse
    {
        $sets = match ($logType) {
            'static-hold' => [['duration' => 30]],
            'bodyweight' => [['reps' => 10]],
            default => [['weight' => 100, 'reps' => 5]],
        };

        $this->app['auth']->forgetGuards();

        return $this->withHeaders($this->headersFor($athlete))->postJson('/api/sync/logs', [
            'exercise_name' => $name,
            'canonical_name' => $canonicalName,
            'date' => '2026-11-29',
            'log_type' => $logType,
            'weight_unit' => 'lbs',
            'sets' => $sets,
        ])->assertOk();
    }

    /**
     * @return array<string, string>
     */
    private function headersFor(User $athlete): array
    {
        return [
            'Authorization' => 'Bearer '.$athlete->createToken('test-device')->plainTextToken,
            'X-Device-Id' => 'device-66',
        ];
    }
}
