<?php

namespace App\MailGuard\Listeners;

use App\MailGuard\CapturedMailRecorder;
use App\MailGuard\MailGate;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one gate for every email (#189, G2): returning `false` from a `MessageSending` listener cancels the send, for
 * every mailer and every path (Mailables, queued or not, notifications by mail, `Mail::raw`). On production it lets
 * everything through. A blocked email is kept in `captured_mails` and logged (G3); a failure to keep it is logged
 * and the send is still cancelled.
 */
class CancelMailOutsideProduction
{
    public function __construct(
        private MailGate $mailGate,
        private CapturedMailRecorder $recorder,
    ) {}

    public function handle(MessageSending $event): ?bool
    {
        if ($this->mailGate->mayLeave()) {
            return null;
        }

        $email = $event->message;
        $basePath = $this->mailGate->basePath();
        $context = [
            'subject' => $email->getSubject(),
            'to' => CapturedMailRecorder::plainAddresses($email->getTo()),
            'cc' => CapturedMailRecorder::plainAddresses($email->getCc()),
            'bcc' => CapturedMailRecorder::plainAddresses($email->getBcc()),
            'base_path' => $basePath,
        ];

        Log::info('Mail held back: this machine is not the production site', $context);

        try {
            $mailer = $event->data['mailer'] ?? null;
            $this->recorder->keep($email, is_string($mailer) ? $mailer : null, $basePath, $this->mailGate->environment());
        } catch (Throwable $exception) {
            Log::error('Held-back mail could not be kept; it was still not sent', $context + [
                'exception' => $exception::class.': '.$exception->getMessage(),
            ]);
        }

        return false;
    }
}
