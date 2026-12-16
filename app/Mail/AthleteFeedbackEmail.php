<?php

namespace App\Mail;

use App\Sync\FeedbackEmail\FeedbackEmailContent;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * An athlete's feedback, emailed to the owner (#186). From the app's address with the athlete's name (N3) as
 * "{name} via Squirby", never from the athlete's address; Reply-To the signed-in user's email, none otherwise.
 * It only renders what `FeedbackEmailBuilder` returned.
 */
class AthleteFeedbackEmail extends Mailable
{
    use Queueable;

    public function __construct(
        public FeedbackEmailContent $content,
        public ?string $replyToAddress,
    ) {}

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
