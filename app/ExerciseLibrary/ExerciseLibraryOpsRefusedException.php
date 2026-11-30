<?php

namespace App\ExerciseLibrary;

use RuntimeException;

/**
 * An ops file the exercise library refuses to apply, with every reason it was refused and, for a
 * reason about one op, that op's index in the file (null for a reason about the file as a whole).
 */
class ExerciseLibraryOpsRefusedException extends RuntimeException
{
    /**
     * @param  list<string>  $refusals
     * @param  list<int|null>  $opIndexes  the op index of each refusal, in the same order
     */
    public function __construct(public readonly array $refusals, private readonly array $opIndexes = [])
    {
        parent::__construct('The ops were refused: '.implode(' ', $refusals));
    }

    /**
     * @return list<array{index: int|null, reason: string}>
     */
    public function indexedRefusals(): array
    {
        return array_map(
            fn (string $reason, int $position): array => ['index' => $this->opIndexes[$position] ?? null, 'reason' => $reason],
            $this->refusals,
            array_keys($this->refusals),
        );
    }
}
