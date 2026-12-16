<?php

namespace App\Mail;

use App\Sync\FeedbackEmail\FeedbackEmailBuilder;
use App\Sync\FeedbackEmail\FeedbackEmailContent;
use App\Sync\FeedbackEmail\FeedbackEmailFacts;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * An athlete's feedback, emailed to the owner (#186). From the app's address with the athlete's name (N3) as
 * "{name} via Squirby", never from the athlete's address; Reply-To the signed-in user's email, none otherwise.
 * It only renders what `FeedbackEmailBuilder` returned; `fromFacts` is the one way the job and the local outbox
 * build it.
 */
class AthleteFeedbackEmail extends Mailable
{
    use Queueable;

    public function __construct(
        public FeedbackEmailContent $content,
        public ?string $replyToAddress,
    ) {}

    /**
     * The email for one feedback: the builders' words, and Reply-To the user's email only when the row is signed in.
     */
    public static function fromFacts(FeedbackEmailFacts $facts): self
    {
        return new self(
            FeedbackEmailBuilder::build($facts),
            $facts->isSignedIn() ? $facts->userEmail : null,
        );
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), "{$this->content->athleteName} via Squirby"),
            replyTo: $this->replyToAddress !== null ? [new Address($this->replyToAddress)] : [],
            subject: $this->content->subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.athlete-feedback',
            text: 'emails.athlete-feedback-text',
            with: ['sections' => $this->content->sections],
        );
    }
}
