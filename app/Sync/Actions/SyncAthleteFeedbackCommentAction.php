<?php

namespace App\Sync\Actions;

use App\Sync\Models\AthleteFeedback;
use App\Sync\Models\PrismProgramComment;
use Ramsey\Uuid\Uuid;

/**
 * Keeps the athlete comment of one feedback key in step with its feedback (#181). Called inside the feedback
 * write's transaction. Feedback with trimmed text, a gym and a workout has a live comment; otherwise an existing
 * live comment is soft-deleted. A comment a coach removed (`removed_by_user_id` set) is never touched.
 */
class SyncAthleteFeedbackCommentAction
{
    /** Longest device id the comment row holds; a longer one is left off it. */
    private const MAX_DEVICE_ID_LENGTH = 36;

    /**
     * @param  AthleteFeedback|null  $feedback  The key's feedback as saved, or null when the send deleted it.
     */
    public function execute(string $deviceId, string $date, string $track, ?AthleteFeedback $feedback): void
    {
        $uuid = self::commentUuid($deviceId, $date, $track);
        $comment = PrismProgramComment::withTrashed()
            ->where('uuid', $uuid)
            ->where('source', PrismProgramComment::SOURCE_ATHLETE)
            ->first();

        if ($comment?->removed_by_user_id !== null) {
            return;
        }

        $body = trim((string) $feedback?->comment);

        if ($feedback === null || $body === '' || $feedback->gym_id === null || $feedback->workout_uuid === null) {
            if ($comment !== null && ! $comment->trashed()) {
                $comment->delete();
            }

            return;
        }

        $comment ??= new PrismProgramComment(['uuid' => $uuid]);
        $comment->fill([
            'gym_id' => $feedback->gym_id,
            'program_uuid' => $feedback->program_uuid,
            'workout_uuid' => $feedback->workout_uuid,
            'body' => $body,
            'author_user_id' => $feedback->user_id,
            'device_id' => strlen($deviceId) <= self::MAX_DEVICE_ID_LENGTH ? $deviceId : null,
            'source' => PrismProgramComment::SOURCE_ATHLETE,
            'deleted_at' => null,
        ])->save();
    }

    /**
     * The uuid of a feedback key's athlete comment: the same key always gives the same uuid.
     */
    public static function commentUuid(string $deviceId, string $date, string $track): string
    {
        return Uuid::uuid5(
            (string) config('athlete_feedback.comment_uuid_namespace'),
            "athlete-feedback:{$deviceId}:{$date}:{$track}",
        )->toString();
    }
}
