<?php

namespace Tests\Feature\PR;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\PersonalRecord;
use App\Models\User;
use App\Services\PR\PrNaturalKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * #120 S2: the database refuses a second live PR with the same natural key, speed included, through a
 * virtual generated column holding PrNaturalKey's SQL form and a unique index on it. Trashed rows are out of
 * the index. The migration refuses, creating nothing, while a live row has no slot or two live rows share a
 * key, and down() reverses it.
 */
class PrNaturalKeyUniqueIndexTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_01_190000_add_pr_natural_key_unique_index_to_personal_records_table.php';

    private const COLUMN = 'pr_natural_key';

    private const INDEX = 'personal_records_pr_natural_key_unique';

    private User $athlete;

    private Exercise $exercise;

    private LiftLog $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->athlete = User::factory()->create();
        $this->exercise = Exercise::factory()->create(['user_id' => null]);
        $this->log = LiftLog::factory()->create(['user_id' => $this->athlete->id, 'exercise_id' => $this->exercise->id]);
    }

    private function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function pr(array $overrides = []): int
    {
        return DB::table('personal_records')->insertGetId(array_merge([
            'user_id' => $this->athlete->id,
            'exercise_id' => $this->exercise->id,
            'lift_log_id' => $this->log->id,
            'pr_type' => 'rep_specific',
            'rep_count' => 5,
            'weight' => 100,
            'pr_slot' => 'reps=5',
            'unit' => 'lbs',
            'value' => 100,
            'achieved_at' => '2026-11-20 09:00:00',
            'created_at' => '2026-11-20 09:00:00',
            'updated_at' => '2026-11-20 09:00:00',
            'deleted_at' => null,
        ], $overrides));
    }

    /**
     * @return array<string, mixed>
     */
    private function speed(string $slot): array
    {
        return ['pr_type' => 'speed', 'rep_count' => null, 'weight' => 220, 'pr_slot' => $slot];
    }

    private function assertIndexed(): void
    {
        $this->assertTrue(Schema::hasColumn('personal_records', self::COLUMN));
        $this->assertContains(self::INDEX, array_column(Schema::getIndexes('personal_records'), 'name'));
    }

    private function assertNotIndexed(): void
    {
        $this->assertFalse(Schema::hasColumn('personal_records', self::COLUMN));
        $this->assertNotContains(self::INDEX, array_column(Schema::getIndexes('personal_records'), 'name'));
    }

    private function assertRefused(string $expectedCount, string $expectedCommand): void
    {
        try {
            $this->migration()->up();
            $this->fail('The migration ran over rows it should refuse.');
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString($expectedCount, $refusal->getMessage());
            $this->assertStringContainsString($expectedCommand, $refusal->getMessage());
        }

        $this->assertNotIndexed();
    }

    #[Test]
    public function the_column_holds_the_sql_form_of_the_key(): void
    {
        $this->assertIndexed();

        $live = $this->pr();
        $trashed = $this->pr(['value' => 90, 'deleted_at' => '2026-11-21 09:00:00']);
        $withoutSlot = $this->pr(['pr_type' => 'one_rm', 'pr_slot' => null]);

        $this->assertSame(
            PrNaturalKey::forRow((array) DB::table('personal_records')->find($live)),
            DB::table('personal_records')->where('id', $live)->value(self::COLUMN),
        );
        $this->assertNull(DB::table('personal_records')->where('id', $trashed)->value(self::COLUMN));
        $this->assertNull(DB::table('personal_records')->where('id', $withoutSlot)->value(self::COLUMN));
    }

    #[Test]
    public function a_second_live_row_with_the_same_key_is_refused(): void
    {
        $this->pr();

        $this->expectException(QueryException::class);
        $this->pr(['value' => 110]);
    }

    #[Test]
    public function a_second_live_speed_row_with_the_same_key_is_refused(): void
    {
        $this->pr($this->speed('load=220;distance=40'));
        $this->pr($this->speed('load=220;distance=80'));

        $this->expectException(QueryException::class);
        $this->pr($this->speed('load=220;distance=40') + ['value' => 5.1]);
    }

    #[Test]
    public function restoring_a_trashed_duplicate_of_a_live_row_is_refused(): void
    {
        $this->pr($this->speed('load=220;distance=40'));
        $trashed = $this->pr($this->speed('load=220;distance=40') + ['deleted_at' => '2026-11-21 09:00:00']);

        $this->expectException(QueryException::class);
        PersonalRecord::onlyTrashed()->whereKey($trashed)->restore();
    }

    #[Test]
    public function trashed_duplicates_are_allowed(): void
    {
        $this->pr($this->speed('load=220;distance=40'));
        $this->pr($this->speed('load=220;distance=40') + ['deleted_at' => '2026-11-21 09:00:00']);
        $this->pr($this->speed('load=220;distance=40') + ['deleted_at' => '2026-11-22 09:00:00']);

        $this->assertSame(3, PersonalRecord::withTrashed()->count());
    }

    #[Test]
    public function live_rows_without_a_slot_are_out_of_the_index(): void
    {
        $this->pr(['pr_slot' => null]);
        $this->pr(['pr_slot' => null]);

        $this->assertSame(2, PersonalRecord::query()->count());
    }

    #[Test]
    public function the_column_never_reaches_a_serialized_pr(): void
    {
        $id = $this->pr();

        $this->assertArrayNotHasKey(self::COLUMN, PersonalRecord::query()->findOrFail($id)->toArray());
    }

    #[Test]
    public function down_drops_the_index_and_the_column_and_up_puts_them_back(): void
    {
        $this->pr();

        $this->migration()->down();
        $this->assertNotIndexed();
        $this->pr(['value' => 110, 'deleted_at' => '2026-11-21 09:00:00']);

        $this->migration()->up();
        $this->assertIndexed();
        $this->assertSame(2, PersonalRecord::withTrashed()->count());
    }

    #[Test]
    public function the_migration_refuses_over_two_live_rows_sharing_a_key(): void
    {
        $this->migration()->down();
        $this->pr();
        $this->pr(['value' => 110]);
        $this->pr($this->speed('load=220;distance=40'));
        $this->pr($this->speed('load=220;distance=40') + ['value' => 5.1]);
        $this->pr($this->speed('load=220;distance=80'));

        $this->assertRefused('2 natural key(s)', 'prs:fold-duplicate-prs');
    }

    #[Test]
    public function the_migration_refuses_over_a_live_row_without_a_slot(): void
    {
        $this->migration()->down();
        $this->pr();
        $this->pr(['pr_type' => 'one_rm', 'pr_slot' => null]);

        $this->assertRefused('1 live PR row(s)', 'prs:fill-slots --rebuild');
    }

    #[Test]
    public function the_migration_ignores_trashed_duplicates_and_trashed_rows_without_a_slot(): void
    {
        $this->migration()->down();
        $this->pr($this->speed('load=220;distance=40'));
        $this->pr($this->speed('load=220;distance=40') + ['deleted_at' => '2026-11-21 09:00:00']);
        $this->pr(['pr_slot' => null, 'deleted_at' => '2026-11-21 09:00:00']);

        $this->migration()->up();

        $this->assertIndexed();
    }
}
