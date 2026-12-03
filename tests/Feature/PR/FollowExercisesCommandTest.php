<?php

namespace Tests\Feature\PR;

use App\Events\LiftLogCompleted;
use App\ExerciseLibrary\ExerciseLogTypes;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PersonalRecord;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #141 S3 (X1): `prs:follow-exercises` keeps PRs on the family each exercise's computed log type gives,
 * without anyone running a command by hand. It rebuilds the exercises changed since its last run (and the
 * gym rows on a changed standard row), or every PR when the log type rules changed or it has no record of
 * a last run. The exercise edits here skip model events, so only the command can move the PRs.
 */
class FollowExercisesCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $athlete;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00'));
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        $this->athlete = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function it_runs_every_five_minutes_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'prs:follow-exercises'));

        $this->assertCount(1, $events);
        $this->assertSame('*/5 * * * *', $events->first()->expression);
        $this->assertTrue($events->first()->withoutOverlapping);
    }

    #[Test]
    public function an_equipment_change_rebuilds_the_exercises_prs_on_the_next_run(): void
    {
        $exercise = $this->exercise(['equipment' => ['barbell']]);
        $this->loggedWithPrs($exercise);
        $this->followExercises();

        $this->later();
        $this->editQuietly($exercise, ['equipment' => ['band']]);
        $this->assertTrue($this->hasLivePrs($exercise), 'nothing but the command moves the PRs');

        $this->followExercises();

        $this->assertFalse($this->hasLivePrs($exercise));
    }

    #[Test]
    public function a_standard_rows_change_rebuilds_the_prs_of_the_gym_rows_on_it(): void
    {
        $standard = $this->exercise(['canonical_name' => 'bench_press', 'equipment' => ['barbell']]);
        $gymRow = $this->exercise(['canonical_name' => 'bench_press', 'gym_id' => 'flagship', 'equipment' => []]);
        $this->loggedWithPrs($gymRow);
        $this->followExercises();

        $this->later();
        $this->editQuietly($standard, ['equipment' => ['band']]);
        $this->followExercises();

        $this->assertFalse($this->hasLivePrs($gymRow));
    }

    #[Test]
    public function a_deleted_standard_row_rebuilds_the_gym_rows_that_stood_on_it(): void
    {
        $standard = $this->exercise(['canonical_name' => 'band_row', 'equipment' => ['band']]);
        $gymRow = $this->exercise(['canonical_name' => 'band_row', 'gym_id' => 'flagship', 'equipment' => []]);
        $log = $this->loggedWithPrs($gymRow, expectPrs: false);
        $this->followExercises();

        $this->later();
        Exercise::withoutEvents(fn () => $standard->delete());
        app()->forgetInstance(ExerciseLogTypes::class);
        $this->followExercises();

        $this->assertTrue($this->hasLivePrs($gymRow), 'the gym row now resolves on its own fields, as bodyweight');
        $this->assertTrue((bool) $log->fresh()->is_pr);
    }

    #[Test]
    public function a_changed_rules_fingerprint_rebuilds_all_prs(): void
    {
        $exercise = $this->exercise(['equipment' => ['barbell']]);
        $this->loggedWithPrs($exercise);
        $this->later();
        $this->followExercises();
        $ids = $this->livePrIds();
        PersonalRecord::query()->whereKey($ids)->delete();

        $this->later();
        $this->followExercises();
        $this->assertSame([], $this->livePrIds(), 'an unchanged exercise is not rebuilt');

        Cache::forever('prs:follow-exercises:rules-fingerprint', 'an-older-rules-file');
        $this->followExercises();

        $this->assertSame($ids, $this->livePrIds());
    }

    #[Test]
    public function a_run_with_nothing_changed_writes_nothing(): void
    {
        $exercise = $this->exercise(['equipment' => ['barbell']]);
        $this->loggedWithPrs($exercise);
        $this->later();
        $this->followExercises();

        $this->later();
        $writes = $this->countWrites(fn () => $this->followExercises());

        $this->assertSame([], $writes);
    }

    #[Test]
    public function a_full_rebuild_over_current_prs_writes_nothing(): void
    {
        $exercise = $this->exercise(['equipment' => ['barbell']]);
        $this->loggedWithPrs($exercise);

        $writes = $this->countWrites(fn () => $this->followExercises());

        $this->assertSame([], $writes);
    }

    #[Test]
    public function a_cleared_cache_rebuilds_everything_and_keeps_every_pr_id(): void
    {
        $barbell = $this->exercise(['equipment' => ['barbell']]);
        $dumbbells = $this->exercise(['equipment' => ['dumbbells']]);
        $this->loggedWithPrs($barbell);
        $this->loggedWithPrs($dumbbells);
        $this->followExercises();
        $ids = $this->livePrIds();
        $lost = PersonalRecord::query()->where('exercise_id', $dumbbells->id)->pluck('id')->all();
        PersonalRecord::query()->whereKey($lost)->delete();

        $this->later();
        Cache::flush();
        $this->followExercises();

        $this->assertSame($ids, $this->livePrIds());
    }

    #[Test]
    public function edits_made_in_the_second_of_a_run_are_picked_up_by_the_next_one(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00.200'));
        $exercise = $this->exercise(['equipment' => ['barbell']]);
        $this->loggedWithPrs($exercise);
        $this->followExercises();

        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00.700'));
        $this->editQuietly($exercise, ['equipment' => ['band']]);

        $this->later();
        $this->followExercises();

        $this->assertFalse($this->hasLivePrs($exercise));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function exercise(array $attributes): Exercise
    {
        $exercise = new Exercise;
        $exercise->forceFill(['name' => fake()->unique()->words(3, true), ...$attributes]);
        $exercise->save();

        return $exercise;
    }

    /**
     * Two logs, the second heavier, completed through the listener as an athlete's would be.
     */
    private function loggedWithPrs(Exercise $exercise, bool $expectPrs = true): LiftLog
    {
        $log = null;
        foreach ([[100, 5, 1], [110, 5, 0]] as [$weight, $reps, $daysAgo]) {
            $log = LiftLog::factory()->create([
                'user_id' => $this->athlete->id,
                'exercise_id' => $exercise->id,
                'logged_at' => Carbon::now()->subDays($daysAgo + 1)->setTime(9, 0),
            ]);
            LiftSet::create(['lift_log_id' => $log->id, 'weight' => $weight, 'reps' => $reps, 'unit' => 'lbs', 'band_color' => 'red']);
            LiftLogCompleted::dispatch($log->fresh(), false);
        }

        $this->assertSame($expectPrs, $this->hasLivePrs($exercise));

        return $log;
    }

    /**
     * Change a row's facts as a write that fires no model event would, stamping `updated_at`, in a request
     * of its own: the command reads with a fresh resolver, as its own process does.
     *
     * @param  array<string, mixed>  $facts
     */
    private function editQuietly(Exercise $exercise, array $facts): void
    {
        Exercise::withoutEvents(fn () => $exercise->forceFill($facts)->save());
        app()->forgetInstance(ExerciseLogTypes::class);
    }

    private function later(): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes(5));
    }

    private function followExercises(): void
    {
        $this->artisan('prs:follow-exercises', ['--no-interaction' => true])->assertSuccessful();
    }

    private function hasLivePrs(Exercise $exercise): bool
    {
        return PersonalRecord::query()->where('exercise_id', $exercise->id)->exists();
    }

    /**
     * @return array<int, int>
     */
    private function livePrIds(): array
    {
        return PersonalRecord::query()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * The insert, update and delete statements the callback runs.
     *
     * @return array<int, string>
     */
    private function countWrites(callable $callback): array
    {
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $callback();

        return $writes;
    }
}
