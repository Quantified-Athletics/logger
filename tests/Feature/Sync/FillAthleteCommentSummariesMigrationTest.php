<?php

namespace Tests\Feature\Sync;

use App\Models\User;
use App\Sync\AthleteCommentSummary;
use App\Sync\Models\AthleteFeedback;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismProgramComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

/**
 * The one-time data migration brings existing feedback in line with the #183 sync rule: a qualifying row's athlete
 * comment gets its summary (and is created, or restored from the athlete's own removal), a coach-removed comment
 * is untouched, personalization alone makes nothing, and a second run writes nothing (#183 S4).
 */
class FillAthleteCommentSummariesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_16_130000_fill_athlete_comment_summaries_from_feedback.php';

    private const EARLIER_MIGRATION = 'migrations/2026_12_15_140000_create_athlete_comments_from_feedback.php';

    private const NAMESPACE = '0e3b37c0-59e5-4722-bb34-85cfa7c5b236';

    private const DEVICE_ID = '6f1c2b8e-3d4a-4e5f-9a1b-2c3d4e5f6a7b';

    private const PROGRAM_UUID = 'b7e2c1d0-5a4f-4e3d-9c2b-1a0f9e8d7c6b';

    private const WORKOUT_UUID = '3c9d8e7f-6a5b-4c3d-8e2f-1a0b9c8d7e6f';

    private const SUMMARY = [
        'reactions' => [['name' => 'Box Squat', 'reaction' => 'up'], ['name' => 'Burpees', 'reaction' => 'down']],
        'personalized' => [['from' => 'Back Squat', 'to' => 'Box Squat']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
    }

    public function test_an_existing_text_comment_gets_its_summary_and_a_new_updated_at(): void
    {
        $this->feedback(['comment' => 'Felt good', 'reactions' => $this->reactions(), 'context' => $this->context()]);
        $comment = $this->comment('peak', ['body' => 'Felt good']);

        $this->travelTo('2026-12-20 09:00:00');
        $this->runMigration();

        $comment->refresh();
        $this->assertSame(self::SUMMARY, $comment->summary);
        $this->assertSame('Felt good', $comment->body);
        $this->assertFalse($comment->trashed());
        $this->assertSame('2026-12-20 09:00:00', $comment->updated_at->format('Y-m-d H:i:s'));
    }

    public function test_thumbs_only_feedback_gets_a_new_comment_with_an_empty_body(): void
    {
        $user = User::factory()->create();
        $this->feedback(['user_id' => $user->id, 'comment' => '   ', 'reactions' => $this->reactions(), 'context' => $this->context()]);

        $this->travelTo('2026-12-20 09:00:00');
        $this->runMigration();

        $comment = PrismProgramComment::where('uuid', $this->uuidFor('peak'))->sole();
        $this->assertSame('', $comment->body);
        $this->assertSame(self::SUMMARY, $comment->summary);
        $this->assertSame(PrismProgramComment::SOURCE_ATHLETE, $comment->source);
        $this->assertSame('the-cove', $comment->gym_id);
        $this->assertSame(self::PROGRAM_UUID, $comment->program_uuid);
        $this->assertSame(self::WORKOUT_UUID, $comment->workout_uuid);
        $this->assertSame($user->id, (int) $comment->author_user_id);
        $this->assertSame(self::DEVICE_ID, $comment->device_id);
        $this->assertNull($comment->removed_by_user_id);
        $this->assertSame('2026-12-20 09:00:00', $comment->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-20 09:00:00', $comment->updated_at->format('Y-m-d H:i:s'));
    }

    public function test_a_comment_the_athlete_had_removed_with_thumbs_left_is_restored_with_its_summary(): void
    {
        $this->feedback(['comment' => null, 'reactions' => $this->reactions(), 'context' => $this->context()]);
        $comment = $this->comment('peak', ['body' => 'Old text the athlete cleared']);
        $comment->delete();

        $this->travelTo('2026-12-20 09:00:00');
        $this->runMigration();

        $comment = PrismProgramComment::withTrashed()->where('uuid', $this->uuidFor('peak'))->sole();
        $this->assertFalse($comment->trashed());
        $this->assertSame('', $comment->body);
        $this->assertSame(self::SUMMARY, $comment->summary);
        $this->assertSame('2026-12-20 09:00:00', $comment->updated_at->format('Y-m-d H:i:s'));
    }

    public function test_a_coach_removed_comment_is_untouched(): void
    {
        $coach = User::factory()->create();
        $this->feedback(['comment' => 'Felt good', 'reactions' => $this->reactions(), 'context' => $this->context()]);
        $this->comment('peak', ['body' => 'Felt good', 'removed_by_user_id' => $coach->id, 'deleted_at' => '2026-12-15 10:00:00']);
        $before = (array) DB::table('prism_program_comments')->sole();

        $this->travelTo('2026-12-20 09:00:00');
        $this->runMigration();

        $this->assertSame($before, (array) DB::table('prism_program_comments')->sole());
    }

    public function test_personalization_alone_makes_no_comment_and_leaves_a_removed_one_removed(): void
    {
        $this->feedback(['comment' => null, 'reactions' => null, 'context' => $this->context()]);
        $this->feedback(['track' => 'sa', 'comment' => '', 'reactions' => ['0' => ['exerciseName' => '  ', 'reaction' => 'up'], '1' => ['exerciseName' => 'Row', 'reaction' => 'meh']], 'context' => $this->context()]);
        $this->comment('sa', ['body' => 'Old text'])->delete();
        $before = DB::table('prism_program_comments')->get()->map(fn ($row) => (array) $row)->all();

        $this->travelTo('2026-12-20 09:00:00');
        $this->runMigration();

        $this->assertSame($before, DB::table('prism_program_comments')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertFalse(PrismProgramComment::withTrashed()->where('uuid', $this->uuidFor('peak'))->exists());
    }

    public function test_feedback_without_a_workout_or_a_gym_gets_no_comment(): void
    {
        $this->feedback(['workout_uuid' => null, 'comment' => 'Felt good', 'reactions' => $this->reactions()]);
        $this->feedback(['track' => 'sa', 'gym_id' => null, 'comment' => 'Felt good', 'reactions' => $this->reactions()]);

        $this->runMigration();

        $this->assertSame(0, PrismProgramComment::withTrashed()->count());
    }

    public function test_text_without_thumbs_or_swaps_keeps_a_null_summary_and_is_not_written(): void
    {
        $this->feedback(['comment' => 'Felt good']);
        $comment = $this->comment('peak', ['body' => 'Felt good']);
        $before = (array) DB::table('prism_program_comments')->sole();

        $this->travelTo('2026-12-20 09:00:00');
        $this->runMigration();

        $this->assertSame($before, (array) DB::table('prism_program_comments')->sole());
        $this->assertNull($comment->refresh()->summary);
    }

    public function test_a_second_run_writes_nothing(): void
    {
        $this->feedback(['comment' => 'Felt good', 'reactions' => $this->reactions(), 'context' => $this->context()]);
        $this->feedback(['track' => 'sa', 'comment' => null, 'reactions' => $this->reactions()]);
        $this->comment('peak', ['body' => 'Felt good']);

        $this->travelTo('2026-12-20 09:00:00');
        $this->runMigration();
        $afterFirst = DB::table('prism_program_comments')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

        $this->travelTo('2026-12-21 09:00:00');
        $this->runMigration();

        $this->assertCount(2, $afterFirst);
        $this->assertSame($afterFirst, DB::table('prism_program_comments')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
    }

    public function test_a_summary_stored_with_its_keys_in_another_order_is_not_rewritten(): void
    {
        $this->feedback(['comment' => 'Felt good', 'reactions' => $this->reactions(), 'context' => $this->context()]);
        $this->comment('peak', ['body' => 'Felt good']);
        DB::table('prism_program_comments')->update(['summary' => json_encode([
            'personalized' => [['to' => 'Box Squat', 'from' => 'Back Squat']],
            'reactions' => [['reaction' => 'up', 'name' => 'Box Squat'], ['reaction' => 'down', 'name' => 'Burpees']],
        ])]);
        $before = (array) DB::table('prism_program_comments')->sole();

        $this->travelTo('2026-12-20 09:00:00');
        $this->runMigration();

        $this->assertSame($before, (array) DB::table('prism_program_comments')->sole());
    }

    public function test_run_in_file_order_after_the_181_fill_every_qualifying_row_ends_with_its_summary(): void
    {
        $this->feedback(['comment' => 'Felt good', 'reactions' => $this->reactions(), 'context' => $this->context()]);
        $this->feedback(['track' => 'sa', 'comment' => null, 'reactions' => $this->reactions(), 'context' => $this->context()]);

        $this->runMigration(self::EARLIER_MIGRATION);
        $this->runMigration();

        $comments = PrismProgramComment::orderBy('id')->get();
        $this->assertCount(2, $comments);
        $this->assertSame(['Felt good', ''], $comments->pluck('body')->all());
        $this->assertSame([self::SUMMARY, self::SUMMARY], $comments->pluck('summary')->all());
    }

    public function test_it_makes_the_same_uuid_and_summary_a_feedback_send_would(): void
    {
        $this->feedback(['comment' => null, 'reactions' => $this->reactions(), 'context' => $this->context()]);

        $this->runMigration();

        $expected = Uuid::uuid5(config('athlete_feedback.comment_uuid_namespace'), 'athlete-feedback:'.self::DEVICE_ID.':2026-12-14:peak')->toString();
        $comment = PrismProgramComment::sole();
        $this->assertSame($expected, $comment->uuid);
        $this->assertSame(
            AthleteCommentSummary::fromFeedback($this->reactions(), $this->context()),
            $comment->summary,
        );
    }

    private function runMigration(string $file = self::MIGRATION): void
    {
        $migration = include database_path($file);
        $migration->up();
    }

    private function uuidFor(string $track): string
    {
        return Uuid::uuid5(self::NAMESPACE, 'athlete-feedback:'.self::DEVICE_ID.":2026-12-14:{$track}")->toString();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function reactions(): array
    {
        return [
            '10' => ['exerciseName' => ' Burpees ', 'originalName' => null, 'reaction' => 'down'],
            '2' => ['exerciseName' => 'Box Squat', 'originalName' => 'Back Squat', 'reaction' => 'up'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function context(): array
    {
        return ['movements' => [
            ['slotIndex' => 10, 'name' => 'Burpees', 'personalized' => false],
            ['slotIndex' => 2, 'name' => 'Box Squat', 'personalized' => true, 'originalName' => 'Back Squat', 'tag' => 'knee', 'triggerRegion' => 'knee', 'note' => 'sore'],
            ['slotIndex' => 4, 'name' => 'Plank', 'personalized' => true, 'originalName' => null],
            ['slotIndex' => 5, 'name' => 'Row', 'personalized' => true, 'originalName' => ' Row '],
        ]];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function comment(string $track, array $overrides = []): PrismProgramComment
    {
        Carbon::setTestNow('2026-12-15 08:00:00');
        $comment = PrismProgramComment::create(array_merge([
            'gym_id' => 'the-cove',
            'program_uuid' => self::PROGRAM_UUID,
            'uuid' => $this->uuidFor($track),
            'workout_uuid' => self::WORKOUT_UUID,
            'body' => 'Felt good',
            'device_id' => self::DEVICE_ID,
            'source' => PrismProgramComment::SOURCE_ATHLETE,
        ], $overrides));
        Carbon::setTestNow();

        return $comment;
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
