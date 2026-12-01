<?php

namespace App\Console\Commands;

use App\ExerciseLibrary\LogTypeReportService;
use Illuminate\Console\Command;

/**
 * Reports the standard exercises' log types (#81 S5): override, derived, resolved, whether override and
 * derived share a PR family, lift-log counts and the log type the logs fit, then the counts. `--gyms`
 * reports the live gym rows instead (#83 S4), each resolved on its layered record. Read-only. `--json`
 * prints the same as JSON.
 */
class ReportExerciseLogTypes extends Command
{
    protected $signature = 'exercise-library:log-types {--json : Print the report as JSON}
        {--gyms : Report the gym rows instead of the standard rows}';

    protected $description = 'Report each standard (or, with --gyms, gym) exercise\'s override, derived and resolved log type (read-only)';

    public function handle(LogTypeReportService $reportService): int
    {
        $report = $this->option('gyms') ? $reportService->gymReport() : $reportService->report();

        if ($this->option('json')) {
            $this->line(json_encode(
                $report,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ));

            return self::SUCCESS;
        }

        if ($this->option('gyms')) {
            $this->printGymReport($report);

            return self::SUCCESS;
        }

        $this->table(
            ['canonical_name', 'override', 'derived', 'resolved', 'same family', 'lift logs', 'logs fit'],
            array_map(fn (array $row): array => [
                $row['canonical_name'] ?? '-',
                $row['override'] ?? '-',
                $row['derived'],
                $row['resolved'],
                match ($row['same_family']) {
                    true => 'yes',
                    false => 'no',
                    null => '-',
                },
                (string) $row['lift_logs'],
                $row['logs_fit'] ?? '-',
            ], $report['rows']),
        );

        $counts = $report['counts'];
        $this->line("Standard rows: {$counts['standard']}");
        $this->line("Overridden: {$counts['overridden']}");
        $this->line("Override equals derived: {$counts['override_equals_derived']}");
        $this->line("Override in the same PR family: {$counts['override_in_same_family']}");
        $this->line("Override in another PR family: {$counts['override_in_other_family']} (with lift logs: {$counts['override_in_other_family_with_lift_logs']})");

        return self::SUCCESS;
    }

    /**
     * @param  array{rows: list<array<string, mixed>>, counts: array<string, int>}  $report
     */
    private function printGymReport(array $report): void
    {
        $this->table(
            ['gym', 'canonical_name', 'kind', 'gym override', 'standard override', 'derived', 'resolved', 'lift logs', 'logs fit'],
            array_map(fn (array $row): array => [
                $row['gym'],
                $row['canonical_name'] ?? '-',
                $row['kind'],
                $row['gym_override'] ?? '-',
                $row['standard_override'] ?? '-',
                $row['derived'],
                $row['resolved'],
                (string) $row['lift_logs'],
                $row['logs_fit'] ?? '-',
            ], $report['rows']),
        );

        $counts = $report['counts'];
        $this->line("Gym rows: {$counts['gym_rows']} (gym-only: {$counts['gym_only']}, diff: {$counts['diff']})");
        $this->line("Resolved by the gym's override: {$counts['resolved_by_gym_override']}");
        $this->line("Resolved by the standard's override: {$counts['resolved_by_standard_override']}");
        $this->line("Resolved by the rules: {$counts['resolved_by_rules']} (bodyweight: {$counts['resolved_bodyweight_by_rules']})");
        $this->line("With lift logs: {$counts['with_lift_logs']}");
    }
}
