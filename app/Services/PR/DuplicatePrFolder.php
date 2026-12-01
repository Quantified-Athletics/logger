<?php

namespace App\Services\PR;

use App\Models\Notification;
use App\Models\PersonalRecord;
use App\Models\PersonalRecordRead;
use App\Models\PRComment;
use App\Models\PRHighFive;
use Illuminate\Support\Facades\DB;

/**
 * Folds each group of live PR rows sharing a natural key into one row (#116). Before #111, re-syncing a
 * log slot ran PR detection afresh and inserted the log's PRs again, so production holds copies.
 *
 * plan() only reads. The groups are the ones the duplicate check finds (PrNaturalKeyDuplicates), less
 * speed groups, which may be real and are skipped. In each group the row with the most activity
 * (high-fives, comments, read marks and notifications) stays, then the lowest id. The others' activity
 * moves onto it by the same rules as the trashed-PR re-attach: a high-five or read mark whose user already
 * has one on the kept row stays where it is, with the notification of a high-five that stays.
 * `previous_pr_id` pointing at a folded row is repointed to the kept row, and the folded rows are
 * soft-deleted. A re-sync also chained each copy to the one before it, so a kept row linking to a folded
 * copy takes over the first link outside its group; otherwise the PR it beat would count as current
 * again. apply() folds one group in its own transaction, without touching activity timestamps.
 */
class DuplicatePrFolder
{
    public function __construct(
        private PrNaturalKeyDuplicates $duplicates,
        private TrashedPrActivityReattacher $mover,
    ) {}

    /**
     * Every group a real run would fold, and every speed group it skips.
     *
     * @return array{
     *     groups: array<int, array{key: string, keep: int, fold: array<int, int>, moves: array<int, array{kind: string, id: int, from: int, to: int}>, previous: array<int, ?int>}>,
     *     skipped: array<string, array<int, int>>
     * }
     */
    public function plan(): array
    {
        $found = $this->duplicates->find();
        $skipped = array_filter($found, fn (array $ids, string $key): bool => PrNaturalKeyDuplicates::isSpeedKey($key), ARRAY_FILTER_USE_BOTH);
        $toFold = array_diff_key($found, $skipped);

        if ($toFold === []) {
            return ['groups' => [], 'skipped' => $skipped];
        }

        $prIds = array_merge(...array_values($toFold));
        $highFives = PRHighFive::query()->whereIn('personal_record_id', $prIds)->orderBy('id')->get(['id', 'user_id', 'personal_record_id']);
        $comments = PRComment::query()->whereIn('personal_record_id', $prIds)->orderBy('id')->get(['id', 'personal_record_id']);
        $reads = PersonalRecordRead::query()->whereIn('personal_record_id', $prIds)->orderBy('id')->get(['id', 'user_id', 'personal_record_id']);
        $prIdSet = array_flip($prIds);
        $notifications = Notification::query()->whereNotNull('data->personal_record_id')->orderBy('id')->get()
            ->filter(fn (Notification $notification): bool => isset($prIdSet[(int) $notification->data['personal_record_id']]))
            ->values();
        $pointingAtCopies = PersonalRecord::withTrashed()->whereIn('previous_pr_id', $prIds)->orderBy('id')->get(['id', 'previous_pr_id']);

        $activity = array_fill_keys($prIds, 0);
        foreach ([$highFives, $comments, $reads] as $rows) {
            foreach ($rows as $row) {
                $activity[$row->personal_record_id]++;
            }
        }
        foreach ($notifications as $notification) {
            $activity[(int) $notification->data['personal_record_id']]++;
        }

        $storedPrevious = PersonalRecord::query()->whereKey($prIds)->pluck('previous_pr_id', 'id')->all();

        $groups = [];
        $keptFor = [];
        foreach ($toFold as $key => $ids) {
            $keep = $ids[0];
            foreach ($ids as $id) {
                if ($activity[$id] > $activity[$keep]) {
                    $keep = $id;
                }
            }
            $fold = array_values(array_diff($ids, [$keep]));

            $groups[] = [
                'key' => $key,
                'keep' => $keep,
                'fold' => $fold,
                'moves' => $this->movesFor($keep, $fold, $highFives, $comments, $reads, $notifications),
                'previous' => $pointingAtCopies
                    ->filter(fn (PersonalRecord $pr): bool => in_array($pr->previous_pr_id, $fold, true) && ! in_array($pr->id, $ids, true))
                    ->mapWithKeys(fn (PersonalRecord $pr): array => [$pr->id => $keep])
                    ->all(),
            ];
            $keptFor += array_fill_keys($fold, $keep);
        }

        foreach ($groups as $index => $group) {
            if (in_array($storedPrevious[$group['keep']], $group['fold'], true)) {
                $earlier = $this->linkOutside($group['keep'], $group['fold'], $storedPrevious);
                $groups[$index]['previous'][$group['keep']] = $keptFor[$earlier] ?? $earlier;
            }
        }

        return ['groups' => $groups, 'skipped' => $skipped];
    }

    /**
     * Folds one planned group in its own transaction.
     *
     * @param  array{key: string, keep: int, fold: array<int, int>, moves: array<int, array{kind: string, id: int, from: int, to: int}>, previous: array<int, ?int>}  $group
     */
    public function apply(array $group): void
    {
        DB::transaction(function () use ($group): void {
            $this->mover->apply($group['moves']);

            foreach ($group['previous'] as $id => $previousId) {
                PersonalRecord::withTrashed()->whereKey($id)->toBase()->update(['previous_pr_id' => $previousId]);
            }

            PersonalRecord::query()->whereKey($group['fold'])->delete();
        });
    }

    /**
     * The first link outside the folded rows, following the kept row's chain through them.
     *
     * @param  array<int, int>  $fold
     * @param  array<int, ?int>  $storedPrevious
     */
    private function linkOutside(int $keep, array $fold, array $storedPrevious): ?int
    {
        $unvisited = array_flip($fold);
        $link = $storedPrevious[$keep];

        while ($link !== null && isset($unvisited[$link])) {
            unset($unvisited[$link]);
            $link = $storedPrevious[$link];
        }

        return $link;
    }

    /**
     * The activity moves that fold the given rows into the kept one, in a stable order.
     *
     * @param  array<int, int>  $fold
     * @param  \Illuminate\Support\Collection<int, PRHighFive>  $highFives
     * @param  \Illuminate\Support\Collection<int, PRComment>  $comments
     * @param  \Illuminate\Support\Collection<int, PersonalRecordRead>  $reads
     * @param  \Illuminate\Support\Collection<int, Notification>  $notifications
     * @return array<int, array{kind: string, id: int, from: int, to: int}>
     */
    private function movesFor(int $keep, array $fold, $highFives, $comments, $reads, $notifications): array
    {
        $isFolded = array_flip($fold);
        $moves = [];

        $highFiveUsers = $highFives->where('personal_record_id', $keep)->pluck('user_id')->flip()->all();
        $stayingHighFiveIds = [];
        foreach ($highFives as $highFive) {
            if (! isset($isFolded[$highFive->personal_record_id])) {
                continue;
            }
            if (isset($highFiveUsers[$highFive->user_id])) {
                $stayingHighFiveIds[$highFive->id] = true;

                continue;
            }
            $highFiveUsers[$highFive->user_id] = true;
            $moves[] = ['kind' => 'high-five', 'id' => $highFive->id, 'from' => $highFive->personal_record_id, 'to' => $keep];
        }

        foreach ($comments as $comment) {
            if (isset($isFolded[$comment->personal_record_id])) {
                $moves[] = ['kind' => 'comment', 'id' => $comment->id, 'from' => $comment->personal_record_id, 'to' => $keep];
            }
        }

        $readUsers = $reads->where('personal_record_id', $keep)->pluck('user_id')->flip()->all();
        foreach ($reads as $read) {
            if (! isset($isFolded[$read->personal_record_id]) || isset($readUsers[$read->user_id])) {
                continue;
            }
            $readUsers[$read->user_id] = true;
            $moves[] = ['kind' => 'read mark', 'id' => $read->id, 'from' => $read->personal_record_id, 'to' => $keep];
        }

        foreach ($notifications as $notification) {
            $from = (int) $notification->data['personal_record_id'];
            if (! isset($isFolded[$from])) {
                continue;
            }
            if ($notification->notifiable_type === PRHighFive::class && isset($stayingHighFiveIds[$notification->notifiable_id])) {
                continue;
            }
            $moves[] = ['kind' => 'notification', 'id' => $notification->id, 'from' => $from, 'to' => $keep];
        }

        return $moves;
    }
}
