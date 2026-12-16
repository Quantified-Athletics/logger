<?php

namespace App\Sync\FeedbackEmail;

/**
 * The feedback email's words (#186): its subject (E5), the athlete's name by the one name rule (N3) and its
 * sections in E6's order. The Mailable and its views only render this.
 */
final readonly class FeedbackEmailContent
{
    /**
     * @param  list<FeedbackEmailSection>  $sections
     */
    public function __construct(
        public string $subject,
        public string $athleteName,
        public array $sections,
    ) {}
}
