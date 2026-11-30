<?php

namespace Tests\Feature;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;

class ExerciseUnpromoteTest extends TestCase
{
    use RefreshDatabase, WithFaker;

    protected User $adminUser;
    protected User $regularUser;
    protected Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();
        
        // Create admin role and users
        $this->adminRole = Role::factory()->create(['name' => 'Admin']);
        $this->adminUser = User::factory()->create();
        $this->adminUser->roles()->attach($this->adminRole);
        $this->regularUser = User::factory()->create();
        config(['exercise_library.editors' => [$this->adminUser->email]]);
    }

    /**
     * #62: the library has no op that takes a record out, so unpromote refuses every standard exercise.
     */
    private function assertRefusedThroughTheLibrary($response): void
    {
        $response->assertRedirect();
        $response->assertSessionHasErrors('library');
        $this->assertStringContainsString('changed through the library', session('errors')->first('library'));
    }

    /** @test */
    public function unpromote_button_is_hidden_on_global_exercises()
    {
        // Create global exercise with lift logs to establish original owner
        $globalExercise = Exercise::factory()->create([
            'name' => 'Global Exercise',
            'user_id' => null,
        ]);

        // Create lift log to establish original owner
        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->adminUser->id,
            'logged_at' => Carbon::now()->subDays(5),
        ]);

        // Admin views exercise edit page
        $this->actingAs($this->adminUser);
        $response = $this->get(route('exercises.edit', $globalExercise));

        $response->assertStatus(200);
        $response->assertSee('Global Exercise');
        
        // #62: a standard exercise is changed through the library, so there is no unpromote button
        $response->assertDontSee(route('exercises.unpromote', $globalExercise));
    }

    /** @test */
    public function unpromote_button_does_not_appear_for_non_admin_users()
    {
        // Create global exercise
        $globalExercise = Exercise::factory()->create([
            'name' => 'Global Exercise',
            'user_id' => null,
        ]);

        // Regular user cannot access exercise index (admin-only)
        $this->actingAs($this->regularUser);
        $response = $this->get(route('exercises.index'));

        $response->assertStatus(403);
        
        // Regular user also cannot access exercise edit page for global exercises
        $editResponse = $this->get(route('exercises.edit', $globalExercise));
        $editResponse->assertStatus(403);
    }

    /** @test */
    public function unpromote_button_does_not_appear_for_user_exercises()
    {
        // Create user exercise owned by admin (so they can see it)
        $userExercise = Exercise::factory()->create([
            'name' => 'User Exercise',
            'user_id' => $this->adminUser->id,
        ]);

        // Admin views exercise edit page
        $this->actingAs($this->adminUser);
        $response = $this->get(route('exercises.edit', $userExercise));

        $response->assertStatus(200);
        $response->assertSee('User Exercise');
        
        // Should NOT see unpromote button for user exercise
        $response->assertDontSee(route('exercises.unpromote', $userExercise));
    }

    /** @test */
    public function unpromote_is_refused_and_keeps_the_exercise_global()
    {
        // Create global exercise
        $globalExercise = Exercise::factory()->create([
            'name' => 'Global Exercise',
            'user_id' => null,
        ]);

        // Create lift log to establish original owner (only this user has logs)
        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->regularUser->id,
            'logged_at' => Carbon::now()->subDays(5),
        ]);

        // Admin unpromotes exercise
        $response = $this->actingAs($this->adminUser)
            ->post(route('exercises.unpromote', $globalExercise));

        $this->assertRefusedThroughTheLibrary($response);

        $this->assertDatabaseHas('exercises', [
            'id' => $globalExercise->id,
            'name' => 'Global Exercise',
            'user_id' => null,
        ]);
    }

    /** @test */
    public function unpromote_is_refused_when_other_users_have_logs()
    {
        // Create global exercise
        $globalExercise = Exercise::factory()->create([
            'name' => 'Global Exercise',
            'user_id' => null,
        ]);

        // Create lift logs from multiple users
        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->regularUser->id,
            'logged_at' => Carbon::now()->subDays(5), // Original owner (earliest)
        ]);

        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->adminUser->id,
            'logged_at' => Carbon::now()->subDays(3), // Other user
        ]);

        // Admin attempts to unpromote exercise
        $response = $this->actingAs($this->adminUser)
            ->post(route('exercises.unpromote', $globalExercise));

        $this->assertRefusedThroughTheLibrary($response);

        // Assert exercise remains global
        $this->assertDatabaseHas('exercises', [
            'id' => $globalExercise->id,
            'name' => 'Global Exercise',
            'user_id' => null,
        ]);
    }

    /** @test */
    public function unpromote_is_refused_when_no_original_owner_found()
    {
        // Create global exercise with no lift logs
        $globalExercise = Exercise::factory()->create([
            'name' => 'Global Exercise',
            'user_id' => null,
        ]);

        // Admin attempts to unpromote exercise (no lift logs exist)
        $response = $this->actingAs($this->adminUser)
            ->post(route('exercises.unpromote', $globalExercise));

        $this->assertRefusedThroughTheLibrary($response);

        // Assert exercise remains global
        $this->assertDatabaseHas('exercises', [
            'id' => $globalExercise->id,
            'name' => 'Global Exercise',
            'user_id' => null,
        ]);
    }

    /** @test */
    public function error_scenario_displays_appropriate_message_for_non_global_exercise()
    {
        // Create user exercise
        $userExercise = Exercise::factory()->create([
            'name' => 'User Exercise',
            'user_id' => $this->regularUser->id,
        ]);

        // Admin attempts to unpromote non-global exercise
        $response = $this->actingAs($this->adminUser)
            ->post(route('exercises.unpromote', $userExercise));

        // Assert authorization error (403) because admin cannot unpromote non-global exercises
        $response->assertStatus(403);

        // Assert exercise remains user-specific
        $this->assertDatabaseHas('exercises', [
            'id' => $userExercise->id,
            'user_id' => $this->regularUser->id,
        ]);
    }

    /** @test */
    public function non_admin_user_cannot_access_unpromote_functionality()
    {
        // Create global exercise
        $globalExercise = Exercise::factory()->create([
            'name' => 'Global Exercise',
            'user_id' => null,
        ]);

        // Regular user attempts to unpromote exercise
        $response = $this->actingAs($this->regularUser)
            ->post(route('exercises.unpromote', $globalExercise));

        // Assert permission denied
        $response->assertStatus(403);

        // Assert exercise remains global
        $this->assertDatabaseHas('exercises', [
            'id' => $globalExercise->id,
            'user_id' => null,
        ]);
    }

    /** @test */
    public function unauthenticated_user_cannot_access_unpromote_functionality()
    {
        // Create global exercise
        $globalExercise = Exercise::factory()->create([
            'name' => 'Global Exercise',
            'user_id' => null,
        ]);

        // Unauthenticated user attempts unpromote
        $response = $this->post(route('exercises.unpromote', $globalExercise));

        // Should redirect to login
        $response->assertRedirect(route('login'));

        // Exercise should remain unchanged
        $this->assertDatabaseHas('exercises', [
            'id' => $globalExercise->id,
            'user_id' => null,
        ]);
    }

    /** @test */
    public function refused_unpromote_leaves_exercise_metadata_and_lift_logs_unchanged()
    {
        // Create global exercise with specific metadata
        $globalExercise = Exercise::factory()->create([
            'name' => 'Global Exercise',
            'description' => 'Original description',
            'log_type' => 'bodyweight',
            'user_id' => null,
            'created_at' => now()->subDays(10),
        ]);

        $originalCreatedAt = $globalExercise->created_at;

        // Create lift logs to establish original owner
        $liftLog1 = LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->regularUser->id,
            'logged_at' => Carbon::now()->subDays(5),
        ]);

        $liftLog2 = LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->regularUser->id,
            'logged_at' => Carbon::now()->subDays(3),
        ]);

        // Admin unpromotes exercise
        $response = $this->actingAs($this->adminUser)
            ->post(route('exercises.unpromote', $globalExercise));

        $this->assertRefusedThroughTheLibrary($response);

        // Refresh exercise from database
        $globalExercise->refresh();

        // Assert metadata is preserved
        $this->assertNull($globalExercise->user_id);
        $this->assertEquals('Global Exercise', $globalExercise->name);
        $this->assertEquals('Original description', $globalExercise->description);
        $this->assertEquals('bodyweight', $globalExercise->strategyTypeName());
        $this->assertEquals($originalCreatedAt->format('Y-m-d H:i:s'), $globalExercise->created_at->format('Y-m-d H:i:s'));

        // Assert lift logs are preserved and still reference the exercise
        $this->assertDatabaseHas('lift_logs', [
            'id' => $liftLog1->id,
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->regularUser->id,
        ]);
        
        $this->assertDatabaseHas('lift_logs', [
            'id' => $liftLog2->id,
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->regularUser->id,
        ]);
    }

    /** @test */
    public function unpromote_is_refused_when_multiple_other_users_have_logs()
    {
        // Create global exercise
        $globalExercise = Exercise::factory()->create([
            'name' => 'Global Exercise',
            'user_id' => null,
        ]);

        // Create another user
        $thirdUser = User::factory()->create();

        // Create lift logs from multiple users
        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->regularUser->id,
            'logged_at' => Carbon::now()->subDays(5), // Original owner (earliest)
        ]);

        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $this->adminUser->id,
            'logged_at' => Carbon::now()->subDays(3), // Other user 1
        ]);

        LiftLog::factory()->create([
            'exercise_id' => $globalExercise->id,
            'user_id' => $thirdUser->id,
            'logged_at' => Carbon::now()->subDays(1), // Other user 2
        ]);

        // Admin attempts to unpromote exercise
        $response = $this->actingAs($this->adminUser)
            ->post(route('exercises.unpromote', $globalExercise));

        $this->assertRefusedThroughTheLibrary($response);

        // Assert exercise remains global
        $this->assertDatabaseHas('exercises', [
            'id' => $globalExercise->id,
            'name' => 'Global Exercise',
            'user_id' => null,
        ]);
    }
}