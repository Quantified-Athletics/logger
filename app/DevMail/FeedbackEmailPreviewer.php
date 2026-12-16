<?php

namespace App\DevMail;

use App\Mail\AthleteFeedbackEmail;
use App\Sync\FeedbackEmail\FeedbackEmailFactsReader;
use App\Sync\FeedbackEmail\FeedbackEmailSettings;
use App\Sync\Models\AthleteFeedback;

/**
 * The feedback email one row would produce now (#186, O3, O4), built the way the job builds it: the facts reader,
 * then `AthleteFeedbackEmail::fromFacts`, sent to the configured recipients.
 */
class FeedbackEmailPreviewer
{
    public function __construct(
        private FeedbackEmailFactsReader $factsReader,
        private MailPreviewRenderer $renderer,
    ) {}

    public function preview(AthleteFeedback $feedback): MailPreview
    {
        return $this->renderer->render(
            AthleteFeedbackEmail::fromFacts($this->factsReader->read($feedback)),
            FeedbackEmailSettings::recipients(),
        );
    }
}
