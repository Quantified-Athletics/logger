<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\LiftLog;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #80 S5: when Prism removes a gym exercise that has lift logs, live or soft-deleted, the row and its
 * aliases stay as they are, following `Exercise::canBeDeletedBy`. The rest of the push is applied, and a
 * gym exercise without logs is still removed as before.
 */
class GymExerciseWithLogsSurvivesRemovalTest extends TestCase
{
    use RefreshDatabase;

    private Exercise $gymExercise;

    private User $athlete;

    private LiftLog $liftLog;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);

        $this->travelTo(now()->subDays(3));
        $this->gymExercise = Exercise::create([
            'name' => 'Copenhagen Plank',
            'canonical_name' => 'copenhagen_plank',
            'gym_id' => 'the-cove',
        ]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $this->gymExercise->id, 'alias_name' => 'Copenhagen']);
        $this->travelBack();

        $this->athlete = User::factory()->create();
        $this->liftLog = LiftLog::factory()->create([
            'user_id' => $this->athlete->id,
            'exercise_id' => $this->gymExercise->id,
            'log_type' => 'static-hold',
            'logged_at' => now()->subDay()->setTime(9, 0),
        ]);
        $this->liftLog->liftSets()->create(['weight' => 0, 'reps' => 1, 'time' => 30]);
    }

    #[Test]
    public function a_removed_gym_exercise_with_a_log_stays_live_with_its_aliases(): void
    {
        $before = Exercise::findOrFail($this->gymExercise->id)->getAttributes();

        $this->pushRemovals('the-cove', ['copenhagen_plank'])->assertOk()->assertJsonStructure(['updated_at']);

        $row = Exercise::withTrashed()->findOrFail($this->gymExercise->id);
        $this->assertFalse($row->trashed());
        $this->assertEquals($before, $row->getAttributes());
        $this->assertSame(['Copenhagen'], $row->aliases()->pluck('alias_name')->all());
    }

    #[Test]
    public function the_athletes_lifts_page_and_log_edit_still_work_after_the_removal(): void
    {
        $this->pushRemovals('the-cove', ['copenhagen_plank'])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->actingAs($this->athlete)
            ->get(route('mobile-entry.lifts', ['date' => $this->liftLog->logged_at->toDateString()]))
            ->assertOk()
            ->assertSee('Copenhagen');

        $this->actingAs($this->athlete)->get(route('lift-logs.edit', $this->liftLog))->assertOk();

        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $this->liftLog), [
                'exercise_id' => $this->gymExercise->id,
                'time' => 45,
                'reps' => 1,
                'rounds' => 1,
                'comments' => 'Edited',
                'date' => $this->liftLog->logged_at->format('Y-m-d'),
                'logged_at' => '10:00',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(45, $this->liftLog->liftSets()->first()->time);
    }

    #[Test]
    public function a_gym_exercise_whose_only_log_is_soft_deleted_stays_live_too(): void
    {
        $this->liftLog->delete();

        $this->pushRemovals('the-cove', ['copenhagen_plank'])->assertOk();

        $row = Exercise::withTrashed()->findOrFail($this->gymExercise->id);
        $this->assertFalse($row->trashed());
        $this->assertSame(['Copenhagen'], $row->aliases()->pluck('alias_name')->all());
    }

    #[Test]
    public function a_gym_exercise_without_logs_is_still_removed_in_the_same_push(): void
    {
        $unlogged = Exercise::create(['name' => 'Sandbag Shoulder', 'canonical_name' => 'sandbag_shoulder', 'gym_id' => 'the-cove']);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $unlogged->id, 'alias_name' => 'SB Shoulder']);

        $response = $this->pushRemovals('the-cove', ['copenhagen_plank', 'sandbag_shoulder'], [
            ['exercise_id' => 'goblet_carry', 'record' => ['id' => 'goblet_carry', 'name' => 'Goblet Carry', 'aliases' => []]],
        ])->assertOk();

        $unlogged = Exercise::withTrashed()->findOrFail($unlogged->id);
        $this->assertTrue($unlogged->trashed());
        $this->assertSame(0, ExerciseAlias::where('exercise_id', $unlogged->id)->count());
        $this->assertFalse(Exercise::withTrashed()->findOrFail($this->gymExercise->id)->trashed());
        $this->assertTrue(Exercise::where('gym_id', 'the-cove')->where('canonical_name', 'goblet_carry')->exists());
        $this->assertSame($unlogged->deleted_at->toIso8601String(), $response->json('updated_at'));
    }

    #[Test]
    public function another_gyms_logs_on_the_same_id_do_not_keep_this_gyms_row(): void
    {
        $flagshipRow = Exercise::create(['name' => 'Copenhagen Plank', 'canonical_name' => 'copenhagen_plank', 'gym_id' => 'flagship']);

        $this->pushRemovals('flagship', ['copenhagen_plank'])->assertOk();

        $this->assertTrue(Exercise::withTrashed()->findOrFail($flagshipRow->id)->trashed());
        $this->assertFalse(Exercise::withTrashed()->findOrFail($this->gymExercise->id)->trashed());
    }

    #[Test]
    public function the_kept_row_is_not_fed_to_prism_as_removed(): void
    {
        $this->pushRemovals('the-cove', ['copenhagen_plank'])->assertOk();

        $feed = $this->withHeaders(['X-Device-Id' => 'prism-1'])
            ->getJson('/api/sync/prism/the-cove/changes')
            ->assertOk()
            ->json('exercises');

        $entry = collect($feed)->firstWhere('exercise_id', 'copenhagen_plank');
        $this->assertNotNull($entry);
        $this->assertNull($entry['deleted_at']);
        $this->assertNotNull($entry['record']);
    }

    /**
     * @param  list<string>  $exerciseIds
     * @param  list<array{exercise_id: string, record: array<string, mixed>}>  $upserts
     */
    private function pushRemovals(string $gym, array $exerciseIds, array $upserts = []): TestResponse
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        return $this->withHeaders(['X-Device-Id' => 'prism-1'])
            ->postJson("/api/sync/prism/{$gym}/exercises", [
                'upserts' => $upserts,
                'removals' => array_map(fn (string $id): array => ['exercise_id' => $id], $exerciseIds),
            ]);
    }
}
