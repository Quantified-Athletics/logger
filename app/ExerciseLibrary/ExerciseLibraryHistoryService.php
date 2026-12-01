<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\User;
use InvalidArgumentException;

/**
 * Writes the library's change history (#53): one `exercise_library_changes` row per applied op, with
 * the record before and after in the shared shape. Callers write inside the transaction that makes the
 * change, so a rolled-back change keeps no row. A change to a gym's own exercise record (#91) carries
 * the gym's id, may have no reason, and is the only kind that can be a `remove`.
 */
class ExerciseLibraryHistoryService
{
    private const STANDARD_OPS = ['add', 'update', 'merge'];

    private const GYM_OPS = ['add', 'update', 'remove'];

    public function __construct(private ExerciseLibraryExportService $exportService) {}

    /**
     * A standard exercise as the shared record, for a row's `before` or `after`.
     *
     * @return array<string, mixed>
     */
    public function record(Exercise $exercise): array
    {
        return $this->exportService->record($exercise);
    }

    /**
     * A standard change (no `$gymId`) must have a non-empty reason and be an `add`, `update` or `merge`;
     * a gym change may have a null reason and is an `add`, `update` or `remove`. A standard row is written
     * without naming `gym_id`, so the data migrations dated before that column still write their history
     * when a fresh database replays them in order.
     *
     * @param  'add'|'update'|'merge'|'remove'  $op
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     *
     * @throws InvalidArgumentException
     */
    public function write(
        string $op,
        string $canonicalName,
        ?array $before,
        array $after,
        ?string $into,
        ?string $reason,
        ExerciseLibraryChangeSource $source,
        ?User $user,
        ?string $gymId = null,
    ): ExerciseLibraryChange {
        $isGymChange = $gymId !== null;

        if (! in_array($op, $isGymChange ? self::GYM_OPS : self::STANDARD_OPS, true)) {
            throw new InvalidArgumentException(sprintf('A %s change cannot be "%s".', $isGymChange ? 'gym' : 'standard', $op));
        }

        if (! $isGymChange && ($reason === null || trim($reason) === '')) {
            throw new InvalidArgumentException("The standard change to \"{$canonicalName}\" has no reason; every standard change needs one.");
        }

        return ExerciseLibraryChange::create(($isGymChange ? ['gym_id' => $gymId] : []) + [
            'canonical_name' => $canonicalName,
            'op' => $op,
            'before' => $before,
            'after' => $after,
            'into' => $into,
            'reason' => $reason,
            'source' => $source->value,
            'user_id' => $user?->id,
        ]);
    }
}
