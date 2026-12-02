<?php

namespace Tests\Feature;

use App\Models\Exercise;
use App\Models\User;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BandedExerciseCreationTest extends TestCase
{
    use RefreshDatabase;

    protected $withoutMiddleware = [\App\Http\Middleware\VerifyCsrfToken::class];

    protected User $user;
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        
        $adminRole = Role::factory()->create(['name' => 'Admin']);
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach($adminRole);
        config(['exercise_library.editors' => [$this->admin->email]]);
    }

    /** @test */
    public function a_user_can_create_a_resistance_band_exercise()
    {
        $this->actingAs($this->user);

        $response = $this->post(route('exercises.store'), [
            'name' => 'Banded Pull-ups',
            'description' => 'Pull-ups with a resistance band',
            'equipment_choice' => 'band',
        ]);

        $response->assertRedirect(route('exercises.index'));
        $this->assertDatabaseHas('exercises', [
            'name' => 'Banded Pull-ups',
            'user_id' => $this->user->id,
        ]);
        $this->assertSame('banded', Exercise::withTrashed()->where([
            'name' => 'Banded Pull-ups',
            'user_id' => $this->user->id,
        ])->firstOrFail()->log_type);
    }

    /** @test */
    public function a_user_can_create_an_assistance_band_exercise()
    {
        $this->actingAs($this->user);

        $response = $this->post(route('exercises.store'), [
            'name' => 'Assisted Push-ups',
            'description' => 'Push-ups with an assistance band',
            'equipment_choice' => 'band',
        ]);

        $response->assertRedirect(route('exercises.index'));
        $this->assertDatabaseHas('exercises', [
            'name' => 'Assisted Push-ups',
            'user_id' => $this->user->id,
        ]);
        $this->assertSame('banded', Exercise::withTrashed()->where([
            'name' => 'Assisted Push-ups',
            'user_id' => $this->user->id,
        ])->firstOrFail()->log_type);
    }

    /** @test */
    public function creating_a_banded_exercise_sets_exercise_type_correctly()
    {
        $this->actingAs($this->user);

        $response = $this->post(route('exercises.store'), [
            'name' => 'Banded Dips',
            'description' => 'Dips with a resistance band',
            'equipment_choice' => 'band',
        ]);

        $response->assertRedirect(route('exercises.index'));
        $this->assertDatabaseHas('exercises', [
            'name' => 'Banded Dips',
            'user_id' => $this->user->id,
        ]);
        $this->assertSame('banded', Exercise::withTrashed()->where([
            'name' => 'Banded Dips',
            'user_id' => $this->user->id,
        ])->firstOrFail()->log_type);
    }

    /** @test */
    public function a_user_can_edit_a_banded_exercise()
    {
        $this->actingAs($this->user);
        $exercise = Exercise::factory()->create([
            'user_id' => $this->user->id,
            'log_type' => 'banded',
            'name' => 'Old Banded Exercise',
        ]);

        $response = $this->put(route('exercises.update', $exercise->id), [
            'name' => 'Updated Banded Exercise',
            'description' => 'Updated description',
            'equipment_choice' => 'band',
        ]);

        $response->assertRedirect(route('exercises.edit', $exercise));
        $this->assertDatabaseHas('exercises', [
            'id' => $exercise->id,
            'name' => 'Updated Banded Exercise',
        ]);
        $this->assertSame('banded', Exercise::withTrashed()->where([
            'id' => $exercise->id,
            'name' => 'Updated Banded Exercise',
        ])->firstOrFail()->log_type);
    }

    /** @test */
    public function editing_a_banded_exercise_maintains_exercise_type()
    {
        $this->actingAs($this->user);
        $exercise = Exercise::factory()->create([
            'user_id' => $this->user->id,
            'log_type' => 'banded',
        ]);

        $response = $this->put(route('exercises.update', $exercise->id), [
            'name' => $exercise->name,
            'description' => $exercise->description,
            'equipment_choice' => 'band',
        ]);

        $response->assertRedirect(route('exercises.edit', $exercise));
        $this->assertDatabaseHas('exercises', [
            'id' => $exercise->id,
        ]);
        $this->assertSame('banded', Exercise::withTrashed()->where([
            'id' => $exercise->id,
        ])->firstOrFail()->log_type);
    }

    /** @test */
    public function an_admin_can_create_a_global_banded_exercise()
    {
        $this->actingAs($this->admin);

        // Create user exercise first
        $response = $this->post(route('exercises.store'), [
            'name' => 'Global Banded Exercise',
            'description' => 'A global banded exercise',
            'equipment_choice' => 'band',
        ]);

        $response->assertRedirect(route('exercises.index'));
        $this->assertDatabaseHas('exercises', [
            'name' => 'Global Banded Exercise',
            'user_id' => $this->admin->id,
        ]);
        $this->assertSame('banded', Exercise::withTrashed()->where([
            'name' => 'Global Banded Exercise',
            'user_id' => $this->admin->id,
        ])->firstOrFail()->log_type);
        
        // Promote to global
        $exercise = Exercise::where('name', 'Global Banded Exercise')->first();
        $promoteResponse = $this->post(route('exercises.promote', $exercise), ['reason' => 'promoted in a test']);
        $promoteResponse->assertRedirect(route('exercises.edit', $exercise));
        
        // Verify it's now global
        $this->assertDatabaseHas('exercises', [
            'name' => 'Global Banded Exercise',
            'user_id' => null,
        ]);
        $this->assertSame('banded', Exercise::withTrashed()->where([
            'name' => 'Global Banded Exercise',
            'user_id' => null,
        ])->firstOrFail()->log_type);
    }

    /** @test */
    public function an_admin_can_edit_a_global_banded_exercise()
    {
        $this->actingAs($this->admin);
        $exercise = Exercise::factory()->create([
            'user_id' => null,
            'log_type' => 'banded',
            'name' => 'Old Global Banded Exercise',
        ]);

        config(['exercise_library.editors' => [$this->admin->email]]);
        $response = $this->put(route('exercises.update', $exercise->id), [
            'name' => 'Updated Global Banded Exercise',
            'description' => 'Updated global description',
            'log_type' => 'banded',
            'reason' => 'clearer name',
        ]);

        $response->assertRedirect(route('exercises.edit', $exercise));
        $this->assertDatabaseHas('exercises', [
            'id' => $exercise->id,
            'name' => 'Updated Global Banded Exercise',
            'user_id' => null,
        ]);
        $this->assertSame('banded', Exercise::withTrashed()->where([
            'id' => $exercise->id,
            'name' => 'Updated Global Banded Exercise',
            'user_id' => null,
        ])->firstOrFail()->log_type);
    }

    /** @test */
    public function exercise_type_validation_works()
    {
        $this->actingAs($this->user);

        $response = $this->post(route('exercises.store'), [
            'name' => 'Invalid Exercise Type',
            'equipment_choice' => 'invalid_type',
        ]);

        $response->assertSessionHasErrors('equipment_choice');
        $this->assertDatabaseMissing('exercises', [
            'name' => 'Invalid Exercise Type',
        ]);
    }
}
