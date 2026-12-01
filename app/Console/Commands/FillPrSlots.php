<?php

namespace App\Console\Commands;

use App\Services\PR\PrSlotFiller;
use Illuminate\Console\Command;

/**
 * One-time backfill (#119, #124): sets `pr_slot` on stored PR rows that have none, trashed ones included, in
 * place. Each row takes the slot of the PR the engine computes on its log with the same type, value,
 * rep_count and weight; a row matching none, or more than one, is left null and listed. With --rebuild, each
 * athlete and exercise still holding a live row without a slot is then rebuilt on the soft path. A row without
 * a slot has no key (#120), so the rebuild soft-deletes it and writes the PR afresh with its slot, and the
 * rows still without one are counted. Trashed rows never cause a
 * rebuild. Run it with --dry-run first, which writes nothing. Nothing runs this automatically.
 */
class FillPrSlots extends Command
{
    protected $signature = 'prs:fill-slots
                            {--dry-run : Report what would be filled, and write nothing}
                            {--rebuild : Rebuild each athlete and exercise still holding a live row without a slot}';

    protected $description = 'Fill the slot on stored PR rows that have none, from the engine';

    public function handle(PrSlotFiller $filler): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $rebuild = (bool) $this->option('rebuild');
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
        $pairs = $rebuild ? $filler->pairsToRebuild($plan['unmatched']) : [];

        if ($dryRun) {
            $this->info("Would fill {$filled} row(s); {$leftNull} left null.");
            foreach ($pairs as $pair) {
                $this->line("Would rebuild the PRs of user {$pair['user']} on exercise {$pair['exercise']}.");
            }
            $this->line('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        $filler->apply($plan['fills']);
        $this->info("Filled {$filled} row(s); {$leftNull} left null.");

        if (! $rebuild) {
            return self::SUCCESS;
        }

        foreach ($pairs as $pair) {
            $filler->rebuild($pair['user'], $pair['exercise']);
            $this->line("Rebuilt the PRs of user {$pair['user']} on exercise {$pair['exercise']}.");
        }

        $stillNull = $filler->nullCounts();
        $this->info("Without a slot: {$stillNull['live']} live row(s), {$stillNull['trashed']} trashed row(s).");

        return self::SUCCESS;
    }
}
