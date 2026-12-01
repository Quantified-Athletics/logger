<?php

namespace App\Console\Commands;

use App\ExerciseLibrary\LogTypeMigrationOpsService;
use App\ExerciseLibrary\LogTypeReportService;
use Illuminate\Console\Command;

/**
 * Reports the standard exercises' log types (#81 S5): override, derived, resolved, whether override and
 * derived share a PR family, and lift-log counts, then the counts. Read-only. `--json` prints the same
 * as JSON.
 *
 * `--ops=<file>` writes the log type data migration (#84 S1) to the file instead, as one library-ops
 * document for `exercise-library:apply`, and prints its counts. It writes nothing to the database.
 */
class ReportExerciseLogTypes extends Command
{
    protected $signature = 'exercise-library:log-types {--json : Print the report as JSON}
        {--ops= : Write the log type data migration as an ops document to this file (absolute, or relative to the app base path)}';

    protected $description = 'Report each standard exercise\'s override, derived and resolved log type (read-only)';

    public function handle(LogTypeReportService $reportService, LogTypeMigrationOpsService $migrationOps): int
    {
        $opsPath = (string) $this->option('ops');
        if ($opsPath !== '') {
            return $this->writeMigrationOps($migrationOps, str_starts_with($opsPath, '/') ? $opsPath : base_path($opsPath));
        }

        $report = $reportService->report();

        if ($this->option('json')) {
            $this->line(json_encode(
                $report,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ));

            return self::SUCCESS;
        }

        $this->table(
            ['canonical_name', 'override', 'derived', 'resolved', 'same family', 'lift logs'],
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
