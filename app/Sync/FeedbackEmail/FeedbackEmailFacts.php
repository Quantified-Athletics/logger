<?php

namespace App\Sync\FeedbackEmail;

/**
 * Everything the feedback email (#186) is built from, already read from the database, so the builders stay pure.
 *
 * - `feedback`: the row's raw-data fields (`date` as `Y-m-d`, `track`, `device_id`, `user_id`, `program_uuid`,
 *   `workout_id`, `workout_uuid`, `reported_name`, `comment`, `reactions`, `context`).
 * - `userName`, `userEmail`: the row's user, when it has one.
 * - `programName`: `prism_programs.name` for the row's gym and program, when known.
 * - `historyCount`: the athlete's feedback rows (by `user_id` when signed in, else by `device_id`), this one included.
 * - `lastOtherDate`: the newest other row's date (`Y-m-d`), null when this is the first.
 * - `alreadyEmailed`: the row was emailed before, so this send is an update.
 */
final readonly class FeedbackEmailFacts
{
    /**
     * @param  array<string, mixed>  $feedback
     */
    public function __construct(
        public array $feedback,
        public ?string $userName,
        public ?string $userEmail,
        public ?string $programName,
        public int $historyCount,
        public ?string $lastOtherDate,
        public bool $alreadyEmailed,
    ) {}

    public function isSignedIn(): bool
    {
        return ($this->feedback['user_id'] ?? null) !== null;
    }
}
