<?php

namespace App\Console\Commands;

use App\ExerciseLibrary\LogTypeReportService;
use Illuminate\Console\Command;

/**
 * Reports the standard exercises' log types (#81 S5): the stored log type, the one the rules derive
 * now, lift-log counts and the log type the logs fit, then the counts. `--gyms` reports the live gym
 * rows instead (#83 S4), each derived on its layered record. `--drift` (#96) lists instead the
 * exercises with lift logs in another PR family than their log type. Read-only. `--json` prints the
 * same as JSON.
 */
class ReportExerciseLogTypes extends Command
{
    protected $signature = 'exercise-library:log-types {--json : Print the report as JSON}
        {--gyms : Report the gym rows instead of the standard rows}
        {--drift : List the lift logs in another PR family than their exercise}';

    protected $description = 'Report each standard (or, with --gyms, gym) exercise\'s stored and derived log type (read-only)';

    public function handle(LogTypeReportService $reportService): int
    {
        $report = match (true) {
            (bool) $this->option('drift') => $reportService->driftReport(),
            (bool) $this->option('gyms') => $reportService->gymReport(),
            default => $reportService->report(),
        };

        if ($this->option('json')) {
            $this->line(json_encode(
                $report,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ));

            return self::SUCCESS;
        }

        if ($this->option('drift')) {
            $this->printDriftReport($report);

            return self::SUCCESS;
        }

        if ($this->option('gyms')) {
            $this->printGymReport($report);

            return self::SUCCESS;
        }

        $this->table(
            ['canonical_name', 'log type', 'derived', 'lift logs', 'logs fit'],
            array_map(fn (array $row): array => [
                $row['canonical_name'] ?? '-',
                $row['log_type'] ?? '-',
                $row['derived'],
                (string) $row['lift_logs'],
                $row['logs_fit'] ?? '-',
            ], $report['rows']),
        );

        $counts = $report['counts'];
        $this->line("Standard rows: {$counts['standard']}");
        $this->line("Stale (stored is not derived): {$counts['stale']}");

        return self::SUCCESS;
    }

    /**
     * @param  array{rows: list<array<string, mixed>>, counts: array<string, int>}  $report
     */
    private function printGymReport(array $report): void
    {
        $this->table(
            ['gym', 'canonical_name', 'kind', 'log type', 'derived', 'lift logs', 'logs fit'],
            array_map(fn (array $row): array => [
                $row['gym'],
                $row['canonical_name'] ?? '-',
                $row['kind'],
                $row['log_type'] ?? '-',
                $row['derived'],
                (string) $row['lift_logs'],
                $row['logs_fit'] ?? '-',
            ], $report['rows']),
        );

        $counts = $report['counts'];
        $this->line("Gym rows: {$counts['gym_rows']} (gym-only: {$counts['gym_only']}, diff: {$counts['diff']})");
        $this->line("Stale (stored is not derived): {$counts['stale']}");
        $this->line("Bodyweight: {$counts['bodyweight']}");
        $this->line("With lift logs: {$counts['with_lift_logs']}");
    }

    /**
     * @param  array{drifted_logs: list<array<string, mixed>>}  $report
     */
    private function printDriftReport(array $report): void
    {
        $this->table(
            ['exercise', 'canonical_name', 'owner', 'log type', 'lift logs', 'in another PR family', 'their log types'],
            array_map(fn (array $row): array => [
                (string) $row['exercise_id'],
                $row['canonical_name'] ?? '-',
                $row['owner'],
                $row['log_type'] ?? '-',
                (string) $row['lift_logs'],
                (string) $row['other_family_lift_logs'],
                implode(', ', $row['other_family_log_types']),
            ], $report['drifted_logs']),
        );

        $this->line('Exercises with logs in another PR family: '.count($report['drifted_logs']));
    }
}
