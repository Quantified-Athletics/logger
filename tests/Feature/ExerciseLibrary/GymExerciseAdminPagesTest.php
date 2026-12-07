<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * M1 S3 (#74): an admin sees a gym's exercises in the exercise list, labelled with the gym's name, and
 * edits them on the edit page. A gym's edit of a standard exercise shows what the gym set and what it
 * takes from the standard library in two sections; a save stores what differs from the standard record,
 * and the changes feed sends the new diff. Only an exercise-library editor may save.
 */
class GymExerciseAdminPagesTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private Exercise $standard;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);

        $this->standard = Exercise::factory()->create([
            'canonical_name' => 'banded_push_up',
            'name' => 'Push-Up (Banded)',
            'user_id' => null,
            'log_type' => 'banded_resistance',
            'equipment' => ['band'],
            'primary_muscles' => ['chest'],
            'primary_movements' => ['push'],
            'video' => 'standard.mp4',
        ]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $this->standard->id, 'alias_name' => 'Banded Pushup']);
    }

    /**
     * Store a gym's whole record as the push does.
     *
     * @param  array<string, mixed>  $record
     */
    private function gymRecord(string $gymId, string $exerciseId, array $record): Exercise
    {
        $service = app(GymExerciseRecordService::class);

        return $service->save($gymId, $exerciseId, $record, $service->standardRecordsFor([$exerciseId])[$exerciseId] ?? null, Carbon::now());
    }

    /**
     * Flagship's edit of the standard banded push-up: it changes the equipment and adds a spelling.
     */
    private function flagshipEdit(): Exercise
    {
        return $this->gymRecord('flagship', 'banded_push_up', [
            'id' => 'banded_push_up',
            'name' => 'Push-Up (Banded)',
            'aliases' => ['Banded Pushup', 'Band Push Up'],
            'equipment' => ['band', 'mat'],
            'primaryMuscles' => ['chest'],
            'primaryMovements' => ['push'],
            'video' => 'standard.mp4',
        ]);
    }

    private function flagshipOnly(): Exercise
    {
        return $this->gymRecord('flagship', 'sandbag_shoulder', [
            'id' => 'sandbag_shoulder',
            'name' => 'Sandbag Shoulder',
            'aliases' => ['SB Shoulder'],
            'equipment' => ['sandbag'],
            'primaryMuscles' => ['glutes', 'back'],
            'weeklyLimit' => 2,
        ]);
    }

    private function admin(bool $editor = true): User
    {
        $user = User::factory()->create(['name' => 'Ada Admin']);
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$editor ? $user->email : 'someone-else@example.test']]);

        return $user;
    }

    /**
     * The exercise list's items, in order, as [name, label].
     *
     * @return list<array{0: string, 1: string}>
     */
    private function listItems(TestResponse $response): array
    {
        foreach ($response->viewData('data')['components'] as $component) {
            if (($component['type'] ?? null) === 'item-list') {
                return array_map(fn (array $item): array => [$item['name'], $item['type']['label']], $component['data']['items']);
            }
        }

        $this->fail('The page has no item list.');
    }

    /**
     * The edit form's sections, as title => list of field names.
     *
     * @return array<string, list<string>>
     */
    private function formSections(TestResponse $response): array
    {
        foreach ($response->viewData('data')['components'] as $component) {
            if (($component['type'] ?? null) === 'form') {
                $sections = [];
                foreach ($component['data']['sections'] as $section) {
                    $sections[$section['title']] = array_values(array_filter(array_map(
                        fn (array $field): ?string => $field['name'] ?? null,
                        $section['fields'],
                    )));
                }

                return $sections;
            }
        }

        $this->fail('The page has no form.');
    }

    /**
     * @return array<string, mixed>
     */
    private function formField(TestResponse $response, string $name): array
    {
        foreach ($response->viewData('data')['components'] as $component) {
            if (($component['type'] ?? null) === 'form') {
                foreach ($component['data']['sections'] as $section) {
                    foreach ($section['fields'] as $field) {
                        if (($field['name'] ?? null) === $name) {
                            return $field;
                        }
                    }
                }
            }
        }

        $this->fail("The form has no field {$name}.");
    }

    /**
     * @return list<string>
     */
    private function componentTypes(TestResponse $response): array
    {
        return array_map(fn (array $component): string => $component['type'], $response->viewData('data')['components']);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function feedRecord(string $gymId, string $exerciseId): ?array
    {
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'flagship'), ['*']);

        foreach ($this->withHeaders(['X-Device-Id' => 'dev-1'])->getJson("/api/sync/prism/{$gymId}/changes")->assertOk()->json('exercises') as $exercise) {
            if ($exercise['exercise_id'] === $exerciseId) {
                return $exercise['record'];
            }
        }

        $this->fail("The feed has no {$exerciseId}.");
    }

    #[Test]
    public function the_admin_list_labels_each_gym_row_with_its_gym_and_shows_its_effective_name(): void
    {
        $this->flagshipEdit();
        $this->flagshipOnly();
        $this->gymRecord('the-cove', 'banded_push_up', ['id' => 'banded_push_up', 'name' => 'Banded Push-Up']);

        $items = $this->listItems($this->actingAs($this->admin())->get(route('exercises.index'))->assertOk());

        $this->assertContains(['Push-Up (Banded)', 'Everyone'], $items);
        $this->assertContains(['Push-Up (Banded)', 'Flagship'], $items, "A gym edit that didn't rename shows the standard name.");
        $this->assertContains(['Banded Push-Up', 'The Cove'], $items, 'A renamed gym edit shows the gym name for it.');
        $this->assertContains(['Sandbag Shoulder', 'Flagship'], $items);
        $this->assertNotContains(['Sandbag Shoulder', 'Everyone'], $items);
    }

    #[Test]
    public function the_admin_list_is_sorted_by_the_names_it_shows(): void
    {
        $this->flagshipEdit();
        $this->flagshipOnly();
        $this->gymRecord('the-cove', 'banded_push_up', ['id' => 'banded_push_up', 'name' => 'Banded Push-Up']);
        Exercise::factory()->create(['canonical_name' => 'zercher_squat', 'name' => 'Zercher Squat', 'user_id' => null]);

        $items = $this->listItems($this->actingAs($this->admin())->get(route('exercises.index'))->assertOk());

        $this->assertSame([
            ['Banded Push-Up', 'The Cove'],
            ['Push-Up (Banded)', 'Everyone'],
            ['Push-Up (Banded)', 'Flagship'],
            ['Sandbag Shoulder', 'Flagship'],
            ['Zercher Squat', 'Everyone'],
        ], $items);
    }

    #[Test]
    public function the_standard_names_come_from_one_query(): void
    {
        foreach (range(1, 5) as $index) {
            Exercise::factory()->create(['canonical_name' => "standard_{$index}", 'name' => "Standard {$index}", 'user_id' => null]);
            $this->gymRecord('flagship', "standard_{$index}", ['id' => "standard_{$index}", 'aliases' => ["Gym {$index}"]]);
        }
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('exercises.index'))->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $items = $this->listItems($this->actingAs($admin)->get(route('exercises.index'))->assertOk());
        $standardNameQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], '"canonical_name" in'));
        DB::disableQueryLog();

        $this->assertContains(['Standard 3', 'Flagship'], $items);
        $this->assertCount(1, $standardNameQueries);
    }

    #[Test]
    public function a_non_admin_never_sees_a_gym_row(): void
    {
        $this->flagshipEdit();
        $this->flagshipOnly();
        $athlete = User::factory()->create();

        $this->actingAs($athlete)->get(route('exercises.index'))->assertForbidden();
        $this->assertSame([], Exercise::availableToUser($athlete->id)->whereNotNull('gym_id')->pluck('id')->all());
        $this->actingAs($athlete)->get(route('exercises.edit', $this->flagshipOnly()))->assertForbidden();
    }

    #[Test]
    public function the_edit_page_of_a_gym_edit_puts_each_field_in_its_section(): void
    {
        $row = $this->flagshipEdit();

        $response = $this->actingAs($this->admin())->get(route('exercises.edit', $row))->assertOk();

        $response->assertSee('Edit Exercise · Flagship');
        $this->assertContains('summary', $this->componentTypes($response), 'A gym row shows its usage summary (#80).');
        $quickActions = collect($response->viewData('data')['components'])->firstWhere('type', 'quick_actions');
        $this->assertSame(['Merge into standard'], array_column($quickActions['data']['actions'], 'text'), 'A gym row has only the button that takes it into the standard library (#100).');

        $sections = $this->formSections($response);
        $this->assertSame(['Set by Flagship', 'From the standard library', 'Reason'], array_keys($sections));
        $this->assertSame(['aliases', 'equipment', 'use_standard_equipment'], $sections['Set by Flagship']);
        $this->assertContains('name', $sections['From the standard library']);
        $this->assertContains('video', $sections['From the standard library']);
        $this->assertNotContains('log_type', $sections['From the standard library'], 'The log type is a read-only "Logs as" line (#128 S4).');
        $this->assertNotContains('equipment', $sections['From the standard library']);
        $this->assertNotContains('reason', [...$sections['Set by Flagship'], ...$sections['From the standard library']]);
        $this->assertSame(['reason'], $sections['Reason'], 'The reason is optional and kept apart from the record (#91).');

        $equipment = $this->formField($response, 'equipment');
        $this->assertSame('band, mat', $equipment['defaultValue']);
        $this->assertSame('Standard: band', $equipment['description']);
        $this->assertSame('Use the standard value', $this->formField($response, 'use_standard_equipment')['label']);

        $aliases = $this->formField($response, 'aliases');
        $this->assertSame('Band Push Up', $aliases['defaultValue']);
        $this->assertSame('Standard: Banded Pushup', $aliases['description']);

        $this->assertSame('Push-Up (Banded)', $this->formField($response, 'name')['defaultValue']);
        $this->assertSame('standard.mp4', $this->formField($response, 'video')['defaultValue']);
        $response->assertSee('Standard: band');
    }

    #[Test]
    public function the_edit_page_of_a_gym_only_exercise_has_one_section(): void
    {
        $row = $this->flagshipOnly();

        $response = $this->actingAs($this->admin())->get(route('exercises.edit', $row))->assertOk();

        $response->assertSee('Edit Exercise · Flagship');
        $sections = $this->formSections($response);
        $this->assertSame(["Flagship's exercise", 'Reason'], array_keys($sections), 'One section for the record, then the optional reason (#91).');
        $this->assertContains('name', $sections["Flagship's exercise"]);
        $this->assertContains('aliases', $sections["Flagship's exercise"]);
        $this->assertContains('weekly_limit', $sections["Flagship's exercise"]);
        $this->assertSame('Sandbag Shoulder', $this->formField($response, 'name')['defaultValue']);
        $this->assertSame('2', $this->formField($response, 'weekly_limit')['defaultValue']);
    }

    #[Test]
    public function a_save_keeps_what_differs_and_the_feed_sends_the_new_diff(): void
    {
        $row = $this->flagshipEdit();
        $before = $row->fresh()->updated_at;
        Carbon::setTestNow(Carbon::now()->addMinute());

        $response = $this->actingAs($this->admin())->put(route('exercises.update', $row), [
            'name' => 'Push-Up (Banded)',
            'aliases' => 'Band Push Up, Banded Pushup, Pushup Band',
            'equipment' => 'band, mat',
            'use_standard_equipment' => '1',
            'primary_muscles' => 'chest',
            'primary_movements' => 'push',
            'video' => 'flagship.mp4',
        ]);

        $response->assertRedirect(route('exercises.edit', $row));
        $response->assertSessionHasNoErrors();

        $row->refresh();
        $this->assertNull($row->name, 'A name equal to the standard is not the gym\'s.');
        $this->assertNull($row->equipment, '"Use the standard value" clears the field.');
        $this->assertNull($row->primary_muscles);
        $this->assertNull($row->log_type_override);
        $this->assertSame('banded', $row->log_type, 'The rules on the layered record: no override since #132.');
        $this->assertSame('flagship.mp4', $row->video, 'A different value becomes the gym\'s.');
        $this->assertSame(['Band Push Up', 'Pushup Band'], $row->aliases()->orderBy('id')->pluck('alias_name')->all());
        $this->assertTrue($row->updated_at->greaterThan($before));

        $this->assertSame(
            ['id' => 'banded_push_up', 'aliases' => ['Band Push Up', 'Pushup Band'], 'video' => 'flagship.mp4'],
            $this->feedRecord('flagship', 'banded_push_up'),
        );
    }

    #[Test]
    public function a_gym_field_saved_with_the_standard_value_is_cleared(): void
    {
        $row = $this->flagshipEdit();

        $this->actingAs($this->admin())->put(route('exercises.update', $row), [
            'equipment' => 'band',
            'aliases' => 'Band Push Up',
        ])->assertSessionHasNoErrors();

        $this->assertNull($row->fresh()->equipment);
        $this->assertSame(['id' => 'banded_push_up', 'aliases' => ['Band Push Up']], $this->feedRecord('flagship', 'banded_push_up'));
    }

    #[Test]
    public function a_save_of_a_gym_only_exercise_keeps_its_whole_record(): void
    {
        $row = $this->flagshipOnly();

        $this->actingAs($this->admin())->put(route('exercises.update', $row), [
            'name' => 'Sandbag To Shoulder',
            'aliases' => 'SB Shoulder',
            'equipment' => 'sandbag',
            'primary_muscles' => 'glutes, back',
            'weekly_limit' => '3',
        ])->assertSessionHasNoErrors();

        $this->assertSame([
            'id' => 'sandbag_shoulder',
            'name' => 'Sandbag To Shoulder',
            'aliases' => ['SB Shoulder'],
            'equipment' => ['sandbag'],
            'primaryMuscles' => ['glutes', 'back'],
            'weeklyLimit' => 3,
        ], $this->feedRecord('flagship', 'sandbag_shoulder'));
    }

    #[Test]
    public function a_value_that_does_not_fit_its_field_saves_nothing(): void
    {
        $row = $this->flagshipOnly();

        $this->actingAs($this->admin())->put(route('exercises.update', $row), [
            'name' => 'Sandbag Shoulder',
            'weekly_limit' => 'often',
        ])->assertSessionHasErrors('weekly_limit');

        $this->assertSame(2, $row->fresh()->weekly_limit);
    }

    #[Test]
    public function an_admin_who_is_not_an_editor_sees_the_page_read_only_and_cannot_save(): void
    {
        $row = $this->flagshipEdit();
        $admin = $this->admin(editor: false);

        $response = $this->actingAs($admin)->get(route('exercises.edit', $row))->assertOk();
        $response->assertSee('Only exercise library editors can change a gym exercise.');
        $response->assertDontSee('Update Exercise');

        $this->actingAs($admin)->put(route('exercises.update', $row), ['video' => 'other.mp4'])->assertForbidden();
        $this->assertNull($row->fresh()->video);
    }

    #[Test]
    public function a_gym_row_has_no_delete_but_an_editor_may_promote_or_merge_it(): void
    {
        $row = $this->flagshipOnly();
        $admin = $this->admin();

        $this->actingAs($admin)->delete(route('exercises.destroy', $row))->assertForbidden();
        $this->assertTrue($admin->can('promoteToGlobal', $row), 'An editor takes a gym exercise into the standard library (#100).');
        $this->assertTrue($admin->can('merge', $row), 'An editor merges a gym-only exercise into another standard exercise (#102).');
        $nonEditor = $this->admin(false);
        $this->assertFalse($nonEditor->can('promoteToGlobal', $row));
        $this->assertFalse($nonEditor->can('merge', $row));
        $this->assertNotNull($row->fresh());
    }

    #[Test]
    public function a_standard_exercise_keeps_its_page(): void
    {
        $this->flagshipEdit();

        $response = $this->actingAs($this->admin())->get(route('exercises.edit', $this->standard))->assertOk();

        $response->assertSee('name="reason"', false);
        $this->assertContains('summary', $this->componentTypes($response));
        $this->assertSame([], $this->formSections($response));
    }
}
