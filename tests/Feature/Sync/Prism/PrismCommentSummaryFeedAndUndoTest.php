<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\User;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismProgramComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * The changes feed sends an athlete comment's `summary`, and Prism's undo restores a thumbs-only athlete comment
 * (body `''`), while an empty body stays refused everywhere else and a Prism push never touches `summary` (#183 S3).
 */
class PrismCommentSummaryFeedAndUndoTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private const COMMENT = '6f1c2d3e-4a5b-4c6d-8e7f-9a0b1c2d3e4f';

    private const WORKOUT = '7d9f2c1e-8a4b-4c3d-9e2f-1a2b3c4d5e6f';

    private const OTHER_WORKOUT = '8e0a3d2f-9b5c-4d4e-8f3a-2b3c4d5e6f7a';

    private const SUMMARY = [
        'reactions' => [['name' => 'Burpees', 'reaction' => 'down']],
        'personalized' => [['from' => 'Back Squat', 'to' => 'Box Squat']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
    }

    private function athleteComment(string $body = '', ?array $summary = self::SUMMARY): PrismProgramComment
    {
        return PrismProgramComment::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-123',
            'uuid' => self::COMMENT,
            'workout_uuid' => self::WORKOUT,
            'body' => $body,
            'summary' => $summary,
            'author_user_id' => null,
            'device_id' => 'athlete-device',
            'source' => PrismProgramComment::SOURCE_ATHLETE,
        ]);
    }

    private function coachComment(User $author, string $body = 'Go heavy'): PrismProgramComment
    {
        return PrismProgramComment::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-123',
            'uuid' => self::COMMENT,
            'workout_uuid' => self::WORKOUT,
            'body' => $body,
            'author_user_id' => $author->id,
            'device_id' => 'dev-0',
        ]);
    }

    private function editor(): User
    {
        $user = $this->asPrismProgrammer(User::factory()->create(), 'the-cove');
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    private function postComments(array $payload): TestResponse
    {
        return $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->postJson('/api/sync/prism/the-cove/programs/prog-123/comments', $payload);
    }

    private function upsert(string $body, string $workout = self::WORKOUT): TestResponse
    {
        return $this->postComments(['upserts' => [['uuid' => self::COMMENT, 'workout_uuid' => $workout, 'body' => $body]]]);
    }

    private function stored(): PrismProgramComment
    {
        return PrismProgramComment::withTrashed()->where('uuid', self::COMMENT)->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function feedRow(): array
    {
        $this->editor();
        $comments = $this->withHeaders(['X-Device-Id' => 'coach-device'])
            ->getJson('/api/sync/prism/the-cove/changes')->assertOk()->json('comments');
        $row = collect($comments)->firstWhere('uuid', self::COMMENT);
        $this->assertNotNull($row, 'the comment is not in the feed');

        return $row;
    }

    public function test_the_feed_sends_an_athlete_comments_summary(): void
    {
        $this->athleteComment();

        $row = $this->feedRow();

        $this->assertArrayHasKey('summary', $row);
        $this->assertSame(self::SUMMARY, $row['summary']);
        $this->assertSame('', $row['body']);
        $this->assertSame('athlete', $row['source']);
    }

    public function test_the_feed_sends_a_null_summary_on_a_coach_comment(): void
    {
        $this->coachComment(User::factory()->create());

        $row = $this->feedRow();

        $this->assertArrayHasKey('summary', $row);
        $this->assertNull($row['summary']);
    }

    public function test_the_feed_sends_a_null_summary_on_a_text_only_athlete_comment(): void
    {
        $this->athleteComment('Felt strong', null);

        $row = $this->feedRow();

        $this->assertArrayHasKey('summary', $row);
        $this->assertNull($row['summary']);
    }

    public function test_the_display_feed_still_sends_no_comments_or_summary(): void
    {
        $this->athleteComment();

        $body = $this->withHeaders(['X-Device-Id' => 'tv-1'])
            ->getJson('/api/sync/prism/the-cove/display/changes')->assertOk()->getContent();

        foreach (['comments', 'summary', 'Burpees', 'Box Squat'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    public function test_an_editor_removes_a_thumbs_only_athlete_comment_and_restores_it_with_an_empty_body(): void
    {
        $this->athleteComment();
        $editor = $this->editor();

        $this->postComments(['removals' => [['uuid' => self::COMMENT]]])->assertOk();
        $this->assertSame($editor->id, $this->stored()->removed_by_user_id);

        $this->upsert('')->assertOk();

        $restored = $this->stored();
        $this->assertFalse($restored->trashed());
        $this->assertNull($restored->removed_by_user_id);
        $this->assertSame('', $restored->body);
        $this->assertSame(self::SUMMARY, $restored->summary);
        $this->assertSame(PrismProgramComment::SOURCE_ATHLETE, $restored->source);
    }

    public function test_a_retried_restore_of_a_live_thumbs_only_comment_is_accepted_and_changes_nothing(): void
    {
        $this->athleteComment();
        $this->editor();

        $this->upsert('')->assertOk();

        $stored = $this->stored();
        $this->assertFalse($stored->trashed());
        $this->assertSame('', $stored->body);
        $this->assertSame(self::SUMMARY, $stored->summary);
    }

    public function test_a_new_comment_with_an_empty_body_is_refused(): void
    {
        $this->editor();

        $this->upsert('')->assertStatus(422);
        $this->upsert('   ')->assertStatus(422);

        $this->assertSame(0, PrismProgramComment::withTrashed()->count());
    }

    public function test_an_empty_body_upsert_of_a_coach_comment_is_refused(): void
    {
        $editor = $this->editor();
        $this->coachComment($editor);

        $this->upsert('')->assertStatus(422);

        $this->postComments(['removals' => [['uuid' => self::COMMENT]]])->assertOk();
        $this->upsert('')->assertStatus(422);

        $stored = $this->stored();
        $this->assertSame('Go heavy', $stored->body);
        $this->assertTrue($stored->trashed());
    }

    public function test_an_empty_body_upsert_of_an_athlete_comment_with_text_is_refused(): void
    {
        $this->athleteComment('My knee hurt');
        $this->editor();
        $this->postComments(['removals' => [['uuid' => self::COMMENT]]])->assertOk();

        $this->upsert('')->assertStatus(422);

        $stored = $this->stored();
        $this->assertSame('My knee hurt', $stored->body);
        $this->assertTrue($stored->trashed());
    }

    public function test_an_empty_body_upsert_that_moves_a_thumbs_only_comment_is_refused(): void
    {
        $this->athleteComment();
        $this->editor();
        $this->postComments(['removals' => [['uuid' => self::COMMENT]]])->assertOk();

        $this->upsert('', self::OTHER_WORKOUT)->assertStatus(422);

        $stored = $this->stored();
        $this->assertSame(self::WORKOUT, $stored->workout_uuid);
        $this->assertTrue($stored->trashed());
    }

    public function test_a_missing_body_is_still_refused(): void
    {
        $this->athleteComment();
        $this->editor();

        $this->postComments(['upserts' => [['uuid' => self::COMMENT, 'workout_uuid' => self::WORKOUT]]])->assertStatus(422);
    }

    public function test_a_coach_push_never_changes_the_summary(): void
    {
        $editor = $this->editor();
        $comment = $this->coachComment($editor);
        $comment->forceFill(['summary' => self::SUMMARY])->save();

        $this->postComments(['upserts' => [[
            'uuid' => self::COMMENT,
            'workout_uuid' => self::WORKOUT,
            'body' => 'Go lighter',
            'summary' => null,
        ]]])->assertOk();

        $stored = $this->stored();
        $this->assertSame('Go lighter', $stored->body);
        $this->assertSame(self::SUMMARY, $stored->summary);
    }

    public function test_a_new_comment_pushed_with_a_summary_stores_none(): void
    {
        $this->editor();

        $this->postComments(['upserts' => [[
            'uuid' => self::COMMENT,
            'workout_uuid' => self::WORKOUT,
            'body' => 'Go heavy',
            'summary' => self::SUMMARY,
        ]]])->assertOk();

        $this->assertNull($this->stored()->summary);
    }

    public function test_a_restore_pushed_with_a_summary_keeps_the_stored_one(): void
    {
        $this->athleteComment();
        $this->editor();
        $this->postComments(['removals' => [['uuid' => self::COMMENT]]])->assertOk();

        $this->postComments(['upserts' => [[
            'uuid' => self::COMMENT,
            'workout_uuid' => self::WORKOUT,
            'body' => '',
            'summary' => ['reactions' => [], 'personalized' => []],
        ]]])->assertOk();

        $this->assertSame(self::SUMMARY, $this->stored()->summary);
    }
}
