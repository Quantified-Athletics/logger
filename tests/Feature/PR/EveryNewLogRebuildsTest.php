<?php

namespace Tests\Feature\PR;

use App\Events\LiftLogCompleted;
use App\ExerciseLibrary\ExerciseLogTypes;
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
 * #141 S3 (X5): every completed log rebuilds that athlete's PRs on that exercise, so it also repairs the
 * athlete's other PRs on the exercise, which the one-log check never touched. S3 proved a new log gets the
 * PR rows the one-log check gave it, on six scenarios, before S4 deleted that check (`detectPRsWithDetails`).
 */
class EveryNewLogRebuildsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_new_log_restores_the_athletes_earlier_prs_on_the_exercise(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => null, 'equipment' => ['barbell']]);
        $first = $this->log($athlete, $exercise, Carbon::yesterday()->setTime(9, 0), [['weight' => 100, 'reps' => 5]]);
        LiftLogCompleted::dispatch($first->fresh(), false);
        $ids = PersonalRecord::query()->where('lift_log_id', $first->id)->orderBy('id')->pluck('id')->all();
        $this->assertNotEmpty($ids);

        PersonalRecord::query()->whereKey($ids)->delete();

        $second = $this->log($athlete, $exercise, Carbon::today()->setTime(9, 0), [['weight' => 80, 'reps' => 5]]);
        LiftLogCompleted::dispatch($second->fresh(), false);

        $this->assertSame($ids, PersonalRecord::query()->where('lift_log_id', $first->id)->orderBy('id')->pluck('id')->all());
    }

    #[Test]
    public function a_new_log_moves_the_athletes_prs_to_the_exercises_current_family(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => null, 'equipment' => ['barbell']]);
        $first = $this->log($athlete, $exercise, Carbon::yesterday()->setTime(9, 0), [['weight' => 100, 'reps' => 5]]);
        LiftLogCompleted::dispatch($first->fresh(), false);
        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $exercise->id)->where('pr_type', 'one_rm')->exists());

        Exercise::withoutEvents(fn () => $exercise->forceFill(['equipment' => ['band']])->save());
        app()->forgetInstance(ExerciseLogTypes::class);

        $second = $this->log($athlete, $exercise, Carbon::today()->setTime(9, 0), [['weight' => 0, 'reps' => 10, 'band_color' => 'red']]);
        LiftLogCompleted::dispatch($second->fresh(), false);

        $this->assertSame(0, PersonalRecord::query()->where('exercise_id', $exercise->id)->count());
        $this->assertFalse((bool) $first->fresh()->is_pr);
    }

    /**
     * @param  array<int, array<string, mixed>>  $sets
     */
    private function log(User $athlete, Exercise $exercise, Carbon $at, array $sets): LiftLog
    {
        $log = LiftLog::factory()->create([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'logged_at' => $at,
        ]);

        foreach ($sets as $set) {
            LiftSet::create(['lift_log_id' => $log->id, 'unit' => 'lbs', ...$set]);
        }

        return $log;
    }
}
