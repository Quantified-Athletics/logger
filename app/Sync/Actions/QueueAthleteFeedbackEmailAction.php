<?php

namespace App\Sync\Actions;

use App\Sync\FeedbackEmail\FeedbackEmailSettings;
use App\Sync\Jobs\SendAthleteFeedbackEmailJob;
use App\Sync\Models\AthleteFeedback;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queues the feedback email for a saved feedback row (#186, E1–E3), delayed so a quick later save replaces it.
 * Nothing is queued when the email is off or has no recipient. A failed queue push, or a failed send on a sync
 * queue, is logged and never fails the save (D16).
 */
class QueueAthleteFeedbackEmailAction
{
    public function __construct(private Dispatcher $dispatcher) {}

    public function execute(AthleteFeedback $feedback): void
    {
        if (FeedbackEmailSettings::recipients() === [] || $feedback->updated_at === null) {
            return;
        }

        try {
            $this->dispatcher->dispatch(
                (new SendAthleteFeedbackEmailJob($feedback->id, $feedback->updated_at->format($feedback->getDateFormat())))
                    ->delay(FeedbackEmailSettings::delaySeconds())
            );
        } catch (Throwable $exception) {
            Log::error('Failed to queue the athlete feedback email.', [
                'athlete_feedback_id' => $feedback->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
