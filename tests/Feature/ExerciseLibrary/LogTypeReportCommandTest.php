<?php

namespace Tests\Feature\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #81 S5: `exercise-library:log-types` reports, for every standard row, its override, the log type the
 * rules derive, the resolved log type, whether override and derived are in the same PR family, and its
 * lift-log count, then the counts. #83 adds the log type its logs fit (the most frequent among them). `--json` prints the same as JSON. It only reads.
 */
class LogTypeReportCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A small library: an override that equals the derivation, one in the same PR family, one in
     * another family with lift logs, and a row with no override. An athlete's row and a gym's row are
     * left out of the report.
     */
    private function seedLibrary(): void
    {
        $backSquat = Exercise::create(['name' => 'Back Squat', 'canonical_name' => 'back_squat',
            'equipment' => ['barbell'], 'motion' => 'squat', 'log_type_override' => 'barbell']);
        Exercise::create(['name' => 'Dumbbell Press', 'canonical_name' => 'dumbbell_press',
            'equipment' => ['barbell'], 'log_type_override' => 'dual-dumbbell']);
        $plank = Exercise::create(['name' => 'Plank', 'canonical_name' => 'plank',
            'motion' => 'isometric', 'log_type_override' => 'barbell']);
        Exercise::create(['name' => 'Farmer Carry', 'canonical_name' => 'farmer_carry',
            'equipment' => ['kettlebells'], 'motion' => 'carry']);

        $athlete = User::factory()->create();
        Exercise::create(['name' => 'My Lift', 'canonical_name' => 'my_lift', 'user_id' => $athlete->id,
            'equipment' => ['barbell']]);
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Exercise::create(['name' => 'Gym Lift', 'canonical_name' => 'gym_lift', 'gym_id' => 'flagship',
            'log_type_override' => 'sled']);

        $this->logOn($backSquat);
        $this->logOn($backSquat);
        $this->logOn($plank, 'barbell');
        $this->logOn($plank)->delete();
    }

    private function logOn(Exercise $exercise, ?string $logType = null): LiftLog
    {
        return LiftLog::create([
            'user_id' => User::factory()->create()->id,
            'exercise_id' => $exercise->id,
            'log_type' => $logType,
            'logged_at' => Carbon::parse('2026-11-01 09:00:00'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonReport(): array
    {
        $this->assertSame(0, Artisan::call('exercise-library:log-types', ['--json' => true, '--no-interaction' => true]));

        $decoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    #[Test]
    public function the_json_report_lists_every_standard_row_and_the_counts(): void
    {
        $this->seedLibrary();

        $this->assertSame([
            'rows' => [
                ['canonical_name' => 'back_squat', 'override' => 'barbell', 'derived' => 'barbell',
                    'resolved' => 'barbell', 'same_family' => true, 'lift_logs' => 2, 'logs_fit' => null],
                ['canonical_name' => 'dumbbell_press', 'override' => 'dual-dumbbell', 'derived' => 'barbell',
                    'resolved' => 'dual-dumbbell', 'same_family' => true, 'lift_logs' => 0, 'logs_fit' => null],
                ['canonical_name' => 'farmer_carry', 'override' => null, 'derived' => 'weighted-carry-2-kb',
                    'resolved' => 'weighted-carry-2-kb', 'same_family' => null, 'lift_logs' => 0, 'logs_fit' => null],
                ['canonical_name' => 'plank', 'override' => 'barbell', 'derived' => 'static-hold',
                    'resolved' => 'barbell', 'same_family' => false, 'lift_logs' => 2, 'logs_fit' => 'barbell'],
            ],
            'counts' => [
                'standard' => 4,
                'overridden' => 3,
                'override_equals_derived' => 1,
                'override_in_same_family' => 1,
                'override_in_other_family' => 1,
                'override_in_other_family_with_lift_logs' => 1,
            ],
        ], $this->jsonReport());
    }

    #[Test]
    public function the_table_report_prints_the_same_rows_and_counts(): void
    {
        $this->seedLibrary();

        $this->artisan('exercise-library:log-types', ['--no-interaction' => true])
            ->expectsTable(
                ['canonical_name', 'override', 'derived', 'resolved', 'same family', 'lift logs', 'logs fit'],
                [
                    ['back_squat', 'barbell', 'barbell', 'barbell', 'yes', '2', '-'],
                    ['dumbbell_press', 'dual-dumbbell', 'barbell', 'dual-dumbbell', 'yes', '0', '-'],
                    ['farmer_carry', '-', 'weighted-carry-2-kb', 'weighted-carry-2-kb', '-', '0', '-'],
                    ['plank', 'barbell', 'static-hold', 'barbell', 'no', '2', 'barbell'],
                ],
            )
            ->expectsOutputToContain('Standard rows: 4')
            ->expectsOutputToContain('Overridden: 3')
            ->expectsOutputToContain('Override equals derived: 1')
            ->expectsOutputToContain('Override in the same PR family: 1')
            ->expectsOutputToContain('Override in another PR family: 1 (with lift logs: 1)')
            ->assertExitCode(0);
    }

    #[Test]
    public function an_empty_library_reports_zero_counts(): void
    {
        $this->assertSame([
            'rows' => [],
            'counts' => [
                'standard' => 0,
                'overridden' => 0,
                'override_equals_derived' => 0,
                'override_in_same_family' => 0,
                'override_in_other_family' => 0,
                'override_in_other_family_with_lift_logs' => 0,
            ],
        ], $this->jsonReport());
    }

    #[Test]
    public function the_report_writes_nothing(): void
    {
        $this->seedLibrary();
        $before = [
            'exercises' => Exercise::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
            'lift_logs' => LiftLog::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
        ];

        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $this->jsonReport();
        Artisan::call('exercise-library:log-types', ['--no-interaction' => true]);

        $this->assertNotEmpty($statements);
        foreach ($statements as $sql) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $sql, "The report ran a statement that isn't a read: {$sql}");
        }
        $this->assertSame($before, [
            'exercises' => Exercise::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
            'lift_logs' => LiftLog::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
        ]);
    }
}
