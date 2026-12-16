<?php

namespace Tests\Feature\MailGuard;

use App\Mail\AthleteFeedbackEmail;
use App\Mail\TestEmail;
use App\MailGuard\BasePathResolver;
use App\MailGuard\Models\CapturedMail;
use App\Sync\FeedbackEmail\FeedbackEmailFacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * #189 S2 and G3: an email the gate holds back is kept in `captured_mails` (headers, HTML and text, the mailer it
 * would have used, and the folder and environment that blocked it), with one log line. A failure to keep it never
 * lets it through. Only the newest 500 are kept.
 */
class CapturedMailTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCTION_FOLDER = '/home/forge/squirby.ai';

    private const DEV_FOLDER = '/home/forge/dev.squirby.ai';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'array',
            'mail.from.address' => 'hello@squirby.test',
            'mail.from.name' => 'Squirby',
            'mail_guard.production_base_paths' => [self::PRODUCTION_FOLDER],
        ]);
    }

    public function test_a_blocked_feedback_email_is_kept_with_its_headers_bodies_mailer_folder_and_environment(): void
    {
        $this->runFrom(self::DEV_FOLDER, 'staging');

        Mail::to('owner@example.com')->send(AthleteFeedbackEmail::fromFacts($this->feedbackFacts()));

        $this->assertNothingReachedTheTransport();
        $this->assertSame(1, CapturedMail::query()->count());
        $captured = CapturedMail::query()->firstOrFail();
        $this->assertSame('hello@squirby.test', $captured->from_address);
        $this->assertSame('Alex Doe via Squirby', $captured->from_name);
        $this->assertSame([['address' => 'alex@example.com', 'name' => null]], $captured->reply_to_addresses);
        $this->assertSame([['address' => 'owner@example.com', 'name' => null]], $captured->to_addresses);
        $this->assertSame([], $captured->cc_addresses);
        $this->assertSame([], $captured->bcc_addresses);
        $this->assertSame('Alex Doe · Peak Wed Dec 16: "Knee felt off on the squats"', $captured->subject);
        $this->assertStringContainsString('<html', (string) $captured->html_body);
        $this->assertStringContainsString('Knee felt off on the squats', (string) $captured->html_body);
        $this->assertStringContainsString('Raw data', (string) $captured->html_body);
        $this->assertStringNotContainsString('<html', (string) $captured->text_body);
        $this->assertStringContainsString('Knee felt off on the squats', (string) $captured->text_body);
        $this->assertStringContainsString('Raw data', (string) $captured->text_body);
        $this->assertSame([], $captured->attachment_names);
        $this->assertSame('array', $captured->mailer);
        $this->assertSame(self::DEV_FOLDER, $captured->base_path);
        $this->assertSame('staging', $captured->environment);
        $this->assertNotNull($captured->created_at);
    }

    public function test_a_blocked_email_writes_one_log_line_with_subject_recipients_and_folder(): void
    {
        $this->runFrom(self::DEV_FOLDER, 'production');
        Log::spy();

        Mail::to('owner@example.com')->cc('coach@example.com')->send(new TestEmail('Held subject', 'Body'));

        Log::shouldHaveReceived('info')->once()->withArgs(function (string $message, array $context): bool {
            return str_contains($message, 'held back')
                && $context['subject'] === 'Held subject'
                && $context['to'] === ['owner@example.com']
                && $context['cc'] === ['coach@example.com']
                && $context['base_path'] === self::DEV_FOLDER;
        });
        Log::shouldNotHaveReceived('error');
    }

    public function test_cc_bcc_named_recipients_and_attachment_names_are_kept_but_not_the_attachments(): void
    {
        $this->runFrom(self::DEV_FOLDER, 'local');

        Mail::raw('Plain body', function (Message $message): void {
            $message->to('owner@example.com', 'The Owner')
                ->cc('coach@example.com')
                ->bcc('audit@example.com', 'Audit')
                ->subject('Raw with attachment')
                ->attachData('secret,contents', 'report.csv');
        });

        $this->assertNothingReachedTheTransport();
        $captured = CapturedMail::query()->firstOrFail();
        $this->assertSame([['address' => 'owner@example.com', 'name' => 'The Owner']], $captured->to_addresses);
        $this->assertSame([['address' => 'coach@example.com', 'name' => null]], $captured->cc_addresses);
        $this->assertSame([['address' => 'audit@example.com', 'name' => 'Audit']], $captured->bcc_addresses);
        $this->assertSame(['report.csv'], $captured->attachment_names);
        $this->assertSame('Plain body', $captured->text_body);
        $this->assertNull($captured->html_body);
        $this->assertSame('hello@squirby.test', $captured->from_address);
        $this->assertSame('Squirby', $captured->from_name);
        $this->assertSame('local', $captured->environment);
    }

    public function test_the_test_suite_folder_keeps_what_it_blocks(): void
    {
        Mail::to('owner@example.com')->send(new TestEmail('From the suite', 'Body'));

        $this->assertNothingReachedTheTransport();
        $captured = CapturedMail::query()->firstOrFail();
        $this->assertSame('From the suite', $captured->subject);
        $this->assertSame(BasePathResolver::realPathOf(base_path()), $captured->base_path);
        $this->assertSame('testing', $captured->environment);
    }

    public function test_a_failure_to_store_still_cancels_the_send_and_is_logged(): void
    {
        $this->runFrom(self::DEV_FOLDER, 'production');
        Schema::drop('captured_mails');
        Log::spy();

        Mail::to('owner@example.com')->send(new TestEmail('Cannot keep', 'Body'));

        $this->assertNothingReachedTheTransport();
        Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context): bool {
            return str_contains($message, 'could not be kept')
                && $context['subject'] === 'Cannot keep'
                && $context['base_path'] === self::DEV_FOLDER
                && is_string($context['exception']);
        });
    }

    public function test_the_501st_capture_prunes_the_oldest(): void
    {
        $this->runFrom(self::DEV_FOLDER, 'local');
        foreach (range(1, CapturedMail::KEEP_NEWEST) as $number) {
            CapturedMail::query()->create($this->storedRow("Old {$number}"));
        }
        $oldestId = CapturedMail::query()->min('id');

        Mail::to('owner@example.com')->send(new TestEmail('The newest', 'Body'));

        $this->assertSame(500, CapturedMail::KEEP_NEWEST);
        $this->assertSame(500, CapturedMail::query()->count());
        $this->assertNull(CapturedMail::query()->find($oldestId));
        $this->assertTrue(CapturedMail::query()->where('subject', 'Old 2')->exists());
        $this->assertTrue(CapturedMail::query()->where('subject', 'The newest')->exists());
    }

    public function test_fewer_than_500_are_all_kept(): void
    {
        $this->runFrom(self::DEV_FOLDER, 'local');

        Mail::to('owner@example.com')->send(new TestEmail('One', 'Body'));
        Mail::to('owner@example.com')->send(new TestEmail('Two', 'Body'));
        Mail::raw('Three', fn (Message $message) => $message->to('owner@example.com')->subject('Three'));

        $this->assertSame(['One', 'Two', 'Three'], CapturedMail::query()->orderBy('id')->pluck('subject')->all());
    }

    public function test_production_sends_and_keeps_nothing(): void
    {
        $this->runFrom(self::PRODUCTION_FOLDER, 'production');
        Log::spy();

        Mail::to('owner@example.com')->send(AthleteFeedbackEmail::fromFacts($this->feedbackFacts()));

        $this->assertCount(1, Mail::mailer('array')->getSymfonyTransport()->messages());
        $this->assertSame(0, CapturedMail::query()->count());
        Log::shouldNotHaveReceived('info');
    }

    public function test_a_faked_mailer_keeps_nothing(): void
    {
        Mail::fake();

        Mail::to('owner@example.com')->send(new TestEmail('Faked', 'Body'));

        Mail::assertSent(TestEmail::class);
        $this->assertSame(0, CapturedMail::query()->count());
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

    private function assertNothingReachedTheTransport(): void
    {
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    /**
     * @return array<string, mixed>
     */
    private function storedRow(string $subject): array
    {
        return [
            'from_address' => 'hello@squirby.test',
            'from_name' => 'Squirby',
            'reply_to_addresses' => [],
            'to_addresses' => [['address' => 'owner@example.com', 'name' => null]],
            'cc_addresses' => [],
            'bcc_addresses' => [],
            'subject' => $subject,
            'html_body' => null,
            'text_body' => 'Body',
            'attachment_names' => [],
            'mailer' => 'array',
            'base_path' => self::DEV_FOLDER,
            'environment' => 'local',
        ];
    }

    private function feedbackFacts(): FeedbackEmailFacts
    {
        return new FeedbackEmailFacts(
            feedback: [
                'date' => '2026-12-16',
                'track' => 'peak',
                'device_id' => '3f2a9c1b-7d4e-4c1a-9f00-0123456789ab',
                'user_id' => 7,
                'program_uuid' => '11111111-2222-3333-4444-555555555555',
                'workout_id' => 'w2d3',
                'workout_uuid' => '66666666-7777-8888-9999-000000000000',
                'reported_name' => 'Sam',
                'comment' => 'Knee felt off on the squats',
                'reactions' => null,
                'context' => null,
            ],
            userName: 'Alex Doe',
            userEmail: 'alex@example.com',
            programName: 'Winter Block',
            historyCount: 3,
            lastOtherDate: '2026-12-14',
            alreadyEmailed: false,
        );
    }
}
