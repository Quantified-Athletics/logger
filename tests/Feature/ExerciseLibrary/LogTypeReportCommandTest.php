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
 * #81 S5: `exercise-library:log-types` reports, for every standard row, its stored log type, the one the
 * rules derive now, and its lift-log count, then the counts. #83 adds the log type its logs fit (the most
 * frequent among them). Since #132 there is no override: a stored log type that differs from the
 * derived one is stale, left by a rules change. `--json` prints the same as JSON. It only reads.
 */
class LogTypeReportCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A small library: three rows whose stored log type is the derived one and one left stale by a
     * rules change. An athlete's row and a gym's row are left out of the report.
     */
    private function seedLibrary(): void
    {
        $backSquat = Exercise::create(['name' => 'Back Squat', 'canonical_name' => 'back_squat',
            'equipment' => ['barbell'], 'motion' => 'squat']);
        Exercise::create(['name' => 'Dumbbell Press', 'canonical_name' => 'dumbbell_press',
            'equipment' => ['dumbbells']]);
        $plank = Exercise::create(['name' => 'Plank', 'canonical_name' => 'plank', 'motion' => 'isometric']);
        Exercise::query()->whereKey($plank->id)->toBase()->update(['log_type' => 'barbell']);
        Exercise::create(['name' => 'Farmer Carry', 'canonical_name' => 'farmer_carry',
            'equipment' => ['kettlebells'], 'motion' => 'carry']);

        $athlete = User::factory()->create();
        Exercise::create(['name' => 'My Lift', 'canonical_name' => 'my_lift', 'user_id' => $athlete->id,
            'equipment' => ['barbell']]);
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Exercise::create(['name' => 'Gym Lift', 'canonical_name' => 'gym_lift', 'gym_id' => 'flagship',
            'equipment' => ['sled-push']]);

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
                ['canonical_name' => 'back_squat', 'log_type' => 'barbell', 'derived' => 'barbell', 'lift_logs' => 2, 'logs_fit' => null],
                ['canonical_name' => 'dumbbell_press', 'log_type' => 'dual-dumbbell', 'derived' => 'dual-dumbbell', 'lift_logs' => 0, 'logs_fit' => null],
                ['canonical_name' => 'farmer_carry', 'log_type' => 'weighted-carry-2-kb', 'derived' => 'weighted-carry-2-kb', 'lift_logs' => 0, 'logs_fit' => null],
                ['canonical_name' => 'plank', 'log_type' => 'barbell', 'derived' => 'static-hold', 'lift_logs' => 2, 'logs_fit' => 'barbell'],
            ],
            'counts' => ['standard' => 4, 'stale' => 1],
        ], $this->jsonReport());
    }

    #[Test]
    public function the_table_report_prints_the_same_rows_and_counts(): void
    {
        $this->seedLibrary();

        $this->artisan('exercise-library:log-types', ['--no-interaction' => true])
            ->expectsTable(
                ['canonical_name', 'log type', 'derived', 'lift logs', 'logs fit'],
                [
                    ['back_squat', 'barbell', 'barbell', '2', '-'],
                    ['dumbbell_press', 'dual-dumbbell', 'dual-dumbbell', '0', '-'],
                    ['farmer_carry', 'weighted-carry-2-kb', 'weighted-carry-2-kb', '0', '-'],
                    ['plank', 'barbell', 'static-hold', '2', 'barbell'],
                ],
            )
            ->expectsOutputToContain('Standard rows: 4')
            ->expectsOutputToContain('Stale (stored is not derived): 1')
            ->assertExitCode(0);
    }

    #[Test]
    public function an_empty_library_reports_zero_counts(): void
    {
        $this->assertSame(['rows' => [], 'counts' => ['standard' => 0, 'stale' => 0]], $this->jsonReport());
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
