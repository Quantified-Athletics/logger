<?php

namespace Tests\Feature\ExerciseSchema;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\LiftLog;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #97 S1 (was #80 S5): when Prism removes a gym exercise that has lift logs, live or soft-deleted, the row
 * is retired, not soft-deleted: `retired_at` is set, the row and its aliases stay live for its logs, one
 * `remove` change row is written, and the gym's feed sends the id as removed. The rest of the push is
 * applied, and a gym exercise without logs is still removed as before.
 */
class GymExerciseWithLogsSurvivesRemovalTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private Exercise $gymExercise;

    private User $athlete;

    private LiftLog $liftLog;

    private ?User $coach = null;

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
    public function a_removed_gym_exercise_with_a_log_is_retired_and_stays_live_with_its_aliases(): void
    {
        $response = $this->pushRemovals('the-cove', ['copenhagen_plank'])->assertOk()->assertJsonStructure(['updated_at']);

        $row = Exercise::withTrashed()->findOrFail($this->gymExercise->id);
        $this->assertFalse($row->trashed());
        $this->assertNotNull($row->retired_at);
        $this->assertInstanceOf(Carbon::class, $row->retired_at);
        $this->assertSame('Copenhagen Plank', $row->name);
        $this->assertSame(['Copenhagen'], $row->aliases()->pluck('alias_name')->all());
        $this->assertTrue($row->updated_at->greaterThan(now()->subMinute()), 'Retiring touches updated_at.');
        $this->assertSame($row->updated_at->toIso8601String(), $response->json('updated_at'), 'A retire counts as touched for the push\'s answer.');

        $changes = $this->gymChanges();
        $this->assertCount(1, $changes);
        $change = $changes->first();
        $this->assertSame('remove', $change->op);
        $this->assertSame('copenhagen_plank', $change->canonical_name);
        $this->assertSame('the-cove', $change->gym_id);
        $this->assertSame('prism', $change->source);
        $this->assertSame($this->coach->id, $change->user_id);
        $this->assertNull($change->reason);
        $this->assertSame(['id' => 'copenhagen_plank', 'name' => 'Copenhagen Plank', 'aliases' => ['Copenhagen']], $change->before);
        $this->assertSame($change->before, $change->after);
    }

    #[Test]
    public function the_athletes_lifts_page_log_edit_and_log_now_still_work_after_the_removal(): void
    {
        $this->pushRemovals('the-cove', ['copenhagen_plank'])->assertOk();
        $this->assertNotNull(Exercise::findOrFail($this->gymExercise->id)->retired_at);
        $this->app['auth']->forgetGuards();

        $this->actingAs($this->athlete)
            ->get(route('mobile-entry.lifts', ['date' => $this->liftLog->logged_at->toDateString()]))
            ->assertOk()
            ->assertSee('Copenhagen');

        $this->actingAs($this->athlete)->get(route('lift-logs.edit', $this->liftLog))->assertOk();

        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $this->liftLog), [
                'exercise_id' => $this->gymExercise->id,
                'reps' => 3,
                'rounds' => 1,
                'comments' => 'Edited',
                'date' => $this->liftLog->logged_at->format('Y-m-d'),
                'logged_at' => '10:00',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(3, $this->liftLog->liftSets()->first()->reps);
        $this->assertSame(30, $this->liftLog->liftSets()->first()->time, 'The bodyweight form shows no time, so the hold keeps its own.');

        $this->actingAs($this->athlete)
            ->get(route('lift-logs.create', ['exercise_id' => $this->gymExercise->id]))
            ->assertOk();

        $this->actingAs($this->athlete)
            ->post(route('lift-logs.store'), [
                'exercise_id' => $this->gymExercise->id,
                'time' => 40,
                'reps' => 1,
                'rounds' => 1,
                'logged_at' => '10:00',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(2, $this->gymExercise->liftLogs()->count());
    }

    #[Test]
    public function a_gym_exercise_whose_only_log_is_soft_deleted_is_retired_too(): void
    {
        $this->liftLog->delete();

        $this->pushRemovals('the-cove', ['copenhagen_plank'])->assertOk();

        $row = Exercise::withTrashed()->findOrFail($this->gymExercise->id);
        $this->assertFalse($row->trashed());
        $this->assertNotNull($row->retired_at);
        $this->assertSame(['Copenhagen'], $row->aliases()->pluck('alias_name')->all());
        $this->assertSame(['remove'], $this->gymChanges()->pluck('op')->all());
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
        $this->assertNull($unlogged->retired_at, 'A row with no logs is removed, not retired.');
        $this->assertSame(0, ExerciseAlias::where('exercise_id', $unlogged->id)->count());
        $retired = Exercise::withTrashed()->findOrFail($this->gymExercise->id);
        $this->assertFalse($retired->trashed());
        $this->assertNotNull($retired->retired_at);
        $this->assertTrue(Exercise::where('gym_id', 'the-cove')->where('canonical_name', 'goblet_carry')->exists());
        $this->assertSame($unlogged->deleted_at->toIso8601String(), $response->json('updated_at'));
    }

    #[Test]
    public function another_gyms_row_on_the_same_id_is_left_alone(): void
    {
        $flagshipRow = Exercise::create(['name' => 'Copenhagen Plank', 'canonical_name' => 'copenhagen_plank', 'gym_id' => 'flagship']);
        $flagshipBefore = Exercise::findOrFail($flagshipRow->id)->getAttributes();

        $this->pushRemovals('the-cove', ['copenhagen_plank'])->assertOk();

        $this->assertEquals($flagshipBefore, Exercise::withTrashed()->findOrFail($flagshipRow->id)->getAttributes());
        $this->assertNotNull(Exercise::findOrFail($this->gymExercise->id)->retired_at);
        $this->assertSame(['the-cove'], $this->gymChanges()->pluck('gym_id')->all());
    }

    #[Test]
    public function another_gyms_logs_on_the_same_id_do_not_keep_this_gyms_row(): void
    {
        $flagshipRow = Exercise::create(['name' => 'Copenhagen Plank', 'canonical_name' => 'copenhagen_plank', 'gym_id' => 'flagship']);

        $this->pushRemovals('flagship', ['copenhagen_plank'])->assertOk();

        $flagshipRow = Exercise::withTrashed()->findOrFail($flagshipRow->id);
        $this->assertTrue($flagshipRow->trashed());
        $this->assertNull($flagshipRow->retired_at);
        $cove = Exercise::withTrashed()->findOrFail($this->gymExercise->id);
        $this->assertFalse($cove->trashed());
        $this->assertNull($cove->retired_at);
    }

    #[Test]
    public function the_feed_sends_the_retired_row_as_removed(): void
    {
        $before = now()->subSecond();
        $this->travel(1)->seconds();

        $this->pushRemovals('the-cove', ['copenhagen_plank'])->assertOk();

        $feed = $this->withHeaders(['X-Device-Id' => 'prism-1'])
            ->getJson('/api/sync/prism/the-cove/changes?since=' . urlencode($before->toIso8601String()))
            ->assertOk()
            ->json('exercises');

        $entry = collect($feed)->firstWhere('exercise_id', 'copenhagen_plank');
        $this->assertNotNull($entry, 'The retire reaches Prism on its next pull.');
        $this->assertNull($entry['record']);
        $this->assertNotNull($entry['deleted_at']);
    }

    /**
     * @return \Illuminate\Support\Collection<int, ExerciseLibraryChange>
     */
    private function gymChanges()
    {
        return ExerciseLibraryChange::query()->whereNotNull('gym_id')->orderBy('id')->get();
    }

    /**
     * @param  list<string>  $exerciseIds
     * @param  list<array{exercise_id: string, record: array<string, mixed>}>  $upserts
     */
    private function pushRemovals(string $gym, array $exerciseIds, array $upserts = []): TestResponse
    {
        $this->coach = User::factory()->create();
        Sanctum::actingAs($this->asPrismProgrammer($this->coach, $gym), ['*']);

        return $this->withHeaders(['X-Device-Id' => 'prism-1'])
            ->postJson("/api/sync/prism/{$gym}/exercises", [
                'upserts' => $upserts,
                'removals' => array_map(fn (string $id): array => ['exercise_id' => $id], $exerciseIds),
            ]);
    }
}
