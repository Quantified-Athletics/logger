<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #141 S6: `exercises.log_type` is dropped. An exercise's log type is worked out from its record when it
 * is read, so nothing reads the column. Rolling back re-adds it nullable and empty; running it again on a
 * database without the column is clean. `lift_logs.log_type` stays.
 */
class DropLogTypeFromExercisesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_02_220000_drop_log_type_from_exercises_table.php';

    #[Test]
    public function after_migrate_the_column_is_gone_and_lift_logs_keep_theirs(): void
    {
        $this->assertFileExists(base_path(self::MIGRATION));
        $this->assertFalse(Schema::hasColumn('exercises', 'log_type'));
        $this->assertTrue(Schema::hasColumn('lift_logs', 'log_type'));
    }

    #[Test]
    public function every_exercise_still_reads_its_log_type_without_the_column(): void
    {
        $exercise = Exercise::factory()->create(['log_type' => 'weighted-carry-2-kb']);

        $this->assertSame('weighted-carry-2-kb', $exercise->fresh()->log_type);
    }

    #[Test]
    public function rolling_it_back_re_adds_the_column_nullable_and_empty(): void
    {
        $exercise = Exercise::factory()->create(['log_type' => 'banded']);

        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION, '--no-interaction' => true])->assertSuccessful();

        $this->assertTrue(Schema::hasColumn('exercises', 'log_type'));
        $this->assertNull(DB::table('exercises')->where('id', $exercise->id)->value('log_type'));
        $this->assertSame('banded', $exercise->fresh()->log_type, 'The column is never read.');

        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();

        $this->assertFalse(Schema::hasColumn('exercises', 'log_type'));
        $this->assertTrue(Exercise::query()->whereKey($exercise->id)->exists());
    }

    #[Test]
    public function running_it_again_on_a_database_without_the_column_is_clean(): void
    {
        $this->assertFileExists(base_path(self::MIGRATION));

        (require base_path(self::MIGRATION))->up();

        $this->assertFalse(Schema::hasColumn('exercises', 'log_type'));
    }

    #[Test]
    public function rolling_it_back_twice_is_clean(): void
    {
        $this->assertFileExists(base_path(self::MIGRATION));

        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $migration->down();

        $this->assertTrue(Schema::hasColumn('exercises', 'log_type'));
    }
}
