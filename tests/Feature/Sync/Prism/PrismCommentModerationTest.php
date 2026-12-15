<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismProgramComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * Who may do what to a Prism comment (#181 S2): anyone on the route creates; only the author edits, and never
 * an athlete comment; the author, an editor of the gym or an Admin removes any comment (recording who) and
 * restores it with Prism's undo, an upsert with an unchanged body and workout. Anything else refuses the
 * whole request with a 403 and writes nothing.
 */
class PrismCommentModerationTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private const COMMENT = '6f1c2d3e-4a5b-4c6d-8e7f-9a0b1c2d3e4f';

    private const OTHER_COMMENT = '0b1c2d3e-4f5a-4b6c-8d7e-9f0a1b2c3d4e';

    private const WORKOUT = '7d9f2c1e-8a4b-4c3d-9e2f-1a2b3c4d5e6f';

    private const OTHER_WORKOUT = '8e0a3d2f-9b5c-4d4e-8f3a-2b3c4d5e6f7a';

    protected function setUp(): void
    {
        parent::setUp();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Gym::create(['id' => 'elsewhere', 'name' => 'Elsewhere']);
    }

    private function postComments(array $payload)
    {
        return $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->postJson('/api/sync/prism/the-cove/programs/prog-123/comments', $payload);
    }

    private function signIn(User $user): User
    {
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    private function editor(): User
    {
        return $this->asPrismProgrammer(User::factory()->create(), 'the-cove');
    }

    private function viewer(): User
    {
        return $this->asPrismCoach(User::factory()->create(), 'the-cove');
    }

    /**
     * An Admin whose own Prism level is only `viewer`, on another gym: only the Admin flag lets them moderate.
     */
    private function adminOnAnotherGym(): User
    {
        $user = $this->asPrismCoach(User::factory()->create(), 'elsewhere');
        $user->roles()->syncWithoutDetaching([Role::firstOrCreate(['name' => 'Admin'])->id]);
        $user->unsetRelation('roles');

        return $user;
    }

    private function coachComment(User $author, string $uuid = self::COMMENT, string $body = 'Too much volume'): PrismProgramComment
    {
        return PrismProgramComment::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-123',
            'uuid' => $uuid,
            'workout_uuid' => self::WORKOUT,
            'body' => $body,
            'author_user_id' => $author->id,
            'device_id' => 'dev-0',
        ]);
    }

    private function athleteComment(?User $athlete): PrismProgramComment
    {
        return PrismProgramComment::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-123',
            'uuid' => self::COMMENT,
            'workout_uuid' => self::WORKOUT,
            'body' => 'My knee hurt on the squats',
            'author_user_id' => $athlete?->id,
            'device_id' => 'athlete-device',
            'source' => PrismProgramComment::SOURCE_ATHLETE,
        ]);
    }

    private function remove(string $uuid = self::COMMENT)
    {
        return $this->postComments(['removals' => [['uuid' => $uuid]]]);
    }

    private function upsert(string $body, string $workout = self::WORKOUT, string $uuid = self::COMMENT)
    {
        return $this->postComments(['upserts' => [['uuid' => $uuid, 'workout_uuid' => $workout, 'body' => $body]]]);
    }

    private function stored(string $uuid = self::COMMENT): PrismProgramComment
    {
        return PrismProgramComment::withTrashed()->where('uuid', $uuid)->firstOrFail();
    }

    public function test_an_editor_removes_another_coachs_comment_and_restores_it(): void
    {
        $author = $this->editor();
        $this->coachComment($author);
        $editor = $this->signIn($this->editor());

        $this->remove()->assertStatus(200);
        $removed = $this->stored();
        $this->assertTrue($removed->trashed());
        $this->assertSame($editor->id, $removed->removed_by_user_id);

        $this->upsert('Too much volume')->assertStatus(200);
        $restored = $this->stored();
        $this->assertFalse($restored->trashed());
        $this->assertNull($restored->removed_by_user_id);
        $this->assertSame('Too much volume', $restored->body);
        $this->assertSame($author->id, (int) $restored->author_user_id);
        $this->assertSame(PrismProgramComment::SOURCE_COACH, $restored->source);
    }

    public function test_an_editor_removes_an_athlete_comment_and_restores_it(): void
    {
        $athlete = User::factory()->create();
        $this->athleteComment($athlete);
        $editor = $this->signIn($this->editor());

        $this->remove()->assertStatus(200);
        $this->assertTrue($this->stored()->trashed());
        $this->assertSame($editor->id, $this->stored()->removed_by_user_id);

        $this->upsert('My knee hurt on the squats')->assertStatus(200);
        $restored = $this->stored();
        $this->assertFalse($restored->trashed());
        $this->assertNull($restored->removed_by_user_id);
        $this->assertSame(PrismProgramComment::SOURCE_ATHLETE, $restored->source);
        $this->assertSame($athlete->id, (int) $restored->author_user_id);
    }

    public function test_an_editor_removes_an_anonymous_athlete_comment(): void
    {
        $this->athleteComment(null);
        $editor = $this->signIn($this->editor());

        $this->remove()->assertStatus(200);
        $this->assertTrue($this->stored()->trashed());
        $this->assertSame($editor->id, $this->stored()->removed_by_user_id);
    }

    public function test_an_admin_on_another_gym_removes_and_restores_a_comment(): void
    {
        $this->coachComment($this->editor());
        $admin = $this->signIn($this->adminOnAnotherGym());

        $this->remove()->assertStatus(200);
        $this->assertTrue($this->stored()->trashed());
        $this->assertSame($admin->id, $this->stored()->removed_by_user_id);

        $this->upsert('Too much volume')->assertStatus(200);
        $this->assertFalse($this->stored()->trashed());
    }

    public function test_the_author_removing_their_own_comment_is_recorded_as_the_remover(): void
    {
        $author = $this->signIn($this->viewer());
        $this->coachComment($author);

        $this->remove()->assertStatus(200);
        $this->assertSame($author->id, $this->stored()->removed_by_user_id);

        $this->upsert('Too much volume')->assertStatus(200);
        $this->assertFalse($this->stored()->trashed());
        $this->assertNull($this->stored()->removed_by_user_id);
    }

    public function test_a_viewer_cannot_remove_someone_elses_comment(): void
    {
        $this->coachComment($this->editor());
        $this->signIn($this->viewer());

        $this->remove()->assertStatus(403);

        $comment = $this->stored();
        $this->assertFalse($comment->trashed());
        $this->assertNull($comment->removed_by_user_id);
    }

    public function test_a_viewer_cannot_remove_an_athlete_comment(): void
    {
        $this->athleteComment(User::factory()->create());
        $this->signIn($this->viewer());

        $this->remove()->assertStatus(403);
        $this->assertFalse($this->stored()->trashed());
    }

    public function test_a_viewer_cannot_restore_a_comment_someone_else_removed(): void
    {
        $author = $this->editor();
        $comment = $this->coachComment($author);
        $comment->forceFill(['removed_by_user_id' => $author->id])->save();
        $comment->delete();
        $this->signIn($this->viewer());

        $this->upsert('Too much volume')->assertStatus(403);
        $this->assertTrue($this->stored()->trashed());
        $this->assertSame($author->id, $this->stored()->removed_by_user_id);
    }

    public function test_an_editor_cannot_edit_another_coachs_comment(): void
    {
        $this->coachComment($this->editor());
        $this->signIn($this->editor());

        $this->upsert('Hijacked')->assertStatus(403);
        $this->upsert('Too much volume', self::OTHER_WORKOUT)->assertStatus(403);

        $comment = $this->stored();
        $this->assertSame('Too much volume', $comment->body);
        $this->assertSame(self::WORKOUT, $comment->workout_uuid);
    }

    public function test_an_admin_cannot_edit_another_coachs_comment(): void
    {
        $this->coachComment($this->editor());
        $this->signIn($this->asPrismProgrammerOnAnyGym(User::factory()->create()));

        $this->upsert('Hijacked')->assertStatus(403);
        $this->assertSame('Too much volume', $this->stored()->body);
    }

    public function test_an_editor_cannot_edit_a_removed_comment_while_restoring_it(): void
    {
        $comment = $this->coachComment($this->editor());
        $comment->delete();
        $this->signIn($this->editor());

        $this->upsert('Hijacked')->assertStatus(403);

        $stored = $this->stored();
        $this->assertTrue($stored->trashed());
        $this->assertSame('Too much volume', $stored->body);
    }

    public function test_nobody_edits_an_athlete_comment_not_even_its_author(): void
    {
        $athlete = User::factory()->create();
        $this->athleteComment($athlete);

        $this->signIn($this->editor());
        $this->upsert('Rewritten by a coach')->assertStatus(403);

        $this->signIn($this->asPrismProgrammerOnAnyGym(User::factory()->create()));
        $this->upsert('Rewritten by an admin')->assertStatus(403);

        $this->signIn($this->asPrismProgrammer($athlete, 'the-cove'));
        $this->upsert('Rewritten in Prism by the athlete')->assertStatus(403);
        $this->upsert('My knee hurt on the squats', self::OTHER_WORKOUT)->assertStatus(403);

        $comment = $this->stored();
        $this->assertSame('My knee hurt on the squats', $comment->body);
        $this->assertSame(self::WORKOUT, $comment->workout_uuid);
    }

    public function test_the_author_still_edits_their_own_comment(): void
    {
        $author = $this->signIn($this->viewer());
        $this->coachComment($author);

        $this->upsert('People loved this one', self::OTHER_WORKOUT)->assertStatus(200);

        $comment = $this->stored();
        $this->assertSame('People loved this one', $comment->body);
        $this->assertSame(self::OTHER_WORKOUT, $comment->workout_uuid);
    }

    public function test_a_mixed_request_with_one_refused_row_writes_nothing(): void
    {
        $this->coachComment($this->editor());
        $this->coachComment($this->editor(), self::OTHER_COMMENT, 'Swap the lunges');
        $this->signIn($this->editor());

        $this->postComments([
            'upserts' => [
                ['uuid' => '1c2d3e4f-5a6b-4c7d-8e9f-0a1b2c3d4e5f', 'workout_uuid' => self::WORKOUT, 'body' => 'Mine'],
                ['uuid' => self::OTHER_COMMENT, 'workout_uuid' => self::WORKOUT, 'body' => 'Not mine to edit'],
            ],
            'removals' => [['uuid' => self::COMMENT]],
        ])->assertStatus(403);

        $this->assertDatabaseCount('prism_program_comments', 2);
        $this->assertFalse($this->stored()->trashed());
        $this->assertNull($this->stored()->removed_by_user_id);
        $this->assertSame('Swap the lunges', $this->stored(self::OTHER_COMMENT)->body);
    }
}
