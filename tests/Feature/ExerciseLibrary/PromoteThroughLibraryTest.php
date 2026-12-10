<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\ExerciseLibraryExportService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\LiftLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #62 S1: Promote makes a user's exercise standard only through `ExerciseLibraryOpsService`, as one
 * `add` op with source `admin` and a required reason, so it lands in the change history, raises the
 * library version and reaches the apps' pull. Only an exercise-library editor may promote.
 */
class PromoteThroughLibraryTest extends TestCase
{
    use RefreshDatabase;

    private function admin(bool $editor): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$editor ? $user->email : 'someone-else@example.test']]);

        return $user;
    }

    private function usersExercise(): Exercise
    {
        $owner = User::factory()->create();

        return Exercise::factory()->create([
            'canonical_name' => 'bicep_curl_machine',
            'name' => 'Bicep Curl Machine',
            'log_type' => 'machine',
            'user_id' => $owner->id,
            'primary_muscles' => ['biceps'],
            'weekly_limit' => 2,
        ]);
    }

    #[Test]
    public function an_editors_promote_with_a_reason_writes_one_add_and_reaches_the_pull(): void
    {
        $exercise = $this->usersExercise();
        $log = LiftLog::factory()->create(['exercise_id' => $exercise->id, 'user_id' => $exercise->user_id]);
        $editor = $this->admin(true);
        Exercise::factory()->create(['canonical_name' => 'back_squat', 'name' => 'Back Squat', 'user_id' => null]);
        app(ExerciseLibraryOpsService::class)->apply(
            ['ops' => [['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]],
            false,
            ExerciseLibraryChangeSource::Command,
        );
        $since = ExerciseLibraryChange::currentVersion();
        $this->assertGreaterThan(0, $since);

        $response = $this->actingAs($editor)->post(route('exercises.promote', $exercise), ['reason' => 'a common machine']);

        $response->assertRedirect(route('exercises.edit', $exercise));
        $response->assertSessionHasNoErrors();

        $promoted = $exercise->fresh();
        $this->assertNull($promoted->user_id);
        $this->assertSame($exercise->id, Exercise::query()->global()->where('canonical_name', 'bicep_curl_machine')->sole()->id);
        $this->assertSame($exercise->id, $log->fresh()->exercise_id);

        $row = ExerciseLibraryChange::query()->where('id', '>', $since)->sole();
        $this->assertSame('add', $row->op);
        $this->assertSame('admin', $row->source);
        $this->assertSame($editor->id, $row->user_id);
        $this->assertSame('bicep_curl_machine', $row->canonical_name);
        $this->assertSame('a common machine', $row->reason);
        $this->assertNull($row->before);
        $this->assertSame('Bicep Curl Machine', $row->after['name']);
        $this->assertArrayNotHasKey('logType', $row->after);
        $this->assertSame(['biceps'], $row->after['primaryMuscles']);
        $this->assertSame(2, $row->after['weeklyLimit']);
        $this->assertSame($since + 1, ExerciseLibraryChange::currentVersion());

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->getJson("/api/sync/library?since={$since}")
            ->assertOk()
            ->assertExactJson([
                'version' => $since + 1,
                'mark' => ExerciseLibraryChange::historyMark(),
                'full' => false,
                'records' => [app(ExerciseLibraryExportService::class)->record($promoted)],
                'merged' => [],
            ]);
    }

    #[Test]
    public function a_promote_without_a_reason_is_refused_and_changes_nothing(): void
    {
        $exercise = $this->usersExercise();

        $response = $this->actingAs($this->admin(true))->post(route('exercises.promote', $exercise), ['reason' => '']);

        $response->assertSessionHasErrors('reason');
        $this->assertSame($exercise->user_id, $exercise->fresh()->user_id);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function an_admin_who_is_not_a_library_editor_cannot_promote(): void
    {
        $exercise = $this->usersExercise();

        $this->actingAs($this->admin(false))
            ->post(route('exercises.promote', $exercise), ['reason' => 'a common machine'])
            ->assertForbidden();

        $this->assertSame($exercise->user_id, $exercise->fresh()->user_id);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function a_promote_onto_an_id_a_standard_record_holds_shows_the_refusal_and_changes_nothing(): void
    {
        Exercise::factory()->create([
            'canonical_name' => 'bicep_curl_machine',
            'name' => 'Machine Bicep Curl',
            'user_id' => null,
        ]);
        $exercise = $this->usersExercise();

        $response = $this->actingAs($this->admin(true))->post(route('exercises.promote', $exercise), ['reason' => 'a common machine']);

        $response->assertSessionHasErrors('library');
        $this->assertStringContainsString('bicep_curl_machine', session('errors')->first('library'));
        $this->assertSame($exercise->user_id, $exercise->fresh()->user_id);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function a_promote_the_ops_service_refuses_shows_its_message_and_changes_nothing(): void
    {
        $exercise = $this->usersExercise();
        $exercise->forceFill(['weekly_limit' => 0])->save();

        $response = $this->actingAs($this->admin(true))->post(route('exercises.promote', $exercise), ['reason' => 'a common machine']);

        $response->assertSessionHasErrors('library');
        $this->assertStringContainsString('weeklyLimit holds 0', session('errors')->first('library'));
        $this->assertSame($exercise->user_id, $exercise->fresh()->user_id);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function a_promote_onto_a_former_id_of_a_standard_record_is_refused(): void
    {
        Exercise::factory()->create([
            'canonical_name' => 'machine_curl',
            'name' => 'Machine Curl',
            'user_id' => null,
            'former_ids' => ['bicep_curl_machine'],
        ]);

        $this->assertPromoteRefusedNaming($this->usersExercise(), 'machine_curl');
    }

    #[Test]
    public function a_promote_carrying_an_alias_a_standard_record_holds_is_refused(): void
    {
        $holder = Exercise::factory()->create(['canonical_name' => 'machine_curl', 'name' => 'Machine Curl', 'user_id' => null]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $holder->id, 'alias_name' => 'Preacher Machine']);
        $exercise = $this->usersExercise();
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $exercise->id, 'alias_name' => 'preacher machine']);

        $this->assertPromoteRefusedNaming($exercise, 'machine_curl');
    }

    private function assertPromoteRefusedNaming(Exercise $exercise, string $holder): void
    {
        $response = $this->actingAs($this->admin(true))->post(route('exercises.promote', $exercise), ['reason' => 'a common machine']);

        $response->assertSessionHasErrors('library');
        $this->assertStringContainsString($holder, session('errors')->first('library'));
        $this->assertSame($exercise->user_id, $exercise->fresh()->user_id);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function the_edit_page_asks_an_editor_for_a_promote_reason_and_hides_promote_from_a_non_editor(): void
    {
        $exercise = $this->usersExercise();

        $this->actingAs($this->admin(true))->get(route('exercises.edit', $exercise))
            ->assertOk()
            ->assertSee(route('exercises.promote', $exercise), false)
            ->assertSee('name="reason"', false);

        $this->actingAs($this->admin(false))->get(route('exercises.edit', $exercise))
            ->assertOk()
            ->assertDontSee(route('exercises.promote', $exercise), false);
    }
}
