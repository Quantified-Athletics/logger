<?php

namespace Tests\Feature\PR;

use App\Events\LiftLogCompleted;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PersonalRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #111 S3: a log that already has live PRs and completes again (a sync upsert of the same slot sends
 * `LiftLogCompleted` as a new log) is reconciled, not detected afresh, so its PRs are never inserted a
 * second time and the natural-key index never refuses the write.
 */
class RepeatedLogCompletionKeepsPrRowsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_log_completed_twice_keeps_one_live_row_per_pr_and_the_same_ids(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => null, 'log_type' => 'barbell']);
        $log = LiftLog::factory()->create([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'logged_at' => Carbon::today()->setTime(9, 0),
        ]);
        LiftSet::create(['lift_log_id' => $log->id, 'weight' => 100, 'reps' => 5, 'unit' => 'lbs']);

        LiftLogCompleted::dispatch($log->fresh(), false);
        $before = PersonalRecord::query()->where('lift_log_id', $log->id)->orderBy('id')->pluck('id')->all();
        $this->assertNotEmpty($before);

        LiftLogCompleted::dispatch($log->fresh(), false);

        $this->assertSame($before, PersonalRecord::query()->where('lift_log_id', $log->id)->orderBy('id')->pluck('id')->all());
        $this->assertSame(0, PersonalRecord::onlyTrashed()->count());
    }

    #[Test]
    public function a_log_resent_with_heavier_sets_updates_its_prs_in_place(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => null, 'log_type' => 'barbell']);
        $log = LiftLog::factory()->create([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'logged_at' => Carbon::today()->setTime(9, 0),
        ]);
        LiftSet::create(['lift_log_id' => $log->id, 'weight' => 100, 'reps' => 5, 'unit' => 'lbs']);
        LiftLogCompleted::dispatch($log->fresh(), false);
        $oneRm = PersonalRecord::query()->where('lift_log_id', $log->id)->where('pr_type', 'one_rm')->firstOrFail();

        $log->liftSets()->forceDelete();
        LiftSet::create(['lift_log_id' => $log->id, 'weight' => 120, 'reps' => 5, 'unit' => 'lbs']);
        LiftLogCompleted::dispatch($log->fresh(), false);

        $live = PersonalRecord::query()->where('lift_log_id', $log->id)->where('pr_type', 'one_rm')->get();
        $this->assertCount(1, $live);
        $this->assertSame($oneRm->id, $live->first()->id);
        $this->assertGreaterThan((float) $oneRm->value, (float) $live->first()->value);
    }

    #[Test]
    public function a_log_completing_again_with_only_trashed_prs_restores_them(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => null, 'log_type' => 'barbell']);
        $log = LiftLog::factory()->create([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'logged_at' => Carbon::today()->setTime(9, 0),
        ]);
        LiftSet::create(['lift_log_id' => $log->id, 'weight' => 100, 'reps' => 5, 'unit' => 'lbs']);
        LiftLogCompleted::dispatch($log->fresh(), false);
        $before = PersonalRecord::query()->where('lift_log_id', $log->id)->orderBy('id')->pluck('id')->all();
        $this->assertNotEmpty($before);

        $log->liftSets()->forceDelete();
        LiftSet::create(['lift_log_id' => $log->id, 'weight' => 0, 'reps' => 0, 'unit' => 'lbs']);
        LiftLogCompleted::dispatch($log->fresh(), false);
        $this->assertSame(0, PersonalRecord::query()->where('lift_log_id', $log->id)->count());

        $log->liftSets()->forceDelete();
        LiftSet::create(['lift_log_id' => $log->id, 'weight' => 100, 'reps' => 5, 'unit' => 'lbs']);
        LiftLogCompleted::dispatch($log->fresh(), false);

        $this->assertSame($before, PersonalRecord::query()->where('lift_log_id', $log->id)->orderBy('id')->pluck('id')->all());
        $this->assertSame(count($before), PersonalRecord::withTrashed()->count());
    }
}
