<?php

namespace Tests\Feature\Sync;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\User;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismProgram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\Helpers\RunsInProductionTimeZone;
use Tests\TestCase;

/**
 * S5 (#176): in production's time zone (Los Angeles), a cursor a feed returns, sent back as `since`, returns the
 * same rows as today, and the same instant written with `Z` returns them too. A synced lift log keeps its date.
 */
class FeedCursorsInProductionTimeZoneTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess, RunsInProductionTimeZone;

    private User $athlete;

    protected function setUp(): void
    {
        parent::setUp();

        $this->athlete = User::factory()->create();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
    }

    /**
     * The older and the newer row's `updated_at` on Logger's clock, and the newer one's instant written with `Z`.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function rowTimes(): array
    {
        return [
            'December (-08:00)' => ['2026-12-12 10:00:00', '2026-12-12 12:00:00', '2026-12-12T20:00:00Z'],
            'July (-07:00)' => ['2026-07-12 10:00:00', '2026-07-12 12:00:00', '2026-07-12T19:00:00Z'],
        ];
    }

    private function liftLog(string $updatedAt): LiftLog
    {
        $log = LiftLog::factory()->for($this->athlete)->for(Exercise::factory()->create())->create();
        LiftSet::factory()->for($log)->create(['unit' => 'lbs']);
        LiftLog::where('id', $log->id)->update(['updated_at' => Carbon::parse($updatedAt)]);

        return $log;
    }

    private function program(string $uuid, string $updatedAt): void
    {
        $program = PrismProgram::create([
            'gym_id' => 'the-cove',
            'program_uuid' => $uuid,
            'name' => 'Strength Cycle',
            'week_count' => 4,
            'device_id' => 'dev-1',
        ]);
        PrismProgram::where('id', $program->id)->update(['updated_at' => Carbon::parse($updatedAt)]);
    }

    private function read(string $url, ?string $since): TestResponse
    {
        $query = $since === null ? '' : '?since='.urlencode($since);

        return $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])->getJson($url.$query)->assertOk();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function programUuids(array $rows): array
    {
        return array_column($rows, 'program_uuid');
    }

    #[Test]
    #[DataProvider('rowTimes')]
    public function the_changes_cursor_round_trips(string $older, string $newer, string $newerUtc): void
    {
        Sanctum::actingAs($this->athlete, ['*']);
        $this->liftLog($older);
        $newerLog = $this->liftLog($newer);

        $cursor = $this->read('/api/sync/changes', null)->json('cursor');
        $this->assertSame(Carbon::parse($newer)->toIso8601String(), $cursor);

        foreach ([$cursor, $newerUtc] as $since) {
            $response = $this->read('/api/sync/changes', $since);
            $this->assertSame([$newerLog->id], array_column($response->json('logs'), 'id'), "since={$since}");
            $this->assertSame($cursor, $response->json('cursor'), "since={$since}");
        }
    }

    #[Test]
    #[DataProvider('rowTimes')]
    public function the_prism_changes_cursor_round_trips(string $older, string $newer, string $newerUtc): void
    {
        Sanctum::actingAs($this->asPrismProgrammer($this->athlete, 'the-cove'), ['*']);
        $this->program('prog-older', $older);
        $this->program('prog-newer', $newer);

        $cursor = $this->read('/api/sync/prism/the-cove/changes', null)->json('cursor');
        $this->assertSame(Carbon::parse($newer)->toIso8601String(), $cursor);

        foreach ([$cursor, $newerUtc] as $since) {
            $response = $this->read('/api/sync/prism/the-cove/changes', $since);
            $this->assertSame(['prog-newer'], $this->programUuids($response->json('programs')), "since={$since}");
            $this->assertSame($cursor, $response->json('cursor'), "since={$since}");
        }
    }

    #[Test]
    #[DataProvider('rowTimes')]
    public function the_display_cursor_round_trips(string $older, string $newer, string $newerUtc): void
    {
        $this->program('prog-older', $older);
        $this->program('prog-newer', $newer);

        $cursor = $this->read('/api/sync/prism/the-cove/display/changes', null)->json('cursor');
        $this->assertSame(Carbon::parse($newer)->toIso8601String(), $cursor);

        foreach ([$cursor, $newerUtc] as $since) {
            $response = $this->read('/api/sync/prism/the-cove/display/changes', $since);
            $this->assertSame(['prog-newer'], $this->programUuids($response->json('programs')), "since={$since}");
            $this->assertSame($cursor, $response->json('cursor'), "since={$since}");
        }
    }

    #[Test]
    #[DataProvider('rowTimes')]
    public function a_cursor_after_every_row_is_sent_back_as_the_same_instant(string $older, string $newer): void
    {
        Sanctum::actingAs($this->athlete, ['*']);
        $this->liftLog($older);

        $later = Carbon::parse($newer);
        foreach ([$later->toIso8601String(), $later->copy()->utc()->format('Y-m-d\TH:i:s\Z')] as $since) {
            $response = $this->read('/api/sync/changes', $since);
            $this->assertSame([], $response->json('logs'), "since={$since}");
            $this->assertSame($later->toIso8601String(), $response->json('cursor'), "since={$since}");
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function logDates(): array
    {
        return [
            'December' => ['2026-12-12'],
            'July' => ['2026-07-12'],
        ];
    }

    #[Test]
    #[DataProvider('logDates')]
    public function a_synced_lift_log_is_stored_at_noon_of_its_date(string $date): void
    {
        Sanctum::actingAs($this->athlete, ['*']);

        $logId = $this->postJson('/api/sync/logs', [
            'exercise_name' => 'Bench Press',
            'date' => $date,
            'log_type' => 'barbell',
            'weight_unit' => 'lbs',
            'sets' => [['weight' => 135, 'reps' => 8]],
            'idempotency_key' => 'key-'.$date,
        ])->assertOk()->json('log_id');

        $this->assertSame($date.' 12:00:00', LiftLog::findOrFail($logId)->getRawOriginal('logged_at'));
        $this->assertSame([$date], array_column($this->read('/api/sync/changes', null)->json('logs'), 'date'));
    }
}
