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
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * #111 S3: live PR rows are unique on their natural key. A virtual generated column `pr_natural_key`
 * holds the key on live rows and null on trashed ones, under a unique index. A read-only command lists
 * live duplicates; the migration refuses to run while any exist. The PHP key, the command and the
 * column agree on every row.
 */
class PrNaturalKeyIndexTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_01_180000_add_natural_key_index_to_personal_records_table.php';

    private const COMMAND = 'prs:check-natural-key-duplicates';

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
            'unit' => 'lbs',
            'value' => 100,
            'achieved_at' => '2026-11-20 09:00:00',
            'created_at' => '2026-11-20 09:00:00',
            'updated_at' => '2026-11-20 09:00:00',
            'deleted_at' => null,
        ], $overrides));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function prRows(): array
    {
        return DB::table('personal_records')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    private function keyPrefix(): string
    {
        return implode('|', [$this->athlete->id, $this->exercise->id, $this->log->id]);
    }

    #[Test]
    public function the_check_lists_seeded_live_duplicates_and_writes_nothing(): void
    {
        $this->migration()->down();
        $first = $this->pr();
        $second = $this->pr(['value' => 105]);
        $densityA = $this->pr(['pr_type' => 'density', 'rep_count' => null, 'weight' => 100, 'value' => 12]);
        $densityB = $this->pr(['pr_type' => 'density', 'rep_count' => null, 'weight' => '100.00', 'value' => 14]);
        $this->pr(['deleted_at' => '2026-11-21 09:00:00']);
        $this->pr(['pr_type' => 'density', 'rep_count' => null, 'weight' => 120, 'value' => 9]);
        $before = $this->prRows();

        $exitCode = Artisan::call(self::COMMAND, ['--no-interaction' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString($this->keyPrefix().'|rep_specific|5', $output);
        $this->assertStringContainsString("{$first}, {$second}", $output);
        $this->assertStringContainsString($this->keyPrefix().'|density||100.00', $output);
        $this->assertStringContainsString("{$densityA}, {$densityB}", $output);
        $this->assertStringNotContainsString('|density||120.00', $output);
        $this->assertStringContainsString('2 duplicate', $output);
        $this->assertSame($before, $this->prRows());
    }

    #[Test]
    public function the_check_reports_no_duplicates_on_a_clean_table(): void
    {
        $this->pr();
        $this->pr(['rep_count' => 3]);
        $this->pr(['deleted_at' => '2026-11-21 09:00:00']);

        $this->artisan(self::COMMAND, ['--no-interaction' => true])
            ->expectsOutputToContain('No duplicate')
            ->assertExitCode(0);
    }

    #[Test]
    public function the_migration_refuses_while_live_duplicates_exist(): void
    {
        $this->migration()->down();
        $this->pr();
        $this->pr(['value' => 105]);

        try {
            $this->migration()->up();
            $this->fail('The migration ran over duplicate live PR rows.');
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString(self::COMMAND, $refusal->getMessage());
            $this->assertStringContainsString('1 duplicate', $refusal->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('personal_records', 'pr_natural_key'));
    }

    #[Test]
    public function the_migration_adds_the_column_and_index_when_there_are_no_duplicates_and_down_removes_them(): void
    {
        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('personal_records', 'pr_natural_key'));
        $this->pr();
        $this->pr(['deleted_at' => '2026-11-21 09:00:00']);

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('personal_records', 'pr_natural_key'));
        $this->assertContains('personal_records_pr_natural_key_unique', Schema::getIndexListing('personal_records'));

        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('personal_records', 'pr_natural_key'));
        $this->assertNotContains('personal_records_pr_natural_key_unique', Schema::getIndexListing('personal_records'));
    }

    #[Test]
    public function the_database_refuses_a_second_live_row_with_the_same_key(): void
    {
        $this->pr();
        $trashedTwin = $this->pr(['deleted_at' => '2026-11-21 09:00:00']);
        $this->pr(['pr_type' => 'density', 'rep_count' => null, 'weight' => 100]);
        $this->pr(['pr_type' => 'density', 'rep_count' => null, 'weight' => 120]);

        try {
            $this->pr(['value' => 105]);
            $this->fail('A second live rep_specific row was accepted.');
        } catch (QueryException) {
        }

        try {
            $this->pr(['pr_type' => 'density', 'rep_count' => null, 'weight' => '100.00']);
            $this->fail('A second live density row at the same weight was accepted.');
        } catch (QueryException) {
        }

        try {
            PersonalRecord::onlyTrashed()->whereKey($trashedTwin)->restore();
            $this->fail('Restoring a trashed twin of a live row was accepted.');
        } catch (QueryException) {
        }

        $this->assertSame(3, PersonalRecord::query()->count());
    }

    #[Test]
    public function the_command_the_column_and_the_php_key_agree_on_a_row_without_a_rep_count(): void
    {
        $this->migration()->down();
        $kept = $this->pr(['pr_type' => 'speed', 'rep_count' => null, 'weight' => 100, 'value' => 1.2]);
        $duplicate = $this->pr(['pr_type' => 'speed', 'rep_count' => null, 'weight' => 100, 'value' => 1.3]);
        $expected = PrNaturalKey::forRow((array) DB::table('personal_records')->find($kept));

        Artisan::call(self::COMMAND, ['--no-interaction' => true]);
        $this->assertStringContainsString($expected, Artisan::output());

        DB::table('personal_records')->where('id', $duplicate)->update(['deleted_at' => '2026-11-21 09:00:00']);
        $this->migration()->up();

        $this->assertSame($expected, DB::table('personal_records')->where('id', $kept)->value('pr_natural_key'));
        $this->assertNull(DB::table('personal_records')->where('id', $duplicate)->value('pr_natural_key'));
        $this->assertSame($this->keyPrefix().'|speed||100.00', $expected);
    }

    #[Test]
    public function the_column_holds_the_php_key_on_live_rows_with_a_rep_count(): void
    {
        $id = $this->pr(['rep_count' => 8, 'weight' => '95.25']);

        $this->assertSame(
            PrNaturalKey::forRow((array) DB::table('personal_records')->find($id)),
            DB::table('personal_records')->where('id', $id)->value('pr_natural_key'),
        );
    }
}
