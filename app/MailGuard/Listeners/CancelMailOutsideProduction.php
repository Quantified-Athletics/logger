<?php

namespace App\MailGuard\Listeners;

use App\MailGuard\MailGate;
use Illuminate\Mail\Events\MessageSending;

/**
 * The one gate for every email (#189, G2): returning `false` from a `MessageSending` listener cancels the send, for
 * every mailer and every path (Mailables, queued or not, notifications by mail, `Mail::raw`). On production it lets
 * everything through.
 */
class CancelMailOutsideProduction
{
    public function __construct(private MailGate $mailGate) {}

    public function handle(MessageSending $event): ?bool
    {
        if ($this->mailGate->mayLeave()) {
            return null;
        }

        return false;
    }
}
