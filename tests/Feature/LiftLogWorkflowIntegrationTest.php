<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Exercise;
use App\Models\LiftLog;
use Carbon\Carbon;

class LiftLogWorkflowIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    /** @test */
    public function complete_workflow_from_mobile_entry_to_lift_log_and_back()
    {
        $exercise = Exercise::factory()->create(['user_id' => $this->user->id]);
        $date = Carbon::today()->toDateString();

        // Step 1: View mobile-entry page
        $response = $this->get(route('mobile-entry.lifts', ['date' => $date]));
        $response->assertOk();

        // Step 2: Click on an exercise from the list (simulated)
        $response = $this->get(route('lift-logs.create', [
            'exercise_id' => $exercise->id,
            'date' => $date,
            'redirect_to' => 'mobile-entry-lifts'
        ]));

        $response->assertOk();
        $response->assertSee('Log ' . $exercise->name);
        $response->assertSee(route('mobile-entry.lifts', ['date' => $date])); // Back button

        // Step 3: Submit the lift log
        $response = $this->post(route('lift-logs.store'), [
            'exercise_id' => $exercise->id,
            'weight' => 100,
            'reps' => 10,
            'rounds' => 3,
            'date' => $date,
            'logged_at' => '10:00',
            'redirect_to' => 'mobile-entry-lifts'
        ]);

        // Should create the lift log
        $this->assertDatabaseHas('lift_logs', [
            'user_id' => $this->user->id,
            'exercise_id' => $exercise->id
        ]);

        // Should redirect back to mobile-entry (with submitted_lift_log_id)
        $liftLog = LiftLog::where('exercise_id', $exercise->id)->first();
        $response->assertRedirect(route('mobile-entry.lifts', [
            'date' => $date,
            'submitted_lift_log_id' => $liftLog->id
        ]));

        // Step 4: Verify we're back at mobile-entry with the logged exercise
        $response = $this->get(route('mobile-entry.lifts', ['date' => $date]));
        $response->assertOk();
        $response->assertSee($exercise->name);
        $response->assertSee('100 lbs');
    }

    /** @test */
    public function user_can_click_back_button_without_submitting()
    {
        $exercise = Exercise::factory()->create(['user_id' => $this->user->id]);
        $date = Carbon::today()->toDateString();

        // Go to lift-logs/create
        $response = $this->get(route('lift-logs.create', [
            'exercise_id' => $exercise->id,
            'date' => $date,
            'redirect_to' => 'mobile-entry-lifts'
        ]));

        $response->assertOk();

        // Click back button (simulated by going back to mobile-entry)
        $response = $this->get(route('mobile-entry.lifts', ['date' => $date]));
        $response->assertOk();

        // Should not have created any lift log
        $this->assertDatabaseCount('lift_logs', 0);
    }

    /** @test */
    public function mobile_entry_shows_logged_exercises_in_table()
    {
        $exercise = Exercise::factory()->create(['user_id' => $this->user->id]);
        $date = Carbon::today();

        // Log an exercise
        $liftLog = LiftLog::factory()->create([
            'user_id' => $this->user->id,
            'exercise_id' => $exercise->id,
            'logged_at' => $date,
            'comments' => 'Great workout!'
        ]);

        $liftLog->liftSets()->create([
            'weight' => 150,
            'reps' => 5
        ]);

        // View mobile-entry page
        $response = $this->get(route('mobile-entry.lifts', ['date' => $date->toDateString()]));
        $response->assertOk();

        // Should show the logged exercise in the table
        $response->assertSee($exercise->name);
        $response->assertSee('150 lbs');
        $response->assertSee('Great workout!');
    }
}
