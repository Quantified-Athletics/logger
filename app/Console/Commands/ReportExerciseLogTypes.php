<?php

namespace App\Console\Commands;

use App\ExerciseLibrary\LogTypeReportService;
use Illuminate\Console\Command;

/**
 * Reports the standard exercises' log types (#81 S5): override, derived, resolved, whether override and
 * derived share a PR family, and lift-log counts, then the counts. Read-only. `--json` prints the same
 * as JSON.
 */
class ReportExerciseLogTypes extends Command
{
    protected $signature = 'exercise-library:log-types {--json : Print the report as JSON}';

    protected $description = 'Report each standard exercise\'s override, derived and resolved log type (read-only)';

    public function handle(LogTypeReportService $reportService): int
    {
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
}
