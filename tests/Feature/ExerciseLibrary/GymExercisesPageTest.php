<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #100 S3: a library editor finds every gym exercise on the gym exercises page, linked from the exercises
 * index, and takes one into the standard library from its edit page: "Add to standard library" on a
 * gym-only exercise, naming the log type it will get, and "Merge into standard" on a gym edit. Both post to
 * `exercises.promote` with a reason. A non-editor sees neither the page nor the buttons, and the edit pages
 * of standard and athletes' exercises are unchanged.
 */
class GymExercisesPageTest extends TestCase
{
    use RefreshDatabase;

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
            'log_type' => null,
            'equipment' => ['band'],
            'primary_muscles' => ['chest'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function gymRecord(string $gymId, string $exerciseId, array $record): Exercise
    {
        $service = app(GymExerciseRecordService::class);

        return $service->save($gymId, $exerciseId, $record, $service->standardRecordsFor([$exerciseId])[$exerciseId] ?? null, Carbon::now(), ExerciseLibraryChangeSource::Prism);
    }

    /**
     * A gym edit that keeps the standard name: the gym row holds no name of its own.
     */
    private function unnamedEdit(string $gymId): Exercise
    {
        return $this->gymRecord($gymId, 'banded_push_up', [
            'id' => 'banded_push_up',
            'name' => 'Push-Up (Banded)',
            'equipment' => ['band', 'mat'],
            'primaryMuscles' => ['chest'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function gymOnly(string $gymId, string $exerciseId, string $name, array $extra = []): Exercise
    {
        return $this->gymRecord($gymId, $exerciseId, [
            'id' => $exerciseId,
            'name' => $name,
            'equipment' => ['barbell'],
            'primaryMuscles' => ['back'],
            ...$extra,
        ]);
    }

    private function admin(bool $editor = true): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$editor ? $user->email : 'someone-else@example.test']]);

        return $user;
    }

    private function logOn(Exercise $exercise, int $count = 1): void
    {
        $athlete = User::factory()->create();

        for ($i = 0; $i < $count; $i++) {
            LiftLog::create([
                'user_id' => $athlete->id,
                'exercise_id' => $exercise->id,
                'log_type' => $exercise->log_type,
                'logged_at' => Carbon::now()->subDays($i + 1),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function pageComponent(TestResponse $response, string $type): array
    {
        $component = collect($response->viewData('data')['components'])->firstWhere('type', $type);
        $this->assertNotNull($component, "The page has no {$type} component.");

        return $component['data'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function quickActions(TestResponse $response): array
    {
        return $this->pageComponent($response, 'quick_actions')['actions'];
    }

    /**
     * @return list<string>
     */
    private function componentTypes(TestResponse $response): array
    {
        return collect($response->viewData('data')['components'])->pluck('type')->all();
    }

    #[Test]
    public function the_page_lists_every_live_gym_exercise_by_gym_then_name_with_its_badges_and_log_count(): void
    {
        $coveEdit = $this->unnamedEdit('the-cove');
        $coveOnly = $this->gymOnly('the-cove', 'atlas_stone', 'Atlas Stone');
        $flagshipRenamed = $this->gymRecord('flagship', 'banded_push_up', [
            'id' => 'banded_push_up',
            'name' => 'Band Push-Up',
            'equipment' => ['band'],
            'primaryMuscles' => ['chest'],
        ]);
        $flagshipOnly = $this->gymOnly('flagship', 'sandbag_shoulder', 'Sandbag Shoulder');
        $retired = $this->gymOnly('flagship', 'yoke_walk', 'Yoke Walk');
        $this->logOn($retired, 2);
        app(GymExerciseRecordService::class)->retire('flagship', 'yoke_walk', now(), ExerciseLibraryChangeSource::Prism);
        $this->gymOnly('flagship', 'old_thing', 'Old Thing');
        app(GymExerciseRecordService::class)->remove('flagship', 'old_thing', now(), null, ExerciseLibraryChangeSource::Prism);
        $this->logOn($flagshipOnly, 1);

        $response = $this->actingAs($this->admin())->get(route('exercises.gym'))->assertOk();
        $rows = $this->pageComponent($response, 'table')['rows'];

        $this->assertSame(
            [$flagshipRenamed->id, $flagshipOnly->id, $retired->id, $coveOnly->id, $coveEdit->id],
            array_column($rows, 'id'),
            'One row per live gym exercise, by gym, then name; a soft-deleted one is left out.',
        );

        $byId = collect($rows)->keyBy('id');
        $badges = fn (int $id): array => array_column($byId[$id]['badges'] ?? [], 'text');

        $this->assertSame('Band Push-Up', $byId[$flagshipRenamed->id]['line1']);
        $this->assertSame('Flagship · banded_push_up', $byId[$flagshipRenamed->id]['line2']);
        $this->assertSame(['Edit'], $badges($flagshipRenamed->id));

        $this->assertSame('Sandbag Shoulder', $byId[$flagshipOnly->id]['line1']);
        $this->assertSame('Flagship · sandbag_shoulder', $byId[$flagshipOnly->id]['line2']);
        $this->assertSame('1 lift log', $byId[$flagshipOnly->id]['line3']);
        $this->assertSame(['Gym-only'], $badges($flagshipOnly->id));

        $this->assertSame('2 lift logs', $byId[$retired->id]['line3']);
        $this->assertSame(['Gym-only', 'Retired'], $badges($retired->id));

        $this->assertSame('Push-Up (Banded)', $byId[$coveEdit->id]['line1'], 'An unnamed edit shows the standard name.');
        $this->assertSame('The Cove · banded_push_up', $byId[$coveEdit->id]['line2']);
        $this->assertSame('0 lift logs', $byId[$coveEdit->id]['line3']);
        $this->assertSame(['Edit'], $badges($coveEdit->id));

        $this->assertSame(route('exercises.edit', $flagshipOnly), $byId[$flagshipOnly->id]['clickableUrl']);
        $this->assertSame(route('exercises.edit', $retired), $byId[$retired->id]['clickableUrl']);
    }

    #[Test]
    public function the_exercises_index_links_the_page_for_an_editor_only(): void
    {
        $this->actingAs($this->admin())->get(route('exercises.index'))->assertOk()
            ->assertSee(route('exercises.gym'));

        $this->actingAs($this->admin(editor: false))->get(route('exercises.index'))->assertOk()
            ->assertDontSee(route('exercises.gym'));
    }

    #[Test]
    public function a_non_editor_is_refused_the_page(): void
    {
        $this->actingAs($this->admin(editor: false))->get(route('exercises.gym'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('exercises.gym'))->assertForbidden();
    }

    #[Test]
    public function a_gym_only_exercise_offers_add_to_standard_library_naming_the_log_type_the_rules_give(): void
    {
        $row = $this->gymOnly('flagship', 'sandbag_shoulder', 'Sandbag Shoulder');

        $actions = $this->quickActions($this->actingAs($this->admin())->get(route('exercises.edit', $row))->assertOk());

        $this->assertSame(['Add to standard library', 'Merge into another exercise'], array_column($actions, 'text'), 'No Delete; the merge link is #102.');
        $this->assertSame('form', $actions[0]['type']);
        $this->assertSame('Add to standard library', $actions[0]['text']);
        $this->assertSame(route('exercises.promote', $row), $actions[0]['action']);
        $this->assertSame('POST', $actions[0]['method']);
        $this->assertArrayHasKey('reason', $actions[0]['textFields']);
        $this->assertStringContainsString('barbell', $actions[0]['confirm'], 'The rules give a barbell exercise the barbell log type.');
    }

    #[Test]
    public function a_gym_only_exercise_promotes_with_the_log_type_its_own_record_resolves_to(): void
    {
        $row = $this->gymOnly('flagship', 'sandbag_shoulder', 'Sandbag Shoulder');
        $row->forceFill(['equipment' => null, 'motion' => 'isometric'])->save();

        $actions = $this->quickActions($this->actingAs($this->admin())->get(route('exercises.edit', $row))->assertOk());

        $this->assertStringContainsString('static-hold', $actions[0]['confirm']);
        $this->assertStringNotContainsString('barbell', $actions[0]['confirm']);
    }

    #[Test]
    public function a_retired_gym_only_exercise_can_still_be_added(): void
    {
        $row = $this->gymOnly('flagship', 'yoke_walk', 'Yoke Walk');
        $this->logOn($row);
        app(GymExerciseRecordService::class)->retire('flagship', 'yoke_walk', now(), ExerciseLibraryChangeSource::Prism);

        $actions = $this->quickActions($this->actingAs($this->admin())->get(route('exercises.edit', $row->fresh()))->assertOk());

        $this->assertSame(['Add to standard library', 'Merge into another exercise'], array_column($actions, 'text'));
    }

    #[Test]
    public function a_gym_edit_offers_merge_into_standard(): void
    {
        $row = $this->unnamedEdit('flagship');

        $actions = $this->quickActions($this->actingAs($this->admin())->get(route('exercises.edit', $row))->assertOk());

        $this->assertCount(1, $actions);
        $this->assertSame('Merge into standard', $actions[0]['text']);
        $this->assertSame(route('exercises.promote', $row), $actions[0]['action']);
        $this->assertSame('POST', $actions[0]['method']);
        $this->assertArrayHasKey('reason', $actions[0]['textFields']);
        $this->assertNotEmpty($actions[0]['confirm']);
    }

    #[Test]
    public function the_buttons_post_through_to_the_standard_exercise(): void
    {
        $editor = $this->admin();
        $row = $this->gymOnly('flagship', 'sandbag_shoulder', 'Sandbag Shoulder');

        $this->actingAs($editor)->post(route('exercises.promote', $row), ['reason' => 'every gym has one'])
            ->assertRedirect(route('exercises.edit', $row))
            ->assertSessionHas('success');
        $this->assertNull($row->fresh()->gym_id);

        $edit = $this->unnamedEdit('the-cove');
        $this->actingAs($editor)->post(route('exercises.promote', $edit), ['reason' => 'mats everywhere'])
            ->assertRedirect(route('exercises.edit', $this->standard))
            ->assertSessionHas('success');
    }

    #[Test]
    public function a_non_editor_admin_sees_no_button_on_a_gym_exercise(): void
    {
        $admin = $this->admin(editor: false);

        foreach ([$this->gymOnly('flagship', 'sandbag_shoulder', 'Sandbag Shoulder'), $this->unnamedEdit('flagship')] as $row) {
            $response = $this->actingAs($admin)->get(route('exercises.edit', $row))->assertOk();

            $this->assertNotContains('quick_actions', $this->componentTypes($response));
            $response->assertDontSee('Add to standard library');
            $response->assertDontSee('Merge into standard');
        }
    }

    #[Test]
    public function standard_and_athlete_edit_pages_are_unchanged(): void
    {
        $editor = $this->admin();

        $standardActions = $this->quickActions($this->actingAs($editor)->get(route('exercises.edit', $this->standard))->assertOk());
        $this->assertSame(['Delete'], array_column($standardActions, 'text'));

        $athletes = Exercise::factory()->create(['user_id' => User::factory()->create()->id, 'name' => 'My Lift']);
        $athleteActions = $this->quickActions($this->actingAs($editor)->get(route('exercises.edit', $athletes))->assertOk());
        $texts = array_column($athleteActions, 'text');

        $this->assertSame('Promote', $texts[0]);
        $this->assertSame('Delete', end($texts));
        $this->assertNotContains('Add to standard library', $texts);
        $this->assertNotContains('Merge into standard', $texts);
        $this->assertSame('Are you sure you want to add this exercise to the standard library?', $athleteActions[0]['confirm']);
    }
}
