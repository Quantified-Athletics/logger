<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\User;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismProgramComment;
use App\Sync\Services\PrismFeedBuilder;
use App\Sync\Services\PrismFeedStream;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * Comment deletion is Laravel SoftDeletes on the existing `deleted_at` column (#181 S1): a removal stays a
 * tombstone that reaches Prism's changes feed and moves its cursor, and Prism's undo restores the same row.
 */
class PrismCommentSoftDeletesTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private const COMMENT = '6f1c2d3e-4a5b-4c6d-8e7f-9a0b1c2d3e4f';

    private const WORKOUT = '7d9f2c1e-8a4b-4c3d-9e2f-1a2b3c4d5e6f';

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        $this->coach = $this->asPrismProgrammer(User::factory()->create(), 'the-cove');
        Sanctum::actingAs($this->coach, ['*']);
    }

    private function postComments(array $payload)
    {
        return $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->postJson('/api/sync/prism/the-cove/programs/prog-123/comments', $payload);
    }

    private function add(string $body = 'Too much volume'): void
    {
        $this->postComments(['upserts' => [['uuid' => self::COMMENT, 'workout_uuid' => self::WORKOUT, 'body' => $body]]])
            ->assertStatus(200);
    }

    /**
     * @return array<string, mixed>
     */
    private function changes(?string $since = null): array
    {
        $url = '/api/sync/prism/the-cove/changes'.($since !== null ? '?since='.urlencode($since) : '');

        return $this->withHeaders(['X-Device-Id' => 'dev-1'])->getJson($url)->assertStatus(200)->json();
    }

    public function test_the_table_has_source_and_removed_by_and_a_new_comment_is_a_coach_comment(): void
    {
        $this->assertTrue(Schema::hasColumns('prism_program_comments', ['source', 'removed_by_user_id']));

        $this->add();

        $comment = PrismProgramComment::first();
        $this->assertSame('coach', $comment->source);
        $this->assertNull($comment->removed_by_user_id);
    }

    public function test_a_soft_deleted_comment_stays_a_tombstone_in_the_feed_and_moves_the_cursor(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00'));
        $this->add();
        $before = $this->changes();

        Carbon::setTestNow(Carbon::parse('2026-12-01 13:00:00'));
        PrismProgramComment::first()->delete();

        $this->assertSoftDeleted('prism_program_comments', ['uuid' => self::COMMENT]);
        $this->assertNull(PrismProgramComment::query()->where('uuid', self::COMMENT)->first());

        $after = $this->changes($before['cursor']);
        $this->assertCount(1, $after['comments']);
        $this->assertSame(self::COMMENT, $after['comments'][0]['uuid']);
        $this->assertSame('2026-12-01T13:00:00+00:00', $after['comments'][0]['deleted_at']);
        $this->assertSame('2026-12-01T13:00:00+00:00', $after['cursor']);
        $this->assertNotSame($before['cursor'], $after['cursor']);
    }

    public function test_a_removal_through_the_endpoint_reaches_the_feed_and_moves_the_cursor(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00'));
        $this->add();
        $before = $this->changes();

        Carbon::setTestNow(Carbon::parse('2026-12-01 13:00:00'));
        $this->postComments(['removals' => [['uuid' => self::COMMENT]]])->assertStatus(200);

        $this->assertTrue(PrismProgramComment::withTrashed()->first()->trashed());
        $after = $this->changes($before['cursor']);
        $this->assertSame('2026-12-01T13:00:00+00:00', $after['comments'][0]['deleted_at']);
        $this->assertSame('2026-12-01T13:00:00+00:00', $after['cursor']);
    }

    public function test_the_cursor_counts_a_trashed_comments_update(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00'));
        $this->add();
        Carbon::setTestNow(Carbon::parse('2026-12-01 14:00:00'));
        PrismProgramComment::first()->delete();

        $feed = $this->app->make(PrismFeedBuilder::class)->build('the-cove', null, [PrismFeedStream::Comments]);

        $this->assertSame('2026-12-01T14:00:00+00:00', $feed['cursor']);
        $this->assertCount(1, $feed['sections']['comments']);
    }

    public function test_an_undo_restores_a_soft_deleted_comment_in_place(): void
    {
        $this->add();
        $id = PrismProgramComment::first()->id;
        PrismProgramComment::first()->delete();

        $this->add();

        $this->assertDatabaseCount('prism_program_comments', 1);
        $restored = PrismProgramComment::query()->find($id);
        $this->assertNotNull($restored);
        $this->assertFalse($restored->trashed());
        $this->assertNull($restored->deleted_at);
    }

    public function test_an_undo_of_an_endpoint_removal_restores_it(): void
    {
        $this->add();
        $this->postComments(['removals' => [['uuid' => self::COMMENT]]])->assertStatus(200);

        $this->add();

        $this->assertDatabaseCount('prism_program_comments', 1);
        $this->assertNotNull(PrismProgramComment::query()->where('uuid', self::COMMENT)->first());
        $this->assertNull($this->changes()['comments'][0]['deleted_at']);
    }
}
