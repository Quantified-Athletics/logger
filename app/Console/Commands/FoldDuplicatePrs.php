<?php

namespace App\Console\Commands;

use App\Services\PR\DuplicatePrFolder;
use App\Services\PR\TrashedPrActivityReattacher;
use Illuminate\Console\Command;

/**
 * One-time repair (#116): folds each group of live PR rows sharing a natural key into one row, moving the
 * others' high-fives, comments, read marks and notifications onto it and soft-deleting them. Run it with
 * --dry-run first, which lists every group and writes nothing. Speed groups may be real and are skipped,
 * and listed. Nothing runs this automatically.
 */
class FoldDuplicatePrs extends Command
{
    protected $signature = 'prs:fold-duplicate-prs
                            {--dry-run : List what would be folded, and write nothing}';

    protected $description = 'Fold live PR rows that share a natural key into one, keeping their activity';

    public function handle(DuplicatePrFolder $folder): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $plan = $folder->plan();

        $totals = array_fill_keys([...TrashedPrActivityReattacher::KINDS, 'previous_pr_id'], 0);
        $folded = 0;

        foreach ($plan['groups'] as $group) {
            $counts = TrashedPrActivityReattacher::count($group['moves']) + ['previous_pr_id' => count($group['previous'])];
            $this->line(sprintf('%s: keep PR %d, fold PR %s; %s', $group['key'], $group['keep'], implode(', ', $group['fold']), self::summary($counts)));

            if (! $dryRun) {
                $folder->apply($group);
            }

            foreach ($counts as $kind => $count) {
                $totals[$kind] += $count;
            }
            $folded += count($group['fold']);
        }

        foreach ($plan['skipped'] as $key => $ids) {
            $this->line(sprintf('Skipped %s: speed PRs %s may be real (several distances)', $key, implode(', ', $ids)));
        }

        $groups = count($plan['groups']);

        if ($dryRun) {
            $this->info("Would fold {$groups} group(s): {$folded} row(s) soft-deleted.");
            $this->info('Would move: '.self::summary($totals));
            $this->line('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        $this->info("Folded {$groups} group(s): {$folded} row(s) soft-deleted.");
        $this->info('Moved: '.self::summary($totals));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private static function summary(array $counts): string
    {
        return sprintf(
            '%d high-five(s), %d comment(s), %d read mark(s), %d notification(s), %d previous_pr_id repointed.',
            $counts['high-five'],
            $counts['comment'],
            $counts['read mark'],
            $counts['notification'],
            $counts['previous_pr_id'],
        );
    }
}
