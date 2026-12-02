<?php

namespace Tests\Unit;

use App\Http\Controllers\ExerciseController;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExerciseControllerTest extends TestCase
{
    use RefreshDatabase;

    private ExerciseController $controller;

    private User $adminUser;

    private User $regularUser;

    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();

        // Create admin role
        $this->adminRole = Role::factory()->create(['name' => 'Admin']);

        // Create users
        $this->adminUser = User::factory()->create();
        $this->adminUser->roles()->attach($this->adminRole);
        config(['exercise_library.editors' => [$this->adminUser->email]]);

        $this->regularUser = User::factory()->create();

        // Create controller instance with mocked dependencies
        $exerciseService = $this->createMock(\App\Services\ExerciseService::class);
        $exerciseMergeService = $this->createMock(\App\Services\ExerciseMergeService::class);
        $chartService = $this->createMock(\App\Services\ChartService::class);
        $liftLogTablePresenter = $this->createMock(\App\Presenters\LiftLogTablePresenter::class);
        $exercisePRService = $this->createMock(\App\Services\ExercisePRService::class);
        $createExerciseAction = $this->createMock(\App\Actions\Exercises\CreateExerciseAction::class);
        $updateExerciseAction = $this->createMock(\App\Actions\Exercises\UpdateExerciseAction::class);
        $mergeExerciseAction = $this->createMock(\App\Actions\Exercises\MergeExerciseAction::class);
        $exerciseFormService = $this->createMock(\App\Services\ExerciseFormService::class);
        $exercisePageService = $this->createMock(\App\Services\ExercisePageService::class);
        $fabService = $this->createMock(\App\Services\FabService::class);

        $this->controller = new ExerciseController(
            $exerciseService,
            $exerciseMergeService,
            $chartService,
            $liftLogTablePresenter,
            $exercisePRService,
            $createExerciseAction,
            $updateExerciseAction,
            $mergeExerciseAction,
            $exerciseFormService,
            $exercisePageService,
            $fabService
        );
    }

    /**
     * #62: the library has no op that takes a record out, so unpromote refuses every standard exercise.
     */
    private function assertRefusedThroughTheLibrary(\Illuminate\Http\RedirectResponse $response, Exercise $exercise): void
    {
        $this->assertEquals(302, $response->getStatusCode());
        $this->assertStringContainsString('changed through the library', $response->getSession()->get('errors')->first('library'));
        $this->assertNull($exercise->fresh()->user_id);
    }

    /**
     * Promote through the route: authorization and the required reason live in its Form Request.
     */
    private function promote(Exercise $exercise): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('exercises.promote', $exercise), ['reason' => 'promoted in a test']);
    }

    public function test_promote_authorizes_exercise(): void
    {
        $this->actingAs($this->regularUser); // Non-admin user

        $userExercise = Exercise::factory()->create(['user_id' => $this->regularUser->id]);

        $this->promote($userExercise)->assertForbidden();
    }

    public function test_promote_rejects_already_global_exercises(): void
    {
        $this->actingAs($this->adminUser);

        $globalExercise = Exercise::factory()->create(['user_id' => null]);

        // The policy prevents promoting already global exercises
        $this->promote($globalExercise)->assertForbidden();
    }

    public function test_promote_successfully_promotes_user_exercise(): void
    {
        $this->actingAs($this->adminUser);

        $userExercise = Exercise::factory()->create([
            'user_id' => $this->regularUser->id,
            'name' => 'Test Exercise',
        ]);

        $response = $this->promote($userExercise);

        // Check response
        $response->assertRedirect(route('exercises.edit', $userExercise));

        // Check database changes
        $this->assertDatabaseHas('exercises', [
            'id' => $userExercise->id,
            'user_id' => null,
        ]);

        // Check success message
        $response->assertSessionHas('success', "Exercise 'Test Exercise' promoted to global status successfully.");
    }

    public function test_promote_preserves_exercise_data_except_user_id(): void
    {
        $this->actingAs($this->adminUser);

        $userExercise = Exercise::factory()->create([
            'user_id' => $this->regularUser->id,
            'name' => 'Test Exercise',
            'description' => 'Test Description',
            'log_type' => 'bodyweight',
        ]);

        $response = $this->promote($userExercise);

        // Check that all data is preserved except user_id
        $this->assertDatabaseHas('exercises', [
            'id' => $userExercise->id,
            'name' => 'Test Exercise',
            'description' => 'Test Description',
            'user_id' => null,
        ]);
        $this->assertSame('bodyweight', $userExercise->fresh()->log_type);
    }

    public function test_promote_returns_correct_success_message(): void
    {
        $this->actingAs($this->adminUser);

        $userExercise = Exercise::factory()->create([
            'user_id' => $this->regularUser->id,
            'name' => 'My Custom Exercise',
        ]);

        $response = $this->promote($userExercise);

        $response->assertSessionHas('success', "Exercise 'My Custom Exercise' promoted to global status successfully.");
    }

    // Unpromote functionality tests

    public function test_unpromote_authorizes_exercise(): void
    {
        $this->actingAs($this->regularUser); // Non-admin user

        $globalExercise = Exercise::factory()->create(['user_id' => null]);

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);

        $this->controller->unpromote($globalExercise);
    }

    public function test_unpromote_rejects_non_global_exercises(): void
    {
        $this->actingAs($this->adminUser);

        $userExercise = Exercise::factory()->create(['user_id' => $this->regularUser->id]);

        // This should throw an authorization exception because the policy
        // prevents unpromoting non-global exercises
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);

        $this->controller->unpromote($userExercise);
    }

    public function test_unpromote_refuses_a_global_exercise_with_no_lift_logs(): void
    {
        $this->actingAs($this->adminUser);

        $globalExercise = Exercise::factory()->create([
            'user_id' => null,
            'name' => 'Test Exercise',
        ]);

        // No lift logs exist, so no original owner can be determined

        $response = $this->controller->unpromote($globalExercise);

        $this->assertRefusedThroughTheLibrary($response, $globalExercise);
    }

    public function test_unpromote_refuses_a_global_exercise_only_one_user_logs(): void
    {
        $this->actingAs($this->adminUser);

        $globalExercise = Exercise::factory()->create([
            'user_id' => null,
            'name' => 'Test Exercise',
        ]);

        // Create a lift log for the original owner
        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->regularUser->id,
            'logged_at' => now()->subDays(5),
        ]);

        $response = $this->controller->unpromote($globalExercise);

        $this->assertRefusedThroughTheLibrary($response, $globalExercise);
    }

    public function test_unpromote_refuses_a_global_exercise_other_users_log(): void
    {
        $this->actingAs($this->adminUser);

        $anotherUser = User::factory()->create();

        $globalExercise = Exercise::factory()->create([
            'user_id' => null,
            'name' => 'Test Exercise',
        ]);

        // Create lift logs for original owner (earliest)
        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->regularUser->id,
            'logged_at' => now()->subDays(10),
        ]);

        // Create lift log for another user
        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $anotherUser->id,
            'logged_at' => now()->subDays(5),
        ]);

        $response = $this->controller->unpromote($globalExercise);

        $this->assertRefusedThroughTheLibrary($response, $globalExercise);
    }

    public function test_unpromote_refuses_a_global_exercise_several_other_users_log(): void
    {
        $this->actingAs($this->adminUser);

        $anotherUser1 = User::factory()->create();
        $anotherUser2 = User::factory()->create();

        $globalExercise = Exercise::factory()->create([
            'user_id' => null,
            'name' => 'Test Exercise',
        ]);

        // Create lift logs for original owner (earliest)
        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->regularUser->id,
            'logged_at' => now()->subDays(10),
        ]);

        // Create lift logs for other users
        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $anotherUser1->id,
            'logged_at' => now()->subDays(5),
        ]);

        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $anotherUser2->id,
            'logged_at' => now()->subDays(3),
        ]);

        $response = $this->controller->unpromote($globalExercise);

        $this->assertRefusedThroughTheLibrary($response, $globalExercise);
    }

    public function test_unpromote_refuses_a_global_exercise_whatever_the_log_order(): void
    {
        $this->actingAs($this->adminUser);

        $anotherUser = User::factory()->create();

        $globalExercise = Exercise::factory()->create([
            'user_id' => null,
            'name' => 'Test Exercise',
        ]);

        // Create lift log for another user (later)
        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $anotherUser->id,
            'logged_at' => now()->subDays(5),
        ]);

        // Create lift log for original owner (earliest)
        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->regularUser->id,
            'logged_at' => now()->subDays(10),
        ]);

        $response = $this->controller->unpromote($globalExercise);

        $this->assertRefusedThroughTheLibrary($response, $globalExercise);
    }

    public function test_refused_unpromote_leaves_exercise_data_unchanged(): void
    {
        $this->actingAs($this->adminUser);

        $globalExercise = Exercise::factory()->create([
            'user_id' => null,
            'name' => 'Test Exercise',
            'description' => 'Test Description',
            'log_type' => 'bodyweight',
        ]);

        // Create a lift log for the original owner
        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->regularUser->id,
            'logged_at' => now()->subDays(5),
        ]);

        $response = $this->controller->unpromote($globalExercise);

        $this->assertRefusedThroughTheLibrary($response, $globalExercise);
        $this->assertDatabaseHas('exercises', [
            'id' => $globalExercise->id,
            'name' => 'Test Exercise',
            'description' => 'Test Description',
            'user_id' => null,
        ]);
        $this->assertSame('bodyweight', $globalExercise->fresh()->log_type);
    }

    // Show in feed functionality tests

    public function test_create_exercise_with_show_in_feed_enabled(): void
    {
        $this->actingAs($this->regularUser);

        $response = $this->post(route('exercises.store'), [
            'name' => 'New Exercise',
            'description' => 'Test description',
            'equipment_choice' => 'barbell',
            'show_in_feed' => true,
        ]);

        $response->assertRedirect(route('exercises.index'));

        $this->assertDatabaseHas('exercises', [
            'name' => 'New Exercise',
            'user_id' => $this->regularUser->id,
            'show_in_feed' => true,
        ]);
    }

    public function test_create_exercise_with_show_in_feed_disabled(): void
    {
        $this->actingAs($this->regularUser);

        $response = $this->post(route('exercises.store'), [
            'name' => 'New Exercise',
            'description' => 'Test description',
            'equipment_choice' => 'barbell',
            'show_in_feed' => false,
        ]);

        $response->assertRedirect(route('exercises.index'));

        $this->assertDatabaseHas('exercises', [
            'name' => 'New Exercise',
            'user_id' => $this->regularUser->id,
            'show_in_feed' => false,
        ]);
    }

    public function test_create_exercise_defaults_show_in_feed_to_false_when_not_provided(): void
    {
        $this->actingAs($this->regularUser);

        $response = $this->post(route('exercises.store'), [
            'name' => 'New Exercise',
            'description' => 'Test description',
            'equipment_choice' => 'barbell',
            // show_in_feed not provided
        ]);

        $response->assertRedirect(route('exercises.index'));

        $this->assertDatabaseHas('exercises', [
            'name' => 'New Exercise',
            'user_id' => $this->regularUser->id,
            'show_in_feed' => false,
        ]);
    }

    public function test_update_exercise_can_enable_show_in_feed(): void
    {
        $this->actingAs($this->regularUser);

        $exercise = Exercise::factory()->create([
            'user_id' => $this->regularUser->id,
            'name' => 'Test Exercise',
            'show_in_feed' => false,
        ]);

        $response = $this->put(route('exercises.update', $exercise), [
            'name' => 'Test Exercise',
            'description' => 'Test description',
            'equipment_choice' => 'barbell',
            'show_in_feed' => true,
        ]);

        $response->assertRedirect(route('exercises.edit', $exercise));

        $this->assertDatabaseHas('exercises', [
            'id' => $exercise->id,
            'show_in_feed' => true,
        ]);
    }

    public function test_update_exercise_can_disable_show_in_feed(): void
    {
        $this->actingAs($this->regularUser);

        $exercise = Exercise::factory()->create([
            'user_id' => $this->regularUser->id,
            'name' => 'Test Exercise',
            'show_in_feed' => true,
        ]);

        $response = $this->put(route('exercises.update', $exercise), [
            'name' => 'Test Exercise',
            'description' => 'Test description',
            'equipment_choice' => 'barbell',
            'show_in_feed' => false,
        ]);

        $response->assertRedirect(route('exercises.edit', $exercise));

        $this->assertDatabaseHas('exercises', [
            'id' => $exercise->id,
            'show_in_feed' => false,
        ]);
    }

    public function test_update_exercise_defaults_show_in_feed_to_false_when_not_provided(): void
    {
        $this->actingAs($this->regularUser);

        $exercise = Exercise::factory()->create([
            'user_id' => $this->regularUser->id,
            'name' => 'Test Exercise',
            'show_in_feed' => true,
        ]);

        $response = $this->put(route('exercises.update', $exercise), [
            'name' => 'Test Exercise Updated',
            'description' => 'Test description',
            'equipment_choice' => 'barbell',
            // show_in_feed not provided
        ]);

        $response->assertRedirect(route('exercises.edit', $exercise));

        $this->assertDatabaseHas('exercises', [
            'id' => $exercise->id,
            'name' => 'Test Exercise Updated',
            'show_in_feed' => false,
        ]);
    }

    public function test_promote_preserves_show_in_feed_value(): void
    {
        $this->actingAs($this->adminUser);

        $userExercise = Exercise::factory()->create([
            'user_id' => $this->regularUser->id,
            'name' => 'Test Exercise',
            'show_in_feed' => true,
        ]);

        $response = $this->promote($userExercise);

        // Check that show_in_feed is preserved
        $this->assertDatabaseHas('exercises', [
            'id' => $userExercise->id,
            'user_id' => null,
            'show_in_feed' => true,
        ]);
    }

    public function test_refused_unpromote_leaves_show_in_feed_unchanged(): void
    {
        $this->actingAs($this->adminUser);

        $globalExercise = Exercise::factory()->create([
            'user_id' => null,
            'name' => 'Test Exercise',
            'show_in_feed' => true,
        ]);

        // Create a lift log for the original owner
        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->regularUser->id,
            'logged_at' => now()->subDays(5),
        ]);

        $response = $this->controller->unpromote($globalExercise);

        $this->assertRefusedThroughTheLibrary($response, $globalExercise);
        $this->assertDatabaseHas('exercises', [
            'id' => $globalExercise->id,
            'user_id' => null,
            'show_in_feed' => true,
        ]);
    }
}
