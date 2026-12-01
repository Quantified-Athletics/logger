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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #119 S2: `prs:fill-slots` sets the slot on stored PR rows that have none, in place. Each row takes the
 * slot of the PR the engine computes on its log with the same type and value; a row matching none, or more
 * than one, is left null and listed. `--dry-run` writes nothing. The command never creates or deletes a row.
 */
class FillPrSlotsTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'prs:fill-slots';

    private User $athlete;

    protected function setUp(): void
    {
        parent::setUp();
        $this->athlete = User::factory()->create();
    }

    /**
     * Saves one log of the given sets and runs PR detection on it, as a completed log does.
     *
     * @param  array<int, array<string, mixed>>  $sets
     */
    private function saveLog(Exercise $exercise, string $loggedAt, array $sets): LiftLog
    {
        $log = LiftLog::factory()->create([
            'user_id' => $this->athlete->id,
            'exercise_id' => $exercise->id,
            'logged_at' => Carbon::parse($loggedAt),
            'is_pr' => false,
            'pr_count' => 0,
        ]);
        foreach ($sets as $set) {
            LiftSet::factory()->create(array_merge([
                'lift_log_id' => $log->id,
                'weight' => 0,
                'unit' => 'lbs',
                'reps' => 0,
            ], $set));
        }

        app(DetectAndRecordPRs::class)->handle(new LiftLogCompleted($log));

        return $log;
    }

    /**
     * Every stored PR row, trashed ones included, as id => [slot, every other column].
     *
     * @return array<int, array{slot: ?string, rest: array<string, mixed>}>
     */
    private function storedRows(): array
    {
        return PersonalRecord::withTrashed()->orderBy('id')->toBase()->get()
            ->mapWithKeys(function (object $row): array {
                $columns = (array) $row;
                $slot = $columns['pr_slot'];
                unset($columns['pr_slot']);

                return [$row->id => ['slot' => $slot, 'rest' => $columns]];
            })
            ->all();
    }

    /**
     * Clears every row's slot, as on rows stored before the column existed, and returns the slots the save
     * path wrote, by id.
     *
     * @return array<int, string>
     */
    private function clearSlots(): array
    {
        $written = PersonalRecord::withTrashed()->orderBy('id')->pluck('pr_slot', 'id')->all();
        PersonalRecord::withTrashed()->toBase()->update(['pr_slot' => null]);

        return $written;
    }

    private function bench(): Exercise
    {
        return Exercise::factory()->create(['user_id' => null, 'log_type' => 'barbell']);
    }

    #[Test]
    public function the_dry_run_writes_nothing_and_reports_the_counts(): void
    {
        $bench = $this->bench();
        $this->saveLog($bench, '2026-11-01 09:00', [['weight' => 200, 'reps' => 5]]);
        $this->clearSlots();
        $before = $this->storedRows();
        $total = count($before);
        $this->assertGreaterThan(0, $total);

        $this->artisan(self::COMMAND, ['--dry-run' => true, '--no-interaction' => true])
            ->expectsOutputToContain("Would fill {$total} row(s); 0 left null.")
            ->expectsOutputToContain('Dry run: nothing was written.')
            ->assertSuccessful();

        $this->assertSame($before, $this->storedRows());
    }

    #[Test]
    public function the_real_run_fills_each_row_in_place_and_keeps_its_activity(): void
    {
        $bench = $this->bench();
        $this->saveLog($bench, '2026-11-01 09:00', [['weight' => 200, 'reps' => 5]]);
        $this->saveLog($bench, '2026-11-08 09:00', [
            ['weight' => 200, 'reps' => 5],
            ['weight' => 200, 'reps' => 5],
            ['weight' => 210, 'reps' => 3],
        ]);
        $written = $this->clearSlots();
        $before = $this->storedRows();
        $firstId = array_key_first($before);
        $friend = User::factory()->create();
        $highFive = PRHighFive::create(['user_id' => $friend->id, 'personal_record_id' => $firstId]);

        $this->artisan(self::COMMAND, ['--no-interaction' => true])
            ->expectsOutputToContain('Filled '.count($before).' row(s); 0 left null.')
            ->assertSuccessful();

        $after = $this->storedRows();
        $this->assertSame(array_keys($before), array_keys($after), 'No row is created or deleted, and none changes id');
        foreach ($after as $id => $row) {
            $this->assertSame($written[$id], $row['slot'], "PR {$id} takes the slot the save path wrote");
            $this->assertSame($before[$id]['rest'], $row['rest'], "PR {$id} changes nothing but its slot");
        }
        $this->assertSame($firstId, $highFive->fresh()->personal_record_id);
    }

    #[Test]
    public function two_speed_rows_on_one_log_get_their_two_distances(): void
    {
        $sled = Exercise::factory()->create(['user_id' => null, 'log_type' => 'sled']);
        $sets = fn (int $short, int $long): array => [
            ['weight' => 220, 'distance' => 40, 'distance_unit' => 'm', 'time' => $short],
            ['weight' => 220, 'distance' => 80, 'distance_unit' => 'm', 'time' => $long],
        ];
        $this->saveLog($sled, '2026-11-01 09:00', $sets(20, 50));
        $second = $this->saveLog($sled, '2026-11-08 09:00', $sets(18, 45));
        $this->clearSlots();

        Artisan::call(self::COMMAND, ['--no-interaction' => true]);

        $speed = PersonalRecord::query()->where('lift_log_id', $second->id)->where('pr_type', 'speed')
            ->orderBy('pr_slot')->pluck('pr_slot')->all();
        $this->assertSame(['load=220;distance=40', 'load=220;distance=80'], $speed);
    }

    #[Test]
    public function a_trashed_row_is_filled(): void
    {
        $bench = $this->bench();
        $log = $this->saveLog($bench, '2026-11-01 09:00', [['weight' => 200, 'reps' => 5]]);
        $written = $this->clearSlots();
        $trashed = PersonalRecord::query()->where('lift_log_id', $log->id)->where('pr_type', 'rep_specific')->firstOrFail();
        $trashed->delete();

        Artisan::call(self::COMMAND, ['--no-interaction' => true]);

        $filled = PersonalRecord::withTrashed()->findOrFail($trashed->id);
        $this->assertTrue($filled->trashed());
        $this->assertSame('reps=5', $filled->pr_slot);
        $this->assertSame($written[$trashed->id], $filled->pr_slot);
    }

    #[Test]
    public function a_row_matching_no_computed_pr_is_left_null_and_listed(): void
    {
        $bench = $this->bench();
        $log = $this->saveLog($bench, '2026-11-01 09:00', [['weight' => 200, 'reps' => 5]]);
        $this->clearSlots();
        $stray = PersonalRecord::factory()->create([
            'user_id' => $this->athlete->id,
            'exercise_id' => $bench->id,
            'lift_log_id' => $log->id,
            'pr_type' => 'one_rm',
            'rep_count' => null,
            'weight' => null,
            'value' => 999,
            'pr_slot' => null,
        ]);
        $filled = PersonalRecord::withTrashed()->count() - 1;

        $this->artisan(self::COMMAND, ['--no-interaction' => true])
            ->expectsOutputToContain("PR {$stray->id} (one_rm on log {$log->id}, value 999.00): no computed PR matches")
            ->expectsOutputToContain("Filled {$filled} row(s); 1 left null.")
            ->assertSuccessful();

        $this->assertNull($stray->fresh()->pr_slot);
        $this->assertSame($filled, PersonalRecord::withTrashed()->whereNotNull('pr_slot')->count());
    }

    #[Test]
    public function a_row_on_a_soft_deleted_exercise_is_filled(): void
    {
        $bench = $this->bench();
        $this->saveLog($bench, '2026-11-01 09:00', [['weight' => 200, 'reps' => 5]]);
        $written = $this->clearSlots();
        $bench->delete();

        Artisan::call(self::COMMAND, ['--no-interaction' => true]);

        $this->assertSame($written, PersonalRecord::withTrashed()->orderBy('id')->pluck('pr_slot', 'id')->all());
    }

    #[Test]
    public function a_row_matching_more_than_one_computed_pr_is_left_null_and_listed(): void
    {
        $bench = $this->bench();
        $this->saveLog($bench, '2026-11-01 09:00', [['weight' => 200, 'reps' => 5], ['weight' => 210, 'reps' => 3]]);
        $log = $this->saveLog($bench, '2026-11-08 09:00', [
            ['weight' => 200, 'reps' => 5],
            ['weight' => 200, 'reps' => 5],
            ['weight' => 210, 'reps' => 3],
            ['weight' => 210, 'reps' => 3],
        ]);
        $this->clearSlots();
        $density = PersonalRecord::query()->where('lift_log_id', $log->id)->where('pr_type', 'density')
            ->orderBy('id')->get();
        $this->assertCount(2, $density);

        $command = $this->artisan(self::COMMAND, ['--no-interaction' => true]);
        foreach ($density as $row) {
            $command->expectsOutputToContain("PR {$row->id} (density on log {$log->id}, value 2.00): 2 computed PRs match");
        }
        $command->assertSuccessful()->run();

        foreach ($density as $row) {
            $this->assertNull($row->fresh()->pr_slot);
        }
    }

    #[Test]
    public function a_row_that_already_has_a_slot_is_left_as_it_is(): void
    {
        $bench = $this->bench();
        $log = $this->saveLog($bench, '2026-11-01 09:00', [['weight' => 200, 'reps' => 5]]);
        $this->clearSlots();
        $kept = PersonalRecord::query()->where('lift_log_id', $log->id)->where('pr_type', 'one_rm')->firstOrFail();
        PersonalRecord::query()->whereKey($kept->id)->toBase()->update(['pr_slot' => 'set-by-hand']);

        Artisan::call(self::COMMAND, ['--no-interaction' => true]);

        $this->assertSame('set-by-hand', $kept->fresh()->pr_slot);
    }
}
