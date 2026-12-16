<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\User;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismAthletePublication;
use App\Sync\Models\PrismProgramCell;
use App\Sync\Models\PrismProgramComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * The changes feed says whose comment it is: every row carries `source`, and an athlete comment never carries
 * the athlete's email (#181 S4). The display feed still sends no comments.
 */
class PrismCommentFeedSourceTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private const PROGRAM_UUID = 'b7e2c1d0-5a4f-4e3d-9c2b-1a0f9e8d7c6b';

    private const WORKOUT_UUID = '3c9d8e7f-6a5b-4c3d-8e2f-1a0b9c8d7e6f';

    private const COACH_COMMENT = '6f1c2d3e-4a5b-4c6d-8e7f-9a0b1c2d3e4f';

    private const DEVICE_ID = '6f1c2b8e-3d4a-4e5f-9a1b-2c3d4e5f6a7b';

    private const ROW_KEYS = [
        'uuid', 'program_uuid', 'workout_uuid', 'body', 'summary', 'source', 'author_name', 'author_signed_in', 'author_email',
        'created_at', 'deleted_at', 'updated_at',
    ];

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
        PrismProgramCell::create([
            'gym_id' => 'the-cove',
            'program_uuid' => self::PROGRAM_UUID,
            'cell_id' => 'w2d3',
            'workout_uuid' => self::WORKOUT_UUID,
            'text' => 'Back Squat 5x5',
        ]);
    }

    public function test_a_coach_row_says_coach_and_keeps_the_authors_name_and_email(): void
    {
        $coach = $this->asPrismProgrammer(User::factory()->create(['name' => 'Coach Carter', 'email' => 'coach@example.test']), 'the-cove');
        Sanctum::actingAs($coach, ['*']);
        $this->withHeaders(['X-Device-Id' => 'coach-device'])
            ->postJson('/api/sync/prism/the-cove/programs/'.self::PROGRAM_UUID.'/comments', [
                'upserts' => [['uuid' => self::COACH_COMMENT, 'workout_uuid' => self::WORKOUT_UUID, 'body' => 'Go heavy']],
            ])->assertOk();

        $row = $this->row(self::COACH_COMMENT);

        $this->assertSame(self::ROW_KEYS, array_keys($row));
        $this->assertSame('coach', $row['source']);
        $this->assertSame('Coach Carter', $row['author_name']);
        $this->assertSame('coach@example.test', $row['author_email']);
        $this->assertSame('Go heavy', $row['body']);
    }

    public function test_a_signed_in_athletes_comment_says_athlete_with_their_name_and_no_email(): void
    {
        $athlete = User::factory()->create(['name' => 'Sam Athlete', 'email' => 'sam@example.test']);
        $token = $athlete->createToken('athlete')->plainTextToken;
        $this->sendFeedback(['Authorization' => "Bearer {$token}"]);
        $this->app['auth']->forgetGuards();

        $comment = PrismProgramComment::sole();
        $body = $this->changesBody();
        $row = collect(json_decode($body, true)['comments'])->firstWhere('uuid', $comment->uuid);

        $this->assertSame(self::ROW_KEYS, array_keys($row));
        $this->assertSame('athlete', $row['source']);
        $this->assertSame('Sam Athlete', $row['author_name']);
        $this->assertNull($row['author_email']);
        $this->assertStringNotContainsString('sam@example.test', $body);
    }

    public function test_an_anonymous_athletes_comment_says_athlete_with_no_name_or_email(): void
    {
        $this->sendFeedback();

        $row = $this->row(PrismProgramComment::sole()->uuid);

        $this->assertSame('athlete', $row['source']);
        $this->assertNull($row['author_name']);
        $this->assertNull($row['author_email']);
    }

    public function test_a_removed_athlete_comment_still_hides_the_email(): void
    {
        $athlete = User::factory()->create(['name' => 'Sam Athlete', 'email' => 'sam@example.test']);
        $token = $athlete->createToken('athlete')->plainTextToken;
        $this->sendFeedback(['Authorization' => "Bearer {$token}"]);
        $this->app['auth']->forgetGuards();
        $uuid = PrismProgramComment::sole()->uuid;

        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'the-cove'), ['*']);
        $this->withHeaders(['X-Device-Id' => 'coach-device'])
            ->postJson('/api/sync/prism/the-cove/programs/'.self::PROGRAM_UUID.'/comments', ['removals' => [['uuid' => $uuid]]])
            ->assertOk();

        $body = $this->changesBody();
        $row = collect(json_decode($body, true)['comments'])->firstWhere('uuid', $uuid);

        $this->assertNotNull($row['deleted_at']);
        $this->assertSame('athlete', $row['source']);
        $this->assertNull($row['author_email']);
        $this->assertStringNotContainsString('sam@example.test', $body);
    }

    public function test_an_athlete_comment_never_reaches_the_display_feed(): void
    {
        $athlete = User::factory()->create(['name' => 'Sam Athlete', 'email' => 'sam@example.test']);
        $token = $athlete->createToken('athlete')->plainTextToken;
        $this->sendFeedback(['Authorization' => "Bearer {$token}"]);
        $this->app['auth']->forgetGuards();

        $body = $this->withHeaders(['X-Device-Id' => 'tv-1'])
            ->getJson('/api/sync/prism/the-cove/display/changes')->assertOk()->getContent();

        foreach (['comments', 'Felt strong today', 'Sam Athlete', 'sam@example.test', 'athlete'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function sendFeedback(array $headers = []): void
    {
        $this->withHeaders(array_merge(['X-Device-Id' => self::DEVICE_ID], $headers))
            ->postJson('/api/sync/feedback', [
                'date' => '2026-12-14',
                'track' => 'peak',
                'comment' => 'Felt strong today',
                'program_uuid' => self::PROGRAM_UUID,
                'workout_id' => 'w2d3',
            ])->assertOk();
    }

    private function changesBody(): string
    {
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'the-cove'), ['*']);

        return $this->withHeaders(['X-Device-Id' => 'coach-device'])
            ->getJson('/api/sync/prism/the-cove/changes')->assertOk()->getContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $uuid): array
    {
        $row = collect(json_decode($this->changesBody(), true)['comments'])->firstWhere('uuid', $uuid);
        $this->assertNotNull($row, "comment {$uuid} is not in the feed");

        return $row;
    }
}
