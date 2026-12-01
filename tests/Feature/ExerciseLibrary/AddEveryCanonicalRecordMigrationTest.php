<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\Models\Exercise;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * L1b (#56): a data migration applies `database/data/exercise-library/2026-12-library-all.json` (461
 * adds, one per canonical record Logger lacks) after the one applying `2026-12-canonical.json`. The
 * fixture seeds the standard rows the way `AlignStandardExercisesMigrationTest` does: one per id the
 * canonical file updates or merges. After both files Logger holds 721 standard exercises.
 */
class AddEveryCanonicalRecordMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_11_28_140000_add_every_canonical_record_to_standard_exercises.php';

    private const CANONICAL_MIGRATION = 'migrations/2026_11_28_130000_align_standard_exercises_with_exercise_library.php';

    private const STANDARD_EXERCISES_AFTER_BOTH = 721;

    /**
     * @return list<array<string, mixed>>
     */
    private function opsIn(string $file): array
    {
        $document = json_decode(
            (string) file_get_contents(database_path("data/exercise-library/{$file}")),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        return $document['ops'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function libraryAllOps(): array
    {
        return $this->opsIn('2026-12-library-all.json');
    }

    private function migration(): Migration
    {
        return require database_path(self::MIGRATION);
    }

    private function seedStandardRows(): void
    {
        foreach ($this->opsIn('2026-12-canonical.json') as $op) {
            if ($op['op'] === 'add') {
                continue;
            }
            Exercise::factory()->create([
                'canonical_name' => $op['id'],
                'name' => $op['id'],
                'log_type' => 'barbell',
                'user_id' => null,
            ]);
        }

        $user = User::factory()->create();
        Exercise::factory()->create(['user_id' => $user->id, 'canonical_name' => 'my_own_lift', 'name' => 'My Own Lift']);
    }

    /**
     * The library migrations in the order a deploy runs them: by file name.
     */
    private function runLibraryMigrationsInDeployOrder(): void
    {
        $files = [
            ...glob(database_path('migrations/*_create_exercise_library_changes_table.php')),
            database_path(self::CANONICAL_MIGRATION),
            database_path(self::MIGRATION),
        ];
        usort($files, fn (string $a, string $b): int => basename($a) <=> basename($b));
        Schema::drop('exercise_library_changes');

        foreach ($files as $file) {
            (require $file)->up();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function export(): array
    {
        $this->assertSame(0, Artisan::call('exercise-library:export', ['--no-interaction' => true]));

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function databaseSnapshot(): array
    {
        return [
            'exercises' => Exercise::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
            'changes' => ExerciseLibraryChange::query()->orderBy('id')->get()->map->getAttributes()->all(),
        ];
    }

    #[Test]
    public function the_data_file_holds_one_add_per_canonical_record_logger_lacks(): void
    {
        $ops = $this->libraryAllOps();

        $this->assertCount(461, $ops);
        $this->assertSame(['add'], array_values(array_unique(array_column($ops, 'op'))));
        $this->assertCount(461, array_unique(array_column($ops, 'id')));
    }

    #[Test]
    public function the_migration_runs_after_the_canonical_one(): void
    {
        $this->assertFileExists(database_path(self::MIGRATION));
        $this->assertGreaterThan(
            0,
            strcmp(basename(self::MIGRATION), basename(self::CANONICAL_MIGRATION)),
            'The migration would run before the one applying 2026-12-canonical.json.',
        );
    }

    #[Test]
    public function after_both_files_export_prints_every_canonical_record(): void
    {
        $this->seedStandardRows();

        $this->runLibraryMigrationsInDeployOrder();

        $exported = $this->export();
        $this->assertCount(self::STANDARD_EXERCISES_AFTER_BOTH, $exported);
        $this->assertSame(self::STANDARD_EXERCISES_AFTER_BOTH, Exercise::query()->whereNull('user_id')->count());

        foreach ($this->libraryAllOps() as $op) {
            $row = Exercise::query()->whereNull('user_id')->where('canonical_name', $op['id'])->first();
            $this->assertNotNull($row, "{$op['id']} was not added");
            $this->assertSame($op['set']['name'], $row->name);
            $this->assertNotNull($row->log_type, 'The file\'s logType is dropped and the rules decide (#132).');
        }
        $this->assertDatabaseHas('exercises', ['canonical_name' => 'my_own_lift', 'name' => 'My Own Lift', 'deleted_at' => null]);
    }

    #[Test]
    public function the_history_has_one_migration_row_per_add(): void
    {
        $this->seedStandardRows();

        $this->runLibraryMigrationsInDeployOrder();

        foreach ($this->libraryAllOps() as $op) {
            $changes = ExerciseLibraryChange::query()->where('canonical_name', $op['id'])->get();
            $this->assertCount(1, $changes, "{$op['id']} should have one history row");
            $this->assertSame('add', $changes->first()->op);
            $this->assertSame('migration', $changes->first()->source);
            $this->assertSame($op['reason'], $changes->first()->reason);
        }
    }

    #[Test]
    public function a_second_run_changes_nothing(): void
    {
        $this->seedStandardRows();
        $this->runLibraryMigrationsInDeployOrder();
        $afterFirstRun = $this->databaseSnapshot();

        $this->migration()->up();

        $this->assertSame($afterFirstRun, $this->databaseSnapshot());
    }

    #[Test]
    public function a_database_without_standard_exercises_is_left_alone(): void
    {
        $user = User::factory()->create();
        Exercise::factory()->create(['user_id' => $user->id, 'canonical_name' => 'my_own_lift']);
        $before = $this->databaseSnapshot();

        $this->migration()->up();

        $this->assertSame($before, $this->databaseSnapshot());
    }
}
