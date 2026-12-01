<?php

namespace App\Console\Commands;

use App\Services\PR\TrashedPrActivityReattacher;
use Illuminate\Console\Command;

/**
 * One-time repair (#111 S4): moves high-fives, comments, read marks and notifications from trashed PR rows
 * to the live row with the same natural key. Run it with --dry-run first, which lists every move and writes
 * nothing. A trashed PR that several live rows share a key with is skipped, and listed. Nothing runs this
 * automatically.
 */
class ReattachTrashedPrActivity extends Command
{
    protected $signature = 'prs:reattach-trashed-pr-activity
                            {--dry-run : List what would move, and write nothing}';

    protected $description = 'Move social activity from trashed PRs to their live twin on the natural key';

    public function handle(TrashedPrActivityReattacher $reattacher): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $moves = $reattacher->plan();

        foreach ($moves as $move) {
            $this->line("{$move['kind']} {$move['id']}: PR {$move['from']} -> PR {$move['to']}");
        }

        $skipped = $reattacher->skipped();
        foreach ($skipped as $trashedId => $liveIds) {
            $this->line(sprintf('Skipped PR %d: %d live PRs share its key (%s)', $trashedId, count($liveIds), implode(', ', $liveIds)));
        }

        $counts = $dryRun ? TrashedPrActivityReattacher::count($moves) : $reattacher->apply($moves);
        $summary = sprintf(
            '%d high-five(s), %d comment(s), %d read mark(s), %d notification(s).',
            $counts['high-five'],
            $counts['comment'],
            $counts['read mark'],
            $counts['notification'],
        );

        if ($skipped !== []) {
            $this->line('Skipped: '.count($skipped).' trashed PR(s) with more than one live twin.');
        }

        if ($dryRun) {
            $this->info("Would move: {$summary}");
            $this->line('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        $this->info("Moved: {$summary}");

        return self::SUCCESS;
    }
}
