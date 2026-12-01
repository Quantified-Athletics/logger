<?php

namespace Tests\Feature\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PersonalRecord;
use App\Models\PRHighFive;
use App\Models\Role;
use App\Models\User;
use App\Services\PRRecalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #109: a log is read by its exercise's log type (#99), so the merge tool folds an athlete's own exercise
 * into a standard one whatever their log types. The moved logs are read by the target's log type, and the
 * athlete's PRs move to the target and are rebuilt there on the soft-delete path.
 */
class MergeIgnoresLogTypeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $athlete;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        $this->athlete = User::factory()->create();
    }

    #[Test]
    public function the_merge_tool_lists_a_standard_target_of_another_log_type(): void
    {
        $source = Exercise::factory()->create(['user_id' => $this->athlete->id, 'name' => 'My Dips', 'log_type' => 'bodyweight']);
        $target = Exercise::factory()->create(['user_id' => null, 'name' => 'Weighted Dip', 'log_type' => 'barbell']);

        $response = $this->actingAs($this->admin)->get(route('exercises.show-merge', $source))->assertOk();

        $targets = collect($response->viewData('targetsWithInfo'));
        $this->assertSame([$target->id], $targets->pluck('exercise.id')->all());
        $this->assertTrue($targets->first()['compatibility']['can_merge']);
    }

    #[Test]
    public function a_bodyweight_exercise_merges_into_a_barbell_one_and_its_prs_are_rebuilt_there(): void
    {
        $source = Exercise::factory()->create(['user_id' => $this->athlete->id, 'name' => 'My Dips', 'log_type' => 'bodyweight']);
        $target = Exercise::factory()->create(['user_id' => null, 'name' => 'Weighted Dip', 'log_type' => 'barbell']);
        $first = $this->logOn($source, '2026-11-01 09:00:00', 20, 8);
        $second = $this->logOn($source, '2026-11-02 09:00:00', 30, 8);
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($this->athlete->id, $source->id);
        $oldRecord = PersonalRecord::query()->where('exercise_id', $source->id)->firstOrFail();
        $highFive = PRHighFive::create(['user_id' => $this->admin->id, 'personal_record_id' => $oldRecord->id]);

        $this->actingAs($this->admin)
            ->post(route('exercises.merge', $source), ['target_exercise_id' => $target->id])
            ->assertRedirect(route('exercises.index'))
            ->assertSessionHasNoErrors();

        $this->assertSoftDeleted($source);
        $this->assertSame($target->id, $first->fresh()->exercise_id);
        $this->assertSame($target->id, $second->fresh()->exercise_id);

        $this->assertSame(0, PersonalRecord::query()->where('exercise_id', $source->id)->count());
        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $target->id)->where('user_id', $this->athlete->id)->exists());
        $this->assertTrue($second->fresh()->is_pr, 'The heavier log is a PR read as barbell on the target.');
        $this->assertNotNull(PersonalRecord::withTrashed()->find($oldRecord->id), 'The old PR is soft-deleted, not hard-deleted.');
        $this->assertTrue(PRHighFive::query()->whereKey($highFive->id)->exists());

        $logsPage = $this->actingAs($this->athlete)->get(route('exercises.show-logs', $target))->assertOk();
        $this->assertSame(
            [$first->id, $second->id],
            LiftLog::query()->where('exercise_id', $target->id)->orderBy('id')->pluck('id')->all(),
        );
        $logsPage->assertSee('30 lbs')->assertSee('20 lbs');
        $this->actingAs($this->athlete)->get(route('mobile-entry.lifts', ['date' => '2026-11-02']))
            ->assertOk()
            ->assertSee('My Dips');
    }

    #[Test]
    public function every_user_whose_logs_move_gets_their_prs_rebuilt_on_the_target(): void
    {
        $source = Exercise::factory()->create(['user_id' => $this->athlete->id, 'name' => 'My Dips', 'log_type' => 'banded']);
        $target = Exercise::factory()->create(['user_id' => null, 'name' => 'Weighted Dip', 'log_type' => 'barbell']);
        $other = User::factory()->create();
        $log = $this->logOn($source, '2026-11-01 09:00:00', 30, 8, $other);
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($other->id, $source->id);
        $this->assertSame(0, PersonalRecord::query()->where('user_id', $other->id)->count(), 'A banded log scores no PR.');

        $this->actingAs($this->admin)
            ->post(route('exercises.merge', $source), ['target_exercise_id' => $target->id])
            ->assertSessionHasNoErrors();

        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $target->id)->where('user_id', $other->id)->exists());
        $this->assertTrue($log->fresh()->is_pr);
    }

    private function logOn(Exercise $exercise, string $loggedAt, float $weight, int $reps, ?User $user = null): LiftLog
    {
        $log = LiftLog::create([
            'user_id' => ($user ?? $this->athlete)->id,
            'exercise_id' => $exercise->id,
            'log_type' => $exercise->log_type,
            'logged_at' => Carbon::parse($loggedAt),
        ]);

        LiftSet::create(['lift_log_id' => $log->id, 'weight' => $weight, 'reps' => $reps, 'unit' => 'lbs']);

        return $log;
    }
}
