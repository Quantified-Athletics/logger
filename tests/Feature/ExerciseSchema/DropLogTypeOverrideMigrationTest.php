<?php

namespace Tests\Feature\ExerciseSchema;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * #132 S3 (M7d): `exercises.log_type_override` is dropped behind a guard. The migration refuses while any
 * live exercise holds an override, naming the rows; it clears the overrides left on soft-deleted rows,
 * whose `log_type` stays, and then drops the column. Rolling back re-adds the column nullable and empty.
 *
 * Each test first rolls the migration back, so the column is there to seed, and writes the rows with the
 * query builder so no model hook plays a part. #141 S6 drops `log_type` after this migration, so that drop
 * is rolled back first and the column is there again, empty.
 */
class DropLogTypeOverrideMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_02_100000_drop_log_type_override_from_exercises_table.php';

    protected function setUp(): void
    {
        parent::setUp();

        (require base_path('database/migrations/2026_12_02_220000_drop_log_type_from_exercises_table.php'))->down();
        $this->migration()->down();
    }

    private function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function exercise(array $columns): int
    {
        return DB::table('exercises')->insertGetId(array_merge([
            'description' => null,
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ], $columns));
    }

    #[Test]
    public function the_column_is_gone_once_the_migrations_have_run(): void
    {
        $this->migration()->up();

        $this->assertFalse(Schema::hasColumn('exercises', 'log_type_override'));
        $this->assertTrue(Schema::hasColumn('exercises', 'log_type'));
    }

    #[Test]
    public function it_clears_soft_deleted_overrides_and_drops_the_column_keeping_log_type(): void
    {
        $deleted = $this->exercise([
            'name' => 'Merged Away',
            'canonical_name' => 'merged_away',
            'log_type' => 'dual-kettlebell',
            'log_type_override' => 'dual-kettlebell',
            'deleted_at' => '2026-11-20 08:00:00',
        ]);
        $live = $this->exercise(['name' => 'Back Squat', 'canonical_name' => 'back_squat', 'log_type' => 'barbell']);

        $this->migration()->up();

        $this->assertFalse(Schema::hasColumn('exercises', 'log_type_override'));
        $rows = DB::table('exercises')->orderBy('id')->get(['id', 'log_type', 'deleted_at', 'updated_at'])->keyBy('id');
        $this->assertSame('dual-kettlebell', $rows[$deleted]->log_type);
        $this->assertSame('2026-11-20 08:00:00', $rows[$deleted]->deleted_at);
        $this->assertSame('2026-11-01 08:00:00', $rows[$deleted]->updated_at);
        $this->assertSame('barbell', $rows[$live]->log_type);
    }

    #[Test]
    public function it_refuses_while_a_live_exercise_holds_an_override_and_names_it(): void
    {
        $this->exercise(['name' => 'Back Squat', 'canonical_name' => 'back_squat', 'log_type' => 'barbell']);
        $held = $this->exercise([
            'name' => 'Goblet Squat',
            'canonical_name' => 'goblet_squat',
            'log_type' => 'kettlebell',
            'log_type_override' => 'kettlebell',
        ]);
        $deleted = $this->exercise([
            'name' => 'Merged Away',
            'canonical_name' => 'merged_away',
            'log_type' => 'barbell',
            'log_type_override' => 'barbell',
            'deleted_at' => '2026-11-20 08:00:00',
        ]);

        try {
            $this->migration()->up();
            $this->fail('The migration ran with a live override.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString("#{$held}", $exception->getMessage());
            $this->assertStringContainsString('goblet_squat', $exception->getMessage());
            $this->assertStringContainsString('kettlebell', $exception->getMessage());
            $this->assertStringNotContainsString('merged_away', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('exercises', 'log_type_override'));
        $this->assertSame('kettlebell', DB::table('exercises')->where('id', $held)->value('log_type_override'));
        $this->assertSame('barbell', DB::table('exercises')->where('id', $deleted)->value('log_type_override'), 'A refusal changes nothing.');
    }

    #[Test]
    public function an_empty_string_override_on_a_live_row_does_not_count(): void
    {
        $this->exercise(['name' => 'Plank', 'canonical_name' => 'plank', 'log_type' => 'static-hold', 'log_type_override' => '']);

        $this->migration()->up();

        $this->assertFalse(Schema::hasColumn('exercises', 'log_type_override'));
    }

    #[Test]
    public function rolling_back_re_adds_the_column_nullable_and_empty(): void
    {
        $id = $this->exercise(['name' => 'Back Squat', 'canonical_name' => 'back_squat', 'log_type' => 'barbell']);
        $this->migration()->up();

        $this->migration()->down();

        $this->assertTrue(Schema::hasColumn('exercises', 'log_type_override'));
        $this->assertNull(DB::table('exercises')->where('id', $id)->value('log_type_override'));
        $this->assertSame('barbell', DB::table('exercises')->where('id', $id)->value('log_type'));
    }
}
