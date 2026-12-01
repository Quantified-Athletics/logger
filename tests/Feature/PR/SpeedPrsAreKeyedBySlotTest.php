<?php

namespace Tests\Feature\PR;

use App\Events\LiftLogCompleted;
use App\Listeners\DetectAndRecordPRs;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PersonalRecord;
use App\Models\PRHighFive;
use App\Models\User;
use App\Services\PRRecalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #120 S1: a speed PR is keyed by its slot like every other PR, so speed PRs at one load over several
 * distances are told apart by their distance, never by their time. A re-sync keeps each one's row, id and
 * activity, and a speed PR's previous PR is the earlier one at the same load and distance, on save and on
 * rebuild.
 */
class SpeedPrsAreKeyedBySlotTest extends TestCase
{
    use RefreshDatabase;

    private User $athlete;

    private Exercise $exercise;

    protected function setUp(): void
    {
        parent::setUp();

        $this->athlete = User::factory()->create();
        $this->exercise = Exercise::factory()->create(['user_id' => null, 'log_type' => 'sled']);
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $distancesAndTimes
     */
    private function sledLog(Carbon $loggedAt, array $distancesAndTimes): LiftLog
    {
        $log = LiftLog::factory()->create([
            'user_id' => $this->athlete->id,
            'exercise_id' => $this->exercise->id,
            'logged_at' => $loggedAt,
            'is_pr' => false,
            'pr_count' => 0,
        ]);
        $this->setSets($log, $distancesAndTimes);

        app(DetectAndRecordPRs::class)->handle(new LiftLogCompleted($log));

        return $log;
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $distancesAndTimes
     */
    private function setSets(LiftLog $log, array $distancesAndTimes): void
    {
        $log->liftSets()->forceDelete();
        foreach ($distancesAndTimes as [$distance, $time]) {
            LiftSet::factory()->create([
                'lift_log_id' => $log->id,
                'weight' => 220,
                'unit' => 'lbs',
                'reps' => 0,
                'distance' => $distance,
                'distance_unit' => 'm',
                'time' => $time,
            ]);
        }
    }

    private function resync(LiftLog $log, array $distancesAndTimes): void
    {
        $this->setSets($log, $distancesAndTimes);
        app(DetectAndRecordPRs::class)->handle(new LiftLogCompleted($log->fresh(), true));
    }

    /**
     * Live speed PR rows on a log: id => time.
     *
     * @return array<int, string>
     */
    private function speedRows(LiftLog $log): array
    {
        return PersonalRecord::query()
            ->where('lift_log_id', $log->id)
            ->where('pr_type', 'speed')
            ->orderBy('id')
            ->pluck('value', 'id')
            ->map(fn ($value): string => number_format((float) $value, 2, '.', ''))
            ->all();
    }

    private function speedPrAt(LiftLog $log, int $distance): PersonalRecord
    {
        return PersonalRecord::query()
            ->where('lift_log_id', $log->id)
            ->where('pr_type', 'speed')
            ->get()
            ->filter(fn (PersonalRecord $pr): bool => str_ends_with((string) $pr->pr_slot, "distance={$distance}"))
            ->sole();
    }

    #[Test]
    public function a_resynced_speed_log_keeps_each_distance_on_its_own_row_with_its_activity(): void
    {
        $friend = User::factory()->create();
        $this->sledLog(Carbon::parse('2026-11-01 09:00'), [[40, 50], [80, 60]]);
        $second = $this->sledLog(Carbon::parse('2026-11-08 09:00'), [[40, 30], [80, 45]]);
        $at40 = $this->speedPrAt($second, 40);
        $at80 = $this->speedPrAt($second, 80);
        $highFive40 = PRHighFive::create(['user_id' => $friend->id, 'personal_record_id' => $at40->id]);
        $highFive80 = PRHighFive::create(['user_id' => $this->athlete->id, 'personal_record_id' => $at80->id]);

        $this->resync($second, [[40, 45], [80, 40]]);

        $this->assertSame([$at40->id, $at80->id], array_keys($this->speedRows($second)), 'Both rows are kept, no new ones');
        $this->assertSame($at40->id, $this->speedPrAt($second, 40)->id, 'The 40 m PR keeps its row');
        $this->assertSame($at80->id, $this->speedPrAt($second, 80)->id, 'The 80 m PR keeps its row');
        $this->assertSame('45.00', number_format((float) $at40->fresh()->value, 2, '.', ''), 'The 40 m row takes its new time');
        $this->assertSame('40.00', number_format((float) $at80->fresh()->value, 2, '.', ''), 'The 80 m row takes its new time');
        $this->assertSame($at40->id, $highFive40->fresh()->personal_record_id);
        $this->assertSame($at80->id, $highFive80->fresh()->personal_record_id);
    }

    #[Test]
    public function sled_speed_prs_at_one_load_keep_their_rows_and_times_through_both_rebuilds(): void
    {
        $this->sledLog(Carbon::parse('2026-11-01 09:00'), [[40, 20], [80, 50]]);
        $second = $this->sledLog(Carbon::parse('2026-11-08 09:00'), [[40, 18], [80, 45]]);

        $saved = $this->speedRows($second);
        $this->assertSame(['18.00', '45.00'], array_values($saved), 'Both speed PRs of log 2 are saved');

        $service = app(PRRecalculationService::class);
        $service->recalculateAllPRsForExercise($this->athlete->id, $this->exercise->id);
        $this->assertSame($saved, $this->speedRows($second), 'The live rebuild keeps both ids and their times');

        $service->recalculateAllPRsBatch(null, [$this->exercise->id]);
        $this->assertSame($saved, $this->speedRows($second), 'The batch rebuild keeps both ids and their times');
    }

    #[Test]
    public function speed_prs_restored_after_both_were_trashed_each_come_back_with_their_own_time(): void
    {
        $this->sledLog(Carbon::parse('2026-11-01 09:00'), [[40, 20], [80, 50]]);
        $second = $this->sledLog(Carbon::parse('2026-11-08 09:00'), [[40, 18], [80, 45]]);
        $saved = $this->speedRows($second);

        $backdated = $this->sledLog(Carbon::parse('2026-11-04 09:00'), [[40, 15], [80, 40]]);
        $this->assertSame([], $this->speedRows($second), 'The faster backdated log takes both speed PRs away');

        $backdated->delete();
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($this->athlete->id, $this->exercise->id);

        $this->assertSame($saved, $this->speedRows($second));
    }

    #[Test]
    public function the_previous_pr_of_a_speed_pr_is_the_earlier_one_at_the_same_load_and_distance(): void
    {
        $this->sledLog(Carbon::parse('2026-11-01 09:00'), [[40, 20], [80, 50]]);
        $second = $this->sledLog(Carbon::parse('2026-11-08 09:00'), [[40, 18], [80, 45]]);
        $earlier40 = $this->speedPrAt($second, 40);
        $this->assertLessThan($this->speedPrAt($second, 80)->id, $earlier40->id, 'The 80 m PR is the newer row');

        $third = $this->sledLog(Carbon::parse('2026-11-15 09:00'), [[40, 16]]);

        $this->assertSame($earlier40->id, $this->speedPrAt($third, 40)->previous_pr_id, 'On save');

        app(PRRecalculationService::class)->recalculateAllPRsForExercise($this->athlete->id, $this->exercise->id);

        $this->assertSame($earlier40->id, $this->speedPrAt($third, 40)->fresh()->previous_pr_id, 'On rebuild');
    }
}
