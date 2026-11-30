<?php

namespace Tests\Feature\ExerciseSchema;

use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * D2: one migration drops `prism_exercise_overlay`, after 2026_11_30_130000 moved its rows into `exercises`.
 * Before the drop it writes every row as JSON to the local disk. Rolling it back recreates the table, empty;
 * running it again without the table is clean.
 */
class DropPrismExerciseOverlayMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'prism_exercise_overlay';

    private const MIGRATION = 'database/migrations/2026_11_30_140000_drop_prism_exercise_overlay_table.php';

    #[Test]
    public function after_migrate_the_table_is_gone(): void
    {
        $this->assertFalse(Schema::hasTable(self::TABLE));
    }

    #[Test]
    public function it_copies_every_row_to_the_local_disk_before_dropping_the_table(): void
    {
        Storage::fake('local');
        $migration = require base_path(self::MIGRATION);
        $migration->down();
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        DB::table(self::TABLE)->insert([
            ['gym_id' => 'flagship', 'exercise_id' => 'kb_bicep_curls', 'record' => json_encode(['id' => 'kb_bicep_curls', 'name' => 'KB Bicep Curls']), 'deleted_at' => null],
            ['gym_id' => 'flagship', 'exercise_id' => 'gone', 'record' => null, 'deleted_at' => now()],
        ]);

        $migration->up();

        $this->assertFalse(Schema::hasTable(self::TABLE));
        $files = Storage::disk('local')->files('backups');
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('#^backups/prism_exercise_overlay-\d{8}-\d{6}\.json$#', $files[0]);
        $copy = json_decode(Storage::disk('local')->get($files[0]), true);
        $this->assertSame(['kb_bicep_curls', 'gone'], array_column($copy, 'exercise_id'));
        $this->assertSame('KB Bicep Curls', json_decode($copy[0]['record'], true)['name']);
        $this->assertNull($copy[1]['record']);
    }

    #[Test]
    public function an_empty_table_is_dropped_without_a_copy(): void
    {
        Storage::fake('local');
        $migration = require base_path(self::MIGRATION);
        $migration->down();

        $migration->up();

        $this->assertFalse(Schema::hasTable(self::TABLE));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[Test]
    public function rolling_it_back_recreates_the_table_empty(): void
    {
        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION, '--no-interaction' => true])->assertSuccessful();

        $this->assertTrue(Schema::hasTable(self::TABLE));
        $this->assertTrue(Schema::hasColumns(self::TABLE, ['gym_id', 'exercise_id', 'record', 'device_id', 'deleted_at']));
        $this->assertSame(0, DB::table(self::TABLE)->count());

        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();

        $this->assertFalse(Schema::hasTable(self::TABLE));
    }

    #[Test]
    public function running_it_again_without_the_table_is_clean(): void
    {
        (require base_path(self::MIGRATION))->up();

        $this->assertFalse(Schema::hasTable(self::TABLE));
    }
}
