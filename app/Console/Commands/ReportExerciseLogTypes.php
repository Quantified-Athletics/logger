<?php

namespace App\Console\Commands;

use App\ExerciseLibrary\LogTypeMigrationOpsService;
use App\ExerciseLibrary\LogTypeReportService;
use Illuminate\Console\Command;

/**
 * Reports the standard exercises' log types (#81 S5): override, derived, resolved, whether override and
 * derived share a PR family, lift-log counts and the log type the logs fit, then the counts. `--gyms`
 * reports the live gym rows instead (#83 S4), each resolved on its layered record. `--drift` (#96)
 * lists instead the exercises with lift logs in another PR family than their log type, and every gym
 * row with a log type override. Read-only. `--json` prints the same as JSON.
 *
 * `--ops=<file>` writes the log type data migration (#84 S1) to the file instead, as one library-ops
 * document for `exercise-library:apply`, and prints its counts. It writes nothing to the database.
 */
class ReportExerciseLogTypes extends Command
{
    protected $signature = 'exercise-library:log-types {--json : Print the report as JSON}
        {--gyms : Report the gym rows instead of the standard rows}
        {--drift : List the lift logs in another PR family than their exercise, and the gym rows with an override}
        {--ops= : Write the log type data migration as an ops document to this file (absolute, or relative to the app base path)}';

    protected $description = 'Report each standard (or, with --gyms, gym) exercise\'s override, derived and resolved log type (read-only)';

    public function handle(LogTypeReportService $reportService, LogTypeMigrationOpsService $migrationOps): int
    {
        $opsPath = (string) $this->option('ops');
        if ($opsPath !== '') {
            return $this->writeMigrationOps($migrationOps, str_starts_with($opsPath, '/') ? $opsPath : base_path($opsPath));
        }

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

    /**
     * @param  array{drifted_logs: list<array<string, mixed>>, gym_overrides: list<array<string, mixed>>}  $report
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

        $this->table(
            ['exercise', 'gym', 'canonical_name', 'override', 'removed'],
            array_map(fn (array $row): array => [
                (string) $row['exercise_id'],
                $row['gym'],
                $row['canonical_name'] ?? '-',
                $row['override'],
                $row['removed'] ? 'yes' : 'no',
            ], $report['gym_overrides']),
        );

        $this->line('Exercises with logs in another PR family: '.count($report['drifted_logs']));
        $this->line('Gym rows with an override: '.count($report['gym_overrides']));
    }

    private function writeMigrationOps(LogTypeMigrationOpsService $migrationOps, string $path): int
    {
        $migration = $migrationOps->build();

        $json = json_encode(
            $migration['document'],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
        if (file_put_contents($path, $json."\n") === false) {
            $this->error("Could not write the ops document to {$path}.");

            return self::FAILURE;
        }

        $counts = $migration['counts'];
        $this->info("Wrote {$path}; nothing was written to the database.");
        $this->line("Renames: {$counts['renamed']}");
        $this->line("Trims: {$counts['trimmed']}");
        $this->line("Keeping their override: {$counts['kept']}");
        foreach ($migration['skipped'] as $id) {
            $this->warn("{$id}: its equipment is not renamed, as the rename would change its resolved log type.");
        }

        return self::SUCCESS;
    }
}
