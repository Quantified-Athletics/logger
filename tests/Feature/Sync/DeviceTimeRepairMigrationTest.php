<?php

namespace Tests\Feature\Sync;

use App\Models\User;
use App\Sync\DeviceTime;
use App\Sync\Models\Gym;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\RunsInProductionTimeZone;
use Tests\TestCase;

/**
 * S4 (#176): the device times stored before the fix are repaired. A My Plan row's `item_updated_at` is set
 * from its own JSON `updatedAt` read on Logger's clock; a Prism `committed_at` or `archived_at` is shifted
 * from UTC digits to Los Angeles digits. The rows are seeded with the query builder in the form the old code
 * wrote them. These run in production's time zone.
 */
class DeviceTimeRepairMigrationTest extends TestCase
{
    use RefreshDatabase;
    use RunsInProductionTimeZone;

    private const MIGRATION = 'database/migrations/2026_12_13_120000_repair_device_times_on_app_clock.php';

    private User $athlete;

    protected function setUp(): void
    {
        parent::setUp();

        $this->athlete = User::factory()->create();
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
    }

    private function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function instantsPerOffset(): array
    {
        return [
            'December (-08:00)' => ['2026-12-12T18:04:11.532Z', '2026-12-12 18:04:11.532000', '2026-12-12 10:04:11.532000'],
            'July (-07:00)' => ['2026-07-12T18:04:11.532Z', '2026-07-12 18:04:11.532000', '2026-07-12 11:04:11.532000'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function archiveTimesPerOffset(): array
    {
        return [
            'December (-08:00)' => ['2026-12-12 18:00:00', '2026-12-12 10:00:00'],
            'July (-07:00)' => ['2026-07-12 18:00:00', '2026-07-12 11:00:00'],
        ];
    }

    private function queueRow(string $itemId, string $updatedAt, string $storedDigits, ?string $deletedAt = null): int
    {
        return DB::table('athlete_queue_items')->insertGetId([
            'user_id' => $this->athlete->id,
            'item_id' => $itemId,
            'item' => json_encode(['id' => $itemId, 'updatedAt' => $updatedAt, 'source' => 'custom']),
            'item_updated_at' => $storedDigits,
            'deleted_at' => $deletedAt,
            'created_at' => '2026-12-01 08:00:00.000000',
            'updated_at' => '2026-12-01 08:00:00.000000',
        ]);
    }

    private function revisionRow(string $cellId, ?string $committedAt): int
    {
        return DB::table('prism_cell_revisions')->insertGetId([
            'gym_id' => 'flagship',
            'program_uuid' => 'program-1',
            'cell_id' => $cellId,
            'kind' => 'upsert',
            'text' => 'Back Squat 5x5',
            'fingerprint' => 'abc123',
            'commit_id' => $committedAt === null ? null : 'commit-'.$cellId,
            'committed_at' => $committedAt,
            'created_at' => '2026-12-01 08:00:00.000000',
        ]);
    }

    private function programRow(string $programUuid, ?string $archivedAt): int
    {
        return DB::table('prism_programs')->insertGetId([
            'gym_id' => 'flagship',
            'program_uuid' => $programUuid,
            'name' => 'Strength',
            'week_count' => 4,
            'archived_at' => $archivedAt,
            'created_at' => '2026-12-01 08:00:00.000000',
            'updated_at' => '2026-12-01 08:00:00.000000',
        ]);
    }

    private function column(string $table, int $id, string $column): ?string
    {
        return DB::table($table)->where('id', $id)->value($column);
    }

    #[Test]
    #[DataProvider('instantsPerOffset')]
    public function a_queue_row_takes_its_json_updated_at_on_the_app_clock(string $updatedAt, string $utcDigits, string $appDigits): void
    {
        $id = $this->queueRow('q-1', $updatedAt, $utcDigits);

        $this->migration()->up();

        $this->assertSame($appDigits, $this->column('athlete_queue_items', $id, 'item_updated_at'));
        $this->assertSame(DeviceTime::parse($updatedAt)->format('Y-m-d H:i:s.u'), $this->column('athlete_queue_items', $id, 'item_updated_at'));
        $this->assertSame('2026-12-01 08:00:00.000000', $this->column('athlete_queue_items', $id, 'updated_at'));
    }

    #[Test]
    #[DataProvider('instantsPerOffset')]
    public function a_queue_row_already_on_the_app_clock_is_left_unchanged(string $updatedAt, string $utcDigits, string $appDigits): void
    {
        $id = $this->queueRow('q-1', $updatedAt, $appDigits);

        $this->migration()->up();
        $this->assertSame($appDigits, $this->column('athlete_queue_items', $id, 'item_updated_at'));

        $this->migration()->up();
        $this->assertSame($appDigits, $this->column('athlete_queue_items', $id, 'item_updated_at'));
        $this->assertSame('2026-12-01 08:00:00.000000', $this->column('athlete_queue_items', $id, 'updated_at'));
    }

    #[Test]
    public function a_tombstone_keeps_its_deleted_at(): void
    {
        $id = $this->queueRow('q-1', '2026-12-12T18:04:11.532Z', '2026-12-12 18:04:11.532000', '2026-12-12 10:30:00.000000');

        $this->migration()->up();

        $this->assertSame('2026-12-12 10:04:11.532000', $this->column('athlete_queue_items', $id, 'item_updated_at'));
        $this->assertSame('2026-12-12 10:30:00.000000', $this->column('athlete_queue_items', $id, 'deleted_at'));
    }

    #[Test]
    public function a_queue_row_without_a_readable_updated_at_is_left_alone(): void
    {
        $id = DB::table('athlete_queue_items')->insertGetId([
            'user_id' => $this->athlete->id,
            'item_id' => 'q-odd',
            'item' => json_encode(['id' => 'q-odd', 'source' => 'custom']),
            'item_updated_at' => '2026-12-12 18:04:11.532000',
            'created_at' => '2026-12-01 08:00:00.000000',
            'updated_at' => '2026-12-01 08:00:00.000000',
        ]);

        $this->migration()->up();

        $this->assertSame('2026-12-12 18:04:11.532000', $this->column('athlete_queue_items', $id, 'item_updated_at'));
    }

    #[Test]
    #[DataProvider('instantsPerOffset')]
    public function rolling_back_restores_the_queue_rows_utc_digits(string $updatedAt, string $utcDigits): void
    {
        $id = $this->queueRow('q-1', $updatedAt, $utcDigits);

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame($utcDigits, $this->column('athlete_queue_items', $id, 'item_updated_at'));
    }

    #[Test]
    #[DataProvider('instantsPerOffset')]
    public function a_commit_time_shifts_to_the_app_clock_and_back(string $sent, string $utcDigits, string $appDigits): void
    {
        $id = $this->revisionRow('c1', $utcDigits);
        $baseline = $this->revisionRow('c2', null);

        $this->migration()->up();

        $this->assertSame($appDigits, $this->column('prism_cell_revisions', $id, 'committed_at'));
        $this->assertNull($this->column('prism_cell_revisions', $baseline, 'committed_at'));
        $this->assertSame('2026-12-01 08:00:00.000000', $this->column('prism_cell_revisions', $id, 'created_at'));

        $this->migration()->down();

        $this->assertSame($utcDigits, $this->column('prism_cell_revisions', $id, 'committed_at'));
        $this->assertNull($this->column('prism_cell_revisions', $baseline, 'committed_at'));
    }

    #[Test]
    #[DataProvider('archiveTimesPerOffset')]
    public function an_archive_time_shifts_to_the_app_clock_and_back(string $utcDigits, string $appDigits): void
    {
        $archived = $this->programRow('program-1', $utcDigits);
        $live = $this->programRow('program-2', null);

        $this->migration()->up();

        $this->assertSame($appDigits, $this->column('prism_programs', $archived, 'archived_at'));
        $this->assertNull($this->column('prism_programs', $live, 'archived_at'));
        $this->assertSame('2026-12-01 08:00:00.000000', $this->column('prism_programs', $archived, 'updated_at'));

        $this->migration()->down();

        $this->assertSame($utcDigits, $this->column('prism_programs', $archived, 'archived_at'));
        $this->assertNull($this->column('prism_programs', $live, 'archived_at'));
    }
}
