<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * R3 S3 (#154): Logger keeps no list of categories. An ops file may set any category string, unchecked,
 * and the web edit form of a gym's exercise has no category field: a save keeps the category the record
 * holds.
 */
class CategoriesAreUncheckedTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $opsFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->opsFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    /**
     * @param  list<array<string, mixed>>  $ops
     */
    private function opsFile(array $ops): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ops').'.json';
        file_put_contents($path, json_encode(['ops' => $ops]));
        $this->opsFiles[] = $path;

        return $path;
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$user->email]]);

        return $user;
    }

    /**
     * Every field name the page's form holds.
     *
     * @return list<string>
     */
    private function formFieldNames(TestResponse $response): array
    {
        $names = [];
        foreach ($response->viewData('data')['components'] as $component) {
            if (($component['type'] ?? null) === 'form') {
                foreach ($component['data']['sections'] as $section) {
                    foreach ($section['fields'] as $field) {
                        if (isset($field['name'])) {
                            $names[] = $field['name'];
                        }
                    }
                }
            }
        }

        $this->assertNotSame([], $names, 'The page has no form.');

        return $names;
    }

    private function gymRecord(string $exerciseId, array $record): Exercise
    {
        Gym::firstOrCreate(['id' => 'flagship'], ['name' => 'Flagship']);
        $service = app(GymExerciseRecordService::class);

        return $service->save('flagship', $exerciseId, $record, $service->standardRecordsFor([$exerciseId])[$exerciseId] ?? null, Carbon::now());
    }

    #[Test]
    public function an_ops_file_with_any_category_string_applies(): void
    {
        $exercise = Exercise::factory()->create(['canonical_name' => 'back_squat', 'name' => 'Back Squat', 'user_id' => null]);

        $update = $this->opsFile([['op' => 'update', 'id' => 'back_squat', 'set' => ['category' => 'Not In Any List'], 'reason' => 'r']]);
        $this->artisan('exercise-library:apply', ['--ops' => $update, '--check' => true])->assertExitCode(0);
        $this->artisan('exercise-library:apply', ['--ops' => $update])->assertExitCode(0);
        $this->assertSame('Not In Any List', $exercise->fresh()->category);

        $add = $this->opsFile([['op' => 'add', 'id' => 'sled_push', 'set' => ['name' => 'Sled Push', 'category' => 'compound · legs'], 'reason' => 'new']]);
        $this->artisan('exercise-library:apply', ['--ops' => $add])->assertExitCode(0);
        $this->assertSame('compound · legs', Exercise::query()->global()->where('canonical_name', 'sled_push')->sole()->category);
    }

    #[Test]
    public function the_gym_edit_form_has_no_category_field(): void
    {
        Exercise::factory()->create(['canonical_name' => 'back_squat', 'name' => 'Back Squat', 'user_id' => null, 'category' => 'Legs']);
        $gymEdit = $this->gymRecord('back_squat', ['id' => 'back_squat', 'name' => 'Back Squat', 'category' => 'Squat']);
        $gymOnly = $this->gymRecord('sandbag_shoulder', ['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'category' => 'Carry']);
        $admin = $this->admin();

        foreach ([$gymEdit, $gymOnly] as $row) {
            $names = $this->formFieldNames($this->actingAs($admin)->get(route('exercises.edit', $row))->assertOk());

            $this->assertContains('name', $names);
            $this->assertNotContains('category', $names);
            $this->assertNotContains('use_standard_category', $names);
        }
    }

    #[Test]
    public function a_save_of_the_gym_edit_form_keeps_the_category_the_record_holds(): void
    {
        $row = $this->gymRecord('sandbag_shoulder', ['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'category' => 'Carry']);

        $this->actingAs($this->admin())->put(route('exercises.update', $row), [
            'name' => 'Sandbag To Shoulder',
            'category' => 'Something Else',
        ])->assertSessionHasNoErrors();

        $row->refresh();
        $this->assertSame('Sandbag To Shoulder', $row->name);
        $this->assertSame('Carry', $row->category);
    }

    #[Test]
    public function nothing_in_app_or_tests_names_the_category_registry(): void
    {
        $needles = ['categories'.'.json', 'Category'.'Registry'];
        $found = [];

        foreach (Finder::create()->files()->name('*.php')->in([base_path('app'), base_path('tests')]) as $file) {
            if ($file->getRealPath() === realpath(__FILE__)) {
                continue;
            }

            foreach ($needles as $needle) {
                if (str_contains($file->getContents(), $needle)) {
                    $found[] = $file->getRelativePathname().': '.$needle;
                }
            }
        }

        $this->assertSame([], $found);
    }
}
