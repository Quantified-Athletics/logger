<?php

namespace App\Services\PR;

/**
 * What a PR rebuild must write, as decided by PrReconciler: rows to keep (and update in place),
 * insert, soft-delete and restore. Computed rows are referred to by their index in the rebuild.
 */
final class PrReconciliation
{
    /**
     * @param  array<int, int>  $keep  Computed index => id of the stored row it keeps.
     * @param  array<int, array<string, mixed>>  $updates  Id => the fields that changed on a kept row.
     * @param  array<int, array<string, mixed>>  $inserts  Computed index => the row to insert.
     * @param  array<int, int>  $softDeletes  Ids of live rows no longer computed.
     * @param  array<int, int>  $restores  Ids of trashed rows computed again (also in $keep).
     * @param  array<int, ?int>  $predecessors  Computed index => index of the previous row on its chain.
     * @param  array<int, ?int>  $storedPreviousIds  Id of a kept row => its stored previous_pr_id.
     */
    public function __construct(
        public readonly array $keep,
        public readonly array $updates,
        public readonly array $inserts,
        public readonly array $softDeletes,
        public readonly array $restores,
        private readonly array $predecessors,
        private readonly array $storedPreviousIds,
    ) {}

    public function changesAnything(): bool
    {
        return $this->updates !== [] || $this->inserts !== [] || $this->softDeletes !== [] || $this->restores !== [];
    }

    /**
     * The previous_pr_id links that depend on a newly inserted row, once its id is known: an inserted
     * row pointing at its predecessor, and a kept row whose predecessor was inserted.
     *
     * @param  array<int, int>  $insertedIds  Computed index => id the insert got.
     * @return array<int, int> Row id => previous_pr_id to write.
     */
    public function previousIdWrites(array $insertedIds): array
    {
        $ids = $this->keep + $insertedIds;
        ksort($ids);

        $writes = [];
        foreach ($ids as $index => $id) {
            $predecessor = $this->predecessors[$index] ?? null;
            if ($predecessor === null) {
                continue;
            }
            $isInsert = isset($insertedIds[$index]);
            $predecessorIsInsert = isset($insertedIds[$predecessor]);
            if (! $isInsert && ! $predecessorIsInsert) {
                continue;
            }
            $previousId = $ids[$predecessor];
            if ($isInsert || $this->storedPreviousIds[$id] !== $previousId) {
                $writes[$id] = $previousId;
            }
        }

        return $writes;
    }
}
