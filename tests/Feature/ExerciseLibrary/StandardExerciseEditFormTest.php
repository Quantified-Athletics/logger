<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\RecordFields;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * L3 (#58): Logger's exercise edit page edits every record field of a standard exercise, with a
 * required reason. A save is one `update` op through `ExerciseLibraryOpsService`, so it lands in the
 * change history as `admin`. Only an exercise-library editor may save one.
 */
class StandardExerciseEditFormTest extends TestCase
{
    use RefreshDatabase;

    private function standard(): Exercise
    {
        $exercise = Exercise::factory()->create([
            'canonical_name' => 'back_squat',
            'name' => 'Back Squat',
            'log_type' => 'barbell',
            'user_id' => null,
            'video' => 'squat.mp4',
            'primary_muscles' => ['quads'],
            'weekly_limit' => 2,
        ]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $exercise->id, 'alias_name' => 'Squat']);

        return $exercise;
    }

    /**
     * A library editor: an Admin on the editor list (#138).
     */
    private function editor(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$user->email]]);

        return $user;
    }

    private function nonEditorAdmin(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => ['someone-else@example.test']]);

        return $user;
    }

    #[Test]
    public function the_edit_page_shows_every_record_field_and_a_reason(): void
    {
        $exercise = $this->standard();

        $response = $this->actingAs($this->editor())->get(route('exercises.edit', $exercise));

        $response->assertOk();
        foreach (RecordFields::SETTABLE as $field => $definition) {
            if ($field === 'logType') {
                continue;
            }
            $response->assertSee('name="'.($definition['column'] ?? 'aliases').'"', false);
        }
        $response->assertDontSee('name="log_type"', false);
        $response->assertSee('Logs as: Barbell', false);
        $response->assertSee('name="reason"', false);
        $response->assertSee('name="description"', false);
        $response->assertSee('name="show_in_feed"', false);
        $response->assertSee('value="squat.mp4"', false);
        $response->assertSee('value="Squat"', false);
    }

    #[Test]
    public function an_editors_save_writes_one_admin_history_row_and_raises_the_library_version(): void
    {
        $exercise = $this->standard();
        $editor = $this->editor();
        $this->assertSame(0, ExerciseLibraryChange::currentVersion());

        $response = $this->actingAs($editor)->put(route('exercises.update', $exercise), [
            'name' => 'Barbell Back Squat',
            'log_type' => 'barbell',
            'description' => 'Squat with a bar',
            'aliases' => 'Squat, BB Squat',
            'video' => '',
            'primary_muscles' => 'quads, glutes',
            'equipment' => 'band|cable-machine, wall',
            'regions_loaded' => "lower=heavy\nupper=",
            'weekly_limit' => '3',
            'generator_eligible' => 'true',
            'reason' => 'fuller record',
        ]);

        $response->assertRedirect(route('exercises.edit', $exercise));
        $response->assertSessionHasNoErrors();

        $row = ExerciseLibraryChange::query()->sole();
        $this->assertSame('update', $row->op);
        $this->assertSame('admin', $row->source);
        $this->assertSame($editor->id, $row->user_id);
        $this->assertSame('back_squat', $row->canonical_name);
        $this->assertSame('fuller record', $row->reason);
        $this->assertSame('Back Squat', $row->before['name']);
        $this->assertSame('squat.mp4', $row->before['video']);
        $this->assertSame('Barbell Back Squat', $row->after['name']);
        $this->assertNull($row->after['video']);
        $this->assertSame(['quads', 'glutes'], $row->after['primaryMuscles']);
        $this->assertSame([['band', 'cable-machine'], 'wall'], $row->after['equipment']);
        $this->assertSame(['lower' => 'heavy', 'upper' => null], $row->after['regionsLoaded']);
        $this->assertSame(3, $row->after['weeklyLimit']);
        $this->assertTrue($row->after['generatorEligible']);
        $this->assertSame(['BB Squat', 'Squat'], $row->after['aliases']);
        $this->assertSame(1, ExerciseLibraryChange::currentVersion());

        $this->assertSame('Squat with a bar', $exercise->fresh()->description);
    }

    #[Test]
    public function the_op_holds_only_the_changed_fields(): void
    {
        $exercise = $this->standard();

        $this->actingAs($this->editor())->put(route('exercises.update', $exercise), [
            'name' => 'Back Squat',
            'log_type' => 'barbell',
            'aliases' => 'Squat',
            'video' => 'squat.mp4',
            'primary_muscles' => 'quads',
            'weekly_limit' => '2',
            'motion' => 'squat',
            'description' => $exercise->description,
            'reason' => 'add a motion',
        ])->assertSessionHasNoErrors();

        $activity = $exercise->fresh()->activities()->where('description', 'add a motion')->sole();
        $this->assertSame(['motion'], array_keys($activity->properties['attributes']));
        $this->assertSame(1, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function a_save_without_a_reason_fails_and_saves_nothing(): void
    {
        $exercise = $this->standard();

        $this->actingAs($this->editor())->put(route('exercises.update', $exercise), [
            'name' => 'Barbell Back Squat',
            'log_type' => 'barbell',
            'reason' => '',
        ])->assertSessionHasErrors('reason');

        $this->assertSame('Back Squat', $exercise->fresh()->name);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function a_refusal_shows_the_services_message_and_saves_nothing(): void
    {
        $exercise = $this->standard();

        $response = $this->actingAs($this->editor())->put(route('exercises.update', $exercise), [
            'name' => 'Barbell Back Squat',
            'log_type' => 'barbell',
            'description' => 'Changed',
            'weekly_limit' => 'lots',
            'reason' => 'bad number',
        ]);

        $response->assertSessionHasErrors('library');
        $this->assertStringContainsString('weeklyLimit holds', session('errors')->first('library'));
        $this->assertSame('Back Squat', $exercise->fresh()->name);
        $this->assertNotSame('Changed', $exercise->fresh()->description);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function an_editor_who_is_also_an_admin_saves_through_the_service(): void
    {
        $exercise = $this->standard();

        $this->actingAs($this->editor())->put(route('exercises.update', $exercise), [
            'name' => 'Barbell Back Squat',
            'log_type' => 'barbell',
            'reason' => 'clearer name',
        ])->assertSessionHasNoErrors();

        $this->assertSame('admin', ExerciseLibraryChange::query()->sole()->source);
    }

    #[Test]
    public function an_admin_who_is_not_an_editor_gets_403_on_save_and_a_read_only_page(): void
    {
        $exercise = $this->standard();
        $admin = $this->nonEditorAdmin();

        $this->actingAs($admin)->put(route('exercises.update', $exercise), [
            'name' => 'Barbell Back Squat',
            'log_type' => 'barbell',
            'reason' => 'clearer name',
        ])->assertForbidden();

        $this->assertSame('Back Squat', $exercise->fresh()->name);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());

        $page = $this->actingAs($admin)->get(route('exercises.edit', $exercise));
        $page->assertOk();
        $page->assertSee('Only exercise library editors can change a standard exercise.');
        $page->assertDontSee('Update Exercise');
    }

    /**
     * @return array<string, string> the text the edit page puts in each field
     */
    private function formValues(User $user, Exercise $exercise): array
    {
        $components = $this->actingAs($user)->get(route('exercises.edit', $exercise))->viewData('data')['components'];
        $form = collect($components)->firstWhere('type', 'form');

        return collect($form['data']['numericFields'])
            ->mapWithKeys(fn (array $field): array => [$field['name'] => (string) $field['defaultValue']])
            ->all();
    }

    #[Test]
    public function an_alias_holding_a_comma_survives_a_save_of_another_field(): void
    {
        $exercise = $this->standard();
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $exercise->id, 'alias_name' => 'Squat, Back (2" Heels)']);
        $editor = $this->editor();
        $values = $this->formValues($editor, $exercise);

        $this->put(route('exercises.update', $exercise), [...$values, 'motion' => 'squat', 'reason' => 'add a motion'])
            ->assertSessionHasNoErrors();

        $row = ExerciseLibraryChange::query()->sole();
        $this->assertSame(['Squat', 'Squat, Back (2" Heels)'], $row->after['aliases']);

        $values = $this->formValues($editor, $exercise);
        $this->put(route('exercises.update', $exercise), [...$values, 'aliases' => $values['aliases'].', BB Squat', 'reason' => 'add an alias'])
            ->assertSessionHasNoErrors();

        $this->assertSame(
            ['BB Squat', 'Squat', 'Squat, Back (2" Heels)'],
            ExerciseLibraryChange::query()->latest('id')->first()->after['aliases'],
        );
    }

    #[Test]
    public function saving_the_form_as_shown_changes_no_record_field(): void
    {
        $exercise = $this->standard();
        $exercise->update([
            'equipment' => [['band'], 'wall'],
            'tags' => ['push, pull'],
            'regions_loaded' => ['upper' => null, 'lower' => 'heavy'],
            'generator_eligible' => false,
            'record_created_at' => '2026-01-02T03:04:05.678Z',
        ]);
        $editor = $this->editor();
        $values = $this->formValues($editor, $exercise);
        $values['regions_loaded'] = str_replace("\n", "\r\n", $values['regions_loaded']);

        $this->put(route('exercises.update', $exercise), [...$values, 'reason' => 'nothing'])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function a_user_exercise_still_saves_as_before_without_a_reason_or_history(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => $user->id, 'name' => 'My Lift', 'log_type' => null, 'equipment' => ['barbell']]);

        $page = $this->actingAs($user)->get(route('exercises.edit', $exercise));
        $page->assertOk();
        $page->assertDontSee('name="reason"', false);

        $this->actingAs($user)->put(route('exercises.update', $exercise), [
            'name' => 'My Better Lift',
            'description' => 'Mine',
            'equipment_choice' => 'kettlebell',
            'show_in_feed' => '1',
        ])->assertRedirect(route('exercises.edit', $exercise));

        $exercise->refresh();
        $this->assertSame('My Better Lift', $exercise->name);
        $this->assertSame('kettlebell', $exercise->log_type);
        $this->assertTrue((bool) $exercise->show_in_feed);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function the_form_shows_again_after_a_save_with_empty_reason_and_description(): void
    {
        $exercise = $this->standard();

        $response = $this->actingAs($this->editor())
            ->from(route('exercises.edit', $exercise))
            ->followingRedirects()
            ->put(route('exercises.update', $exercise), [
                'name' => 'Back Squat',
                'log_type' => 'barbell',
                'description' => '',
                'reason' => '',
            ]);

        $response->assertOk();
        $response->assertSee('name="reason"', false);
        $response->assertSee('Give a reason', false);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function a_user_exercise_form_shows_again_after_a_save_with_empty_name_and_description(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => $user->id, 'name' => 'My Lift', 'log_type' => 'barbell']);

        $response = $this->actingAs($user)
            ->from(route('exercises.edit', $exercise))
            ->followingRedirects()
            ->put(route('exercises.update', $exercise), [
                'name' => '',
                'description' => '',
                'log_type' => 'barbell',
            ]);

        $response->assertOk();
        $response->assertSee('name="name"', false);
        $this->assertSame('My Lift', $exercise->fresh()->name);
    }
}
