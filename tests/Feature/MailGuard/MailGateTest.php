<?php

namespace Tests\Feature\MailGuard;

use App\Mail\TestEmail;
use App\MailGuard\BasePathResolver;
use App\MailGuard\MailGate;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Message;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Tests\TestCase;

/**
 * #189 S1, G2 and G6: one listener on `MessageSending` cancels every email whenever G1 says this machine may not
 * send. Proven through real sends on the `array` mailer: a blocked send leaves the transport empty.
 */
class MailGateTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCTION_FOLDER = '/home/forge/squirby.ai';

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.default' => 'array', 'mail_guard.production_base_paths' => [self::PRODUCTION_FOLDER]]);
    }

    public function test_the_test_suite_itself_cannot_send(): void
    {
        $this->assertFalse(app(MailGate::class)->mayLeave());

        Mail::to('someone@example.com')->send(new TestEmail('Hello', 'Body'));

        $this->assertNothingReachedTheTransport();
    }

    public function test_a_mailable_from_another_folder_is_cancelled_even_under_production(): void
    {
        $this->runFrom('/home/forge/dev.squirby.ai', 'production');

        Mail::to('someone@example.com')->send(new TestEmail('Hello', 'Body'));

        $this->assertNothingReachedTheTransport();
    }

    public function test_a_mailable_from_the_production_folder_under_local_is_cancelled(): void
    {
        $this->runFrom(self::PRODUCTION_FOLDER, 'local');

        Mail::to('someone@example.com')->send(new TestEmail('Hello', 'Body'));

        $this->assertNothingReachedTheTransport();
    }

    public function test_a_queued_mailable_run_by_the_queue_is_cancelled(): void
    {
        $this->runFrom('/Users/owner/Herd/logger', 'local');
        config(['queue.default' => 'sync']);

        Mail::to('someone@example.com')->queue(new TestEmail('Queued', 'Body'));

        $this->assertNothingReachedTheTransport();
    }

    public function test_a_should_queue_mailable_is_cancelled(): void
    {
        $this->runFrom('/Users/owner/Herd/logger', 'local');
        config(['queue.default' => 'sync']);

        Mail::to('someone@example.com')->send(new QueuedGateTestEmail);

        $this->assertNothingReachedTheTransport();
    }

    public function test_raw_mail_is_cancelled(): void
    {
        $this->runFrom('/Users/owner/Herd/logger', 'local');

        Mail::raw('Plain body', fn (Message $message) => $message->to('someone@example.com')->subject('Raw'));

        $this->assertNothingReachedTheTransport();
    }

    public function test_a_mail_notification_is_cancelled(): void
    {
        $this->runFrom('/Users/owner/Herd/logger', 'local');

        NotificationFacade::route('mail', 'someone@example.com')->notifyNow(new GateTestNotification);

        $this->assertNothingReachedTheTransport();
    }

    public function test_a_named_mailer_is_cancelled_too(): void
    {
        $this->runFrom('/home/forge/dev.squirby.ai', 'production');
        config(['mail.mailers.second_array' => ['transport' => 'array']]);

        Mail::mailer('second_array')->to('someone@example.com')->send(new TestEmail('Hello', 'Body'));

        $this->assertCount(0, Mail::mailer('second_array')->getSymfonyTransport()->messages());
    }

    public function test_a_cancelled_send_fires_no_sent_event(): void
    {
        $this->runFrom('/Users/owner/Herd/logger', 'local');
        $sent = 0;
        Event::listen(MessageSent::class, function () use (&$sent): void {
            $sent++;
        });

        Mail::to('someone@example.com')->send(new TestEmail('Hello', 'Body'));

        $this->assertSame(0, $sent);
    }

    public function test_the_production_folder_under_production_sends_a_mailable(): void
    {
        $this->runFrom(self::PRODUCTION_FOLDER, 'production');

        Mail::to('someone@example.com')->send(new TestEmail('Hello', 'Body'));

        $messages = $this->transportMessages();
        $this->assertCount(1, $messages);
        $this->assertSame('Hello', $messages->first()->getOriginalMessage()->getSubject());
    }

    public function test_the_production_folder_under_production_sends_queued_raw_and_notification_mail(): void
    {
        $this->runFrom(self::PRODUCTION_FOLDER.'/', 'production');
        config(['queue.default' => 'sync']);

        Mail::to('someone@example.com')->queue(new TestEmail('Queued', 'Body'));
        Mail::raw('Plain body', fn (Message $message) => $message->to('someone@example.com')->subject('Raw'));
        NotificationFacade::route('mail', 'someone@example.com')->notifyNow(new GateTestNotification);

        $this->assertCount(3, $this->transportMessages());
    }

    public function test_the_gate_listens_to_message_sending_once(): void
    {
        $listeners = Event::getListeners(MessageSending::class);

        $this->assertCount(1, $listeners);
    }

    public function test_a_faked_mailer_is_unaffected(): void
    {
        Mail::fake();

        Mail::to('someone@example.com')->send(new TestEmail('Hello', 'Body'));

        Mail::assertSent(TestEmail::class);
    }

    private function runFrom(string $basePath, string $environment): void
    {
        $this->app->instance(BasePathResolver::class, new class($basePath) extends BasePathResolver
        {
            public function __construct(private string $fixedPath) {}

            public function resolve(): string
            {
                return $this->fixedPath;
            }
        });
        $this->app['env'] = $environment;
    }

    private function transportMessages(): \Illuminate\Support\Collection
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages();
    }

    private function assertNothingReachedTheTransport(): void
    {
        $this->assertCount(0, $this->transportMessages());
    }
}

class QueuedGateTestEmail extends TestEmail implements ShouldQueue
{
}

class GateTestNotification extends Notification
{
    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Notified')->line('A line.');
    }
}
