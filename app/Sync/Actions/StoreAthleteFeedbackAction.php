<?php

namespace App\Sync\Actions;

use App\Sync\Models\AthleteFeedback;
use App\Sync\Models\PrismAthletePublication;
use App\Sync\Models\PrismCoachPublication;
use App\Sync\Models\PrismProgramCell;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Saves, replaces or deletes a device's feedback on one day's track (#179).
 */
class StoreAthleteFeedbackAction
{
    public const SAVED = 'saved';

    public const DELETED = 'deleted';

    public function __construct(
        private SyncAthleteFeedbackCommentAction $syncComment,
        private QueueAthleteFeedbackEmailAction $queueEmail,
    ) {}

    /**
     * An empty send (no comment once trimmed, no reactions) hard-deletes the row for its device, date and track.
     * Any other send replaces that row whole: an omitted optional field becomes null. A signed-in send takes the
     * row for its user; an anonymous one keeps the stored user. `gym_id` and `workout_uuid` are resolved here on
     * every send, never taken from the client. `athlete_name` is stored trimmed as `reported_name`, null when
     * blank or absent (#186). The key's athlete comment is kept in step in the same transaction. Once a save that
     * leaves feedback has committed, its feedback email is queued (#186); a deleting send queues none.
     *
     * @param  array{date: string, track: string, comment?: ?string, reactions?: ?stdClass, program_uuid?: ?string, workout_id?: ?string, context?: ?stdClass, athlete_name?: ?string}  $feedback
     * @return self::SAVED|self::DELETED
     */
    public function execute(string $deviceId, ?int $userId, array $feedback): string
    {
        $comment = trim((string) ($feedback['comment'] ?? ''));
        $reactions = $feedback['reactions'] ?? null;

        if ($comment === '' && ($reactions === null || get_object_vars($reactions) === [])) {
            DB::transaction(function () use ($deviceId, $feedback): void {
                $this->rowFor($deviceId, $feedback['date'], $feedback['track'])->delete();
                $this->syncComment->execute($deviceId, $feedback['date'], $feedback['track'], null);
            });

            return self::DELETED;
        }

        $programUuid = $feedback['program_uuid'] ?? null;
        $workoutId = $feedback['workout_id'] ?? null;
        $gymId = $programUuid !== null && $workoutId !== null ? $this->gymOf($programUuid) : null;

        $reportedName = trim((string) ($feedback['athlete_name'] ?? ''));

        $attributes = [
            'reported_name' => $reportedName === '' ? null : $reportedName,
            'gym_id' => $gymId,
            'program_uuid' => $programUuid,
            'workout_id' => $workoutId,
            'workout_uuid' => $gymId !== null ? $this->liveWorkoutUuid($gymId, $programUuid, $workoutId) : null,
            'comment' => $comment === '' ? null : $comment,
            'reactions' => $reactions,
            'context' => $feedback['context'] ?? null,
        ];

        if ($userId !== null) {
            $attributes['user_id'] = $userId;
        }

        try {
            $row = $this->save($deviceId, $feedback['date'], $feedback['track'], $attributes);
        } catch (UniqueConstraintViolationException) {
            $row = $this->save($deviceId, $feedback['date'], $feedback['track'], $attributes);
        }

        $this->queueEmail->execute($row);

        return self::SAVED;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function save(string $deviceId, string $date, string $track, array $attributes): AthleteFeedback
    {
        return DB::transaction(function () use ($deviceId, $date, $track, $attributes): AthleteFeedback {
            $row = $this->rowFor($deviceId, $date, $track)->first()
                ?? new AthleteFeedback(['device_id' => $deviceId, 'date' => $date, 'track' => $track]);

            $row->fill($attributes)->save();
            $this->syncComment->execute($deviceId, $date, $track, $row);

            return $row;
        });
    }

    /**
     * @return Builder<AthleteFeedback>
     */
    private function rowFor(string $deviceId, string $date, string $track): Builder
    {
        return AthleteFeedback::query()
            ->where('device_id', $deviceId)
            ->whereDate('date', $date)
            ->where('track', $track);
    }

    /**
     * The gym whose track or coach publications carry the program, when exactly one gym has any.
     */
    private function gymOf(string $programUuid): ?string
    {
        $gymIds = PrismAthletePublication::query()->where('program_uuid', $programUuid)->distinct()->pluck('gym_id')
            ->merge(PrismCoachPublication::query()->where('program_uuid', $programUuid)->distinct()->pluck('gym_id'))
            ->unique();

        return $gymIds->count() === 1 ? (string) $gymIds->first() : null;
    }

    private function liveWorkoutUuid(string $gymId, string $programUuid, string $workoutId): ?string
    {
        return PrismProgramCell::query()
            ->where('gym_id', $gymId)
            ->where('program_uuid', $programUuid)
            ->where('cell_id', $workoutId)
            ->whereNull('deleted_at')
            ->value('workout_uuid');
    }
}
