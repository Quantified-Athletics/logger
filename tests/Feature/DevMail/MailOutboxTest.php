<?php

namespace Tests\Feature\DevMail;

use App\Mail\AthleteFeedbackEmail;
use App\Mail\TestEmail;
use App\Models\User;
use App\Sync\FeedbackEmail\FeedbackEmailFactsReader;
use App\Sync\Jobs\SendAthleteFeedbackEmailJob;
use App\Sync\Models\AthleteFeedback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * #186 S5: the local-only mail outbox (`/dev/mail`, O1–O6). It lists pending mail jobs from the database queue and
 * the latest feedback rows, and shows an email as it would be sent, rendered through the Mailable, without ever
 * sending, dispatching, deleting or releasing a job. Outside `local` the page doesn't exist.
 */
class MailOutboxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'athlete_feedback.email.enabled' => true,
            'athlete_feedback.email.to' => 'coach@example.com, owner@example.com',
            'athlete_feedback.email.delay_seconds' => 120,
            'mail.from.address' => 'feedback@example.com',
            'mail.from.name' => 'Squirby',
        ]);
    }

    public function test_the_outbox_is_not_found_under_testing(): void
    {
        $this->get('/dev/mail')->assertNotFound();
    }

    public function test_the_outbox_is_not_found_under_production_even_when_its_routes_file_is_loaded(): void
    {
        $this->loadOutboxRoutesAs('production');

        $this->get('/dev/mail')->assertNotFound();
        $this->get('/dev/mail/feedback/1')->assertNotFound();
        $this->get('/dev/mail/jobs/1')->assertNotFound();
    }

    public function test_the_web_routes_load_the_outbox_routes_file(): void
    {
        $this->assertStringContainsString("require __DIR__.'/dev-mail.php';", file_get_contents(base_path('routes/web.php')));
    }

    public function test_the_list_shows_queued_feedback_emails_newest_first_with_subject_to_and_due_time(): void
    {
        $this->loadOutboxRoutesAs('local');
        Carbon::setTestNow('2026-12-16 10:00:00');
        $first = $this->feedback(['comment' => 'Knee felt off on the squats']);
        $this->queueFeedbackJob($first);
        Carbon::setTestNow('2026-12-16 10:05:00');
        $second = $this->feedback(['device_id' => 'device-two-0000', 'track' => 'pump', 'comment' => 'Loved the finisher', 'user_id' => null, 'reported_name' => 'Sam']);
        $this->queueFeedbackJob($second);

        $response = $this->get('/dev/mail')->assertOk();

        $response->assertSeeInOrder([
            'Sam (not signed in) · Pump Wed Dec 16: &quot;Loved the finisher&quot;',
            '2026-12-16 10:07:00',
            'Alex Doe · Peak Wed Dec 16: &quot;Knee felt off on the squats&quot;',
            '2026-12-16 10:02:00',
        ], false);
        $response->assertSee('coach@example.com, owner@example.com');
    }

    public function test_the_list_includes_a_generic_queued_mailable_and_skips_jobs_that_are_not_mail(): void
    {
        $this->loadOutboxRoutesAs('local');
        Mail::to('someone@example.com')->later(now()->addMinutes(5), (new TestEmail('Hello from the queue'))->onConnection('database'));
        $this->insertJobRow(json_encode([
            'displayName' => 'App\\Jobs\\SomethingElse',
            'data' => ['commandName' => 'App\\Jobs\\SomethingElse', 'command' => 'O:8:"stdClass":0:{}'],
        ]));

        $response = $this->get('/dev/mail')->assertOk();

        $response->assertSee('Hello from the queue');
        $response->assertSee('someone@example.com');
        $response->assertDontSee('SomethingElse');
    }

    public function test_an_unreadable_payload_shows_as_unreadable_never_an_error_page(): void
    {
        $this->loadOutboxRoutesAs('local');
        $notJson = $this->insertJobRow('this is not json');
        $badCommand = $this->insertJobRow(json_encode([
            'displayName' => SendAthleteFeedbackEmailJob::class,
            'data' => ['commandName' => SendAthleteFeedbackEmailJob::class, 'command' => 'O:999:"broken'],
        ]));

        $this->get('/dev/mail')->assertOk()->assertSee('unreadable');
        $this->get("/dev/mail/jobs/{$notJson}")->assertOk()->assertSee('unreadable');
        $this->get("/dev/mail/jobs/{$badCommand}")->assertOk()->assertSee('unreadable');
    }

    public function test_the_detail_shows_the_feedback_email_as_it_would_be_sent_through_the_mailable(): void
    {
        $this->loadOutboxRoutesAs('local');
        $row = $this->feedback();
        $jobId = $this->queueFeedbackJob($row);
        $expected = AthleteFeedbackEmail::fromFacts(app(FeedbackEmailFactsReader::class)->read($row->fresh()));
        $expectedHtml = $expected->render();

        $response = $this->get("/dev/mail/jobs/{$jobId}")->assertOk();

        $response->assertSeeInOrder([
            'From', 'Alex Doe via Squirby', 'feedback@example.com',
            'Reply-To', 'alex@example.com',
            'To', 'coach@example.com, owner@example.com',
            'Subject', 'Alex Doe · Peak Wed Dec 16: &quot;Knee felt off on the squats&quot;',
        ], false);
        $response->assertSee('<iframe sandbox="" srcdoc="'.e($expectedHtml).'"', false);
        $response->assertSee('- Burpees');
        $response->assertSee('&quot;device_id&quot;: &quot;device-one-0000&quot;', false);
    }

    public function test_an_anonymous_feedback_detail_shows_no_reply_to(): void
    {
        $this->loadOutboxRoutesAs('local');
        $row = $this->feedback(['user_id' => null, 'reported_name' => 'Sam']);
        $jobId = $this->queueFeedbackJob($row);

        $response = $this->get("/dev/mail/jobs/{$jobId}")->assertOk();

        $response->assertSee('Sam (not signed in) via Squirby');
        $response->assertDontSee('alex@example.com');
        $response->assertSee('(none)');
    }

    public function test_viewing_sends_nothing_and_leaves_the_job_rows_and_the_feedback_unchanged(): void
    {
        $this->loadOutboxRoutesAs('local');
        $row = $this->feedback();
        $jobId = $this->queueFeedbackJob($row);
        Mail::to('someone@example.com')->later(now()->addMinutes(5), (new TestEmail('Hello from the queue'))->onConnection('database'));
        $genericJobId = (int) DB::table('jobs')->max('id');
        $jobsBefore = DB::table('jobs')->orderBy('id')->get()->map(fn ($job): array => (array) $job)->all();
        $feedbackBefore = DB::table('athlete_feedback')->get()->map(fn ($feedback): array => (array) $feedback)->all();
        Mail::fake();
        Queue::fake();

        $this->get('/dev/mail')->assertOk();
        $this->get("/dev/mail/jobs/{$jobId}")->assertOk();
        $this->get("/dev/mail/jobs/{$genericJobId}")->assertOk()->assertSee('Hello from the queue');
        $this->get("/dev/mail/feedback/{$row->id}")->assertOk();

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
        $this->assertSame($jobsBefore, DB::table('jobs')->orderBy('id')->get()->map(fn ($job): array => (array) $job)->all());
        $this->assertSame($feedbackBefore, DB::table('athlete_feedback')->get()->map(fn ($feedback): array => (array) $feedback)->all());
    }

    public function test_preview_by_feedback_lists_the_latest_rows_and_renders_each_through_the_mailable(): void
    {
        $this->loadOutboxRoutesAs('local');
        $row = $this->feedback(['emailed_at' => now()->subDay()]);
        $expected = AthleteFeedbackEmail::fromFacts(app(FeedbackEmailFactsReader::class)->read($row->fresh()));
        $expectedHtml = $expected->render();

        $this->get('/dev/mail')->assertOk()
            ->assertSee('Preview by feedback')
            ->assertSee("/dev/mail/feedback/{$row->id}");

        $response = $this->get("/dev/mail/feedback/{$row->id}")->assertOk();
        $response->assertSee('Updated: Alex Doe · Peak Wed Dec 16: &quot;Knee felt off on the squats&quot;', false);
        $response->assertSee('<iframe sandbox="" srcdoc="'.e($expectedHtml).'"', false);
        $response->assertSee('coach@example.com, owner@example.com');
    }

    public function test_an_unknown_job_or_feedback_is_not_found(): void
    {
        $this->loadOutboxRoutesAs('local');

        $this->get('/dev/mail/jobs/999')->assertNotFound();
        $this->get('/dev/mail/feedback/999')->assertNotFound();
    }

    /**
     * Loads the outbox's routes file as the app would, under the given environment.
     */
    private function loadOutboxRoutesAs(string $environment): void
    {
        $this->app['env'] = $environment;
        Route::middleware('web')->group(base_path('routes/dev-mail.php'));
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function feedback(array $overrides = []): AthleteFeedback
    {
        $user = User::query()->where('email', 'alex@example.com')->first()
            ?? User::factory()->create(['name' => 'Alex Doe', 'email' => 'alex@example.com']);

        return AthleteFeedback::create(array_merge([
            'device_id' => 'device-one-0000',
            'user_id' => $user->id,
            'date' => '2026-12-16',
            'track' => 'peak',
            'comment' => 'Knee felt off on the squats',
            'reactions' => [
                '1' => ['exerciseName' => 'Burpees', 'reaction' => 'up'],
                '2' => ['exerciseName' => 'Goblet Squat', 'reaction' => 'down'],
            ],
            'context' => ['programDayName' => 'Lower Strength'],
        ], $overrides));
    }

    private function queueFeedbackJob(AthleteFeedback $feedback): int
    {
        Queue::connection('database')->later(
            120,
            new SendAthleteFeedbackEmailJob($feedback->id, $feedback->updated_at->format('Y-m-d H:i:s')),
        );

        return (int) DB::table('jobs')->max('id');
    }

    private function insertJobRow(string $payload): int
    {
        return (int) DB::table('jobs')->insertGetId([
            'queue' => 'default',
            'payload' => $payload,
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->addMinutes(2)->getTimestamp(),
            'created_at' => now()->getTimestamp(),
        ]);
    }
}
