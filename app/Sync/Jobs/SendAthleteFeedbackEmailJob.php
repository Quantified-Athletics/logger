<?php

namespace App\Sync\Jobs;

use App\Mail\AthleteFeedbackEmail;
use App\Sync\FeedbackEmail\FeedbackEmailBuilder;
use App\Sync\FeedbackEmail\FeedbackEmailFactsReader;
use App\Sync\FeedbackEmail\FeedbackEmailSettings;
use App\Sync\Models\AthleteFeedback;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails one athlete feedback (#186), queued with a delay after each save that leaves feedback (E1, E2). It sends
 * only when the row still exists and its `updated_at` is still the one it was queued for: a newer save queued its
 * own job, which sends instead. Before sending it claims the row by setting `emailed_at` (D14) and `updated_at` to
 * the same moment, on that condition and only when the row's last write wasn't such a claim, so two jobs queued
 * for the same save never both send. A send for a row emailed
 * before is an update (`Updated: `).
 */
class SendAthleteFeedbackEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public int $feedbackId,
        public string $queuedUpdatedAt,
    ) {}

    public function handle(FeedbackEmailFactsReader $factsReader): void
    {
        $recipients = FeedbackEmailSettings::recipients();
        $feedback = AthleteFeedback::query()->with('user')->find($this->feedbackId);

        if ($recipients === [] || $feedback === null || ! $this->isStillQueuedSave($feedback)) {
            return;
        }

        $facts = $factsReader->read($feedback);
        $claimedAt = $feedback->freshTimestampString();
        $claimed = AthleteFeedback::query()
            ->whereKey($this->feedbackId)
            ->where('updated_at', $this->queuedUpdatedAt)
            ->where(fn ($query) => $query->whereNull('emailed_at')->orWhereColumn('emailed_at', '!=', 'updated_at'))
            ->update(['emailed_at' => $claimedAt, 'updated_at' => $claimedAt]);

        if ($claimed === 0) {
            return;
        }

        try {
            Mail::to($recipients)->send(new AthleteFeedbackEmail(
                FeedbackEmailBuilder::build($facts),
                $feedback->user?->email,
            ));
        } catch (Throwable $exception) {
            $this->releaseClaim($feedback, $claimedAt);

            throw $exception;
        }
    }

    private function isStillQueuedSave(AthleteFeedback $feedback): bool
    {
        return $feedback->updated_at?->format($feedback->getDateFormat()) === $this->queuedUpdatedAt;
    }

    /**
     * Puts back `emailed_at` and `updated_at` as they were, unless the row changed since, so a retry can send.
     */
    private function releaseClaim(AthleteFeedback $feedback, string $claimedAt): void
    {
        AthleteFeedback::query()
            ->whereKey($this->feedbackId)
            ->where('emailed_at', $claimedAt)
            ->where('updated_at', $claimedAt)
            ->update([
                'emailed_at' => $feedback->getRawOriginal('emailed_at'),
                'updated_at' => $this->queuedUpdatedAt,
            ]);
    }
}
