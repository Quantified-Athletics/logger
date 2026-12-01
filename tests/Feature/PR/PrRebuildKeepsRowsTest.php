<?php

namespace Tests\Feature\PR;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PersonalRecord;
use App\Models\PRComment;
use App\Models\PRHighFive;
use App\Models\User;
use App\Services\PRRecalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Both PR rebuild paths reconcile the stored rows against what they compute (#111): a PR that still
 * holds keeps its row and id, so its high-fives, comments and read marks stay attached.
 */
class PrRebuildKeepsRowsTest extends TestCase
{
    use RefreshDatabase;

    private function logOn(Exercise $exercise, User $athlete, Carbon $loggedAt, float $weight, int $reps): LiftLog
    {
        $log = LiftLog::factory()->create([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'logged_at' => $loggedAt,
            'is_pr' => false,
            'pr_count' => 0,
        ]);
        LiftSet::create(['lift_log_id' => $log->id, 'weight' => $weight, 'reps' => $reps, 'unit' => 'lbs']);

        return $log;
    }

    /**
     * Live PR ids keyed by natural key.
     *
     * @return array<string, int>
     */
    private function liveIdsByKey(int $userId, int $exerciseId, ?array $logIds = null): array
    {
        $query = PersonalRecord::query()->where('user_id', $userId)->where('exercise_id', $exerciseId);
        if ($logIds !== null) {
            $query->whereIn('lift_log_id', $logIds);
        }

        return $query->get()
            ->mapWithKeys(fn (PersonalRecord $record): array => [
                implode('|', [$record->lift_log_id, $record->pr_type, $record->rep_count ?? '', $record->rep_count === null ? $record->weight : '']) => $record->id,
            ])
            ->sort()
            ->all();
    }

    #[Test]
    public function editing_one_log_keeps_the_ids_high_fives_and_comments_of_the_other_prs_and_the_feed_shows_them(): void
    {
        $athlete = User::factory()->create();
        $friend = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => null, 'log_type' => 'barbell', 'show_in_feed' => true]);
        $today = Carbon::today();
        $first = $this->logOn($exercise, $athlete, $today->copy()->subDays(2)->setTime(9, 0), 100, 8);
        $second = $this->logOn($exercise, $athlete, $today->copy()->subDay()->setTime(9, 0), 110, 5);
        $edited = $this->logOn($exercise, $athlete, $today->copy()->setTime(14, 30), 120, 3);
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($athlete->id, $exercise->id);

        $before = $this->liveIdsByKey($athlete->id, $exercise->id, [$first->id, $second->id]);
        $this->assertNotEmpty($before);
        $record = PersonalRecord::query()->current()->where('lift_log_id', $first->id)->firstOrFail();
        $highFive = PRHighFive::create(['user_id' => $friend->id, 'personal_record_id' => $record->id]);
        PRComment::create(['user_id' => $friend->id, 'personal_record_id' => $record->id, 'comment' => 'Huge eight-rep set']);

        $this->actingAs($athlete)->put(route('lift-logs.update', $edited), [
            'exercise_id' => $exercise->id,
            'weight' => 125,
            'reps' => 3,
            'rounds' => 1,
            'date' => $today->toDateString(),
            'logged_at' => '14:30',
        ])->assertSessionHasNoErrors();

        $this->assertSame($before, $this->liveIdsByKey($athlete->id, $exercise->id, [$first->id, $second->id]));
        $this->assertFalse(PersonalRecord::withTrashed()->findOrFail($record->id)->trashed());
        $this->assertSame([$highFive->id], PersonalRecord::query()->findOrFail($record->id)->highFives()->pluck('id')->all());

        $this->actingAs($athlete)->get(route('feed.index'))
            ->assertOk()
            ->assertSee('Huge eight-rep set');
    }

    #[Test]
    public function a_rebuild_with_nothing_changed_writes_nothing_to_the_prs(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['log_type' => 'barbell']);
        $this->logOn($exercise, $athlete, Carbon::parse('2026-11-01 09:00'), 100, 5);
        $this->logOn($exercise, $athlete, Carbon::parse('2026-11-02 09:00'), 110, 5);
        $service = app(PRRecalculationService::class);
        $service->recalculateAllPRsForExercise($athlete->id, $exercise->id);
        $rows = PersonalRecord::withTrashed()->orderBy('id')->get()->map->getAttributes()->all();

        $this->travel(5)->minutes();
        $service->recalculateAllPRsForExercise($athlete->id, $exercise->id);
        $this->assertSame($rows, PersonalRecord::withTrashed()->orderBy('id')->get()->map->getAttributes()->all());

        $this->travel(5)->minutes();
        PersonalRecord::factory()->create(['user_id' => User::factory()->create()->id]);
        $rows = PersonalRecord::withTrashed()->orderBy('id')->get()->map->getAttributes()->all();
        $service->recalculateAllPRsBatch(null, [$exercise->id]);
        $this->assertSame($rows, PersonalRecord::withTrashed()->orderBy('id')->get()->map->getAttributes()->all());
    }

    #[Test]
    public function calculate_historical_hard_deletes_nothing_and_a_high_five_survives_it(): void
    {
        $athlete = User::factory()->create();
        $friend = User::factory()->create();
        $exercise = Exercise::factory()->create(['log_type' => 'barbell']);
        $first = $this->logOn($exercise, $athlete, Carbon::parse('2026-11-01 09:00'), 100, 5);
        $second = $this->logOn($exercise, $athlete, Carbon::parse('2026-11-02 09:00'), 110, 5);
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($athlete->id, $exercise->id);
        $stale = PersonalRecord::factory()->create([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'lift_log_id' => $second->id,
            'pr_type' => 'volume',
            'rep_count' => null,
            'weight' => 999,
            'value' => 999,
            'deleted_at' => now(),
        ]);
        $orphanExercise = Exercise::factory()->create(['log_type' => 'barbell']);
        $orphan = PersonalRecord::factory()->create([
            'user_id' => $athlete->id,
            'exercise_id' => $orphanExercise->id,
            'lift_log_id' => $first->id,
        ]);
        $record = PersonalRecord::query()->where('lift_log_id', $second->id)->firstOrFail();
        $highFive = PRHighFive::create(['user_id' => $friend->id, 'personal_record_id' => $record->id]);
        $idsBefore = PersonalRecord::withTrashed()->orderBy('id')->pluck('id')->all();
        $liveBefore = $this->liveIdsByKey($athlete->id, $exercise->id);

        $this->artisan('prs:calculate-historical', ['--force' => true])->assertExitCode(0);

        $this->assertSame($idsBefore, PersonalRecord::withTrashed()->orderBy('id')->pluck('id')->all());
        $this->assertSame($liveBefore, $this->liveIdsByKey($athlete->id, $exercise->id));
        $this->assertTrue(PRHighFive::query()->whereKey($highFive->id)->where('personal_record_id', $record->id)->exists());
        $this->assertTrue(PersonalRecord::withTrashed()->findOrFail($stale->id)->trashed());
        $this->assertTrue(PersonalRecord::withTrashed()->findOrFail($orphan->id)->trashed());
    }

    #[Test]
    public function calculate_historical_inserts_new_prs_after_the_existing_ids_and_links_them(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['log_type' => 'barbell']);
        $this->logOn($exercise, $athlete, Carbon::parse('2026-11-01 09:00'), 100, 5);
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($athlete->id, $exercise->id);
        $keptIds = PersonalRecord::query()->orderBy('id')->pluck('id')->all();
        $later = $this->logOn($exercise, $athlete, Carbon::parse('2026-11-02 09:00'), 110, 5);
        $spent = PersonalRecord::factory()->create(['user_id' => User::factory()->create()->id]);
        $spent->forceDelete();

        $this->artisan('prs:calculate-historical', ['--force' => true])->assertExitCode(0);

        $this->assertGreaterThan($spent->id, PersonalRecord::query()->where('lift_log_id', $later->id)->min('id'), 'The database gives new rows their ids; an id once used is never handed out again.');
        $this->assertSame($keptIds, PersonalRecord::query()->where('lift_log_id', '!=', $later->id)->orderBy('id')->pluck('id')->all());
        $oneRm = PersonalRecord::query()->where('lift_log_id', $later->id)->where('pr_type', 'one_rm')->sole();
        $this->assertContains($oneRm->previous_pr_id, $keptIds);
        $this->assertTrue($later->fresh()->is_pr);
    }

    #[Test]
    public function a_log_type_change_keeps_the_ids_of_prs_that_still_hold(): void
    {
        $athlete = User::factory()->create();
        $friend = User::factory()->create();
        $exercise = Exercise::create([
            'name' => 'My Db Press',
            'canonical_name' => 'my_db_press',
            'user_id' => $athlete->id,
            'equipment' => [],
        ]);
        $this->logOn($exercise, $athlete, Carbon::parse('2026-11-01 09:00'), 40, 10);
        $this->logOn($exercise, $athlete, Carbon::parse('2026-11-02 09:00'), 50, 12);
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($athlete->id, $exercise->id);
        $before = $this->liveIdsByKey($athlete->id, $exercise->id);
        foreach ($before as $id) {
            PRHighFive::create(['user_id' => $friend->id, 'personal_record_id' => $id]);
        }

        $exercise->update(['equipment' => ['dumbbells']]);

        $after = $this->liveIdsByKey($athlete->id, $exercise->id);
        $stillHolding = array_intersect_key($after, $before);
        $this->assertNotEmpty($stillHolding, 'Some PRs hold under both log types.');
        $this->assertSame(array_intersect_key($before, $after), $stillHolding);
        foreach ($stillHolding as $id) {
            $this->assertSame(1, PersonalRecord::query()->findOrFail($id)->highFives()->count());
        }
    }
}
