<?php

namespace App\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\User;

/**
 * Writes the standard library's change history (#53): one `exercise_library_changes` row per applied
 * op, with the record before and after in the shared shape. Callers write inside the transaction that
 * makes the change, so a rolled-back change keeps no row.
 */
class ExerciseLibraryHistoryService
{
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
     * @param  'add'|'update'|'merge'  $op
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    public function write(
        string $op,
        string $canonicalName,
        ?array $before,
        array $after,
        ?string $into,
        string $reason,
        ExerciseLibraryChangeSource $source,
        ?User $user,
    ): ExerciseLibraryChange {
        return ExerciseLibraryChange::create([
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
