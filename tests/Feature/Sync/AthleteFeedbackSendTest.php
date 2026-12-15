<?php

namespace Tests\Feature\Sync;

use App\Models\User;
use App\Sync\Models\AthleteFeedback;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismAthletePublication;
use App\Sync\Models\PrismCoachPublication;
use App\Sync\Models\PrismProgramCell;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * `POST /feedback` saves, replaces and deletes an athlete's feedback on a day's track (issue #179, S2).
 */
class AthleteFeedbackSendTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_ID = '6f1c2b8e-3d4a-4e5f-9a1b-2c3d4e5f6a7b';

    private const OTHER_DEVICE_ID = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    private const PROGRAM_UUID = 'b7e2c1d0-5a4f-4e3d-9c2b-1a0f9e8d7c6b';

    private const WORKOUT_UUID = '3c9d8e7f-6a5b-4c3d-8e2f-1a0b9c8d7e6f';

    public function test_an_anonymous_send_is_saved_without_a_user(): void
    {
        $this->send($this->payload())->assertOk()->assertExactJson(['status' => 'saved']);

        $feedback = AthleteFeedback::sole();
        $this->assertSame(self::DEVICE_ID, $feedback->device_id);
        $this->assertNull($feedback->user_id);
        $this->assertSame('2026-12-14', $feedback->date->format('Y-m-d'));
        $this->assertSame('peak', $feedback->track);
        $this->assertSame('Felt strong today', $feedback->comment);
        $this->assertSame(
            ['0' => ['exerciseName' => 'Back Squat', 'originalName' => null, 'reaction' => 'up']],
            $feedback->reactions,
        );
        $this->assertSame(['app_version' => '1.2.3'], $feedback->context);
    }

    public function test_a_signed_in_send_gets_the_user(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('athlete')->plainTextToken;

        $this->send($this->payload(), ['Authorization' => "Bearer {$token}"])->assertOk();

        $this->assertSame($user->id, AthleteFeedback::sole()->user_id);
    }

    public function test_a_bad_token_is_sent_as_anonymous(): void
    {
        $this->send($this->payload(), ['Authorization' => 'Bearer 999|not-a-real-token'])
            ->assertOk()->assertExactJson(['status' => 'saved']);

        $this->assertNull(AthleteFeedback::sole()->user_id);
    }

    public function test_a_narrow_token_does_not_name_the_user(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('relay', [PrismAthletePublication::READ_ABILITY])->plainTextToken;

        $this->send($this->payload(), ['Authorization' => "Bearer {$token}"])->assertOk();

        $this->assertNull(AthleteFeedback::sole()->user_id);
    }

    public function test_a_re_send_replaces_the_row_and_nulls_an_omitted_field(): void
    {
        $this->send($this->payload())->assertOk();

        $this->send([
            'date' => '2026-12-14',
            'track' => 'peak',
            'comment' => 'Changed my mind',
        ])->assertOk()->assertExactJson(['status' => 'saved']);

        $feedback = AthleteFeedback::sole();
        $this->assertSame('Changed my mind', $feedback->comment);
        $this->assertNull($feedback->reactions);
        $this->assertNull($feedback->context);
    }

    public function test_another_track_or_date_or_device_gets_its_own_row(): void
    {
        $this->send($this->payload())->assertOk();
        $this->send($this->payload(['track' => 'sa']))->assertOk();
        $this->send($this->payload(['date' => '2026-12-15']))->assertOk();
        $this->send($this->payload(), ['X-Device-Id' => self::OTHER_DEVICE_ID])->assertOk();

        $this->assertSame(4, AthleteFeedback::count());
    }

    public function test_an_anonymous_re_send_keeps_the_stored_user(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('athlete')->plainTextToken;
        $this->send($this->payload(), ['Authorization' => "Bearer {$token}"])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->send($this->payload(['comment' => 'Signed out now']))->assertOk();

        $feedback = AthleteFeedback::sole();
        $this->assertSame($user->id, $feedback->user_id);
        $this->assertSame('Signed out now', $feedback->comment);
    }

    public function test_a_signed_in_re_send_takes_over_an_anonymous_row(): void
    {
        $this->send($this->payload())->assertOk();
        $user = User::factory()->create();
        $token = $user->createToken('athlete')->plainTextToken;

        $this->send($this->payload(), ['Authorization' => "Bearer {$token}"])->assertOk();

        $this->assertSame($user->id, AthleteFeedback::sole()->user_id);
    }

    public function test_the_comment_is_stored_trimmed_and_null_when_blank(): void
    {
        $this->send($this->payload(['comment' => "  Heavy day  \n"]))->assertOk();
        $this->assertSame('Heavy day', AthleteFeedback::sole()->comment);

        $this->send($this->payload(['comment' => '   ']))->assertOk()->assertExactJson(['status' => 'saved']);
        $this->assertNull(AthleteFeedback::sole()->comment);
    }

    public function test_an_empty_send_deletes_the_row(): void
    {
        $this->send($this->payload())->assertOk();
        $this->send($this->payload(['date' => '2026-12-15']))->assertOk();

        $this->send(['date' => '2026-12-14', 'track' => 'peak', 'comment' => '  ', 'reactions' => (object) []])
            ->assertOk()->assertExactJson(['status' => 'deleted']);

        $this->assertSame(['2026-12-15'], AthleteFeedback::all()->map(fn (AthleteFeedback $row): string => $row->date->format('Y-m-d'))->all());
    }

    public function test_an_empty_send_with_nothing_to_delete_answers_deleted(): void
    {
        $this->send(['date' => '2026-12-14', 'track' => 'peak', 'comment' => null, 'reactions' => null])
            ->assertOk()->assertExactJson(['status' => 'deleted']);

        $this->send(['date' => '2026-12-14', 'track' => 'peak'])
            ->assertOk()->assertExactJson(['status' => 'deleted']);

        $this->assertSame(0, AthleteFeedback::count());
    }

    public function test_a_send_with_reactions_only_is_saved(): void
    {
        $this->send($this->payload(['comment' => '']))->assertOk()->assertExactJson(['status' => 'saved']);

        $this->assertNull(AthleteFeedback::sole()->comment);
    }

    public function test_a_missing_device_id_is_refused(): void
    {
        $this->postJson('/api/sync/feedback', $this->payload())
            ->assertStatus(422)
            ->assertExactJson(['status' => 'error', 'message' => 'The X-Device-Id header is required.']);

        $this->assertSame(0, AthleteFeedback::count());
    }

    public function test_a_too_long_device_id_is_refused(): void
    {
        $this->send($this->payload(), ['X-Device-Id' => str_repeat('a', 65)])->assertStatus(422);
        $this->send($this->payload(), ['X-Device-Id' => str_repeat('a', 64)])->assertOk();
    }

    public function test_a_device_id_in_the_body_does_not_stand_in_for_the_header(): void
    {
        $this->postJson('/api/sync/feedback', $this->payload(['device_id' => self::DEVICE_ID]))->assertStatus(422);
    }

    /**
     * Each body, and a fragment of the one message the sync API answers with.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidBodies(): array
    {
        $reaction = ['exerciseName' => 'Back Squat', 'originalName' => null, 'reaction' => 'up'];

        return [
            'no date' => [['date' => null], 'date'],
            'a date not Y-m-d' => [['date' => '14-12-2026'], 'date'],
            'no track' => [['track' => null], 'track'],
            'a track too long' => [['track' => str_repeat('t', 33)], 'track'],
            'a comment too long' => [['comment' => str_repeat('c', 5001)], 'comment'],
            'a bad reaction value' => [['reactions' => (object) ['0' => [...$reaction, 'reaction' => 'meh']]], 'A reaction must be "up" or "down"'],
            'a reaction without an exercise name' => [['reactions' => (object) ['0' => ['reaction' => 'up']]], 'reactions.0.exerciseName'],
            'an exercise name too long' => [['reactions' => (object) ['0' => [...$reaction, 'exerciseName' => str_repeat('e', 256)]]], 'reactions.0.exerciseName'],
            'an original name too long' => [['reactions' => (object) ['0' => [...$reaction, 'originalName' => str_repeat('e', 256)]]], 'reactions.0.originalName'],
            'a reaction key that is no slot index' => [['reactions' => ['squat' => $reaction]], 'keyed by slot index'],
            'reactions as a list' => [['reactions' => [$reaction]], 'reactions'],
            'reactions as a string' => [['reactions' => 'up'], 'reactions'],
            'too many reactions' => [['reactions' => array_combine(array_map('strval', range(1, 101)), array_fill(0, 101, $reaction))], 'reactions'],
            'a program uuid too long' => [['program_uuid' => str_repeat('p', 65), 'workout_id' => 'w1d1'], 'program uuid'],
            'a workout id too long' => [['program_uuid' => self::PROGRAM_UUID, 'workout_id' => str_repeat('w', 17)], 'workout id'],
            'a program without a workout' => [['program_uuid' => self::PROGRAM_UUID], 'workout id is required with a program uuid'],
            'context as a list' => [['context' => ['a', 'b']], 'context'],
            'context as a string' => [['context' => 'x'], 'context'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidBodies')]
    public function test_an_invalid_body_is_refused(array $overrides, string $messageFragment): void
    {
        $response = $this->send($this->payload($overrides))->assertStatus(422)->assertJsonPath('status', 'error');
        $this->assertStringContainsString($messageFragment, (string) $response->json('message'));

        $this->assertSame(0, AthleteFeedback::count());
    }

    public function test_an_unreadable_body_is_refused(): void
    {
        $this->call('POST', '/api/sync/feedback', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DEVICE_ID' => self::DEVICE_ID,
        ], '{"date": "2026-12-14", "track": "pe')->assertStatus(422);

        $this->assertSame(0, AthleteFeedback::count());
    }

    public function test_unknown_top_level_keys_are_ignored(): void
    {
        $this->send($this->payload(['mood' => 'great', 'rating' => 5]))->assertOk()->assertExactJson(['status' => 'saved']);

        $this->assertSame(1, AthleteFeedback::count());
    }

    public function test_context_is_stored_verbatim(): void
    {
        $context = ['app_version' => '1.2.3', 'screen' => ['width' => 390, 'dark' => true], 'flags' => []];

        $this->send($this->payload(['context' => $context]))->assertOk();

        $this->assertSame($context, AthleteFeedback::sole()->context);
    }

    public function test_a_body_over_64_kb_is_refused(): void
    {
        $this->send($this->payload(['context' => ['padding' => str_repeat('x', 64 * 1024)]]))->assertStatus(413);

        $this->assertSame(0, AthleteFeedback::count());
    }

    public function test_a_body_just_under_64_kb_is_accepted(): void
    {
        $payload = $this->payload(['context' => ['padding' => '']]);
        $room = 64 * 1024 - strlen((string) json_encode($payload));
        $payload['context']['padding'] = str_repeat('x', $room);

        $this->send($payload)->assertOk();
    }

    public function test_the_21st_send_in_a_minute_from_one_device_is_throttled(): void
    {
        for ($attempt = 1; $attempt <= 20; $attempt++) {
            $this->send($this->payload())->assertOk();
        }

        $this->send($this->payload())->assertStatus(429);
        $this->send($this->payload(), ['X-Device-Id' => self::OTHER_DEVICE_ID])->assertOk();
        $this->withHeaders(['X-Device-Id' => self::DEVICE_ID])
            ->postJson('/api/sync/telemetry', ['events' => [['screen' => 'welcome']]])
            ->assertOk();
    }

    public function test_telemetry_sends_do_not_use_up_the_feedback_limit(): void
    {
        for ($attempt = 1; $attempt <= 30; $attempt++) {
            $this->withHeaders(['X-Device-Id' => self::DEVICE_ID])
                ->postJson('/api/sync/telemetry', ['events' => [['screen' => 'welcome']]])
                ->assertOk();
        }

        $this->send($this->payload())->assertOk();
    }

    public function test_a_track_publication_gives_the_gym_and_the_live_cell(): void
    {
        $this->publishToTrack('the-cove');
        $this->addCell('the-cove', 'w2d3', self::WORKOUT_UUID);

        $this->send($this->payload(['program_uuid' => self::PROGRAM_UUID, 'workout_id' => 'w2d3']))->assertOk();

        $feedback = AthleteFeedback::sole();
        $this->assertSame('the-cove', $feedback->gym_id);
        $this->assertSame(self::PROGRAM_UUID, $feedback->program_uuid);
        $this->assertSame('w2d3', $feedback->workout_id);
        $this->assertSame(self::WORKOUT_UUID, $feedback->workout_uuid);
    }

    public function test_a_coach_publication_gives_the_gym_and_the_live_cell(): void
    {
        $this->gym('north-gym');
        PrismCoachPublication::factory()->create(['gym_id' => 'north-gym', 'program_uuid' => self::PROGRAM_UUID]);
        $this->addCell('north-gym', 'w1d1', self::WORKOUT_UUID);

        $this->send($this->payload(['program_uuid' => self::PROGRAM_UUID, 'workout_id' => 'w1d1']))->assertOk();

        $feedback = AthleteFeedback::sole();
        $this->assertSame('north-gym', $feedback->gym_id);
        $this->assertSame(self::WORKOUT_UUID, $feedback->workout_uuid);
    }

    public function test_a_track_and_coach_publication_of_one_gym_give_that_gym(): void
    {
        $this->publishToTrack('the-cove');
        PrismCoachPublication::factory()->create(['gym_id' => 'the-cove', 'program_uuid' => self::PROGRAM_UUID]);

        $this->send($this->payload(['program_uuid' => self::PROGRAM_UUID, 'workout_id' => 'w1d1']))->assertOk();

        $feedback = AthleteFeedback::sole();
        $this->assertSame('the-cove', $feedback->gym_id);
        $this->assertNull($feedback->workout_uuid);
    }

    public function test_a_soft_deleted_cell_gives_no_workout_uuid(): void
    {
        $this->publishToTrack('the-cove');
        $this->addCell('the-cove', 'w2d3', self::WORKOUT_UUID, now());

        $this->send($this->payload(['program_uuid' => self::PROGRAM_UUID, 'workout_id' => 'w2d3']))->assertOk();

        $feedback = AthleteFeedback::sole();
        $this->assertSame('the-cove', $feedback->gym_id);
        $this->assertNull($feedback->workout_uuid);
    }

    public function test_an_unknown_program_gives_nulls(): void
    {
        $this->publishToTrack('the-cove');
        $this->addCell('the-cove', 'w2d3', self::WORKOUT_UUID);

        $this->send($this->payload(['program_uuid' => 'unknown-program', 'workout_id' => 'w2d3']))->assertOk();

        $feedback = AthleteFeedback::sole();
        $this->assertSame('unknown-program', $feedback->program_uuid);
        $this->assertNull($feedback->gym_id);
        $this->assertNull($feedback->workout_uuid);
    }

    public function test_two_gyms_with_the_same_program_give_nulls(): void
    {
        $this->publishToTrack('the-cove');
        $this->addCell('the-cove', 'w2d3', self::WORKOUT_UUID);
        $this->gym('north-gym');
        PrismCoachPublication::factory()->create(['gym_id' => 'north-gym', 'program_uuid' => self::PROGRAM_UUID]);

        $this->send($this->payload(['program_uuid' => self::PROGRAM_UUID, 'workout_id' => 'w2d3']))->assertOk();

        $feedback = AthleteFeedback::sole();
        $this->assertNull($feedback->gym_id);
        $this->assertNull($feedback->workout_uuid);
    }

    public function test_a_cell_of_another_gym_is_not_used(): void
    {
        $this->publishToTrack('the-cove');
        $this->gym('north-gym');
        $this->addCell('north-gym', 'w2d3', self::WORKOUT_UUID);

        $this->send($this->payload(['program_uuid' => self::PROGRAM_UUID, 'workout_id' => 'w2d3']))->assertOk();

        $feedback = AthleteFeedback::sole();
        $this->assertSame('the-cove', $feedback->gym_id);
        $this->assertNull($feedback->workout_uuid);
    }

    public function test_a_client_sent_gym_or_workout_uuid_is_ignored(): void
    {
        $this->gym('the-cove');

        $this->send($this->payload([
            'gym_id' => 'the-cove',
            'workout_uuid' => self::WORKOUT_UUID,
            'user_id' => 1,
        ]))->assertOk();

        $feedback = AthleteFeedback::sole();
        $this->assertNull($feedback->gym_id);
        $this->assertNull($feedback->workout_uuid);
        $this->assertNull($feedback->user_id);
    }

    public function test_a_re_send_resolves_again(): void
    {
        $this->publishToTrack('the-cove');
        $this->addCell('the-cove', 'w2d3', self::WORKOUT_UUID);
        $this->send($this->payload(['program_uuid' => self::PROGRAM_UUID, 'workout_id' => 'w2d3']))->assertOk();

        $this->send($this->payload())->assertOk();

        $feedback = AthleteFeedback::sole();
        $this->assertNull($feedback->program_uuid);
        $this->assertNull($feedback->workout_id);
        $this->assertNull($feedback->gym_id);
        $this->assertNull($feedback->workout_uuid);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'date' => '2026-12-14',
            'track' => 'peak',
            'comment' => 'Felt strong today',
            'reactions' => (object) ['0' => ['exerciseName' => 'Back Squat', 'originalName' => null, 'reaction' => 'up']],
            'context' => ['app_version' => '1.2.3'],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    private function send(array $payload, array $headers = []): TestResponse
    {
        return $this->withHeaders(array_merge(['X-Device-Id' => self::DEVICE_ID], $headers))
            ->postJson('/api/sync/feedback', $payload);
    }

    private function gym(string $id): Gym
    {
        return Gym::query()->firstOrCreate(['id' => $id], ['name' => ucfirst($id)]);
    }

    private function publishToTrack(string $gymId): void
    {
        $this->gym($gymId);
        PrismAthletePublication::create([
            'gym_id' => $gymId,
            'program_uuid' => self::PROGRAM_UUID,
            'track' => 'peak',
            'start_date' => '2026-12-07',
            'raw' => '{"metadata":{},"workouts":[]}',
            'published_at' => now(),
        ]);
    }

    private function addCell(string $gymId, string $cellId, string $workoutUuid, mixed $deletedAt = null): void
    {
        PrismProgramCell::create([
            'gym_id' => $gymId,
            'program_uuid' => self::PROGRAM_UUID,
            'cell_id' => $cellId,
            'workout_uuid' => $workoutUuid,
            'text' => 'Back Squat 5x5',
            'deleted_at' => $deletedAt,
        ]);
    }
}
