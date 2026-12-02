<?php

namespace Tests\Feature\PR;

use App\Events\LiftLogCompleted;
use App\ExerciseLibrary\ExerciseLogTypes;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PersonalRecord;
use App\Models\User;
use App\Services\PRDetectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #141 S3 (X5): every completed log rebuilds that athlete's PRs on that exercise. A new log still gets the
 * PR rows today's one-log check gave it, and the rebuild also repairs the athlete's other PRs on the
 * exercise, which the one-log check never touched.
 */
class EveryNewLogRebuildsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Each scenario is an exercise's log type (the factory turns it into facts) and a run of logs, oldest first; a log is a list of sets.
     *
     * @return array<string, array{0: array<string, mixed>, 1: array<int, array<int, array<string, mixed>>>}>
     */
    public static function scenarios(): array
    {
        return [
            'barbell, rising then falling' => [['log_type' => 'barbell'], [
                [['weight' => 100, 'reps' => 5]],
                [['weight' => 110, 'reps' => 5], ['weight' => 100, 'reps' => 8]],
                [['weight' => 90, 'reps' => 10]],
                [['weight' => 120, 'reps' => 1], ['weight' => 120, 'reps' => 1]],
                [['weight' => 105, 'reps' => 5]],
            ]],
            'dumbbells, a tie then a rep record' => [['log_type' => 'dual-dumbbell'], [
                [['weight' => 30, 'reps' => 10]],
                [['weight' => 30, 'reps' => 10]],
                [['weight' => 30, 'reps' => 12]],
            ]],
            'bodyweight reps' => [['log_type' => 'bodyweight'], [
                [['weight' => 0, 'reps' => 8]],
                [['weight' => 0, 'reps' => 12], ['weight' => 0, 'reps' => 10]],
                [['weight' => 0, 'reps' => 6]],
            ]],
            'static hold' => [['log_type' => 'static-hold'], [
                [['weight' => 0, 'reps' => 1, 'time' => 30]],
                [['weight' => 0, 'reps' => 1, 'time' => 45]],
                [['weight' => 0, 'reps' => 1, 'time' => 40]],
            ]],
            'cardio distance' => [['log_type' => 'cardio-distance'], [
                [['weight' => 0, 'reps' => 0, 'distance' => 1000, 'distance_unit' => 'm', 'time' => 300]],
                [['weight' => 0, 'reps' => 0, 'distance' => 2000, 'distance_unit' => 'm', 'time' => 560]],
                [['weight' => 0, 'reps' => 0, 'distance' => 1000, 'distance_unit' => 'm', 'time' => 280]],
            ]],
            'banded, no PRs' => [['log_type' => 'banded'], [
                [['weight' => 0, 'reps' => 10, 'band_color' => 'red']],
                [['weight' => 0, 'reps' => 12, 'band_color' => 'blue']],
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<int, array<int, array<string, mixed>>>  $logs
     */
    #[Test]
    #[DataProvider('scenarios')]
    public function a_new_log_gets_the_pr_rows_the_one_log_check_gave_it(array $facts, array $logs): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => null, ...$facts]);

        foreach ($logs as $day => $sets) {
            $log = $this->log($athlete, $exercise, Carbon::today()->subDays(count($logs) - $day)->setTime(9, 0), $sets);

            $expected = $this->oneLogRows($log);

            LiftLogCompleted::dispatch($log->fresh(), false);

            $this->assertEquals($expected, $this->storedRows($log), "log {$day}");
            $this->assertSame(count($expected) > 0, (bool) $log->fresh()->is_pr, "is_pr on log {$day}");
            $this->assertSame(count($expected), (int) $log->fresh()->pr_count, "pr_count on log {$day}");
        }
    }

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

    /**
     * The rows today's one-log check (`detectPRsWithDetails`) would store for the log, before it completes.
     *
     * @return array<int, array<string, mixed>>
     */
    private function oneLogRows(LiftLog $log): array
    {
        $log = $log->fresh(['exercise', 'liftSets']);
        $rows = array_map(fn (array $pr): array => [
            'pr_type' => $pr['type'],
            'pr_slot' => $pr['slot'],
            'rep_count' => isset($pr['rep_count']) ? (int) $pr['rep_count'] : null,
            'weight' => isset($pr['weight']) ? round((float) $pr['weight'], 2) : null,
            'unit' => $pr['unit'] ?? ($log->liftSets->first()->unit ?? 'lbs'),
            'value' => round((float) $pr['value'], 2),
            'previous_pr_id' => isset($pr['previous_pr_id']) ? (int) $pr['previous_pr_id'] : null,
            'previous_value' => isset($pr['previous_value']) ? round((float) $pr['previous_value'], 2) : null,
        ], app(PRDetectionService::class)->detectPRsWithDetails($log));

        return $this->sorted($rows);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function storedRows(LiftLog $log): array
    {
        return $this->sorted(PersonalRecord::query()->where('lift_log_id', $log->id)->get()->map(fn (PersonalRecord $pr): array => [
            'pr_type' => $pr->pr_type,
            'pr_slot' => $pr->pr_slot,
            'rep_count' => $pr->rep_count === null ? null : (int) $pr->rep_count,
            'weight' => $pr->weight === null ? null : round((float) $pr->weight, 2),
            'unit' => $pr->unit,
            'value' => round((float) $pr->value, 2),
            'previous_pr_id' => $pr->previous_pr_id === null ? null : (int) $pr->previous_pr_id,
            'previous_value' => $pr->previous_value === null ? null : round((float) $pr->previous_value, 2),
        ])->all());
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function sorted(array $rows): array
    {
        usort($rows, fn (array $a, array $b): int => [$a['pr_type'], $a['pr_slot']] <=> [$b['pr_type'], $b['pr_slot']]);

        return $rows;
    }
}
