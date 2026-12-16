<?php

namespace Tests\Feature\Sync;

use App\Models\User;
use App\Sync\Models\AthleteFeedback;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismAthletePublication;
use App\Sync\Models\PrismProgramCell;
use App\Sync\Models\PrismProgramComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Ramsey\Uuid\Uuid;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * Thumbs keep an athlete comment, and every athlete comment carries the summary of its feedback's thumbs and
 * that day's personalized swaps (#183 S2), through the real `POST /feedback` route.
 */
class AthleteCommentSummarySyncTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private const NAMESPACE = '0e3b37c0-59e5-4722-bb34-85cfa7c5b236';

    private const DEVICE_ID = '6f1c2b8e-3d4a-4e5f-9a1b-2c3d4e5f6a7b';

    private const PROGRAM_UUID = 'b7e2c1d0-5a4f-4e3d-9c2b-1a0f9e8d7c6b';

    private const WORKOUT_UUID = '3c9d8e7f-6a5b-4c3d-8e2f-1a0b9c8d7e6f';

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

    public function test_thumbs_without_text_keep_a_comment_with_an_empty_body_and_the_summary(): void
    {
        $this->send($this->payload([
            'comment' => null,
            'reactions' => $this->reactions(['2' => ['Burpees', 'down'], '0' => ['Box Squat', 'up', 'Back Squat']]),
            'context' => $this->context(),
        ]))->assertOk()->assertExactJson(['status' => 'saved']);

        $comment = PrismProgramComment::sole();
        $this->assertSame($this->uuid(), $comment->uuid);
        $this->assertSame('', $comment->body);
        $this->assertSame(PrismProgramComment::SOURCE_ATHLETE, $comment->source);
        $this->assertFalse($comment->trashed());
        $this->assertSame([
            'reactions' => [
                ['name' => 'Box Squat', 'reaction' => 'up'],
                ['name' => 'Burpees', 'reaction' => 'down'],
            ],
            'personalized' => [['from' => 'Back Squat', 'to' => 'Box Squat']],
        ], $comment->summary);
    }

    public function test_text_with_swaps_and_no_thumbs_carries_the_swaps_only(): void
    {
        $this->send($this->payload(['context' => $this->context()]))->assertOk();

        $comment = PrismProgramComment::sole();
        $this->assertSame('Felt strong today', $comment->body);
        $this->assertSame([
            'reactions' => [],
            'personalized' => [['from' => 'Back Squat', 'to' => 'Box Squat']],
        ], $comment->summary);
    }

    public function test_text_alone_carries_no_summary(): void
    {
        $this->send($this->payload())->assertOk();

        $this->assertNull(PrismProgramComment::sole()->summary);
    }

    public function test_the_summary_holds_nothing_about_the_athletes_body(): void
    {
        $this->send($this->payload(['context' => $this->context()]))->assertOk();

        $stored = json_encode(PrismProgramComment::sole()->summary);
        foreach (['knee', 'pain', 'moderate', 'rule-7', 'Go easy', 'joint'] as $private) {
            $this->assertStringNotContainsString($private, $stored);
        }
    }

    public function test_a_swap_without_text_or_thumbs_makes_no_comment(): void
    {
        $this->send($this->payload(['comment' => null, 'context' => $this->context()]))->assertOk();

        $this->assertSame(0, PrismProgramComment::withTrashed()->count());
    }

    public function test_a_swap_without_text_or_thumbs_removes_an_earlier_comment(): void
    {
        $this->send($this->payload(['reactions' => $this->reactions(['0' => ['Box Squat', 'up']])]))->assertOk();

        $this->send($this->payload(['comment' => '  ', 'context' => $this->context()]))->assertOk();

        $comment = PrismProgramComment::withTrashed()->sole();
        $this->assertTrue($comment->trashed());
        $this->assertNull($comment->removed_by_user_id);
    }

    public function test_clearing_everything_soft_deletes_a_thumbs_only_comment(): void
    {
        $this->send($this->payload(['comment' => null, 'reactions' => $this->reactions(['0' => ['Box Squat', 'up']])]))
            ->assertOk();

        $this->send(['date' => '2026-12-14', 'track' => 'peak'])->assertOk()->assertExactJson(['status' => 'deleted']);

        $comment = PrismProgramComment::withTrashed()->sole();
        $this->assertTrue($comment->trashed());
        $this->assertNull($comment->removed_by_user_id);
    }

    public function test_a_re_send_that_only_changes_a_thumb_updates_the_summary_and_moves_updated_at(): void
    {
        $this->travelTo(now()->subHour());
        $this->send($this->payload(['comment' => null, 'reactions' => $this->reactions(['0' => ['Box Squat', 'up']])]))
            ->assertOk();
        $before = PrismProgramComment::sole()->updated_at;
        $this->travelBack();

        $this->send($this->payload(['comment' => null, 'reactions' => $this->reactions(['0' => ['Box Squat', 'down']])]))
            ->assertOk();

        $comment = PrismProgramComment::sole();
        $this->assertSame([['name' => 'Box Squat', 'reaction' => 'down']], $comment->summary['reactions']);
        $this->assertSame('', $comment->body);
        $this->assertTrue($comment->updated_at->greaterThan($before));
    }

    public function test_a_re_send_with_the_same_summary_in_mysqls_key_order_leaves_the_comment_alone(): void
    {
        $this->travelTo(now()->subHour());
        $this->send($this->payload(['context' => $this->context()]))->assertOk();
        PrismProgramComment::query()->toBase()->update([
            'summary' => '{"reactions": [], "personalized": [{"to": "Box Squat", "from": "Back Squat"}]}',
        ]);
        $before = PrismProgramComment::sole()->updated_at;
        $this->travelBack();

        $this->send($this->payload(['context' => $this->context()]))->assertOk();

        $this->assertEquals($before, PrismProgramComment::sole()->updated_at);
    }

    public function test_a_coach_removed_comment_stays_removed_and_unchanged_after_a_thumbs_send(): void
    {
        $this->send($this->payload())->assertOk();
        $editor = $this->asPrismProgrammer(User::factory()->create(), 'the-cove');
        Sanctum::actingAs($editor, ['*']);
        $this->withHeaders(['X-Device-Id' => 'coach-device'])
            ->postJson('/api/sync/prism/the-cove/programs/'.self::PROGRAM_UUID.'/comments', ['removals' => [['uuid' => $this->uuid()]]])
            ->assertOk();
        $this->app['auth']->forgetGuards();
        $removed = PrismProgramComment::withTrashed()->sole();

        $this->send($this->payload([
            'comment' => null,
            'reactions' => $this->reactions(['0' => ['Box Squat', 'down']]),
            'context' => $this->context(),
        ]))->assertOk();

        $comment = PrismProgramComment::withTrashed()->sole();
        $this->assertTrue($comment->trashed());
        $this->assertSame($editor->id, $comment->removed_by_user_id);
        $this->assertSame('Felt strong today', $comment->body);
        $this->assertNull($comment->summary);
        $this->assertEquals($removed->deleted_at, $comment->deleted_at);
        $this->assertEquals($removed->updated_at, $comment->updated_at);
        $this->assertSame(1, AthleteFeedback::count());
    }

    private function uuid(): string
    {
        return Uuid::uuid5(self::NAMESPACE, 'athlete-feedback:'.self::DEVICE_ID.':2026-12-14:peak')->toString();
    }

    /**
     * @param  array<string, array{0: string, 1: string, 2?: string}>  $bySlot
     * @return object A JSON object keyed by slot index, never a list.
     */
    private function reactions(array $bySlot): object
    {
        return (object) array_map(fn (array $entry): array => [
            'exerciseName' => $entry[0],
            'originalName' => $entry[2] ?? null,
            'reaction' => $entry[1],
        ], $bySlot);
    }

    /**
     * Slot 0 swapped Back Squat for Box Squat because of the knee; slot 1 is plain; slot 2 an added accessory.
     *
     * @return array<string, mixed>
     */
    private function context(): array
    {
        return ['movements' => [
            ['slotIndex' => 1, 'exerciseId' => 'burpee', 'name' => 'Burpees', 'reps' => 10, 'sets' => 3, 'modifier' => null, 'personalized' => false],
            [
                'slotIndex' => 0, 'exerciseId' => 'box-squat', 'name' => 'Box Squat', 'reps' => 5, 'sets' => 5, 'modifier' => null,
                'personalized' => true, 'originalName' => 'Back Squat', 'tag' => 'joint', 'ruleId' => 'rule-7',
                'triggerRegion' => 'knee', 'triggerStatus' => 'pain', 'triggerIntensity' => 'moderate', 'note' => 'Go easy',
            ],
            ['slotIndex' => 2, 'exerciseId' => 'plank', 'name' => 'Plank', 'reps' => null, 'sets' => 2, 'modifier' => null, 'personalized' => true, 'originalName' => null],
        ]];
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
     */
    private function send(array $payload): TestResponse
    {
        return $this->withHeaders(['X-Device-Id' => self::DEVICE_ID])->postJson('/api/sync/feedback', $payload);
    }
}
