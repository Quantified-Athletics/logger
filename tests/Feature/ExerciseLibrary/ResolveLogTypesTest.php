<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\ExerciseLibraryPullService;
use App\ExerciseLibrary\LogTypeRules;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #84 S2: `exercise-library:resolve-log-types` re-resolves the standard library after a rules change,
 * through its history. Each standard row without an override whose stored `log_type` differs from what
 * the rules now derive is saved again, with an `exercise_library_changes` row (reason "log type rules
 * changed") and a version bump, so the export, pull and `since=` clients see it. A row with lift logs
 * takes the new log type too, in any PR family (#96). `--check` lists the same and writes nothing.
 */
class ResolveLogTypesTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'log type rules changed';

    /**
     * Standard rows added through the library under today's rules, so the history has a version to pull
     * since: rows without an override, one with an override, one with lift logs, and an athlete's row.
     */
    private function seedLibrary(): void
    {
        $add = fn (string $id, array $set): array => [
            'op' => 'add', 'id' => $id,
            'set' => ['name' => ucwords(str_replace('_', ' ', $id)), ...$set],
            'reason' => 'seeded',
        ];

        app(ExerciseLibraryOpsService::class)->apply(['ops' => [
            $add('press', ['equipment' => ['barbell'], 'motion' => 'push']),
            $add('back_squat', ['equipment' => ['barbell'], 'motion' => 'squat']),
            $add('box_squat', ['equipment' => ['barbell'], 'motion' => 'squat']),
            $add('kb_swing', ['equipment' => ['kettlebell'], 'motion' => 'hinge']),
            $add('odd_press', ['equipment' => ['barbell'], 'motion' => 'push']),
        ]], false, ExerciseLibraryChangeSource::Command);
        $this->standardRow('odd_press')->forceFill(['log_type_override' => 'dual-dumbbell'])->save();

        LiftLog::create([
            'user_id' => User::factory()->create()->id,
            'exercise_id' => $this->standardRow('back_squat')->id,
            'logged_at' => Carbon::parse('2026-11-01 09:00:00'),
        ]);

        Exercise::create(['name' => 'My Press', 'canonical_name' => 'my_press', 'user_id' => User::factory()->create()->id,
            'equipment' => ['barbell'], 'motion' => 'push']);
    }

    /**
     * Today's rules with `$extra` put first, as a change to the rules file would.
     *
     * @param  list<array{logType: string, when: list<array<string, mixed>>}>  $extra
     */
    private function changeRules(array $extra): void
    {
        $this->app->instance(LogTypeRules::class, new LogTypeRules([...$extra, ...(new LogTypeRules)->rules()]));
    }

    /**
     * Barbell presses are now logged as kettlebells: `press` derives differently, in the same PR family.
     */
    private function pressesBecomeKettlebell(): void
    {
        $this->changeRules([
            ['logType' => 'kettlebell', 'when' => [['field' => 'equipment', 'has' => 'barbell'], ['field' => 'motion', 'has' => 'push']]],
        ]);
    }

    /**
     * Squats are now static holds: another PR family for `back_squat` (lift logs) and `box_squat` (none).
     */
    private function squatsBecomeStaticHolds(): void
    {
        $this->changeRules([
            ['logType' => 'static-hold', 'when' => [['field' => 'motion', 'has' => 'squat']]],
        ]);
    }

    private function standardRow(string $canonicalName): Exercise
    {
        return Exercise::query()->standard()->where('canonical_name', $canonicalName)->sole();
    }

    /**
     * @return array<string, array{log_type: ?string, log_type_override: ?string}>
     */
    private function rows(): array
    {
        return Exercise::query()->withTrashed()->orderBy('canonical_name')->get()
            ->mapWithKeys(fn (Exercise $exercise): array => [$exercise->canonical_name => [
                'log_type' => $exercise->log_type,
                'log_type_override' => $exercise->log_type_override,
            ]])
            ->all();
    }

    #[Test]
    public function check_lists_the_row_that_derives_differently_and_writes_nothing(): void
    {
        $this->seedLibrary();
        $this->pressesBecomeKettlebell();
        $rowsBefore = $this->rows();
        $versionBefore = ExerciseLibraryChange::currentVersion();

        $this->artisan('exercise-library:resolve-log-types', ['--check' => true, '--no-interaction' => true])
            ->expectsOutputToContain('press: barbell → kettlebell')
            ->expectsOutputToContain('Re-resolved: 1')
            ->doesntExpectOutputToContain('odd_press')
            ->doesntExpectOutputToContain('my_press')
            ->doesntExpectOutputToContain('kb_swing')
            ->assertExitCode(0);

        $this->assertSame($rowsBefore, $this->rows());
        $this->assertSame($versionBefore, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function the_run_records_one_history_row_bumps_the_version_once_and_changes_that_row(): void
    {
        $this->seedLibrary();
        $this->pressesBecomeKettlebell();
        $rowsBefore = $this->rows();
        $versionBefore = ExerciseLibraryChange::currentVersion();

        $this->artisan('exercise-library:resolve-log-types', ['--no-interaction' => true])
            ->expectsOutputToContain('press: barbell → kettlebell')
            ->expectsOutputToContain('Re-resolved: 1')
            ->assertExitCode(0);

        $this->assertSame($versionBefore + 1, ExerciseLibraryChange::currentVersion());

        $change = ExerciseLibraryChange::query()->where('id', '>', $versionBefore)->sole();
        $this->assertSame('press', $change->canonical_name);
        $this->assertSame('update', $change->op);
        $this->assertSame(self::REASON, $change->reason);
        $this->assertSame(ExerciseLibraryChangeSource::Command->value, $change->source);
        $this->assertArrayNotHasKey('logType', $change->before);
        $this->assertArrayNotHasKey('logType', $change->after);

        $expected = $rowsBefore;
        $expected['press'] = ['log_type' => 'kettlebell', 'log_type_override' => null];
        $this->assertSame($expected, $this->rows());
    }

    #[Test]
    public function a_pull_since_the_old_version_sees_the_re_resolved_row(): void
    {
        $this->seedLibrary();
        $this->pressesBecomeKettlebell();
        $versionBefore = ExerciseLibraryChange::currentVersion();

        $this->artisan('exercise-library:resolve-log-types', ['--no-interaction' => true])->assertExitCode(0);

        $pull = app(ExerciseLibraryPullService::class)->pull($versionBefore);
        $this->assertFalse($pull['full']);
        $this->assertSame(['press'], array_column($pull['records'], 'id'));
        $this->assertArrayNotHasKey('logType', $pull['records'][0]);
    }

    #[Test]
    public function a_row_with_lift_logs_across_families_takes_the_new_log_type(): void
    {
        $this->seedLibrary();
        $this->squatsBecomeStaticHolds();
        $versionBefore = ExerciseLibraryChange::currentVersion();

        $this->artisan('exercise-library:resolve-log-types', ['--no-interaction' => true])
            ->expectsOutputToContain('back_squat: barbell → static-hold')
            ->expectsOutputToContain('box_squat: barbell → static-hold')
            ->expectsOutputToContain('Re-resolved: 2')
            ->doesntExpectOutputToContain('Kept as an override')
            ->assertExitCode(0);

        $backSquat = $this->standardRow('back_squat');
        $this->assertSame('static-hold', $backSquat->log_type);
        $this->assertNull($backSquat->log_type_override);

        $boxSquat = $this->standardRow('box_squat');
        $this->assertSame('static-hold', $boxSquat->log_type);
        $this->assertNull($boxSquat->log_type_override);

        $changes = ExerciseLibraryChange::query()->where('id', '>', $versionBefore)->orderBy('canonical_name')->get();
        $this->assertSame(['back_squat', 'box_squat'], $changes->pluck('canonical_name')->all());
        $this->assertSame([self::REASON, self::REASON], $changes->pluck('reason')->all());
        $this->assertSame($versionBefore + 2, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function check_lists_a_row_with_lift_logs_across_families_too_and_writes_nothing(): void
    {
        $this->seedLibrary();
        $this->squatsBecomeStaticHolds();
        $rowsBefore = $this->rows();
        $versionBefore = ExerciseLibraryChange::currentVersion();

        $this->artisan('exercise-library:resolve-log-types', ['--check' => true, '--no-interaction' => true])
            ->expectsOutputToContain('back_squat: barbell → static-hold')
            ->expectsOutputToContain('box_squat: barbell → static-hold')
            ->assertExitCode(0);

        $this->assertSame($rowsBefore, $this->rows());
        $this->assertSame($versionBefore, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function every_standard_log_type_change_has_a_history_row_and_a_second_run_does_nothing(): void
    {
        $this->seedLibrary();
        $this->changeRules([
            ['logType' => 'static-hold', 'when' => [['field' => 'motion', 'has' => 'squat']]],
            ['logType' => 'kettlebell', 'when' => [['field' => 'equipment', 'has' => 'barbell'], ['field' => 'motion', 'has' => 'push']]],
        ]);
        $rowsBefore = $this->rows();
        $versionBefore = ExerciseLibraryChange::currentVersion();

        $this->artisan('exercise-library:resolve-log-types', ['--no-interaction' => true])->assertExitCode(0);

        $rowsAfter = $this->rows();
        $changes = ExerciseLibraryChange::query()->where('id', '>', $versionBefore)->get()->keyBy('canonical_name');
        foreach ($rowsAfter as $id => $row) {
            if ($row === $rowsBefore[$id]) {
                $this->assertArrayNotHasKey($id, $changes->all(), "{$id} did not change but has a history row");

                continue;
            }

            $this->assertTrue($changes->has($id), "{$id}'s log type changed without a history row");
            $this->assertArrayNotHasKey('logType', $changes[$id]->after);
            $this->assertSame(self::REASON, $changes[$id]->reason);
        }
        $this->assertSame($rowsBefore['my_press'], $rowsAfter['my_press']);

        $versionAfter = ExerciseLibraryChange::currentVersion();
        $this->artisan('exercise-library:resolve-log-types', ['--no-interaction' => true])
            ->expectsOutputToContain('Re-resolved: 0')
            ->assertExitCode(0);
        $this->assertSame($versionAfter, ExerciseLibraryChange::currentVersion());
        $this->assertSame($rowsAfter, $this->rows());
    }
}
