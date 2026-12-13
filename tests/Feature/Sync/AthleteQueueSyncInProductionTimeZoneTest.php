<?php

namespace Tests\Feature\Sync;

use App\Models\User;
use App\Sync\Models\AthleteQueueItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\RunsInProductionTimeZone;
use Tests\TestCase;

/**
 * S2 (#176): My Plan's last-write-wins compares a device's `updatedAt` with what Logger stored, on Logger's
 * clock. These run in production's time zone (Los Angeles), one case per daylight saving offset.
 */
class AthleteQueueSyncInProductionTimeZoneTest extends TestCase
{
    use RefreshDatabase;
    use RunsInProductionTimeZone;

    private User $athlete;

    protected function setUp(): void
    {
        parent::setUp();

        $this->athlete = User::factory()->create();
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function editsOneMinuteApart(): array
    {
        return [
            'December (-08:00)' => ['2026-12-12T18:00:00.000Z', '2026-12-12T18:01:00.000Z', '2026-12-12T18:30:00Z', '2026-12-12 10:01:00.000000'],
            'July (-07:00)' => ['2026-07-12T18:00:00.000Z', '2026-07-12T18:01:00.000Z', '2026-07-12T18:30:00Z', '2026-07-12 11:01:00.000000'],
        ];
    }

    private function push(array $items, array $deletedIds = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $this->athlete->createToken('test')->plainTextToken;

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/sync/queue/sync', ['items' => $items, 'deletedIds' => $deletedIds]);
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $updatedAt, string $title): array
    {
        return [
            'id' => 'q-1',
            'updatedAt' => $updatedAt,
            'source' => 'custom',
            'blocks' => [['type' => 'strength', 'exercises' => [['name' => 'Back Squat', 'sets' => 5]]]],
            'meta' => ['title' => $title],
        ];
    }

    private function stored(): AthleteQueueItem
    {
        return AthleteQueueItem::query()->where('user_id', $this->athlete->id)->where('item_id', 'q-1')->firstOrFail();
    }

    private function storedTitle(): string
    {
        return json_decode($this->stored()->item, true)['meta']['title'];
    }

    #[Test]
    #[DataProvider('editsOneMinuteApart')]
    public function an_edit_a_minute_later_is_stored(string $first, string $edit, string $now, string $editDigits): void
    {
        Carbon::setTestNow($now);

        $this->push([$this->item($first, 'Saved')])->assertOk()->assertExactJson(['ok' => true, 'stored' => 1, 'skipped_coach' => 0]);
        $this->push([$this->item($edit, 'Edited')])->assertOk()->assertExactJson(['ok' => true, 'stored' => 1, 'skipped_coach' => 0]);

        $stored = $this->stored();
        $this->assertSame('Edited', $this->storedTitle());
        $this->assertSame(Carbon::parse($edit)->getTimestampMs(), $stored->item_updated_at->getTimestampMs());
        $this->assertSame($editDigits, $stored->getRawOriginal('item_updated_at'));
    }

    #[Test]
    #[DataProvider('editsOneMinuteApart')]
    public function an_older_edit_is_still_refused(string $first, string $edit, string $now): void
    {
        Carbon::setTestNow($now);

        $this->push([$this->item($edit, 'Newer')])->assertOk();
        $this->push([$this->item($first, 'Older')])->assertOk()->assertJsonPath('stored', 0);

        $this->assertSame('Newer', $this->storedTitle());
        $this->assertSame(Carbon::parse($edit)->getTimestampMs(), $this->stored()->item_updated_at->getTimestampMs());
    }

    #[Test]
    #[DataProvider('editsOneMinuteApart')]
    public function a_tombstone_is_lifted_only_by_a_newer_edit(string $first, string $edit, string $now): void
    {
        Carbon::setTestNow($now);

        $this->push([$this->item($first, 'Original')])->assertOk();
        $this->push([], ['q-1'])->assertOk();

        $this->push([$this->item($edit, 'Edited before the delete')])->assertOk()->assertJsonPath('stored', 0);
        $this->assertNotNull($this->stored()->deleted_at);

        $afterDelete = Carbon::parse($now)->addMillisecond()->utc()->format('Y-m-d\TH:i:s.v\Z');
        $this->push([$this->item($afterDelete, 'Revived')])->assertOk()->assertJsonPath('stored', 1);

        $this->assertNull($this->stored()->deleted_at);
        $this->assertSame('Revived', $this->storedTitle());
    }
}
