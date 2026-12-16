<?php

namespace Tests\Feature\Sync;

use App\Models\User;
use App\Sync\Models\AthleteFeedback;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismAthletePublication;
use App\Sync\Models\PrismProgramCell;
use App\Sync\Models\PrismProgramComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Ramsey\Uuid\Uuid;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * An athlete's feedback text on a Prism workout is kept as an athlete comment in Prism's comment rows, in step
 * with every `POST /feedback` (#181 S3). One comment per feedback key, a coach's removal sticks, and a sign-in
 * gives the device's anonymous athlete comments their author.
 */
class AthleteFeedbackCommentTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    /** The fixed namespace athlete comment uuids are made under; Prism and the data migration rely on it. */
    private const NAMESPACE = '0e3b37c0-59e5-4722-bb34-85cfa7c5b236';

    private const DEVICE_ID = '6f1c2b8e-3d4a-4e5f-9a1b-2c3d4e5f6a7b';

    private const OTHER_DEVICE_ID = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    private const PROGRAM_UUID = 'b7e2c1d0-5a4f-4e3d-9c2b-1a0f9e8d7c6b';

    private const WORKOUT_UUID = '3c9d8e7f-6a5b-4c3d-8e2f-1a0b9c8d7e6f';

    private const OTHER_WORKOUT_UUID = '4d0e9f8a-7b6c-4d5e-9f3a-2b1c0d9e8f7a';

    protected function setUp(): void
    {
        parent::setUp();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        PrismAthletePublication::create([
            'gym_id' => 'the-cove',
            'program_uuid' => self::PROGRAM_UUID,
            'track' => 'peak',
            'start_date' => '2026-12-07',
            'raw' => '{"metadata":{},"workouts":[]}',
            'published_at' => now(),
        ]);
        $this->addCell('w2d3', self::WORKOUT_UUID);
        $this->addCell('w2d4', self::OTHER_WORKOUT_UUID);
    }

    public function test_the_namespace_is_in_config(): void
    {
        $this->assertSame(self::NAMESPACE, config('athlete_feedback.comment_uuid_namespace'));
    }

    public function test_a_send_with_text_and_a_resolved_workout_creates_an_athlete_comment(): void
    {
        $this->send($this->payload())->assertOk()->assertExactJson(['status' => 'saved']);

        $comment = PrismProgramComment::sole();
        $this->assertSame($this->uuidFor(self::DEVICE_ID, '2026-12-14', 'peak'), $comment->uuid);
        $this->assertSame('the-cove', $comment->gym_id);
        $this->assertSame(self::PROGRAM_UUID, $comment->program_uuid);
        $this->assertSame(self::WORKOUT_UUID, $comment->workout_uuid);
        $this->assertSame('Felt strong today', $comment->body);
        $this->assertSame(PrismProgramComment::SOURCE_ATHLETE, $comment->source);
        $this->assertNull($comment->author_user_id);
        $this->assertSame(self::DEVICE_ID, $comment->device_id);
        $this->assertNull($comment->removed_by_user_id);
        $this->assertFalse($comment->trashed());
    }

    public function test_a_signed_in_send_makes_the_user_the_author(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('athlete')->plainTextToken;

        $this->send($this->payload(), ['Authorization' => "Bearer {$token}"])->assertOk();

        $this->assertSame($user->id, (int) PrismProgramComment::sole()->author_user_id);
    }

    public function test_the_comment_body_is_the_trimmed_text(): void
    {
        $this->send($this->payload(['comment' => "  Heavy day \n"]))->assertOk();

        $this->assertSame('Heavy day', PrismProgramComment::sole()->body);
    }

    public function test_a_re_send_updates_the_same_comment(): void
    {
        $this->send($this->payload())->assertOk();
        $first = PrismProgramComment::sole();

        $this->send($this->payload(['comment' => 'Changed my mind', 'workout_id' => 'w2d4']))->assertOk();

        $comment = PrismProgramComment::withTrashed()->sole();
        $this->assertSame($first->id, $comment->id);
        $this->assertSame('Changed my mind', $comment->body);
        $this->assertSame(self::OTHER_WORKOUT_UUID, $comment->workout_uuid);
    }

    public function test_each_feedback_key_gets_its_own_comment_and_never_two(): void
    {
        $this->send($this->payload())->assertOk();
        $this->send($this->payload())->assertOk();
        $this->send($this->payload(['track' => 'sa']))->assertOk();
        $this->send($this->payload(['date' => '2026-12-15']))->assertOk();
        $this->send($this->payload(), ['X-Device-Id' => self::OTHER_DEVICE_ID])->assertOk();

        $this->assertSame(4, PrismProgramComment::withTrashed()->count());
        $this->assertSame(1, PrismProgramComment::withTrashed()
            ->where('uuid', $this->uuidFor(self::DEVICE_ID, '2026-12-14', 'peak'))->count());
    }

    public function test_an_empty_send_soft_deletes_the_comment_without_a_remover(): void
    {
        $this->send($this->payload())->assertOk();

        $this->send(['date' => '2026-12-14', 'track' => 'peak'])->assertOk()->assertExactJson(['status' => 'deleted']);

        $this->assertSame(0, AthleteFeedback::count());
        $comment = PrismProgramComment::withTrashed()->sole();
        $this->assertTrue($comment->trashed());
        $this->assertNull($comment->removed_by_user_id);
    }

    /**
     * Before #183 a send with thumbs and no text removed the comment; thumbs now keep it, with an empty body.
     */
    public function test_a_send_without_text_but_with_a_thumb_keeps_the_comment_with_an_empty_body(): void
    {
        $this->send($this->payload())->assertOk();
        $first = PrismProgramComment::sole();

        $this->send($this->payload([
            'comment' => '   ',
            'reactions' => (object) ['0' => ['exerciseName' => 'Back Squat', 'originalName' => null, 'reaction' => 'up']],
        ]))->assertOk()->assertExactJson(['status' => 'saved']);

        $this->assertNull(AthleteFeedback::sole()->comment);

        $comment = PrismProgramComment::withTrashed()->sole();
        $this->assertSame($first->id, $comment->id);
        $this->assertFalse($comment->trashed());
        $this->assertSame('', $comment->body);
        $this->assertSame([['name' => 'Back Squat', 'reaction' => 'up']], $comment->summary['reactions']);
    }

    public function test_a_send_that_loses_its_workout_soft_deletes_the_comment(): void
    {
        $this->send($this->payload())->assertOk();

        $this->send($this->payload(['program_uuid' => null, 'workout_id' => null]))->assertOk();

        $this->assertTrue(PrismProgramComment::withTrashed()->sole()->trashed());
    }

    public function test_a_later_send_with_text_restores_the_same_comment(): void
    {
        $this->send($this->payload())->assertOk();
        $first = PrismProgramComment::sole();
        $this->send(['date' => '2026-12-14', 'track' => 'peak'])->assertOk();

        $this->send($this->payload(['comment' => 'Back again']))->assertOk();

        $comment = PrismProgramComment::withTrashed()->sole();
        $this->assertSame($first->id, $comment->id);
        $this->assertFalse($comment->trashed());
        $this->assertSame('Back again', $comment->body);
    }

    public function test_a_coach_removed_comment_stays_removed_after_re_sends(): void
    {
        $this->send($this->payload())->assertOk();
        $editor = $this->asPrismProgrammer(User::factory()->create(), 'the-cove');
        $uuid = $this->uuidFor(self::DEVICE_ID, '2026-12-14', 'peak');
        Sanctum::actingAs($editor, ['*']);
        $this->withHeaders(['X-Device-Id' => 'coach-device'])
            ->postJson('/api/sync/prism/the-cove/programs/'.self::PROGRAM_UUID.'/comments', ['removals' => [['uuid' => $uuid]]])
            ->assertOk();
        $this->app['auth']->forgetGuards();
        $removed = PrismProgramComment::withTrashed()->sole();
        $this->assertSame($editor->id, $removed->removed_by_user_id);

        $this->send($this->payload(['comment' => 'Please read this']))->assertOk();
        $this->send(['date' => '2026-12-14', 'track' => 'peak'])->assertOk();
        $this->send($this->payload(['comment' => 'And this']))->assertOk();

        $comment = PrismProgramComment::withTrashed()->sole();
        $this->assertTrue($comment->trashed());
        $this->assertSame($editor->id, $comment->removed_by_user_id);
        $this->assertSame('Felt strong today', $comment->body);
        $this->assertEquals($removed->deleted_at, $comment->deleted_at);
    }

    public function test_feedback_without_a_resolved_workout_makes_no_comment(): void
    {
        $this->send($this->payload(['program_uuid' => null, 'workout_id' => null]))->assertOk();
        $this->send($this->payload(['track' => 'sa', 'workout_id' => 'no-such-cell']))->assertOk();
        $this->send($this->payload(['date' => '2026-12-15', 'program_uuid' => 'unknown-program']))->assertOk();

        $this->assertSame(3, AthleteFeedback::count());
        $this->assertSame(0, PrismProgramComment::withTrashed()->count());
    }

    public function test_a_later_send_that_resolves_a_workout_makes_the_comment(): void
    {
        $this->send($this->payload(['workout_id' => 'no-such-cell']))->assertOk();
        $this->assertSame(0, PrismProgramComment::withTrashed()->count());

        $this->send($this->payload())->assertOk();

        $this->assertSame(self::WORKOUT_UUID, PrismProgramComment::sole()->workout_uuid);
    }

    public function test_a_device_id_too_long_for_the_comment_row_is_left_off_it(): void
    {
        $longDeviceId = str_repeat('d', 40);

        $this->send($this->payload(), ['X-Device-Id' => $longDeviceId])->assertOk();

        $comment = PrismProgramComment::sole();
        $this->assertSame($this->uuidFor($longDeviceId, '2026-12-14', 'peak'), $comment->uuid);
        $this->assertNull($comment->device_id);
    }

    public function test_the_athlete_comment_reaches_the_changes_feed_and_so_does_its_removal(): void
    {
        $this->send($this->payload())->assertOk();
        $uuid = $this->uuidFor(self::DEVICE_ID, '2026-12-14', 'peak');

        $row = collect($this->changes()['comments'])->firstWhere('uuid', $uuid);
        $this->assertSame('Felt strong today', $row['body']);
        $this->assertNull($row['deleted_at']);

        $this->app['auth']->forgetGuards();
        $this->send(['date' => '2026-12-14', 'track' => 'peak'])->assertOk();

        $row = collect($this->changes()['comments'])->firstWhere('uuid', $uuid);
        $this->assertNotNull($row['deleted_at']);
    }

    public function test_sign_in_sets_the_author_of_the_devices_anonymous_athlete_comments(): void
    {
        $user = User::factory()->create(['email' => 'sam@example.test', 'password' => Hash::make('secret123')]);
        $other = User::factory()->create();
        $this->send($this->payload())->assertOk();
        $this->send(['date' => '2026-12-15', 'track' => 'peak'] + $this->payload())->assertOk();
        $this->send(['date' => '2026-12-15', 'track' => 'peak'])->assertOk();
        $this->send($this->payload(), ['X-Device-Id' => self::OTHER_DEVICE_ID])->assertOk();
        $coachComment = PrismProgramComment::create([
            'gym_id' => 'the-cove',
            'program_uuid' => self::PROGRAM_UUID,
            'uuid' => '9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d',
            'workout_uuid' => self::WORKOUT_UUID,
            'body' => 'Coach note',
            'author_user_id' => null,
            'device_id' => self::DEVICE_ID,
        ]);
        $ownedByOther = PrismProgramComment::create([
            'gym_id' => 'the-cove',
            'program_uuid' => self::PROGRAM_UUID,
            'uuid' => '1b2c3d4e-5f6a-4b7c-8d9e-0f1a2b3c4d5e',
            'workout_uuid' => self::WORKOUT_UUID,
            'body' => 'Someone else',
            'author_user_id' => $other->id,
            'device_id' => self::DEVICE_ID,
            'source' => PrismProgramComment::SOURCE_ATHLETE,
        ]);

        $this->postJson('/api/sync/login', [
            'email' => 'sam@example.test',
            'password' => 'secret123',
            'device_id' => self::DEVICE_ID,
        ])->assertOk();

        $this->assertSame($user->id, (int) PrismProgramComment::where('uuid', $this->uuidFor(self::DEVICE_ID, '2026-12-14', 'peak'))->value('author_user_id'));
        $this->assertSame($user->id, (int) PrismProgramComment::withTrashed()->where('uuid', $this->uuidFor(self::DEVICE_ID, '2026-12-15', 'peak'))->value('author_user_id'));
        $this->assertNull(PrismProgramComment::where('uuid', $this->uuidFor(self::OTHER_DEVICE_ID, '2026-12-14', 'peak'))->value('author_user_id'));
        $this->assertNull($coachComment->fresh()->author_user_id);
        $this->assertSame($other->id, (int) $ownedByOther->fresh()->author_user_id);
    }

    private function uuidFor(string $deviceId, string $date, string $track): string
    {
        return Uuid::uuid5(self::NAMESPACE, "athlete-feedback:{$deviceId}:{$date}:{$track}")->toString();
    }

    /**
     * @return array<string, mixed>
     */
    private function changes(): array
    {
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'the-cove'), ['*']);

        return $this->withHeaders(['X-Device-Id' => 'coach-device'])
            ->getJson('/api/sync/prism/the-cove/changes')->assertOk()->json();
    }

    private function addCell(string $cellId, string $workoutUuid): void
    {
        PrismProgramCell::create([
            'gym_id' => 'the-cove',
            'program_uuid' => self::PROGRAM_UUID,
            'cell_id' => $cellId,
            'workout_uuid' => $workoutUuid,
            'text' => 'Back Squat 5x5',
        ]);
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
            'program_uuid' => self::PROGRAM_UUID,
            'workout_id' => 'w2d3',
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
}
