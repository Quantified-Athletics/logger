<?php

namespace App\Console\Commands;

use App\Services\PR\ExerciseChangePrFollower;
use Illuminate\Console\Command;

/**
 * Rebuilds the PRs of the exercises changed since its last run, or every PR after a new copy of the log type
 * rules (#141, X1). Scheduled every five minutes in `routes/console.php`; see `ExerciseChangePrFollower`.
 */
class FollowExercisePrs extends Command
{
    protected $signature = 'prs:follow-exercises';

    protected $description = 'Rebuild the PRs of exercises changed since the last run, or all PRs after a log type rules change';

    public function handle(ExerciseChangePrFollower $follower): int
    {
        $result = $follower->follow();

        $this->info($result['rebuilt'] === 'all'
            ? 'Rebuilt every PR: the log type rules changed, or there was no record of a last run.'
            : "Rebuilt the PRs of {$result['exercises']} changed exercise(s).");

        return self::SUCCESS;
    }
}
