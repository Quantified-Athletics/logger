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
 * #83 S4: `exercise-library:log-types --gyms` reports every live gym row: its gym, `canonical_name`,
 * whether it is gym-only or a diff on a live standard row, the gym's override, the standard's override,
 * the log type the rules derive from its layered record, the resolved log type, its lift-log count and
 * the log type its logs fit. `--json` prints the same as JSON. It only reads.
 */
class GymLogTypeReportCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Two gyms: gym-only rows (one thin), diff rows resolved by the rules, by the standard's override and
     * by the gym's own override, a diff row on a deleted standard row, and a removed gym row.
     */
    private function seedGyms(): void
    {
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Gym::create(['id' => 'north', 'name' => 'North']);

        Exercise::create(['name' => 'Db Row', 'canonical_name' => 'db_row', 'equipment' => ['dumbbells']]);
        Exercise::create(['name' => 'Plank', 'canonical_name' => 'plank', 'motion' => 'isometric',
            'log_type_override' => 'barbell']);
        Exercise::create(['name' => 'Old Lift', 'canonical_name' => 'old_lift', 'equipment' => ['dumbbells']])->delete();

        Exercise::create(['name' => 'Carry', 'canonical_name' => 'gym_carry', 'gym_id' => 'flagship',
            'equipment' => ['kettlebells'], 'motion' => 'carry']);
        Exercise::create(['name' => 'DB Press', 'canonical_name' => 'gym_db_press', 'gym_id' => 'flagship',
            'equipment' => []]);
        Exercise::create(['canonical_name' => 'db_row', 'gym_id' => 'flagship', 'equipment' => ['dumbbell']]);
        Exercise::create(['canonical_name' => 'old_lift', 'gym_id' => 'flagship', 'equipment' => ['barbell']]);
        Exercise::create(['name' => 'Gone', 'canonical_name' => 'gym_gone', 'gym_id' => 'flagship'])->delete();

        Exercise::create(['canonical_name' => 'plank', 'gym_id' => 'north']);
        $sledRow = Exercise::create(['canonical_name' => 'db_row', 'gym_id' => 'north', 'log_type_override' => 'sled']);

        $this->logOn($sledRow, 'sled');
        $this->logOn($sledRow, 'sled')->delete();
    }

    private function logOn(Exercise $exercise, ?string $logType): LiftLog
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
        $this->assertSame(0, Artisan::call('exercise-library:log-types', ['--gyms' => true, '--json' => true, '--no-interaction' => true]));

        $decoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    #[Test]
    public function the_json_report_lists_every_live_gym_row_and_the_counts(): void
    {
        $this->seedGyms();

        $this->assertSame([
            'rows' => [
                ['gym' => 'flagship', 'canonical_name' => 'db_row', 'kind' => 'diff', 'gym_override' => null,
                    'standard_override' => null, 'derived' => 'single-dumbbell', 'resolved' => 'single-dumbbell',
                    'lift_logs' => 0, 'logs_fit' => null],
                ['gym' => 'flagship', 'canonical_name' => 'gym_carry', 'kind' => 'gym-only', 'gym_override' => null,
                    'standard_override' => null, 'derived' => 'weighted-carry-2-kb', 'resolved' => 'weighted-carry-2-kb',
                    'lift_logs' => 0, 'logs_fit' => null],
                ['gym' => 'flagship', 'canonical_name' => 'gym_db_press', 'kind' => 'gym-only', 'gym_override' => null,
                    'standard_override' => null, 'derived' => 'bodyweight', 'resolved' => 'bodyweight',
                    'lift_logs' => 0, 'logs_fit' => null],
                ['gym' => 'flagship', 'canonical_name' => 'old_lift', 'kind' => 'gym-only', 'gym_override' => null,
                    'standard_override' => null, 'derived' => 'barbell', 'resolved' => 'barbell',
                    'lift_logs' => 0, 'logs_fit' => null],
                ['gym' => 'north', 'canonical_name' => 'db_row', 'kind' => 'diff', 'gym_override' => 'sled',
                    'standard_override' => null, 'derived' => 'dual-dumbbell', 'resolved' => 'sled',
                    'lift_logs' => 2, 'logs_fit' => 'sled'],
                ['gym' => 'north', 'canonical_name' => 'plank', 'kind' => 'diff', 'gym_override' => null,
                    'standard_override' => 'barbell', 'derived' => 'static-hold', 'resolved' => 'barbell',
                    'lift_logs' => 0, 'logs_fit' => null],
            ],
            'counts' => [
                'gym_rows' => 6,
                'gym_only' => 3,
                'diff' => 3,
                'resolved_by_gym_override' => 1,
                'resolved_by_standard_override' => 1,
                'resolved_by_rules' => 4,
                'resolved_bodyweight_by_rules' => 1,
                'with_lift_logs' => 1,
            ],
        ], $this->jsonReport());
    }

    #[Test]
    public function the_table_report_prints_the_same_rows_and_counts(): void
    {
        $this->seedGyms();

        $this->artisan('exercise-library:log-types', ['--gyms' => true, '--no-interaction' => true])
            ->expectsTable(
                ['gym', 'canonical_name', 'kind', 'gym override', 'standard override', 'derived', 'resolved', 'lift logs', 'logs fit'],
                [
                    ['flagship', 'db_row', 'diff', '-', '-', 'single-dumbbell', 'single-dumbbell', '0', '-'],
                    ['flagship', 'gym_carry', 'gym-only', '-', '-', 'weighted-carry-2-kb', 'weighted-carry-2-kb', '0', '-'],
                    ['flagship', 'gym_db_press', 'gym-only', '-', '-', 'bodyweight', 'bodyweight', '0', '-'],
                    ['flagship', 'old_lift', 'gym-only', '-', '-', 'barbell', 'barbell', '0', '-'],
                    ['north', 'db_row', 'diff', 'sled', '-', 'dual-dumbbell', 'sled', '2', 'sled'],
                    ['north', 'plank', 'diff', '-', 'barbell', 'static-hold', 'barbell', '0', '-'],
                ],
            )
            ->expectsOutputToContain('Gym rows: 6 (gym-only: 3, diff: 3)')
            ->expectsOutputToContain("Resolved by the gym's override: 1")
            ->expectsOutputToContain("Resolved by the standard's override: 1")
            ->expectsOutputToContain('Resolved by the rules: 4 (bodyweight: 1)')
            ->expectsOutputToContain('With lift logs: 1')
            ->assertExitCode(0);
    }

    #[Test]
    public function no_gym_rows_report_zero_counts(): void
    {
        Exercise::create(['name' => 'Db Row', 'canonical_name' => 'db_row', 'equipment' => ['dumbbells']]);

        $this->assertSame([
            'rows' => [],
            'counts' => [
                'gym_rows' => 0,
                'gym_only' => 0,
                'diff' => 0,
                'resolved_by_gym_override' => 0,
                'resolved_by_standard_override' => 0,
                'resolved_by_rules' => 0,
                'resolved_bodyweight_by_rules' => 0,
                'with_lift_logs' => 0,
            ],
        ], $this->jsonReport());
    }

    #[Test]
    public function the_gym_report_writes_nothing(): void
    {
        $this->seedGyms();
        $before = [
            'exercises' => Exercise::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
            'lift_logs' => LiftLog::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
        ];

        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $this->jsonReport();
        Artisan::call('exercise-library:log-types', ['--gyms' => true, '--no-interaction' => true]);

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
