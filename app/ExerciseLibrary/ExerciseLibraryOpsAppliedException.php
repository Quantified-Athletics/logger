<?php

namespace App\ExerciseLibrary;

use RuntimeException;
use Throwable;

/**
 * The ops committed, but work that runs once they commit failed: the rebuild of the PRs of every
 * exercise whose log type changed (`LogTypeChangePrRebuilder`). The ops' writes stay; `$report`
 * counts them, and the previous exception is the failure.
 */
class ExerciseLibraryOpsAppliedException extends RuntimeException
{
    /**
     * @param  array{added: int, updated: int, merged: int, already_merged: int, unchanged: int}  $report
     */
    public function __construct(public readonly array $report, Throwable $previous)
    {
        parent::__construct('The ops were applied, but rebuilding personal records failed: '.$previous->getMessage(), 0, $previous);
    }
}
