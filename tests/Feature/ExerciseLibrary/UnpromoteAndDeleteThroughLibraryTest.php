<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #62 S2: the library has no op that takes a record out, so Unpromote and Delete refuse a standard
 * exercise, change nothing and leave the library version as it was. Only an exercise-library editor
 * gets as far as the refusal; any other admin is forbidden. Deleting a user's own exercise is unchanged.
 */
class UnpromoteAndDeleteThroughLibraryTest extends TestCase
{
    use RefreshDatabase;

    private function admin(bool $editor): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$editor ? $user->email : 'someone-else@example.test']]);

        return $user;
    }

    /**
     * A standard exercise with one change already in its history, so the version is above zero.
     */
    private function standardExercise(): Exercise
    {
        $exercise = Exercise::factory()->create([
            'canonical_name' => 'back_squat',
            'name' => 'Back Squat',
            'user_id' => null,
        ]);
        app(ExerciseLibraryOpsService::class)->apply(
            ['ops' => [['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]],
            false,
            ExerciseLibraryChangeSource::Command,
        );
        $this->assertGreaterThan(0, ExerciseLibraryChange::currentVersion());

        return $exercise;
    }

    #[Test]
    public function an_editors_unpromote_of_a_standard_exercise_is_refused_and_changes_nothing(): void
    {
        $exercise = $this->standardExercise();
        $owner = User::factory()->create();
        LiftLog::factory()->create(['exercise_id' => $exercise->id, 'user_id' => $owner->id]);
        $version = ExerciseLibraryChange::currentVersion();

        $response = $this->actingAs($this->admin(true))
            ->from(route('exercises.edit', $exercise))
            ->post(route('exercises.unpromote', $exercise));

        $response->assertRedirect(route('exercises.edit', $exercise));
        $response->assertSessionHasErrors('library');
        $this->assertStringContainsString('changed through the library', session('errors')->first('library'));
        $this->assertNull($exercise->fresh()->user_id);
        $this->assertSame($version, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function an_admin_who_is_not_a_library_editor_cannot_unpromote(): void
    {
        $exercise = $this->standardExercise();
        $version = ExerciseLibraryChange::currentVersion();

        $this->actingAs($this->admin(false))
            ->post(route('exercises.unpromote', $exercise))
            ->assertForbidden();

        $this->assertNull($exercise->fresh()->user_id);
        $this->assertSame($version, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function an_editors_delete_of_a_standard_exercise_is_refused_and_changes_nothing(): void
    {
        $exercise = $this->standardExercise();
        $version = ExerciseLibraryChange::currentVersion();

        $response = $this->actingAs($this->admin(true))
            ->from(route('exercises.edit', $exercise))
            ->delete(route('exercises.destroy', $exercise));

        $response->assertRedirect(route('exercises.edit', $exercise));
        $response->assertSessionHasErrors('library');
        $this->assertStringContainsString('changed through the library', session('errors')->first('library'));
        $this->assertNotSoftDeleted($exercise);
        $this->assertSame($version, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function an_admin_who_is_not_a_library_editor_cannot_delete_a_standard_exercise(): void
    {
        $exercise = $this->standardExercise();
        $version = ExerciseLibraryChange::currentVersion();

        $this->actingAs($this->admin(false))
            ->delete(route('exercises.destroy', $exercise))
            ->assertForbidden();

        $this->assertNotSoftDeleted($exercise);
        $this->assertSame($version, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function a_user_still_deletes_their_own_exercise(): void
    {
        $this->standardExercise();
        $version = ExerciseLibraryChange::currentVersion();
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => $user->id]);

        $this->actingAs($user)
            ->delete(route('exercises.destroy', $exercise))
            ->assertRedirect(route('exercises.index'))
            ->assertSessionHasNoErrors();

        $this->assertSoftDeleted($exercise);
        $this->assertSame($version, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function an_admin_still_deletes_a_users_exercise(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => $user->id]);

        $this->actingAs($this->admin(false))
            ->delete(route('exercises.destroy', $exercise))
            ->assertRedirect(route('exercises.index'));

        $this->assertSoftDeleted($exercise);
    }

    #[Test]
    public function the_edit_page_of_a_standard_exercise_hides_unpromote_and_disables_delete(): void
    {
        $exercise = $this->standardExercise();

        $this->actingAs($this->admin(true))->get(route('exercises.edit', $exercise))
            ->assertOk()
            ->assertDontSee(route('exercises.unpromote', $exercise), false)
            ->assertSee('title="A standard exercise is changed through the library', false);
    }
}
