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
 * Every PR row stores its slot, the engine's bucket key as field=value pairs (#119 S1), on the save path
 * and the rebuild path alike, while rep_count and weight keep the values they had before.
 */
class PrSlotIsStoredTest extends TestCase
{
    use RefreshDatabase;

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
     * The live PR rows on a log, ordered by type and slot: [type, slot, rep_count, weight].
     *
     * @return array<int, array{0: string, 1: ?string, 2: ?int, 3: ?string}>
     */
    private function rows(LiftLog $log): array
    {
        return PersonalRecord::query()
            ->where('lift_log_id', $log->id)
            ->get()
            ->map(fn (PersonalRecord $pr): array => [
                $pr->pr_type,
                $pr->pr_slot,
                $pr->rep_count === null ? null : (int) $pr->rep_count,
                $pr->weight === null ? null : number_format((float) $pr->weight, 2, '.', ''),
            ])
            ->sortBy(fn (array $row): string => $row[0].'#'.$row[1])
            ->values()
            ->all();
    }

    /**
     * The rows the rebuild paths write for the same PRs: the live rebuild over the stored rows, the batch
     * rebuild over the stored rows, and the live rebuild again after every PR row was removed, so each
     * row is inserted afresh.
     *
     * @return array<string, array<int, array{0: string, 1: ?string, 2: ?int, 3: ?string}>>
     */
    private function rebuiltRows(Exercise $exercise, LiftLog $log): array
    {
        $service = app(PRRecalculationService::class);

        $service->recalculateAllPRsForExercise($this->athlete->id, $exercise->id);
        $live = $this->rows($log);

        $service->recalculateAllPRsBatch(null, [$exercise->id]);
        $batch = $this->rows($log);

        PersonalRecord::withTrashed()->where('exercise_id', $exercise->id)->forceDelete();
        $service->recalculateAllPRsForExercise($this->athlete->id, $exercise->id);
        $inserted = $this->rows($log);

        return ['live' => $live, 'batch' => $batch, 'inserted' => $inserted];
    }

    private function assertRebuildWritesTheSameRows(Exercise $exercise, LiftLog $log, array $saved): void
    {
        foreach ($this->rebuiltRows($exercise, $log) as $path => $rows) {
            $this->assertSame($saved, $rows, "The {$path} rebuild writes the same slots as the save");
        }
    }

    #[Test]
    public function a_speed_log_at_one_load_over_two_distances_stores_one_slot_per_distance(): void
    {
        $sled = Exercise::factory()->create(['user_id' => null, 'log_type' => 'sled']);
        $sets = fn (int $short, int $long): array => [
            ['weight' => 220, 'distance' => 40, 'distance_unit' => 'm', 'time' => $short],
            ['weight' => 220, 'distance' => 80, 'distance_unit' => 'm', 'time' => $long],
        ];
        $this->saveLog($sled, '2026-11-01 09:00', $sets(20, 50));
        $second = $this->saveLog($sled, '2026-11-08 09:00', $sets(18, 45));

        $speed = array_values(array_filter($this->rows($second), fn (array $row): bool => $row[0] === 'speed'));

        $this->assertSame([
            ['speed', 'load=220;distance=40', null, '220.00'],
            ['speed', 'load=220;distance=80', null, '220.00'],
        ], $speed);
        $this->assertRebuildWritesTheSameRows($sled, $second, $this->rows($second));
    }

    #[Test]
    public function a_barbell_log_stores_reps_slots_for_rep_maxes_and_load_slots_for_hypertrophy_and_density(): void
    {
        $bench = Exercise::factory()->create(['user_id' => null, 'log_type' => 'barbell']);
        $this->saveLog($bench, '2026-11-01 09:00', [['weight' => 200, 'reps' => 5]]);
        $second = $this->saveLog($bench, '2026-11-08 09:00', [
            ['weight' => 200, 'reps' => 5],
            ['weight' => 200, 'reps' => 5],
            ['weight' => 210, 'reps' => 3],
        ]);

        $this->assertSame([
            ['density', 'load=200', null, '200.00'],
            ['hypertrophy', 'load=200', null, '200.00'],
            ['rep_specific', 'reps=3', 3, '210.00'],
            ['volume', '', null, null],
        ], $this->rows($second));
        $this->assertRebuildWritesTheSameRows($bench, $second, $this->rows($second));
    }

    #[Test]
    public function a_static_hold_stores_a_time_slot_for_density_and_the_empty_slot_for_consistency(): void
    {
        $plank = Exercise::factory()->create(['user_id' => null, 'log_type' => 'static-hold']);
        $this->saveLog($plank, '2026-11-01 09:00', [['time' => 60]]);
        $second = $this->saveLog($plank, '2026-11-08 09:00', [['time' => 60], ['time' => 60]]);

        $this->assertSame([
            ['consistency', '', 2, null],
            ['density', 'time=60', 60, null],
            ['volume', '', null, null],
        ], $this->rows($second));
        $this->assertRebuildWritesTheSameRows($plank, $second, $this->rows($second));
    }

    #[Test]
    public function a_cardio_log_stores_a_rounds_slot_for_its_distance_per_round(): void
    {
        $run = Exercise::factory()->create(['user_id' => null, 'log_type' => 'cardio-distance']);
        $log = $this->saveLog($run, '2026-11-01 09:00', [
            ['distance' => 400, 'distance_unit' => 'm'],
            ['distance' => 400, 'distance_unit' => 'm'],
            ['distance' => 400, 'distance_unit' => 'm'],
        ]);

        $this->assertSame([
            ['endurance', '', null, null],
            ['rep_specific', 'rounds=3', 3, null],
            ['volume', '', null, null],
        ], $this->rows($log));
        $this->assertRebuildWritesTheSameRows($run, $log, $this->rows($log));
    }

    #[Test]
    public function a_rebuild_replaces_a_row_that_has_no_slot_with_one_that_has_it(): void
    {
        $bench = Exercise::factory()->create(['user_id' => null, 'log_type' => 'barbell']);
        $log = $this->saveLog($bench, '2026-11-01 09:00', [['weight' => 200, 'reps' => 5]]);
        $saved = $this->rows($log);
        $ids = PersonalRecord::query()->where('lift_log_id', $log->id)->orderBy('id')->pluck('id')->all();
        PersonalRecord::query()->where('lift_log_id', $log->id)->update(['pr_slot' => null]);

        app(PRRecalculationService::class)->recalculateAllPRsForExercise($this->athlete->id, $bench->id);

        $this->assertSame($saved, $this->rows($log), 'The live rows have their slots');
        $this->assertSame([], array_intersect($ids, PersonalRecord::query()->where('lift_log_id', $log->id)->pluck('id')->all()), 'A row without a slot has no key, so none is kept (#120)');
        $this->assertSame($ids, PersonalRecord::onlyTrashed()->where('lift_log_id', $log->id)->orderBy('id')->pluck('id')->all(), 'They are soft-deleted, never hard-deleted');
    }
}
