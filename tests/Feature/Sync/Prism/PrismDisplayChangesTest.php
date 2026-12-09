<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\Exercise;
use App\Models\User;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismProgram;
use App\Sync\Models\PrismProgramCell;
use App\Sync\Models\PrismProgramComment;
use App\Sync\Models\PrismProgramDestination;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A gym display (a TV) reads a gym's programs, cells and Momence destinations without sign-in (#172, S3).
 */
class PrismDisplayChangesTest extends TestCase
{
    use RefreshDatabase;

    private const DESTINATION_KEYS = [
        'program_uuid', 'type', 'momence_track', 'momence_cycle_prefix', 'momence_bridge_prefix',
        'momence_bridge_weeks', 'deleted_at', 'updated_at',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 17:00:00');
        Gym::create(['id' => 'flagship', 'name' => 'Flagship', 'timezone' => 'America/Los_Angeles']);
        Gym::create(['id' => 'other-gym', 'name' => 'Other Gym', 'timezone' => 'Europe/Amsterdam']);
    }

    private function read(string $gym = 'flagship', ?string $since = null, string $device = 'tv-1'): TestResponse
    {
        $query = $since === null ? '' : '?since='.urlencode($since);

        return $this->withHeaders(['X-Device-Id' => $device])->getJson("/api/sync/prism/{$gym}/display/changes{$query}");
    }

    private function program(string $uuid, Carbon $updatedAt, string $gym = 'flagship', ?Carbon $archivedAt = null): PrismProgram
    {
        $program = PrismProgram::create([
            'gym_id' => $gym,
            'program_uuid' => $uuid,
            'name' => 'Strength Cycle',
            'week_count' => 4,
            'start_date' => '2026-12-07',
            'archived_at' => $archivedAt,
            'device_id' => 'dev-1',
        ]);
        PrismProgram::where('id', $program->id)->update(['updated_at' => $updatedAt]);

        return $program;
    }

    private function cell(string $cellId, Carbon $updatedAt): void
    {
        $cell = PrismProgramCell::create([
            'gym_id' => 'flagship',
            'program_uuid' => 'prog-1',
            'cell_id' => $cellId,
            'workout_uuid' => 'workout-1',
            'text' => 'Back squat 5x5',
            'device_id' => 'dev-1',
        ]);
        PrismProgramCell::where('id', $cell->id)->update(['updated_at' => $updatedAt]);
    }

    private function momenceDestination(Carbon $updatedAt): void
    {
        $user = User::factory()->create(['name' => 'Coach Linker']);
        $destination = PrismProgramDestination::create([
            'gym_id' => 'flagship',
            'program_uuid' => 'prog-1',
            'type' => PrismProgramDestination::TYPE_MOMENCE,
            'momence_track' => 'hyrox',
            'momence_cycle_prefix' => 'HYROX C1',
            'momence_bridge_prefix' => 'HYROX Bridge',
            'momence_bridge_weeks' => 1,
            'linked_by_user_id' => $user->id,
            'linked_at' => $updatedAt,
        ]);
        PrismProgramDestination::where('id', $destination->id)->update(['updated_at' => $updatedAt]);
    }

    private function sheetDestination(Carbon $updatedAt): void
    {
        $destination = PrismProgramDestination::create([
            'gym_id' => 'flagship',
            'program_uuid' => 'prog-1',
            'type' => 'google_sheets',
            'spreadsheet_id' => 'secret-sheet-id',
            'sheet_id' => 0,
            'title' => 'Peak sheet',
        ]);
        PrismProgramDestination::where('id', $destination->id)->update(['updated_at' => $updatedAt]);
    }

    private function comment(Carbon $updatedAt): PrismProgramComment
    {
        $comment = PrismProgramComment::create([
            'gym_id' => 'flagship',
            'program_uuid' => 'prog-1',
            'uuid' => 'comment-1',
            'workout_uuid' => 'workout-1',
            'body' => 'Coach-only note',
            'device_id' => 'dev-1',
        ]);
        PrismProgramComment::where('id', $comment->id)->update(['updated_at' => $updatedAt]);

        return $comment;
    }

    public function test_it_needs_no_sign_in_and_has_the_frozen_top_level_shape(): void
    {
        $t = Carbon::parse('2026-12-09 16:00:00');
        $this->program('prog-1', $t);

        $response = $this->read();

        $response->assertOk();
        $this->assertSame(['status', 'cursor', 'gym', 'programs', 'cells', 'destinations'], array_keys($response->json()));
        $this->assertSame('ok', $response->json('status'));
        $this->assertSame(['id' => 'flagship', 'timezone' => 'America/Los_Angeles'], $response->json('gym'));
        $this->assertSame($t->toIso8601String(), $response->json('cursor'));
    }

    public function test_the_gym_carries_its_own_time_zone(): void
    {
        $this->read('other-gym')->assertOk()->assertJsonPath('gym', ['id' => 'other-gym', 'timezone' => 'Europe/Amsterdam']);
    }

    public function test_an_unknown_gym_is_a_404(): void
    {
        $this->read('no-such-gym')->assertNotFound();
    }

    public function test_an_invalid_since_is_a_422_as_on_changes(): void
    {
        $this->read(since: 'not-a-date')->assertStatus(422)->assertJson(['status' => 'error']);
    }

    public function test_program_and_cell_rows_are_the_changes_rows(): void
    {
        $t = Carbon::parse('2026-12-09 16:00:00');
        $this->program('prog-1', $t, archivedAt: $t);
        $this->cell('c1', $t);

        $response = $this->read()->assertOk();

        $this->assertSame([[
            'program_uuid' => 'prog-1',
            'name' => 'Strength Cycle',
            'week_count' => 4,
            'start_date' => '2026-12-07',
            'archived_at' => $t->toIso8601String(),
            'tab_position' => null,
            'updated_at' => $t->toIso8601String(),
        ]], $response->json('programs'));
        $this->assertSame([[
            'program_uuid' => 'prog-1',
            'cell_id' => 'c1',
            'workout_uuid' => 'workout-1',
            'text' => 'Back squat 5x5',
            'deleted_at' => null,
            'updated_at' => $t->toIso8601String(),
        ]], $response->json('cells'));
    }

    public function test_destinations_are_momence_rows_narrowed_to_the_frozen_keys(): void
    {
        $t = Carbon::parse('2026-12-09 16:00:00');
        $this->momenceDestination($t);
        $this->sheetDestination($t);

        $destinations = $this->read()->assertOk()->json('destinations');

        $this->assertCount(1, $destinations);
        $this->assertSame(self::DESTINATION_KEYS, array_keys($destinations[0]));
        $this->assertSame([
            'program_uuid' => 'prog-1',
            'type' => 'momence',
            'momence_track' => 'hyrox',
            'momence_cycle_prefix' => 'HYROX C1',
            'momence_bridge_prefix' => 'HYROX Bridge',
            'momence_bridge_weeks' => 1,
            'deleted_at' => null,
            'updated_at' => $t->toIso8601String(),
        ], $destinations[0]);
    }

    public function test_nothing_outside_the_frozen_shape_leaks(): void
    {
        $t = Carbon::parse('2026-12-09 16:00:00');
        $this->program('prog-1', $t);
        $this->momenceDestination($t);
        $this->sheetDestination($t);
        $this->comment($t);
        Exercise::factory()->create(['gym_id' => 'flagship', 'canonical_name' => 'gym_move', 'name' => 'Gym Move']);

        $body = $this->read()->assertOk()->getContent();

        foreach (['secret-sheet-id', 'Peak sheet', 'Coach Linker', 'Coach-only note', 'gym_move', 'spreadsheet_id', 'linked_by', 'libraryVersion', 'comments', 'exercises', 'preferences', 'dismissals', 'exercise_families'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    public function test_a_comment_edit_after_the_cursor_does_not_move_it(): void
    {
        $t = Carbon::parse('2026-12-09 16:00:00');
        $this->program('prog-1', $t);
        $this->comment($t->copy()->addMinutes(30));

        $this->read()->assertOk()->assertJsonPath('cursor', $t->toIso8601String());
    }

    public function test_an_archive_after_since_comes_back(): void
    {
        $tBefore = Carbon::parse('2026-12-09 10:00:00');
        $tSince = Carbon::parse('2026-12-09 12:00:00');
        $tArchive = Carbon::parse('2026-12-09 14:00:00');
        $program = $this->program('prog-1', $tBefore);

        $this->assertSame([], $this->read(since: $tSince->toIso8601String())->json('programs'));

        PrismProgram::where('id', $program->id)->update(['archived_at' => $tArchive, 'updated_at' => $tArchive]);

        $response = $this->read(since: $tSince->toIso8601String())->assertOk();
        $this->assertCount(1, $response->json('programs'));
        $this->assertSame($tArchive->toIso8601String(), $response->json('programs.0.archived_at'));
        $this->assertSame($tArchive->toIso8601String(), $response->json('cursor'));
    }

    public function test_without_since_the_whole_gym_comes_back_and_no_other_gym(): void
    {
        $this->program('prog-1', Carbon::parse('2026-01-01 00:00:00'));
        $this->program('prog-2', Carbon::parse('2026-12-01 00:00:00'));
        $this->program('prog-x', Carbon::parse('2026-12-01 00:00:00'), 'other-gym');

        $uuids = array_column($this->read()->json('programs'), 'program_uuid');
        sort($uuids);

        $this->assertSame(['prog-1', 'prog-2'], $uuids);
    }

    public function test_a_token_is_neither_required_nor_used(): void
    {
        $this->program('prog-1', Carbon::parse('2026-12-09 16:00:00'));
        $anonymous = $this->read()->assertOk()->json();

        $this->withHeaders(['Authorization' => 'Bearer not-a-real-token'])->read()->assertOk()->assertExactJson($anonymous);
    }

    public function test_the_throttle_keys_by_device(): void
    {
        config(['rate_limits.prism_display.per_minute' => 2]);

        foreach (['tv-a', 'tv-b'] as $device) {
            for ($request = 0; $request < 2; $request++) {
                $this->read(device: $device)->assertOk();
            }
        }

        $this->read(device: 'tv-a')->assertStatus(429);
        $this->read(device: 'tv-c')->assertOk();
    }

    public function test_the_limiter_allows_ten_a_minute_and_three_hundred_an_hour(): void
    {
        $this->assertSame(['per_minute' => 10, 'per_hour' => 300], config('rate_limits.prism_display'));
    }

    public function test_the_route_takes_no_sign_in(): void
    {
        $route = collect(app('router')->getRoutes()->getRoutes())
            ->first(fn ($route): bool => $route->uri() === 'api/sync/prism/{gym}/display/changes' && in_array('GET', $route->methods(), true));

        $this->assertNotNull($route, 'Missing GET api/sync/prism/{gym}/display/changes');
        $middleware = $route->gatherMiddleware();
        $this->assertContains('device-id', $middleware);
        $this->assertContains('throttle:prism-display', $middleware);
        $this->assertNotContains('auth:sanctum', $middleware);
        $this->assertNotContains('log-sync-request', $middleware);
        foreach ($middleware as $entry) {
            $this->assertStringNotContainsString('EnsurePrismAccess', $entry);
        }
    }
}
