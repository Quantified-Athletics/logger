<?php

namespace App\Sync\FeedbackEmail;

use App\Sync\Models\AthleteFeedback;
use App\Sync\Models\PrismProgram;

/**
 * Reads what the feedback email (#186) is built from for one feedback row, so `FeedbackEmailBuilder` stays pure.
 */
class FeedbackEmailFactsReader
{
    public function read(AthleteFeedback $feedback): FeedbackEmailFacts
    {
        $user = $feedback->user;
        $history = AthleteFeedback::query()->when(
            $feedback->user_id !== null,
            fn ($query) => $query->where('user_id', $feedback->user_id),
            fn ($query) => $query->where('device_id', $feedback->device_id),
        );
        $lastOther = (clone $history)->whereKeyNot($feedback->getKey())->latest('date')->first();

        return new FeedbackEmailFacts(
            feedback: [
                'date' => $feedback->date->format('Y-m-d'),
                'track' => $feedback->track,
                'device_id' => $feedback->device_id,
                'user_id' => $feedback->user_id,
                'program_uuid' => $feedback->program_uuid,
                'workout_id' => $feedback->workout_id,
                'workout_uuid' => $feedback->workout_uuid,
                'reported_name' => $feedback->reported_name,
                'comment' => $feedback->comment,
                'reactions' => $feedback->reactions,
                'context' => $feedback->context,
            ],
            userName: $user?->name,
            userEmail: $user?->email,
            programName: $this->programName($feedback),
            historyCount: $history->count(),
            lastOtherDate: $lastOther?->date->format('Y-m-d'),
            alreadyEmailed: $feedback->emailed_at !== null,
        );
    }

    private function programName(AthleteFeedback $feedback): ?string
    {
        if ($feedback->gym_id === null || $feedback->program_uuid === null) {
            return null;
        }

        return PrismProgram::query()
            ->where('gym_id', $feedback->gym_id)
            ->where('program_uuid', $feedback->program_uuid)
            ->value('name');
    }
}
