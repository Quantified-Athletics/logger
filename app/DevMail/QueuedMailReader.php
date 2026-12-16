<?php

namespace App\DevMail;

use App\DevMail\Models\QueuedJob;
use App\Sync\FeedbackEmail\FeedbackEmailSettings;
use App\Sync\Jobs\SendAthleteFeedbackEmailJob;
use App\Sync\Models\AthleteFeedback;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Reads pending mail jobs from the database queue for the local outbox (#186, O2, O3): the feedback email's job and
 * queued Mailables. Other jobs are left out. A payload that can't be read becomes an "unreadable" entry, never an
 * error. It only reads: it never runs, dispatches, deletes or releases a job.
 */
class QueuedMailReader
{
    public function __construct(
        private MailPreviewRenderer $renderer,
        private FeedbackEmailPreviewer $feedbackPreviewer,
    ) {}

    /**
     * Pending mail jobs, newest first.
     *
     * @return list<OutboxEntry>
     */
    public function pending(): array
    {
        $entries = [];

        foreach (QueuedJob::query()->orderByDesc('id')->get() as $job) {
            $entry = $this->read($job);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * One job as an outbox entry; null when the job isn't a mail job.
     */
    public function read(QueuedJob $job): ?OutboxEntry
    {
        $availableAt = is_numeric($job->available_at)
            ? Carbon::createFromTimestamp((int) $job->available_at, config('app.timezone'))
            : null;
        $payload = json_decode((string) $job->payload, true);

        if (! is_array($payload)) {
            return OutboxEntry::unreadable($job->id, $availableAt, 'The payload is not JSON.');
        }

        $commandName = $payload['data']['commandName'] ?? $payload['displayName'] ?? null;
        if ($commandName !== SendAthleteFeedbackEmailJob::class && $commandName !== SendQueuedMailable::class) {
            return null;
        }

        try {
            $command = $this->unserializeCommand($payload['data']['command'] ?? null);

            if ($command instanceof SendAthleteFeedbackEmailJob) {
                return $this->feedbackEntry($job->id, $availableAt, $command);
            }

            if ($command instanceof SendQueuedMailable && $command->mailable instanceof Mailable) {
                return new OutboxEntry($job->id, $availableAt, true, $this->renderer->render($command->mailable));
            }
        } catch (Throwable $exception) {
            return OutboxEntry::unreadable($job->id, $availableAt, 'The job can\'t be read: '.$exception->getMessage());
        }

        return OutboxEntry::unreadable($job->id, $availableAt, 'The job\'s command can\'t be read.');
    }

    private function feedbackEntry(int $jobId, ?Carbon $availableAt, SendAthleteFeedbackEmailJob $command): OutboxEntry
    {
        $feedback = AthleteFeedback::query()->with('user')->find($command->feedbackId);

        if ($feedback === null) {
            return new OutboxEntry($jobId, $availableAt, true, null, 'The feedback was deleted: this job will send nothing.');
        }

        $note = null;
        if (! $command->isStillQueuedSave($feedback)) {
            $note = 'The feedback changed since this job was queued: this job will send nothing (the newer save\'s job sends). Shown as the feedback reads now.';
        } elseif (FeedbackEmailSettings::recipients() === []) {
            $note = 'The email is off or has no recipient: this job will send nothing.';
        }

        return new OutboxEntry($jobId, $availableAt, true, $this->feedbackPreviewer->preview($feedback), $note);
    }

    /**
     * Unserializes a queued command the way the queue worker does: plain, or encrypted for `ShouldBeEncrypted`.
     */
    private function unserializeCommand(mixed $command): mixed
    {
        if (! is_string($command)) {
            return null;
        }

        if (! str_starts_with($command, 'O:')) {
            $command = app(Encrypter::class)->decrypt($command);
        }

        return unserialize($command);
    }
}
