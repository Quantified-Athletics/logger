<?php

namespace Tests\Feature\Sync;

use App\Mail\AthleteFeedbackEmail;
use App\Models\User;
use App\Sync\Jobs\SendAthleteFeedbackEmailJob;
use App\Sync\Models\AthleteFeedback;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismAthletePublication;
use App\Sync\Models\PrismProgram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * #186 S3: each feedback save that leaves feedback queues one debounced feedback email (E1–E3), and the job sends
 * only for the save it was queued for (E2), proven through the real `POST /api/sync/feedback` route.
 */
class AthleteFeedbackEmailQueueTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_ID = '6f1c2b8e-3d4a-4e5f-9a1b-2c3d4e5f6a7b';

    private const PROGRAM_UUID = 'b7e2c1d0-5a4f-4e3d-9c2b-1a0f9e8d7c6b';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'athlete_feedback.email.enabled' => true,
            'athlete_feedback.email.to' => 'coach@example.com, owner@example.com',
            'athlete_feedback.email.delay_seconds' => 120,
            'mail.from.address' => 'feedback@example.com',
        ]);
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        PrismAthletePublication::create([
            'gym_id' => 'the-cove',
            'program_uuid' => self::PROGRAM_UUID,
            'track' => 'peak',
            'start_date' => '2026-12-07',
            'raw' => '{"metadata":{},"workouts":[]}',
            'published_at' => now(),
        ]);
        PrismProgram::create(['gym_id' => 'the-cove', 'program_uuid' => self::PROGRAM_UUID, 'name' => 'Winter Block', 'week_count' => 4]);
    }

    public function test_the_settings_default_to_off_with_no_recipient_and_a_two_minute_delay(): void
    {
        $config = require base_path('config/athlete_feedback.php');

        $this->assertFalse($config['email']['enabled']);
        $this->assertSame('', $config['email']['to']);
        $this->assertSame(120, $config['email']['delay_seconds']);
    }

    public function test_a_save_with_text_queues_one_job_with_the_configured_delay(): void
    {
        Queue::fake();
        config(['athlete_feedback.email.delay_seconds' => 300]);

        $this->send($this->payload())->assertOk()->assertExactJson(['status' => 'saved']);

        $row = AthleteFeedback::sole();
        Queue::assertPushed(SendAthleteFeedbackEmailJob::class, 1);
        Queue::assertPushed(SendAthleteFeedbackEmailJob::class, function (SendAthleteFeedbackEmailJob $job) use ($row): bool {
            return $job->feedbackId === $row->id
                && $job->queuedUpdatedAt === $row->updated_at->format('Y-m-d H:i:s')
                && $job->delay === 300;
        });
    }

    public function test_a_save_with_only_a_thumb_queues_one_job(): void
    {
        Queue::fake();

        $this->send($this->payload(['comment' => null, 'reactions' => ['3' => ['exerciseName' => 'Back Squat', 'reaction' => 'up']]]))
            ->assertOk();

        Queue::assertPushed(SendAthleteFeedbackEmailJob::class, 1);
    }

    public function test_a_delay_of_zero_queues_for_the_next_queue_run(): void
    {
        Queue::fake();
        config(['athlete_feedback.email.delay_seconds' => '0']);

        $this->send($this->payload())->assertOk();

        Queue::assertPushed(SendAthleteFeedbackEmailJob::class, fn (SendAthleteFeedbackEmailJob $job): bool => $job->delay === 0);
    }

    public function test_a_clearing_send_queues_nothing(): void
    {
        Queue::fake();

        $this->send($this->payload(['comment' => '  ', 'reactions' => null]))->assertOk()->assertExactJson(['status' => 'deleted']);

        Queue::assertNothingPushed();
    }

    public function test_clearing_a_saved_feedback_queues_no_further_job(): void
    {
        Queue::fake();

        $this->send($this->payload())->assertOk()->assertExactJson(['status' => 'saved']);
        $this->send($this->payload(['comment' => '  ', 'reactions' => null]))->assertOk()->assertExactJson(['status' => 'deleted']);

        Queue::assertPushed(SendAthleteFeedbackEmailJob::class, 1);
    }

    public function test_a_disabled_email_queues_nothing(): void
    {
        Queue::fake();
        config(['athlete_feedback.email.enabled' => false]);

        $this->send($this->payload())->assertOk()->assertExactJson(['status' => 'saved']);

        Queue::assertNothingPushed();
    }

    public function test_no_recipient_queues_nothing(): void
    {
        Queue::fake();
        config(['athlete_feedback.email.to' => ' , ']);

        $this->send($this->payload())->assertOk()->assertExactJson(['status' => 'saved']);

        Queue::assertNothingPushed();
    }

    public function test_an_unchanged_row_sends_once_to_every_recipient_and_records_it(): void
    {
        $job = $this->queuedJobFor($this->payload());
        Mail::fake();
        $this->travel(2)->minutes();

        $this->runJob($job);
        $this->runJob($job);

        Mail::assertSentCount(1);
        Mail::assertSent(AthleteFeedbackEmail::class, function (AthleteFeedbackEmail $mail): bool {
            return $mail->hasTo('coach@example.com')
                && $mail->hasTo('owner@example.com')
                && $mail->content->subject === 'Anonymous athlete · Peak Mon Dec 14: "Felt strong today"';
        });
        $this->assertNotNull(AthleteFeedback::sole()->emailed_at);
    }

    public function test_two_quick_saves_send_one_email_for_the_newest(): void
    {
        Queue::fake();
        $this->send($this->payload(['comment' => 'First thought']))->assertOk();
        $this->travel(5)->seconds();
        $this->send($this->payload(['comment' => 'Second thought']))->assertOk();
        $jobs = Queue::pushed(SendAthleteFeedbackEmailJob::class);
        $this->assertCount(2, $jobs);

        Mail::fake();
        $this->travel(2)->minutes();
        $jobs->each(fn (SendAthleteFeedbackEmailJob $job) => $this->runJob($job));

        Mail::assertSentCount(1);
        Mail::assertSent(AthleteFeedbackEmail::class, fn (AthleteFeedbackEmail $mail): bool => str_ends_with($mail->content->subject, '"Second thought"'));
    }

    public function test_two_saves_in_the_same_second_send_one_email(): void
    {
        Queue::fake();
        $this->freezeSecond();
        $this->send($this->payload(['comment' => 'First thought']))->assertOk();
        $this->send($this->payload(['comment' => 'Second thought']))->assertOk();
        $jobs = Queue::pushed(SendAthleteFeedbackEmailJob::class);

        Mail::fake();
        $this->travel(2)->minutes();
        $jobs->each(fn (SendAthleteFeedbackEmailJob $job) => $this->runJob($job));

        Mail::assertSentCount(1);
    }

    public function test_a_row_changed_since_sends_nothing(): void
    {
        $job = $this->queuedJobFor($this->payload());
        $this->travel(5)->seconds();
        AthleteFeedback::sole()->update(['comment' => 'Changed my mind']);

        Mail::fake();
        $this->runJob($job);

        Mail::assertNothingSent();
        $this->assertNull(AthleteFeedback::sole()->emailed_at);
    }

    public function test_a_deleted_row_sends_nothing(): void
    {
        $job = $this->queuedJobFor($this->payload());
        Queue::fake();
        $this->send($this->payload(['comment' => null]))->assertExactJson(['status' => 'deleted']);

        Mail::fake();
        $this->runJob($job);

        Mail::assertNothingSent();
    }

    public function test_a_row_already_emailed_sends_an_update(): void
    {
        $first = $this->queuedJobFor($this->payload());
        Mail::fake();
        $this->travel(2)->minutes();
        $this->runJob($first);

        $this->travel(1)->minutes();
        $second = $this->queuedJobFor($this->payload(['comment' => 'Actually it was hard']));
        $this->travel(2)->minutes();
        $this->runJob($second);

        Mail::assertSentCount(2);
        Mail::assertSent(AthleteFeedbackEmail::class, fn (AthleteFeedbackEmail $mail): bool => $mail->content->subject === 'Updated: Anonymous athlete · Peak Mon Dec 14: "Actually it was hard"');
    }

    public function test_a_job_finding_the_email_turned_off_since_sends_nothing(): void
    {
        $job = $this->queuedJobFor($this->payload());
        config(['athlete_feedback.email.enabled' => false]);

        Mail::fake();
        $this->travel(2)->minutes();
        $this->runJob($job);

        Mail::assertNothingSent();
    }

    public function test_the_email_names_the_athlete_and_replies_to_a_signed_in_user(): void
    {
        $user = User::factory()->create(['name' => 'Sam Rivers', 'email' => 'sam@example.com']);
        Sanctum::actingAs($user, ['*']);
        $job = $this->queuedJobFor($this->payload(['athlete_name' => 'Sammy']));

        Mail::fake();
        $this->travel(2)->minutes();
        $this->runJob($job);

        Mail::assertSent(AthleteFeedbackEmail::class, function (AthleteFeedbackEmail $mail): bool {
            return $mail->hasFrom('feedback@example.com', 'Sam Rivers via Squirby')
                && $mail->hasReplyTo('sam@example.com')
                && str_starts_with($mail->content->subject, 'Sam Rivers · ');
        });
    }

    public function test_an_anonymous_athlete_gets_no_reply_to_and_the_reported_name(): void
    {
        $job = $this->queuedJobFor($this->payload(['athlete_name' => 'Sam']));

        Mail::fake();
        $this->travel(2)->minutes();
        $this->runJob($job);

        Mail::assertSent(AthleteFeedbackEmail::class, function (AthleteFeedbackEmail $mail): bool {
            return $mail->hasFrom('feedback@example.com', 'Sam (not signed in) via Squirby')
                && $mail->replyTo === []
                && collect($mail->content->sections)->firstWhere('key', 'workout')?->lines[0] === 'Program: Winter Block';
        });
    }

    public function test_a_failing_mailer_does_not_fail_the_save(): void
    {
        config(['athlete_feedback.email.delay_seconds' => 0, 'mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'missing']]);

        $this->send($this->payload())->assertOk()->assertExactJson(['status' => 'saved']);

        $this->assertSame('Felt strong today', AthleteFeedback::sole()->comment);
        $this->assertNull(AthleteFeedback::sole()->emailed_at);
    }

    public function test_a_failing_queue_push_does_not_fail_the_save(): void
    {
        config(['queue.default' => 'missing']);

        $this->send($this->payload())->assertOk()->assertExactJson(['status' => 'saved']);

        $this->assertSame('Felt strong today', AthleteFeedback::sole()->comment);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function queuedJobFor(array $payload): SendAthleteFeedbackEmailJob
    {
        Queue::fake();
        $this->send($payload)->assertOk()->assertExactJson(['status' => 'saved']);
        $jobs = Queue::pushed(SendAthleteFeedbackEmailJob::class);
        $this->assertCount(1, $jobs);

        return $jobs->first();
    }

    private function runJob(SendAthleteFeedbackEmailJob $job): void
    {
        $this->app->call([unserialize(serialize($job)), 'handle']);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'date' => '2026-12-14',
            'track' => 'peak',
            'comment' => 'Felt strong today',
            'program_uuid' => self::PROGRAM_UUID,
            'workout_id' => 'w2d3',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(array $payload): TestResponse
    {
        return $this->withHeaders(['X-Device-Id' => self::DEVICE_ID])->postJson('/api/sync/feedback', $payload);
    }
}
