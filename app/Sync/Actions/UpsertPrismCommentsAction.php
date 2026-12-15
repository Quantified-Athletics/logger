<?php

namespace App\Sync\Actions;

use App\Sync\Models\PrismProgramComment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class UpsertPrismCommentsAction
{
    /**
     * Create, edit, restore and remove a program's comments (#181).
     *
     * - A new uuid is created with the signed-in user as author, by anyone on the route.
     * - An edit (an upsert of an existing uuid that changes `body` or `workout_uuid`) is the author's alone, and
     *   never of an athlete comment.
     * - A removal, and a restore (an upsert of a removed comment with an unchanged body and workout: Prism's
     *   undo), is allowed to the author, an editor of the gym or an Admin, for any comment. A removal records
     *   the remover in `removed_by_user_id`; a restore clears it.
     *
     * If any row is refused, nothing is written and null is returned.
     *
     * @param  array<int, array{uuid: string, workout_uuid: string, body: string}>  $upserts
     * @param  array<int, array{uuid: string}>  $removals
     * @param  array{admin: bool, prism: 'editor'|'viewer'|null, gym: ?string}  $capabilities  the signer's, from `SignedInUser::capabilities()`
     */
    public function execute(string $gymId, string $programUuid, array $upserts, array $removals, int $userId, array $capabilities, ?string $deviceId): ?Carbon
    {
        $uuids = array_merge(array_column($upserts, 'uuid'), array_column($removals, 'uuid'));
        $existing = PrismProgramComment::withTrashed()
            ->where('gym_id', $gymId)
            ->whereIn('uuid', $uuids)
            ->get()
            ->keyBy('uuid');

        $moderates = $capabilities['admin']
            || ($capabilities['prism'] === 'editor' && $capabilities['gym'] === $gymId);

        if (! $this->allows($upserts, $removals, $existing, $userId, $moderates)) {
            return null;
        }

        $now = Carbon::now();

        DB::transaction(function () use ($gymId, $programUuid, $upserts, $removals, $userId, $deviceId, $existing, $now): void {
            foreach ($upserts as $row) {
                $comment = $existing->get($row['uuid']);

                if ($comment === null) {
                    $comment = new PrismProgramComment([
                        'gym_id' => $gymId,
                        'uuid' => $row['uuid'],
                        'author_user_id' => $userId,
                        'program_uuid' => $programUuid,
                        'workout_uuid' => $row['workout_uuid'],
                        'body' => $row['body'],
                    ]);
                } elseif ($this->changes($comment, $row)) {
                    $comment->fill([
                        'program_uuid' => $programUuid,
                        'workout_uuid' => $row['workout_uuid'],
                        'body' => $row['body'],
                    ]);
                } elseif (! $comment->trashed() && ! $this->isAuthor($comment, $userId)) {
                    continue;
                }

                $comment->fill([
                    'device_id' => $deviceId,
                    'deleted_at' => null,
                    'removed_by_user_id' => null,
                ]);
                $comment->updated_at = $now;
                $comment->save();
            }

            foreach ($removals as $row) {
                $comment = $existing->get($row['uuid']);
                if ($comment === null || $comment->trashed()) {
                    continue;
                }
                $comment->fill(['device_id' => $deviceId, 'deleted_at' => $now, 'removed_by_user_id' => $userId]);
                $comment->updated_at = $now;
                $comment->save();
            }
        });

        return $now;
    }

    /**
     * Whether the signer may make every change in the request.
     *
     * @param  array<int, array{uuid: string, workout_uuid: string, body: string}>  $upserts
     * @param  array<int, array{uuid: string}>  $removals
     * @param  Collection<string, PrismProgramComment>  $existing
     */
    private function allows(array $upserts, array $removals, Collection $existing, int $userId, bool $moderates): bool
    {
        foreach ($upserts as $row) {
            $comment = $existing->get($row['uuid']);
            if ($comment === null) {
                continue;
            }
            $authored = $this->isAuthor($comment, $userId);
            $allowed = $this->changes($comment, $row)
                ? $authored && $comment->source !== PrismProgramComment::SOURCE_ATHLETE
                : $authored || $moderates;
            if (! $allowed) {
                return false;
            }
        }

        foreach ($removals as $row) {
            $comment = $existing->get($row['uuid']);
            if ($comment === null) {
                continue;
            }
            $authored = $this->isAuthor($comment, $userId);
            if (! $authored && ! $moderates) {
                return false;
            }
        }

        return true;
    }

    private function isAuthor(PrismProgramComment $comment, int $userId): bool
    {
        return $comment->author_user_id !== null && (int) $comment->author_user_id === $userId;
    }

    /**
     * Whether an upsert edits the comment: a new body or workout. One with neither is a restore (Prism's undo).
     *
     * @param  array{uuid: string, workout_uuid: string, body: string}  $row
     */
    private function changes(PrismProgramComment $comment, array $row): bool
    {
        return $comment->body !== $row['body'] || $comment->workout_uuid !== $row['workout_uuid'];
    }
}
