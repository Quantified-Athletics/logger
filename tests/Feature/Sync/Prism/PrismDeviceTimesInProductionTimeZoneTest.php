<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\User;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismCellRevision;
use App\Sync\Models\PrismProgram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\Helpers\RunsInProductionTimeZone;
use Tests\TestCase;

/**
 * S3 (#176): a Prism commit's `at` and a program's `archived_at` are stored as the instant Prism sent, on
 * Logger's clock. These run in production's time zone (Los Angeles), one case per daylight saving offset.
 */
class PrismDeviceTimesInProductionTimeZoneTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess, RunsInProductionTimeZone;

    private const CELLS_URL = '/api/sync/prism/the-cove/programs/prog-123/cells';

    private const PROGRAM_URL = '/api/sync/prism/the-cove/programs/prog-123';

    protected function setUp(): void
    {
        parent::setUp();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'the-cove'), ['*']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function commitTimes(): array
    {
        return [
            'December (-08:00)' => ['2026-12-12T18:04:11.532Z', '2026-12-12 10:04:11.532000'],
            'July (-07:00)' => ['2026-07-12T18:04:11.532Z', '2026-07-12 11:04:11.532000'],
        ];
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function archiveTimes(): array
    {
        return [
            'December (-08:00)' => ['2026-12-12T18:00:00.000Z', '2026-12-12T10:00:00-08:00', '2026-12-12 10:00:00'],
            'July (-07:00)' => ['2026-07-12T18:00:00.000Z', '2026-07-12T11:00:00-07:00', '2026-07-12 11:00:00'],
        ];
    }

    private function pushProgram(array $payload): TestResponse
    {
        return $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])->postJson(self::PROGRAM_URL, $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function feedProgram(): array
    {
        $programs = $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])
            ->getJson('/api/sync/prism/the-cove/changes')
            ->assertOk()
            ->json('programs');
        $this->assertCount(1, $programs);

        return $programs[0];
    }

    #[Test]
    #[DataProvider('commitTimes')]
    public function a_commit_time_is_stored_as_the_instant_prism_sent(string $sentAt, string $storedDigits): void
    {
        $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])->postJson(self::CELLS_URL, [
            'cells' => [[
                'cell_id' => 'w2d1',
                'text' => '8 Back Squat',
                'commit' => [
                    'id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b',
                    'at' => $sentAt,
                    'source' => 'editor',
                    'base' => '42e9ddb9d4d19fa1',
                ],
            ]],
            'removals' => [],
        ])->assertOk();

        $revision = PrismCellRevision::query()->where('kind', 'upsert')->sole();
        $this->assertSame($sentAt, $revision->committed_at->utc()->format('Y-m-d\TH:i:s.v\Z'));
        $this->assertSame($storedDigits, $revision->getRawOriginal('committed_at'));
    }

    #[Test]
    #[DataProvider('archiveTimes')]
    public function an_archive_time_is_served_as_the_instant_prism_sent(string $sentAt, string $served, string $storedDigits): void
    {
        $this->pushProgram(['name' => 'Spring Block', 'week_count' => 6, 'archived_at' => $sentAt])->assertOk();

        $this->assertSame($served, $this->feedProgram()['archived_at']);
        $this->assertSame($storedDigits, substr((string) PrismProgram::sole()->getRawOriginal('archived_at'), 0, 19));
    }

    #[Test]
    #[DataProvider('archiveTimes')]
    public function an_archive_time_sent_as_an_update_is_served_as_the_instant_prism_sent(string $sentAt, string $served): void
    {
        $this->pushProgram(['name' => 'Spring Block', 'week_count' => 6])->assertOk();
        $this->pushProgram(['archived_at' => $sentAt])->assertOk();

        $this->assertSame($served, $this->feedProgram()['archived_at']);
    }

    #[Test]
    public function a_null_archive_time_unarchives_as_today(): void
    {
        $this->pushProgram(['name' => 'Spring Block', 'week_count' => 6, 'archived_at' => '2026-12-12T18:00:00.000Z'])->assertOk();
        $this->pushProgram(['archived_at' => null])->assertOk();

        $this->assertNull(PrismProgram::sole()->archived_at);
        $this->assertNull($this->feedProgram()['archived_at']);
    }
}
