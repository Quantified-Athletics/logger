<?php

namespace Tests\Feature\Sync;

use App\Models\User;
use App\Sync\Models\AthleteFeedback;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismProgramComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

/**
 * The one-time data migration gives every existing feedback row with text and a resolved workout its athlete
 * comment, by the same rule a feedback send keeps (#181 S3), and is safe to run twice.
 */
class CreateAthleteCommentsFromFeedbackMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_15_140000_create_athlete_comments_from_feedback.php';

    private const DEVICE_ID = '6f1c2b8e-3d4a-4e5f-9a1b-2c3d4e5f6a7b';

    private const PROGRAM_UUID = 'b7e2c1d0-5a4f-4e3d-9c2b-1a0f9e8d7c6b';

    private const WORKOUT_UUID = '3c9d8e7f-6a5b-4c3d-8e2f-1a0b9c8d7e6f';

    protected function setUp(): void
    {
        parent::setUp();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
    }

    public function test_it_creates_a_comment_for_each_row_with_text_and_a_workout_and_is_safe_to_run_twice(): void
    {
        $user = User::factory()->create();
        $this->feedback(['user_id' => $user->id, 'comment' => '  Felt strong  ']);
        $this->feedback(['track' => 'sa']);
        $this->feedback(['track' => 'engine', 'comment' => null, 'reactions' => ['0' => ['exerciseName' => 'Row', 'reaction' => 'up']]]);
        $this->feedback(['track' => 'skill', 'workout_uuid' => null]);
        $this->feedback(['track' => 'gym-less', 'gym_id' => null]);
        $this->feedback(['track' => 'long', 'device_id' => str_repeat('d', 40)]);

        $this->runMigration();
        $this->runMigration();

        $this->assertSame(3, PrismProgramComment::withTrashed()->count());
        $comment = PrismProgramComment::where('uuid', $this->uuidFor(self::DEVICE_ID, 'peak'))->sole();
        $this->assertSame('the-cove', $comment->gym_id);
        $this->assertSame(self::PROGRAM_UUID, $comment->program_uuid);
        $this->assertSame(self::WORKOUT_UUID, $comment->workout_uuid);
        $this->assertSame('Felt strong', $comment->body);
        $this->assertSame($user->id, (int) $comment->author_user_id);
        $this->assertSame(self::DEVICE_ID, $comment->device_id);
        $this->assertSame(PrismProgramComment::SOURCE_ATHLETE, $comment->source);
        $this->assertNull($comment->removed_by_user_id);
        $this->assertNotNull($comment->created_at);
        $this->assertNotNull($comment->updated_at);

        $this->assertNull(PrismProgramComment::where('uuid', $this->uuidFor(self::DEVICE_ID, 'sa'))->sole()->author_user_id);
        $this->assertNull(PrismProgramComment::where('uuid', $this->uuidFor(str_repeat('d', 40), 'long'))->sole()->device_id);
    }

    public function test_it_leaves_an_existing_athlete_comment_alone(): void
    {
        $this->feedback();
        $existing = PrismProgramComment::create([
            'gym_id' => 'the-cove',
            'program_uuid' => self::PROGRAM_UUID,
            'uuid' => $this->uuidFor(self::DEVICE_ID, 'peak'),
            'workout_uuid' => self::WORKOUT_UUID,
            'body' => 'Already here',
            'device_id' => self::DEVICE_ID,
            'source' => PrismProgramComment::SOURCE_ATHLETE,
        ]);
        $existing->delete();

        $this->runMigration();

        $comment = PrismProgramComment::withTrashed()->sole();
        $this->assertSame('Already here', $comment->body);
        $this->assertTrue($comment->trashed());
    }

    public function test_it_makes_the_same_uuid_a_feedback_send_would(): void
    {
        $this->feedback();

        $this->runMigration();

        $expected = Uuid::uuid5(config('athlete_feedback.comment_uuid_namespace'), 'athlete-feedback:'.self::DEVICE_ID.':2026-12-14:peak')->toString();
        $this->assertSame($expected, PrismProgramComment::sole()->uuid);
    }

    private function runMigration(): void
    {
        $migration = include database_path(self::MIGRATION);
        $migration->up();
    }

    private function uuidFor(string $deviceId, string $track): string
    {
        return Uuid::uuid5('0e3b37c0-59e5-4722-bb34-85cfa7c5b236', "athlete-feedback:{$deviceId}:2026-12-14:{$track}")->toString();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function feedback(array $overrides = []): AthleteFeedback
    {
        return AthleteFeedback::create(array_merge([
            'device_id' => self::DEVICE_ID,
            'user_id' => null,
            'gym_id' => 'the-cove',
            'program_uuid' => self::PROGRAM_UUID,
            'workout_id' => 'w2d3',
            'workout_uuid' => self::WORKOUT_UUID,
            'date' => '2026-12-14',
            'track' => 'peak',
            'comment' => 'Felt good',
        ], $overrides));
    }
}
