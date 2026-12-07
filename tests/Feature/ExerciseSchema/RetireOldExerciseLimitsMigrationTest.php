<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use App\Sync\Models\Gym;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * #160 S5 (decision 7): the Cue 3.0 limits retire. After S4 moved them onto the records, the exercises'
 * four old limit columns, the gym families' `cap_count`/`cap_period` and the gym cap and membership tables
 * are dropped. Each migration's `down()` re-adds what it dropped, empty; running one again is clean.
 */
class RetireOldExerciseLimitsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const EXERCISE_COLUMNS_MIGRATION = 'database/migrations/2026_12_07_140000_drop_old_limit_columns_from_exercises_table.php';

    private const FAMILY_COLUMNS_MIGRATION = 'database/migrations/2026_12_07_140100_drop_cap_columns_from_prism_exercise_families_table.php';

    private const TABLES_MIGRATION = 'database/migrations/2026_12_07_140200_drop_gym_exercise_cap_and_membership_tables.php';

    private const DATA_MIGRATION = 'database/migrations/2026_12_07_130000_move_exercise_limits_into_records.php';

    private const OLD_EXERCISE_COLUMNS = ['max_per_week', 'repeat_cooldown', 'suggestion_count', 'suggestion_period'];

    private const OLD_FAMILY_COLUMNS = ['cap_count', 'cap_period'];

    private const OLD_TABLES = ['prism_exercise_caps', 'prism_exercise_family_members'];

    private function migration(string $path): Migration
    {
        $this->assertFileExists(base_path($path));

        return require base_path($path);
    }

    #[Test]
    public function after_migrate_the_old_columns_and_tables_are_gone(): void
    {
        foreach (self::OLD_EXERCISE_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('exercises', $column), "exercises.{$column} is still there.");
        }
        foreach (self::OLD_FAMILY_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('prism_exercise_families', $column), "prism_exercise_families.{$column} is still there.");
        }
        foreach (self::OLD_TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} is still there.");
        }

        $this->assertTrue(Schema::hasColumns('exercises', ['weekly_limit', 'program_limit', 'min_weeks_between', 'suggestable', 'cleared_fields']));
        $this->assertTrue(Schema::hasColumns('prism_exercise_families', ['weekly_limit', 'program_limit', 'min_weeks_between']));
    }

    #[Test]
    public function the_exercise_model_no_longer_names_an_old_column(): void
    {
        $exercise = new Exercise;

        foreach (self::OLD_EXERCISE_COLUMNS as $column) {
            $this->assertNotContains($column, $exercise->getFillable());
            $this->assertArrayNotHasKey($column, $exercise->getCasts());
        }
    }

    #[Test]
    public function an_exercise_saves_and_reads_its_limits_without_the_old_columns(): void
    {
        $exercise = Exercise::factory()->create(['weekly_limit' => 2, 'suggestable' => false]);

        $fresh = $exercise->fresh();
        $this->assertSame(2, $fresh->weekly_limit);
        $this->assertFalse($fresh->suggestable);
        foreach (self::OLD_EXERCISE_COLUMNS as $column) {
            $this->assertArrayNotHasKey($column, $fresh->getAttributes());
        }
    }

    #[Test]
    public function rolling_each_back_re_adds_what_it_dropped_empty_and_running_it_again_drops_it(): void
    {
        $standard = Exercise::factory()->create(['weekly_limit' => 1]);
        DB::table('gyms')->insert(['id' => 'the-cove', 'name' => 'The Cove', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('prism_exercise_families')->insert([
            'gym_id' => 'the-cove', 'family_id' => 'jump_rope', 'name' => 'Jump Rope', 'weekly_limit' => 2,
            'device_id' => 'dev-1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->migration(self::TABLES_MIGRATION)->down();
        $this->migration(self::FAMILY_COLUMNS_MIGRATION)->down();
        $this->migration(self::EXERCISE_COLUMNS_MIGRATION)->down();

        foreach (self::OLD_EXERCISE_COLUMNS as $column) {
            $this->assertTrue(Schema::hasColumn('exercises', $column));
            $this->assertNull(DB::table('exercises')->where('id', $standard->id)->value($column));
        }
        foreach (self::OLD_FAMILY_COLUMNS as $column) {
            $this->assertTrue(Schema::hasColumn('prism_exercise_families', $column));
            $this->assertNull(DB::table('prism_exercise_families')->where('family_id', 'jump_rope')->value($column));
        }
        foreach (self::OLD_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table));
            $this->assertSame(0, DB::table($table)->count());
        }
        $this->assertSame(1, (int) DB::table('exercises')->where('id', $standard->id)->value('weekly_limit'));
        $this->assertSame(2, (int) DB::table('prism_exercise_families')->where('family_id', 'jump_rope')->value('weekly_limit'));

        $this->migration(self::EXERCISE_COLUMNS_MIGRATION)->up();
        $this->migration(self::FAMILY_COLUMNS_MIGRATION)->up();
        $this->migration(self::TABLES_MIGRATION)->up();
        $this->migration(self::EXERCISE_COLUMNS_MIGRATION)->up();
        $this->migration(self::FAMILY_COLUMNS_MIGRATION)->up();
        $this->migration(self::TABLES_MIGRATION)->up();

        $this->after_migrate_the_old_columns_and_tables_are_gone();
        $this->assertSame(1, (int) DB::table('exercises')->where('id', $standard->id)->value('weekly_limit'));
    }

    /**
     * The data migration and the drops in file order, with rows seeded: the limits land on the records
     * before the old columns and tables go.
     */
    #[Test]
    public function in_file_order_the_old_limits_reach_the_records_before_the_drops(): void
    {
        $this->migration(self::TABLES_MIGRATION)->down();
        $this->migration(self::FAMILY_COLUMNS_MIGRATION)->down();
        $this->migration(self::EXERCISE_COLUMNS_MIGRATION)->down();

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        $standardId = DB::table('exercises')->insertGetId([
            'name' => 'Jump Rope', 'canonical_name' => 'jump_rope', 'max_per_week' => 1,
            'created_at' => '2026-11-01 08:00:00', 'updated_at' => '2026-11-01 08:00:00',
        ]);
        DB::table('exercises')->insert([
            'name' => 'Back Squat', 'canonical_name' => 'back_squat',
            'created_at' => '2026-11-01 08:00:00', 'updated_at' => '2026-11-01 08:00:00',
        ]);
        DB::table('prism_exercise_caps')->insert([
            'gym_id' => 'the-cove', 'exercise_id' => 'back_squat', 'cap_count' => 2, 'cap_period' => 'program',
            'device_id' => 'dev-1', 'created_at' => '2026-11-01 08:00:00', 'updated_at' => '2026-11-01 08:00:00',
        ]);

        $data = $this->migration(self::DATA_MIGRATION);
        $data->output = new BufferedOutput;
        $data->up();
        $this->migration(self::EXERCISE_COLUMNS_MIGRATION)->up();
        $this->migration(self::FAMILY_COLUMNS_MIGRATION)->up();
        $this->migration(self::TABLES_MIGRATION)->up();

        $this->after_migrate_the_old_columns_and_tables_are_gone();
        $this->assertSame(1, (int) DB::table('exercises')->where('id', $standardId)->value('weekly_limit'));
        $this->assertSame(2, (int) DB::table('exercises')->where('gym_id', 'the-cove')->where('canonical_name', 'back_squat')->value('program_limit'));
    }
}
