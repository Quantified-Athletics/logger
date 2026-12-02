<?php

namespace Tests\Feature\ExerciseSchema;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #141: a migration runs again on every fresh database (the tests, a new dev setup), years after it ran in
 * production, so it may not reach for an app class a later change deletes. Every `App\` class a migration
 * imports must still exist, and the two shipped data migrations that called `ExerciseLogTypeMaterialiser`
 * no longer do.
 */
class MigrationsUseNoDeletedClassTest extends TestCase
{
    #[Test]
    public function every_app_class_a_migration_imports_exists(): void
    {
        $missing = [];

        foreach (File::files(database_path('migrations')) as $file) {
            preg_match_all('/^use (App\\\\[A-Za-z0-9_\\\\]+);/m', $file->getContents(), $matches);

            foreach ($matches[1] as $class) {
                if (! class_exists($class) && ! interface_exists($class) && ! enum_exists($class) && ! trait_exists($class)) {
                    $missing[] = $file->getFilename().': '.$class;
                }
            }
        }

        $this->assertSame([], $missing, 'These migrations import a class that no longer exists.');
    }

    #[Test]
    public function the_shipped_log_type_migrations_do_not_call_the_materialiser(): void
    {
        foreach ([
            '2026_12_01_130000_resolve_gym_exercise_log_types.php',
            '2026_12_01_190000_convert_own_exercise_log_type_overrides_to_facts.php',
        ] as $migration) {
            $source = File::get(database_path('migrations/'.$migration));

            $this->assertStringNotContainsString('use App\\ExerciseLibrary\\ExerciseLogTypeMaterialiser;', $source, $migration);
            $this->assertStringNotContainsString('ExerciseLogTypeMaterialiser::class', $source, $migration);
        }
    }
}
