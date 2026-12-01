<?php

namespace App\Console\Commands;

use App\Services\PR\PrSlotFiller;
use Illuminate\Console\Command;

/**
 * One-time backfill (#119): sets `pr_slot` on stored PR rows that have none, trashed ones included, in
 * place. Each row takes the slot of the PR the engine computes on its log with the same type and value; a
 * row matching none, or more than one, is left null and listed. Run it with --dry-run first, which writes
 * nothing. Nothing runs this automatically.
 */
class FillPrSlots extends Command
{
    protected $signature = 'prs:fill-slots
                            {--dry-run : Report what would be filled, and write nothing}';

    protected $description = 'Fill the slot on stored PR rows that have none, from the engine';

    public function handle(PrSlotFiller $filler): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $plan = $filler->plan();

        foreach ($plan['unmatched'] as $row) {
            $this->line(sprintf(
                'PR %d (%s on log %d, value %s): %s',
                $row['id'],
                $row['type'],
                $row['log'],
                $row['value'],
                $row['matches'] === 0 ? 'no computed PR matches' : "{$row['matches']} computed PRs match",
            ));
        }

        $filled = count($plan['fills']);
        $leftNull = count($plan['unmatched']);

        if ($dryRun) {
            $this->info("Would fill {$filled} row(s); {$leftNull} left null.");
            $this->line('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        $filler->apply($plan['fills']);
        $this->info("Filled {$filled} row(s); {$leftNull} left null.");

        return self::SUCCESS;
    }
}
