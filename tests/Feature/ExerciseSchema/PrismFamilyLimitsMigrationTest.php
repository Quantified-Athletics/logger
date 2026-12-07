<?php

namespace Tests\Feature\ExerciseSchema;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #160 S3 (decision 3): gym families gain nullable `weekly_limit`, `program_limit` and `min_weeks_between`,
 * converted from `cap_count`/`cap_period`: a count with period `week` becomes `weekly_limit`, with `program`
 * `program_limit`; a count of 0 becomes no limit. `cap_count`/`cap_period` stay until S5 drops them.
 *
 * Each test rolls back S5's drop of `cap_count`/`cap_period` and then the migration, so the rows are
 * seeded as they are before it, with the query builder so no model plays a part.
 */
class PrismFamilyLimitsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_07_120000_add_limits_to_prism_exercise_families_table.php';

    private const CAP_COLUMNS_DROP = 'database/migrations/2026_12_07_140100_drop_cap_columns_from_prism_exercise_families_table.php';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('gyms')->insert(['id' => 'the-cove', 'name' => 'The Cove', 'created_at' => now(), 'updated_at' => now()]);
        $this->migration(self::CAP_COLUMNS_DROP)->down();
        $this->migration()->down();
    }

    private function migration(string $path = self::MIGRATION): Migration
    {
        return require base_path($path);
    }

    private function family(string $familyId, ?int $count, ?string $period, ?string $deletedAt = null): void
    {
        DB::table('prism_exercise_families')->insert([
            'gym_id' => 'the-cove',
            'family_id' => $familyId,
            'name' => ucfirst($familyId),
            'cap_count' => $count,
            'cap_period' => $period,
            'device_id' => 'dev-1',
            'deleted_at' => $deletedAt,
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ]);
    }

    /**
     * @return array{weekly_limit: mixed, program_limit: mixed, min_weeks_between: mixed, updated_at: mixed}
     */
    private function limitsOf(string $familyId): array
    {
        $row = DB::table('prism_exercise_families')->where('family_id', $familyId)->sole();

        return [
            'weekly_limit' => $row->weekly_limit === null ? null : (int) $row->weekly_limit,
            'program_limit' => $row->program_limit === null ? null : (int) $row->program_limit,
            'min_weeks_between' => $row->min_weeks_between === null ? null : (int) $row->min_weeks_between,
            'updated_at' => $row->updated_at,
        ];
    }

    /**
     * @return array<string, array{0: ?int, 1: ?string, 2: ?int, 3: ?int}>
     */
    public static function conversions(): array
    {
        return [
            'count with period week' => [2, 'week', 2, null],
            'count with period program' => [5, 'program', null, 5],
            'count 0 week is no limit' => [0, 'week', null, null],
            'count 0 program is no limit' => [0, 'program', null, null],
            'no count is no limit' => [null, null, null, null],
            'a count above 99 is held at 99' => [250, 'week', 99, null],
        ];
    }

    #[Test]
    #[DataProvider('conversions')]
    public function each_family_row_converts_to_the_new_limits(?int $count, ?string $period, ?int $weekly, ?int $program): void
    {
        $this->family('jump_rope', $count, $period);

        $this->migration()->up();

        $this->assertSame([
            'weekly_limit' => $weekly,
            'program_limit' => $program,
            'min_weeks_between' => null,
            'updated_at' => '2026-11-01 08:00:00',
        ], $this->limitsOf('jump_rope'));
    }

    #[Test]
    public function a_tombstoned_family_converts_too_and_stays_tombstoned(): void
    {
        $this->family('burpees', 3, 'week', '2026-11-20 08:00:00');

        $this->migration()->up();

        $this->assertSame(3, $this->limitsOf('burpees')['weekly_limit']);
        $this->assertSame('2026-11-20 08:00:00', DB::table('prism_exercise_families')->where('family_id', 'burpees')->value('deleted_at'));
    }

    #[Test]
    public function the_old_columns_stay_until_they_retire(): void
    {
        $this->family('jump_rope', 2, 'week');

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumns('prism_exercise_families', ['weekly_limit', 'program_limit', 'min_weeks_between', 'cap_count', 'cap_period']));
        $this->assertSame(2, (int) DB::table('prism_exercise_families')->value('cap_count'));
    }

    #[Test]
    public function down_drops_the_new_columns(): void
    {
        $this->migration()->up();
        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('prism_exercise_families', 'weekly_limit'));
        $this->assertFalse(Schema::hasColumn('prism_exercise_families', 'program_limit'));
        $this->assertFalse(Schema::hasColumn('prism_exercise_families', 'min_weeks_between'));
        $this->assertTrue(Schema::hasColumn('prism_exercise_families', 'cap_count'));
    }
}
