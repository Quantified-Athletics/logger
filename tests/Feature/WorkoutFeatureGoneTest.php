<?php

namespace Tests\Feature;

use App\Services\ComponentBuilder;
use App\Services\ExerciseTypes\BaseExerciseType;
use App\Services\ExerciseTypes\ExerciseTypeInterface;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #148 S2: the workout feature is gone from Logger, simple and advanced alike, with its exercise matching
 * aliases, its text parsing, its tests and its docs. Lift logging stays (LiftLoggingKnowsNoWorkoutsTest).
 *
 * The names below are built from pieces so that this file does not itself match the issue's search.
 */
class WorkoutFeatureGoneTest extends TestCase
{
    private const SCANNED_FOLDERS = ['app', 'config', 'routes', 'resources', 'database/seeders', 'database/factories', 'tests'];

    /**
     * @return array<string, array{0: string}>
     */
    public static function goneRoutes(): array
    {
        $workouts = 'work'.'outs';

        return [
            'workout list' => ["{$workouts}.index"],
            'advanced create' => ["{$workouts}.create"],
            'advanced edit' => ["{$workouts}.edit"],
            'simple create' => ["{$workouts}.create-simple"],
            'simple edit' => ["{$workouts}.edit-simple"],
            'simple add exercise' => ["simple-{$workouts}.add-exercise-new"],
            'simple create exercise' => ["simple-{$workouts}.create-exercise-new"],
            'simple move exercise' => ["simple-{$workouts}.move-exercise"],
            'alias create' => ['exercise-'.'aliases.create'],
            'alias store' => ['exercise-'.'aliases.store'],
            'alias create and link' => ['exercise-'.'aliases.create-and-link'],
        ];
    }

    #[Test]
    #[DataProvider('goneRoutes')]
    public function the_route_is_gone(string $name): void
    {
        $this->assertFalse(Route::has($name), "Route {$name} still exists.");
    }

    #[Test]
    public function no_web_url_starts_with_workouts_or_exercise_aliases(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertDoesNotMatchRegularExpression('#^(work'.'outs|exercise-'.'aliases)(/|$)#', $route->uri(), $route->uri());
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function goneFiles(): array
    {
        $paths = [
            'app/Http/Controllers/'.'Workout'.'Controller.php',
            'app/Http/Controllers/Simple'.'Workout'.'Controller.php',
            'app/Http/Controllers/Exercise'.'Matching'.'AliasController.php',
            'app/Http/Controllers/Concerns/DetectsSimple'.'Work'.'outs.php',
            'app/Models/'.'Workout'.'.php',
            'app/Models/'.'Workout'.'Exercise.php',
            'app/Models/Exercise'.'Matching'.'Alias.php',
            'app/Actions/'.'Workouts',
            'app/Policies/'.'Workout'.'Policy.php',
            'app/Services/Wod'.'Parser.php',
            'app/Services/Wod'.'Display'.'Service.php',
            'app/Services/Wod'.'Logging'.'Service.php',
            'app/Services/Exercise'.'Matching'.'Service.php',
            'app/Services/'.'Workout'.'ExerciseListService.php',
            'app/Services/'.'Workout'.'NameGenerator.php',
            'config/exercise_abbreviations.php',
            'resources/views/components/'.'workouts'.'-table.blade.php',
            'resources/views/mobile-entry/components/wod-form.blade.php',
            'database/factories/'.'Workout'.'Factory.php',
            'database/factories/'.'Workout'.'ExerciseFactory.php',
            'database/seeders/'.'Workout'.'Seeder.php',
            'database/seeders/csv/'.'workouts'.'_from_real_world.csv',
            'database/imports/'.'workouts',
            'tests/Feature/'.'Workout'.'Test.php',
            'tests/Feature/Simple'.'Workout'.'Test.php',
            'tests/Feature/WodExercise'.'Matching'.'Test.php',
            'tests/Feature/'.'Workout'.'NamesAndMergesFallbackTest.php',
            'tests/Feature/LiftLog'.'Workout'.'AssociationTest.php',
            'tests/Feature/ExerciseAliasCreationTest.php',
            'tests/Unit/Wod'.'Parser'.'Test.php',
            'tests/Unit/Exercise'.'Matching'.'ServiceTest.php',
            'tests/Unit/Services/'.'Workout'.'ExerciseListServiceTest.php',
            'tests/Unit/Services/'.'Workout'.'LabelGeneratorTest.php',
            'tests/Unit/Services/'.'Workout'.'NameGeneratorTest.php',
            'app/Services/Components/Interactive/CodeEditorComponentBuilder.php',
            'resources/views/mobile-entry/components/code-editor.blade.php',
            'public/js/mobile-entry/components/code-editor.js',
            'public/js/mobile-entry/components/code-editor-autocomplete.js',
            'public/css/mobile-entry/components/code-editor.css',
            'docs/features/'.'workouts',
            'implementation_plans/'.'workout'.'_refactor_plan.md',
        ];

        return collect($paths)->mapWithKeys(fn (string $path): array => [$path => [$path]])->all();
    }

    #[Test]
    #[DataProvider('goneFiles')]
    public function the_file_is_gone(string $path): void
    {
        $this->assertFileDoesNotExist(base_path($path));
        $this->assertDirectoryDoesNotExist(base_path($path));
    }

    #[Test]
    public function nothing_is_left_of_the_text_editor(): void
    {
        $this->assertFalse(method_exists(ComponentBuilder::class, 'codeEditor'));

        foreach (['views/mobile-entry/flexible.blade.php' => resource_path(), 'css/mobile-entry/components/form.css' => public_path(), 'css/mobile-entry/components/markdown.css' => public_path()] as $file => $root) {
            $this->assertDoesNotMatchRegularExpression('/code-editor|exerciseNames|\.wod-/', file_get_contents($root.'/'.$file), $file);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function goneDisplayMethods(): array
    {
        return [
            'logged item' => ['formatLoggedItemDisplay'],
            'table cell' => ['formatTableCellDisplay'],
            '1RM table cell' => ['format1RMTableCellDisplay'],
        ];
    }

    #[Test]
    #[DataProvider('goneDisplayMethods')]
    public function no_exercise_type_keeps_a_display_only_workouts_used(string $method): void
    {
        $this->assertFalse(method_exists(ExerciseTypeInterface::class, $method));
        $this->assertFalse(method_exists(BaseExerciseType::class, $method));

        foreach (File::files(app_path('Services/ExerciseTypes')) as $file) {
            $this->assertStringNotContainsString($method, $file->getContents(), $file->getFilename());
        }
    }

    #[Test]
    public function the_lift_log_seeder_still_finds_its_data(): void
    {
        $seeder = file_get_contents(database_path('seeders/LiftLogSeeder.php'));

        $this->assertSame(1, preg_match("/base_path\\('([^']+\\.csv)'\\)/", $seeder, $match));
        $this->assertFileExists(base_path($match[1]));
        $this->assertStringNotContainsStringIgnoringCase('work'.'out', $match[1]);
    }

    #[Test]
    public function no_code_refers_to_the_workout_feature(): void
    {
        $pattern = '/Wod(Parser|Display|Logging)|Exercise(Matching)|Workout(Exercise)|Models\\\\Work(out)\b|["\']work(outs)\.|simple-work(outs)|exercise-alias(es)/i';
        $hits = [];

        foreach (self::SCANNED_FOLDERS as $folder) {
            foreach (File::allFiles(base_path($folder)) as $file) {
                foreach (preg_split('/\R/', $file->getContents()) as $number => $line) {
                    if (preg_match($pattern, $line)) {
                        $hits[] = $folder.'/'.$file->getRelativePathname().':'.($number + 1).': '.trim($line);
                    }
                }
            }
        }

        $this->assertSame([], $hits);
    }
}
