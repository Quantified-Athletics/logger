<?php

namespace Tests\Feature\PR;

use App\Events\LiftLogCompleted;
use App\Listeners\DetectAndRecordPRs;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PersonalRecord;
use App\Models\User;
use App\Services\PRRecalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Speed PRs at one load over several distances share a natural key (#111 S5). A rebuild matches them by
 * their time first, so each keeps its row and id, and no row's time moves to another.
 */
class SharedKeyPrsMatchByTimeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<int, array{0: float, 1: float}>  $distancesAndTimes
     */
    private function sledLog(Exercise $exercise, User $athlete, Carbon $loggedAt, array $distancesAndTimes): LiftLog
    {
        $log = LiftLog::factory()->create([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'logged_at' => $loggedAt,
            'is_pr' => false,
            'pr_count' => 0,
        ]);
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

        app(DetectAndRecordPRs::class)->handle(new LiftLogCompleted($log));

        return $log;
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

    #[Test]
    public function sled_speed_prs_at_one_load_keep_their_rows_and_times_through_both_rebuilds(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => null, 'log_type' => 'sled']);
        $this->sledLog($exercise, $athlete, Carbon::parse('2026-11-01 09:00'), [[40, 20], [80, 50]]);
        $second = $this->sledLog($exercise, $athlete, Carbon::parse('2026-11-08 09:00'), [[40, 18], [80, 45]]);

        $saved = $this->speedRows($second);
        $this->assertSame(['18.00', '45.00'], array_values($saved), 'Both speed PRs of log 2 are saved');

        $service = app(PRRecalculationService::class);
        $service->recalculateAllPRsForExercise($athlete->id, $exercise->id);
        $this->assertSame($saved, $this->speedRows($second), 'The live rebuild keeps both ids and their times');

        $service->recalculateAllPRsBatch(null, [$exercise->id]);
        $this->assertSame($saved, $this->speedRows($second), 'The batch rebuild keeps both ids and their times');
    }

    #[Test]
    public function speed_prs_restored_after_both_were_trashed_each_come_back_with_their_own_time(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => null, 'log_type' => 'sled']);
        $this->sledLog($exercise, $athlete, Carbon::parse('2026-11-01 09:00'), [[40, 20], [80, 50]]);
        $second = $this->sledLog($exercise, $athlete, Carbon::parse('2026-11-08 09:00'), [[40, 18], [80, 45]]);
        $saved = $this->speedRows($second);

        $backdated = $this->sledLog($exercise, $athlete, Carbon::parse('2026-11-04 09:00'), [[40, 15], [80, 40]]);
        $this->assertSame([], $this->speedRows($second), 'The faster backdated log takes both speed PRs away');

        $backdated->delete();
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($athlete->id, $exercise->id);

        $this->assertSame($saved, $this->speedRows($second));
    }
}
