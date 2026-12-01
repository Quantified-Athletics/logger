<?php

namespace App\Console\Commands;

use App\ExerciseLibrary\LogTypeResolutionService;
use Illuminate\Console\Command;

/**
 * Re-resolves the standard exercises' log types after a change to the log type rules (#84 S2), each
 * change recorded in the library's history with a version bump. A row with lift logs that would cross a
 * PR family keeps its stored log type as an override, and is reported. `--check` writes nothing.
 */
class ResolveExerciseLogTypes extends Command
{
    protected $signature = 'exercise-library:resolve-log-types
        {--check : List what would change, and write nothing}';

    protected $description = 'Re-resolve standard exercises without an override after a log type rules change, through the library history';

    public function handle(LogTypeResolutionService $resolution): int
    {
        $check = (bool) $this->option('check');
        $report = $resolution->resolve($check);

        foreach ($report['resolved'] as $row) {
            $this->line("{$row['id']}: ".($row['from'] ?? '-')." → {$row['to']}");
        }
        foreach ($report['kept'] as $kept) {
            $this->warn("{$kept['id']} keeps {$kept['kept']} as its log type override: the rules now give {$kept['derived']}, another PR family, and it has lift logs.");
        }

        $this->info($check ? 'Check only; nothing was written.' : 'Recorded in the library history.');
        $this->line('Re-resolved: '.count($report['resolved']));
        $this->line('Kept as an override: '.count($report['kept']));

        return self::SUCCESS;
    }
}
