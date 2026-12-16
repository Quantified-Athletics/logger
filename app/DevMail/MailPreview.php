<?php

namespace App\DevMail;

/**
 * One email as it would be sent (#186, O3): its addresses as display text ("Name <address>"), subject, rendered
 * HTML and plain text, and the raw-data JSON when the email carries one (the feedback email).
 */
final readonly class MailPreview
{
    /**
     * @param  list<string>  $from
     * @param  list<string>  $replyTo
     * @param  list<string>  $to
     */
    public function __construct(
        public array $from,
        public array $replyTo,
        public array $to,
        public string $subject,
        public string $html,
        public ?string $text,
        public ?string $rawJson,
    ) {}
}
