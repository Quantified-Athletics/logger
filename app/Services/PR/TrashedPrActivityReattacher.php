<?php

namespace App\Services\PR;

use App\Models\Notification;
use App\Models\PersonalRecord;
use App\Models\PersonalRecordRead;
use App\Models\PRComment;
use App\Models\PRHighFive;
use Illuminate\Support\Facades\DB;

/**
 * Moves social activity from trashed PR rows to the live row with the same natural key (#111 S4). Before
 * PRs were reconciled, every rebuild trashed and recreated them, leaving high-fives, comments, read marks
 * and notifications on rows the feed no longer shows.
 *
 * plan() and skipped() only read. apply() carries a plan out in one transaction, without touching
 * timestamps. A trashed PR moves its activity only when exactly one live row shares its key; one that
 * several live rows share (copies the fold has not folded yet) is skipped and left as it is. The key is
 * the same for every PR type (#120), and a row without a slot has none, so it is never re-attached. A
 * high-five or read mark stays
 * where it is when its user already has one on the live row (both tables are unique per user and PR), and
 * a notification stays with the high-five it announces when that high-five stays.
 */
class TrashedPrActivityReattacher
{
    public const KINDS = ['high-five', 'comment', 'read mark', 'notification'];

    /**
     * Every move a real run would make, in a stable order.
     *
     * @return array<int, array{kind: string, id: int, from: int, to: int}>
     */
    public function plan(): array
    {
        $highFives = PRHighFive::query()->get(['id', 'user_id', 'personal_record_id']);
        $comments = PRComment::query()->get(['id', 'personal_record_id']);
        $reads = PersonalRecordRead::query()->get(['id', 'user_id', 'personal_record_id']);
        $notifications = Notification::query()->whereNotNull('data->personal_record_id')->orderBy('id')->get();

        $referencedPrIds = collect()
            ->merge($highFives->pluck('personal_record_id'))
            ->merge($comments->pluck('personal_record_id'))
            ->merge($reads->pluck('personal_record_id'))
            ->merge($notifications->map(fn (Notification $notification): int => (int) $notification->data['personal_record_id']))
            ->unique()
            ->values();

        $liveTwinOf = array_map(
            fn (array $liveIds): int => $liveIds[0],
            array_filter($this->liveRowsSharingKey($referencedPrIds->all()), fn (array $liveIds): bool => count($liveIds) === 1),
        );
        if ($liveTwinOf === []) {
            return [];
        }

        $moves = [];

        $takenHighFives = $highFives->map(fn (PRHighFive $highFive): string => $highFive->user_id.'|'.$highFive->personal_record_id)->flip()->all();
        $stayingHighFiveIds = [];
        foreach ($highFives->sortBy('id') as $highFive) {
            $to = $liveTwinOf[$highFive->personal_record_id] ?? null;
            if ($to === null) {
                continue;
            }
            $slot = $highFive->user_id.'|'.$to;
            if (isset($takenHighFives[$slot])) {
                $stayingHighFiveIds[$highFive->id] = true;

                continue;
            }
            $takenHighFives[$slot] = true;
            $moves[] = ['kind' => 'high-five', 'id' => $highFive->id, 'from' => $highFive->personal_record_id, 'to' => $to];
        }

        foreach ($comments->sortBy('id') as $comment) {
            $to = $liveTwinOf[$comment->personal_record_id] ?? null;
            if ($to !== null) {
                $moves[] = ['kind' => 'comment', 'id' => $comment->id, 'from' => $comment->personal_record_id, 'to' => $to];
            }
        }

        $takenReads = $reads->map(fn (PersonalRecordRead $read): string => $read->user_id.'|'.$read->personal_record_id)->flip()->all();
        foreach ($reads->sortBy('id') as $read) {
            $to = $liveTwinOf[$read->personal_record_id] ?? null;
            if ($to === null) {
                continue;
            }
            $slot = $read->user_id.'|'.$to;
            if (isset($takenReads[$slot])) {
                continue;
            }
            $takenReads[$slot] = true;
            $moves[] = ['kind' => 'read mark', 'id' => $read->id, 'from' => $read->personal_record_id, 'to' => $to];
        }

        foreach ($notifications as $notification) {
            $from = (int) $notification->data['personal_record_id'];
            $to = $liveTwinOf[$from] ?? null;
            if ($to === null) {
                continue;
            }
            if ($notification->notifiable_type === PRHighFive::class && isset($stayingHighFiveIds[$notification->notifiable_id])) {
                continue;
            }
            $moves[] = ['kind' => 'notification', 'id' => $notification->id, 'from' => $from, 'to' => $to];
        }

        return $moves;
    }

    /**
     * Trashed PRs that hold activity and share their key with more than one live row, so nothing of theirs
     * moves: trashed PR id => the live ids sharing its key, ascending.
     *
     * @return array<int, array<int, int>>
     */
    public function skipped(): array
    {
        $referencedPrIds = collect()
            ->merge(PRHighFive::query()->pluck('personal_record_id'))
            ->merge(PRComment::query()->pluck('personal_record_id'))
            ->merge(PersonalRecordRead::query()->pluck('personal_record_id'))
            ->merge(Notification::query()->whereNotNull('data->personal_record_id')->get()
                ->map(fn (Notification $notification): int => (int) $notification->data['personal_record_id']))
            ->unique()
            ->values();

        return array_filter(
            $this->liveRowsSharingKey($referencedPrIds->all()),
            fn (array $liveIds): bool => count($liveIds) > 1,
        );
    }

    /**
     * Carries out a plan in one transaction and returns how many rows of each kind moved.
     *
     * @param  array<int, array{kind: string, id: int, from: int, to: int}>  $moves
     * @return array<string, int>
     */
    public function apply(array $moves): array
    {
        DB::transaction(function () use ($moves): void {
            foreach ($moves as $move) {
                match ($move['kind']) {
                    'high-five' => PRHighFive::query()->whereKey($move['id'])->toBase()->update(['personal_record_id' => $move['to']]),
                    'comment' => PRComment::query()->whereKey($move['id'])->toBase()->update(['personal_record_id' => $move['to']]),
                    'read mark' => PersonalRecordRead::query()->whereKey($move['id'])->toBase()->update(['personal_record_id' => $move['to']]),
                    'notification' => $this->repointNotification($move['id'], $move['to']),
                };
            }
        });

        return self::count($moves);
    }

    /**
     * How many moves of each kind a plan holds.
     *
     * @param  array<int, array{kind: string, id: int, from: int, to: int}>  $moves
     * @return array<string, int>
     */
    public static function count(array $moves): array
    {
        $counts = array_fill_keys(self::KINDS, 0);
        foreach ($moves as $move) {
            $counts[$move['kind']]++;
        }

        return $counts;
    }

    private function repointNotification(int $id, int $to): void
    {
        $notification = Notification::query()->findOrFail($id);
        $notification->timestamps = false;
        $notification->data = array_merge($notification->data, ['personal_record_id' => $to]);
        $notification->save();
    }

    /**
     * For each of the given PR ids that is trashed and shares its natural key with at least one live row,
     * the ids of those live rows, ascending; keyed by the trashed id, ascending.
     *
     * @param  array<int, int>  $prIds
     * @return array<int, array<int, int>>
     */
    private function liveRowsSharingKey(array $prIds): array
    {
        if ($prIds === []) {
            return [];
        }

        $trashed = PersonalRecord::onlyTrashed()->whereIn('id', $prIds)->orderBy('id')->get();
        if ($trashed->isEmpty()) {
            return [];
        }

        $liveIdsByKey = [];
        PersonalRecord::query()
            ->whereIn('lift_log_id', $trashed->pluck('lift_log_id')->unique()->all())
            ->orderBy('id')
            ->get()
            ->each(function (PersonalRecord $live) use (&$liveIdsByKey): void {
                $key = PrNaturalKey::forRow($live->getAttributes());
                if ($key !== null) {
                    $liveIdsByKey[$key][] = $live->id;
                }
            });

        $liveRows = [];
        foreach ($trashed as $pr) {
            $key = PrNaturalKey::forRow($pr->getAttributes());
            $liveIds = $key === null ? [] : ($liveIdsByKey[$key] ?? []);
            if ($liveIds !== []) {
                $liveRows[$pr->id] = $liveIds;
            }
        }

        return $liveRows;
    }
}
