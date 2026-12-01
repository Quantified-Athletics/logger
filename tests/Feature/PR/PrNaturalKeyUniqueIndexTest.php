<?php

namespace Tests\Feature\PR;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use App\Services\PR\PrNaturalKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * #117: a virtual `pr_natural_key` column on `personal_records` holds the PR natural key (PrNaturalKey),
 * null on trashed rows and on speed rows, under a unique index. The database refuses a second live row with
 * the same key, except speed PRs. The migration refuses while live duplicates exist and creates nothing.
 */
class PrNaturalKeyUniqueIndexTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_01_180000_add_pr_natural_key_unique_index_to_personal_records.php';

    private const INDEX = 'personal_records_pr_natural_key_unique';

    private User $athlete;

    private Exercise $exercise;

    private LiftLog $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->athlete = User::factory()->create();
        $this->exercise = Exercise::factory()->create(['user_id' => null, 'log_type' => 'barbell']);
        $this->log = LiftLog::factory()->create(['user_id' => $this->athlete->id, 'exercise_id' => $this->exercise->id]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function prRow(array $overrides = []): array
    {
        return array_merge([
            'user_id' => $this->athlete->id,
            'exercise_id' => $this->exercise->id,
            'lift_log_id' => $this->log->id,
            'pr_type' => 'rep_specific',
            'rep_count' => 5,
            'weight' => 100,
            'value' => 100,
            'achieved_at' => '2026-11-20 09:00:00',
            'created_at' => '2026-11-20 09:00:00',
            'updated_at' => '2026-11-20 09:00:00',
            'deleted_at' => null,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function pr(array $overrides = []): int
    {
        return DB::table('personal_records')->insertGetId($this->prRow($overrides));
    }

    private function migration(): Migration
    {
        return include database_path(self::MIGRATION);
    }

    private function hasIndex(): bool
    {
        return collect(Schema::getIndexes('personal_records'))->contains(fn (array $index): bool => $index['name'] === self::INDEX);
    }

    #[Test]
    public function a_second_live_row_with_the_same_key_is_refused(): void
    {
        $this->pr();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->pr(['value' => 110]);
    }

    #[Test]
    public function a_second_live_row_keyed_on_weight_is_refused(): void
    {
        $this->pr(['pr_type' => 'density', 'rep_count' => null, 'weight' => 100]);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->pr(['pr_type' => 'density', 'rep_count' => null, 'weight' => '100.00', 'value' => 9]);
    }

    #[Test]
    public function a_trashed_duplicate_is_allowed(): void
    {
        $this->pr();
        $this->pr(['deleted_at' => '2026-11-21 09:00:00']);
        $this->pr(['deleted_at' => '2026-11-22 09:00:00']);

        $this->assertSame(3, DB::table('personal_records')->count());
    }

    #[Test]
    public function two_speed_rows_with_the_same_key_are_allowed(): void
    {
        $this->pr(['pr_type' => 'speed', 'rep_count' => null, 'weight' => 62.5, 'value' => 4.1]);
        $this->pr(['pr_type' => 'speed', 'rep_count' => null, 'weight' => 62.5, 'value' => 9.8]);

        $this->assertSame(2, DB::table('personal_records')->whereNull('deleted_at')->count());
    }

    #[Test]
    public function the_column_is_null_on_trashed_and_speed_rows(): void
    {
        $trashed = $this->pr(['deleted_at' => '2026-11-21 09:00:00']);
        $speed = $this->pr(['pr_type' => 'speed', 'rep_count' => null, 'weight' => 62.5]);

        $this->assertNull(DB::table('personal_records')->where('id', $trashed)->value('pr_natural_key'));
        $this->assertNull(DB::table('personal_records')->where('id', $speed)->value('pr_natural_key'));
    }

    #[Test]
    public function the_column_and_the_php_key_agree(): void
    {
        $rows = [
            $this->prRow(),
            $this->prRow(['pr_type' => 'density', 'rep_count' => null, 'weight' => 100]),
            $this->prRow(['pr_type' => 'hypertrophy', 'rep_count' => null, 'weight' => '62.5']),
            $this->prRow(['pr_type' => 'hypertrophy', 'rep_count' => null, 'weight' => 0.75]),
            $this->prRow(['pr_type' => 'density', 'rep_count' => null, 'weight' => null]),
        ];

        foreach ($rows as $row) {
            $id = DB::table('personal_records')->insertGetId($row);

            $this->assertSame(
                PrNaturalKey::forRow($row),
                DB::table('personal_records')->where('id', $id)->value('pr_natural_key'),
            );
        }
    }

    #[Test]
    public function the_migration_refuses_over_live_duplicates_and_creates_nothing(): void
    {
        $migration = $this->migration();
        $migration->down();

        $first = $this->pr();
        $second = $this->pr(['value' => 110]);

        try {
            $migration->up();
            $this->fail('The migration ran over live duplicates.');
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString('prs:check-natural-key-duplicates', $refusal->getMessage());
            $this->assertStringContainsString("{$first}, {$second}", $refusal->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('personal_records', 'pr_natural_key'));
        $this->assertFalse($this->hasIndex());
    }

    #[Test]
    public function the_migration_succeeds_over_speed_and_trashed_duplicates(): void
    {
        $migration = $this->migration();
        $migration->down();

        $this->pr();
        $this->pr(['deleted_at' => '2026-11-21 09:00:00']);
        $this->pr(['pr_type' => 'speed', 'rep_count' => null, 'weight' => 62.5, 'value' => 4.1]);
        $this->pr(['pr_type' => 'speed', 'rep_count' => null, 'weight' => 62.5, 'value' => 9.8]);

        $migration->up();

        $this->assertTrue(Schema::hasColumn('personal_records', 'pr_natural_key'));
        $this->assertTrue($this->hasIndex());
    }

    #[Test]
    public function down_drops_the_index_and_the_column(): void
    {
        $this->pr();

        $this->migration()->down();

        $this->assertFalse($this->hasIndex());
        $this->assertFalse(Schema::hasColumn('personal_records', 'pr_natural_key'));

        $this->pr(['value' => 110]);
        $this->assertSame(2, DB::table('personal_records')->count());
    }
}
