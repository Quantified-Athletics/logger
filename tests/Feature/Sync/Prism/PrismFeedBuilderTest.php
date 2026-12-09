<?php

namespace Tests\Feature\Sync\Prism;

use App\Sync\Models\Gym;
use App\Sync\Models\PrismProgram;
use App\Sync\Models\PrismProgramCell;
use App\Sync\Models\PrismProgramComment;
use App\Sync\Models\PrismProgramDestination;
use App\Sync\Services\PrismFeedBuilder;
use App\Sync\Services\PrismFeedStream;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PrismFeedBuilderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
    }

    /**
     * The streams the display endpoint asks for.
     *
     * @return list<PrismFeedStream>
     */
    private function displayStreams(): array
    {
        return [PrismFeedStream::Programs, PrismFeedStream::Cells, PrismFeedStream::Destinations];
    }

    private function builder(): PrismFeedBuilder
    {
        return $this->app->make(PrismFeedBuilder::class);
    }

    private function program(string $uuid, Carbon $updatedAt): PrismProgram
    {
        $program = PrismProgram::create([
            'gym_id' => 'the-cove',
            'program_uuid' => $uuid,
            'name' => 'Strength Cycle',
            'week_count' => 4,
            'device_id' => 'dev-1',
        ]);
        PrismProgram::where('id', $program->id)->update(['updated_at' => $updatedAt]);

        return $program;
    }

    private function comment(Carbon $updatedAt, ?Carbon $deletedAt = null): void
    {
        $comment = PrismProgramComment::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-1',
            'uuid' => 'comment-1',
            'workout_uuid' => 'workout-1',
            'body' => 'Go heavy',
            'device_id' => 'dev-1',
        ]);
        PrismProgramComment::where('id', $comment->id)->update([
            'updated_at' => $updatedAt,
            'deleted_at' => $deletedAt,
        ]);
    }

    private function destination(Carbon $updatedAt, ?Carbon $deletedAt = null): void
    {
        $destination = PrismProgramDestination::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-1',
            'type' => 'google_sheets',
            'spreadsheet_id' => 'sheet-1',
            'sheet_id' => 0,
        ]);
        PrismProgramDestination::where('id', $destination->id)->update([
            'updated_at' => $updatedAt,
            'deleted_at' => $deletedAt,
        ]);
    }

    public function test_sections_are_only_the_requested_streams_in_the_requested_order(): void
    {
        $feed = $this->builder()->build('the-cove', null, [
            PrismFeedStream::Destinations,
            PrismFeedStream::Programs,
        ]);

        $this->assertSame(['destinations', 'programs'], array_keys($feed['sections']));
    }

    public function test_every_stream_gives_the_changes_sections_in_order(): void
    {
        $feed = $this->builder()->build('the-cove', null, PrismFeedStream::cases());

        $this->assertSame(
            ['programs', 'cells', 'exercises', 'preferences', 'dismissals', 'destinations', 'comments', 'exercise_families'],
            array_keys($feed['sections']),
        );
    }

    public function test_cursor_over_a_subset_ignores_a_newer_update_in_an_excluded_stream(): void
    {
        $t = Carbon::parse('2026-12-01 12:00:00');
        $this->program('prog-1', $t);
        $this->comment($t->copy()->addHour());

        $subset = $this->builder()->build('the-cove', null, $this->displayStreams());
        $all = $this->builder()->build('the-cove', null, PrismFeedStream::cases());

        $this->assertSame($t->toIso8601String(), $subset['cursor']);
        $this->assertSame($t->copy()->addHour()->toIso8601String(), $all['cursor']);
    }

    public function test_cursor_over_a_subset_ignores_a_newer_tombstone_in_an_excluded_stream(): void
    {
        $t = Carbon::parse('2026-12-01 12:00:00');
        $this->program('prog-1', $t);
        $this->destination($t->copy()->subDay(), $t->copy()->addHours(2));

        $subset = $this->builder()->build('the-cove', null, [PrismFeedStream::Programs, PrismFeedStream::Cells]);
        $withDestinations = $this->builder()->build('the-cove', null, $this->displayStreams());

        $this->assertSame($t->toIso8601String(), $subset['cursor']);
        $this->assertSame($t->copy()->addHours(2)->toIso8601String(), $withDestinations['cursor']);
    }

    public function test_cursor_counts_an_included_cell_tombstone(): void
    {
        $t = Carbon::parse('2026-12-01 12:00:00');
        $cell = PrismProgramCell::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-1',
            'cell_id' => 'w1d1',
            'text' => 'Squat',
            'device_id' => 'dev-1',
        ]);
        PrismProgramCell::where('id', $cell->id)->update([
            'updated_at' => $t,
            'deleted_at' => $t->copy()->addMinutes(5),
        ]);

        $feed = $this->builder()->build('the-cove', null, [PrismFeedStream::Cells]);

        $this->assertSame($t->copy()->addMinutes(5)->toIso8601String(), $feed['cursor']);
    }

    public function test_cursor_ignores_a_comment_tombstone_as_today(): void
    {
        $t = Carbon::parse('2026-12-01 12:00:00');
        $this->comment($t, $t->copy()->addHour());

        $feed = $this->builder()->build('the-cove', null, [PrismFeedStream::Comments]);

        $this->assertSame($t->toIso8601String(), $feed['cursor']);
    }

    public function test_cursor_is_now_when_the_included_streams_have_no_rows(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 17:00:00'));
        $this->comment(Carbon::parse('2026-12-01 12:00:00'));

        $feed = $this->builder()->build('the-cove', null, $this->displayStreams());

        $this->assertSame('2026-12-09T17:00:00+00:00', $feed['cursor']);
        $this->assertSame(['programs' => [], 'cells' => [], 'destinations' => []], $feed['sections']);
    }

    public function test_cursor_is_never_earlier_than_since(): void
    {
        $t = Carbon::parse('2026-12-01 12:00:00');
        $this->program('prog-1', $t);
        $since = $t->copy()->addDay();

        $feed = $this->builder()->build('the-cove', $since, $this->displayStreams());

        $this->assertSame($since->toIso8601String(), $feed['cursor']);
        $this->assertSame([], $feed['sections']['programs']);
    }

    public function test_since_filters_rows_by_updated_at(): void
    {
        $t = Carbon::parse('2026-12-01 12:00:00');
        $this->program('prog-old', $t->copy()->subDay());
        $this->program('prog-new', $t->copy()->addHour());

        $feed = $this->builder()->build('the-cove', $t, [PrismFeedStream::Programs]);

        $this->assertSame(['prog-new'], array_column($feed['sections']['programs'], 'program_uuid'));
        $this->assertSame($t->copy()->addHour()->toIso8601String(), $feed['cursor']);
    }
}
