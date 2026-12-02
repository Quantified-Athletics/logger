<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryEditors;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #138 S1: one library-editor check. Only an Admin whose e-mail is on `exercise_library.editors` may change
 * the standard library, on the web and through sync alike. The list alone is not enough, nor is the role.
 */
class LibraryEditorIsAnAdminOnTheListTest extends TestCase
{
    use RefreshDatabase;

    private Exercise $standard;

    private Exercise $gymEdit;

    private Exercise $gymOnly;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);

        $this->standard = Exercise::factory()->create([
            'canonical_name' => 'back_squat',
            'name' => 'Back Squat',
            'log_type' => 'barbell',
            'user_id' => null,
        ]);

        $records = app(GymExerciseRecordService::class);
        $this->gymEdit = $records->save('flagship', 'back_squat', [
            'id' => 'back_squat',
            'name' => 'Back Squat',
            'equipment' => ['barbell', 'rack'],
        ], $records->standardRecordsFor(['back_squat'])['back_squat'], Carbon::now());
        $this->gymOnly = $records->save('flagship', 'sandbag_shoulder', [
            'id' => 'sandbag_shoulder',
            'name' => 'Sandbag Shoulder',
            'equipment' => ['sandbag'],
        ], null, Carbon::now());
    }

    private function user(bool $admin, bool $listed): User
    {
        $user = User::factory()->create();
        if ($admin) {
            $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        }
        config(['exercise_library.editors' => [$listed ? $user->email : 'someone-else@example.test']]);

        return $user;
    }

    #[Test]
    public function includes_takes_both_the_admin_role_and_the_list(): void
    {
        $this->assertFalse(ExerciseLibraryEditors::includes($this->user(admin: false, listed: true)));
        $this->assertFalse(ExerciseLibraryEditors::includes($this->user(admin: true, listed: false)));
        $this->assertFalse(ExerciseLibraryEditors::includes($this->user(admin: false, listed: false)));
        $this->assertTrue(ExerciseLibraryEditors::includes($this->user(admin: true, listed: true)));
        $this->assertFalse(ExerciseLibraryEditors::includes(null));
    }

    #[Test]
    public function library_ops_refuse_an_allowlisted_non_admin_and_an_unlisted_admin(): void
    {
        foreach ([[false, true], [true, false]] as [$admin, $listed]) {
            Sanctum::actingAs($this->user($admin, $listed), ['*']);

            $this->postJson('/api/sync/library/ops', [
                'source' => 'prism',
                'ops' => [['op' => 'update', 'id' => 'back_squat', 'set' => ['name' => 'Squat'], 'reason' => 'shorter']],
            ])->assertForbidden();
        }

        $this->assertSame('Back Squat', $this->standard->fresh()->name);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function library_ops_let_an_admin_on_the_list_through(): void
    {
        Sanctum::actingAs($this->user(admin: true, listed: true), ['*']);

        $this->postJson('/api/sync/library/ops', [
            'source' => 'prism',
            'ops' => [['op' => 'update', 'id' => 'back_squat', 'set' => ['name' => 'Squat'], 'reason' => 'shorter']],
        ])->assertOk();

        $this->assertSame('Squat', $this->standard->fresh()->name);
    }

    #[Test]
    public function an_allowlisted_non_admin_is_allowed_on_none_of_the_web_routes(): void
    {
        $this->actingAs($this->user(admin: false, listed: true));

        $this->get(route('exercises.gym'))->assertForbidden();
        $this->get(route('exercises.edit', $this->standard))->assertForbidden();
        $this->put(route('exercises.update', $this->standard), ['name' => 'Squat', 'reason' => 'shorter'])->assertForbidden();
        $this->get(route('exercises.edit', $this->gymEdit))->assertForbidden();
        $this->put(route('exercises.update', $this->gymEdit), ['name' => 'Squat', 'reason' => 'shorter'])->assertForbidden();
        $this->delete(route('exercises.destroy', $this->standard))->assertForbidden();
        $this->post(route('exercises.unpromote', $this->standard))->assertForbidden();
        $this->post(route('exercises.promote', $this->gymOnly), ['reason' => 'promote'])->assertForbidden();
        $this->post(route('exercises.promote', $this->gymEdit), ['reason' => 'merge'])->assertForbidden();
        $this->get(route('exercises.show-merge', $this->gymOnly))->assertForbidden();
        $this->post(route('exercises.merge', $this->gymOnly), ['target_exercise_id' => $this->standard->id, 'reason' => 'merge into'])->assertForbidden();

        $this->assertSame('Back Squat', $this->standard->fresh()->name);
        $this->assertSame(0, ExerciseLibraryChange::query()->whereNull('gym_id')->count());
    }

    #[Test]
    public function an_admin_not_on_the_list_may_change_nothing_on_the_web(): void
    {
        $this->actingAs($this->user(admin: true, listed: false));

        $this->get(route('exercises.gym'))->assertForbidden();
        $this->put(route('exercises.update', $this->standard), ['name' => 'Squat', 'reason' => 'shorter'])->assertForbidden();
        $this->put(route('exercises.update', $this->gymEdit), ['name' => 'Squat', 'reason' => 'shorter'])->assertForbidden();
        $this->delete(route('exercises.destroy', $this->standard))->assertForbidden();
        $this->post(route('exercises.unpromote', $this->standard))->assertForbidden();
        $this->post(route('exercises.promote', $this->gymOnly), ['reason' => 'promote'])->assertForbidden();
        $this->post(route('exercises.promote', $this->gymEdit), ['reason' => 'merge'])->assertForbidden();
        $this->get(route('exercises.show-merge', $this->gymOnly))->assertForbidden();
        $this->post(route('exercises.merge', $this->gymOnly), ['target_exercise_id' => $this->standard->id, 'reason' => 'merge into'])->assertForbidden();

        $this->assertSame('Back Squat', $this->standard->fresh()->name);
    }

    #[Test]
    public function an_admin_on_the_list_passes_on_the_web(): void
    {
        $this->actingAs($this->user(admin: true, listed: true));

        $this->get(route('exercises.gym'))->assertOk();
        $this->get(route('exercises.edit', $this->standard))->assertOk();
        $this->get(route('exercises.edit', $this->gymEdit))->assertOk();
        $this->get(route('exercises.show-merge', $this->gymOnly))->assertOk();
        $this->post(route('exercises.promote', $this->gymOnly), ['reason' => 'every gym has sandbags'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertTrue($this->gymOnly->fresh()?->isStandard() ?? Exercise::query()->standard()->where('canonical_name', 'sandbag_shoulder')->exists());
    }
}
