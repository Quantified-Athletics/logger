<?php

namespace App\DevMail;

use Illuminate\Support\Carbon;

/**
 * One pending mail job in the local outbox (#186, O2). `preview` is null when the job's payload can't be read
 * (`readable` false) or when it would send nothing (the feedback is gone); `note` says why a job would send nothing
 * or what can't be read.
 */
final readonly class OutboxEntry
{
    public function __construct(
        public int $jobId,
        public ?Carbon $availableAt,
        public bool $readable,
        public ?MailPreview $preview,
        public ?string $note = null,
    ) {}

    public static function unreadable(int $jobId, ?Carbon $availableAt, string $reason): self
    {
        return new self($jobId, $availableAt, false, null, $reason);
    }
}
