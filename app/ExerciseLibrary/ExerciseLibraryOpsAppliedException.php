<?php

namespace App\ExerciseLibrary;

use RuntimeException;
use Throwable;

/**
 * The ops committed, but work that runs once they commit (an after-commit callback) failed. The ops'
 * writes stay; `$report` counts them, and the previous exception is the failure. PRs no longer rebuild
 * here: `prs:follow-exercises` follows the ops' edits on its next run (#141).
 */
class ExerciseLibraryOpsAppliedException extends RuntimeException
{
    /**
     * @param  array{added: int, updated: int, merged: int, already_merged: int, unchanged: int}  $report
     */
    public function __construct(public readonly array $report, Throwable $previous)
    {
        parent::__construct('The ops were applied, but work after the commit failed: '.$previous->getMessage(), 0, $previous);
    }
}
