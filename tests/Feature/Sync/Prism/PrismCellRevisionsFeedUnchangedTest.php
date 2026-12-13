<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\User;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismCellRevision;
use App\Sync\Models\PrismProgram;
use App\Sync\Models\PrismProgramCell;
use App\Sync\Services\PrismFeedStream;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #174 S4: recording revisions moves nothing Prism or a display reads. No feed stream lists revisions, a
 * revision never moves a feed's rows or cursor, and the cells push answers exactly as before.
 */
class PrismCellRevisionsFeedUnchangedTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private const URL = '/api/sync/prism/the-cove/programs/prog-123/cells';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-12 18:00:00');
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'the-cove'), ['*']);

        PrismProgram::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-123',
            'name' => 'Strength Cycle',
            'week_count' => 4,
            'device_id' => 'dev-1',
        ]);
        PrismProgramCell::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-123',
            'cell_id' => 'w1d1',
            'text' => '10 Back Squat',
            'workout_uuid' => '11111111-2222-4333-8444-555555555555',
            'device_id' => 'dev-1',
        ]);
        PrismProgramCell::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-123',
            'cell_id' => 'w1d2',
            'text' => '5 Deadlift',
            'workout_uuid' => '22222222-2222-4333-8444-555555555555',
            'device_id' => 'dev-1',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function push(array $payload): TestResponse
    {
        return $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])->postJson(self::URL, $payload);
    }

    /**
     * A push that changes one day with a commit, removes another and adds a third.
     *
     * @return array<string, mixed>
     */
    private static function changingPush(): array
    {
        return [
            'cells' => [
                [
                    'cell_id' => 'w1d1',
                    'text' => '8 Back Squat',
                    'commit' => [
                        'id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b',
                        'at' => '2026-12-12T18:04:11.532Z',
                        'source' => 'editor',
                        'base' => '42e9ddb9d4d19fa1',
                    ],
                ],
                ['cell_id' => 'w1d3', 'text' => '3 Bench Press'],
            ],
            'removals' => [['cell_id' => 'w1d2']],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function changes(?string $since = null): array
    {
        $query = $since === null ? '' : '?since='.urlencode($since);

        return $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])
            ->getJson("/api/sync/prism/the-cove/changes{$query}")
            ->assertOk()
            ->json();
    }

    /**
     * @return array<string, mixed>
     */
    private function displayChanges(?string $since = null): array
    {
        $query = $since === null ? '' : '?since='.urlencode($since);

        return $this->getJson("/api/sync/prism/the-cove/display/changes{$query}")->assertOk()->json();
    }

    /**
     * A later revision of a day, as a future push or study tool might write it.
     */
    private function appendLaterRevision(): void
    {
        PrismCellRevision::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-123',
            'cell_id' => 'w1d1',
            'kind' => PrismCellRevision::KIND_UPSERT,
            'text' => 'later text',
            'fingerprint' => '0000000000000000',
        ]);
    }

    #[Test]
    public function no_feed_stream_lists_revisions(): void
    {
        $this->assertSame(
            ['programs', 'cells', 'exercises', 'preferences', 'dismissals', 'destinations', 'comments', 'exercise_families'],
            array_map(fn (PrismFeedStream $stream): string => $stream->value, PrismFeedStream::cases()),
        );

        Carbon::setTestNow('2026-12-12 18:05:00');
        $this->push(self::changingPush())->assertOk();
        $this->assertGreaterThan(0, PrismCellRevision::query()->count());

        $this->assertSame(
            ['status', 'cursor', 'programs', 'cells', 'exercises', 'preferences', 'dismissals', 'destinations',
                'comments', 'exercise_families', 'libraryVersion', 'libraryMark'],
            array_keys($this->changes()),
        );
        $this->assertSame(
            ['status', 'cursor', 'gym', 'programs', 'cells', 'destinations'],
            array_keys($this->displayChanges()),
        );
    }

    #[Test]
    public function a_revision_moves_neither_the_changes_feed_nor_its_cursor(): void
    {
        Carbon::setTestNow('2026-12-12 18:05:00');
        $this->push(self::changingPush())->assertOk();

        Carbon::setTestNow('2026-12-12 18:10:00');
        $coldBefore = $this->changes();
        $sinceBefore = $this->changes('2026-12-12T18:01:00+00:00');

        Carbon::setTestNow('2026-12-12 18:20:00');
        $this->appendLaterRevision();

        Carbon::setTestNow('2026-12-12 18:10:00');
        $this->assertSame($coldBefore, $this->changes());
        $this->assertSame($sinceBefore, $this->changes('2026-12-12T18:01:00+00:00'));
        $this->assertSame('2026-12-12T18:05:00+00:00', Carbon::parse($coldBefore['cursor'])->toIso8601String());

        $cells = collect($coldBefore['cells'])->keyBy('cell_id');
        $this->assertSame(['w1d1', 'w1d2', 'w1d3'], $cells->keys()->sort()->values()->all());
        $this->assertSame('8 Back Squat', $cells['w1d1']['text']);
        $this->assertSame('', $cells['w1d2']['text']);
        $this->assertNotNull($cells['w1d2']['deleted_at']);
        $this->assertSame('3 Bench Press', $cells['w1d3']['text']);
    }

    #[Test]
    public function a_revision_moves_neither_the_display_feed_nor_its_cursor(): void
    {
        Carbon::setTestNow('2026-12-12 18:05:00');
        $this->push(self::changingPush())->assertOk();

        Carbon::setTestNow('2026-12-12 18:10:00');
        $before = $this->displayChanges();
        $since = $this->displayChanges('2026-12-12T18:01:00+00:00');

        Carbon::setTestNow('2026-12-12 18:20:00');
        $this->appendLaterRevision();

        Carbon::setTestNow('2026-12-12 18:10:00');
        $this->assertSame($before, $this->displayChanges());
        $this->assertSame($since, $this->displayChanges('2026-12-12T18:01:00+00:00'));
    }

    #[Test]
    public function the_cells_push_response_is_unchanged_when_revisions_are_recorded(): void
    {
        Carbon::setTestNow('2026-12-12 18:05:00');
        $response = $this->push(self::changingPush())->assertOk();

        $this->assertSame(['status', 'updated_at'], array_keys($response->json()));
        $response->assertExactJson(['status' => 'ok', 'updated_at' => '2026-12-12T18:05:00+00:00']);
        $this->assertSame(
            ['baseline', 'upsert', 'upsert', 'baseline', 'removal'],
            PrismCellRevision::query()->orderBy('id')->pluck('kind')->all(),
        );
    }

    #[Test]
    public function the_cells_push_response_is_unchanged_when_nothing_is_recorded(): void
    {
        Carbon::setTestNow('2026-12-12 18:05:00');
        $this->push(['cells' => [['cell_id' => 'w1d1', 'text' => '10 Back Squat']], 'removals' => []])
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'updated_at' => '2026-12-12T18:05:00+00:00']);

        $this->assertSame(0, PrismCellRevision::query()->count());
    }
}
