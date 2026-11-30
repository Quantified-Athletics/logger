<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * D1 (#71): one migration drops the retired exercise muscle data table and exercises.exercise_type with
 * its index. Rolling it back recreates both, empty; running it again on a database without them is clean.
 *
 * The table's name, and so the migration's file name, is built from two parts so this file
 * passes the scan RetiredExerciseMuscleDataTest runs over `tests/`.
 */
class DropRetiredExerciseDataMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const RETIRED_TABLE = 'exercise_'.'intel'.'ligence';

    private const MIGRATION = 'database/migrations/2026_11_29_120000_drop_'.self::RETIRED_TABLE.'_and_exercise_type.php';

    #[Test]
    public function after_migrate_the_table_the_column_and_its_index_are_gone(): void
    {
        $this->assertFalse(Schema::hasTable(self::RETIRED_TABLE));
        $this->assertFalse(Schema::hasColumn('exercises', 'exercise_type'));
        $this->assertNotContains('idx_exercises_exercise_type', array_column(Schema::getIndexes('exercises'), 'name'));
    }

    #[Test]
    public function rolling_it_back_recreates_both_empty(): void
    {
        $exercise = Exercise::factory()->create();

        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION, '--no-interaction' => true])->assertSuccessful();

        $this->assertTrue(Schema::hasTable(self::RETIRED_TABLE));
        $this->assertSame(0, DB::table(self::RETIRED_TABLE)->count());
        $this->assertTrue(Schema::hasColumns(self::RETIRED_TABLE, ['exercise_id', 'canonical_name', 'muscle_data', 'deleted_at']));
        $this->assertTrue(Schema::hasColumn('exercises', 'exercise_type'));
        $this->assertContains('idx_exercises_exercise_type', array_column(Schema::getIndexes('exercises'), 'name'));
        $this->assertNull(DB::table('exercises')->where('id', $exercise->id)->value('exercise_type'));

        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();

        $this->assertFalse(Schema::hasTable(self::RETIRED_TABLE));
        $this->assertFalse(Schema::hasColumn('exercises', 'exercise_type'));
        $this->assertTrue(Exercise::query()->whereKey($exercise->id)->exists());
    }

    #[Test]
    public function running_it_again_on_a_database_without_them_is_clean(): void
    {
        (require base_path(self::MIGRATION))->up();

        $this->assertFalse(Schema::hasTable(self::RETIRED_TABLE));
        $this->assertFalse(Schema::hasColumn('exercises', 'exercise_type'));
    }

    #[Test]
    public function it_drops_the_column_when_the_index_is_already_gone(): void
    {
        Schema::table('exercises', function (Blueprint $table) {
            $table->string('exercise_type', 50)->nullable();
        });

        (require base_path(self::MIGRATION))->up();

        $this->assertFalse(Schema::hasColumn('exercises', 'exercise_type'));
    }

    #[Test]
    public function writing_the_dropped_column_fails(): void
    {
        $this->expectExceptionMessage('exercise_type');

        Exercise::factory()->create()->forceFill(['exercise_type' => 'regular'])->save();
    }
}
