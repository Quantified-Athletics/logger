<?php

namespace App\DevMail;

use App\Mail\AthleteFeedbackEmail;
use Illuminate\Mail\Mailable;

/**
 * Renders a Mailable the way it would be sent (#186, O3): `render()` for the HTML, which also fills its envelope,
 * and its text view for the plain text. It never sends.
 */
class MailPreviewRenderer
{
    /**
     * @param  list<string>|null  $recipients  the addresses the sender will use; null to take the Mailable's own
     */
    public function render(Mailable $mailable, ?array $recipients = null): MailPreview
    {
        $html = (string) $mailable->render();
        $text = $mailable->textView !== null
            ? view($mailable->textView, $mailable->buildViewData())->render()
            : null;
        $from = $mailable->from !== []
            ? $mailable->from
            : [['address' => config('mail.from.address'), 'name' => config('mail.from.name')]];

        return new MailPreview(
            from: $this->addresses($from),
            replyTo: $this->addresses($mailable->replyTo),
            to: $recipients ?? $this->addresses($mailable->to),
            subject: (string) ($mailable->subject ?? ''),
            html: $html,
            text: $text,
            rawJson: $this->rawJson($mailable),
        );
    }

    /**
     * @param  array<int, array{address?: mixed, name?: mixed}>  $addresses
     * @return list<string>
     */
    private function addresses(array $addresses): array
    {
        return array_values(array_map(function (array $address): string {
            $name = trim((string) ($address['name'] ?? ''));
            $email = (string) ($address['address'] ?? '');

            return $name !== '' ? "{$name} <{$email}>" : $email;
        }, $addresses));
    }

    private function rawJson(Mailable $mailable): ?string
    {
        if (! $mailable instanceof AthleteFeedbackEmail) {
            return null;
        }

        foreach ($mailable->content->sections as $section) {
            if ($section->key === 'raw') {
                return $section->lines[0] ?? null;
            }
        }

        return null;
    }
}
