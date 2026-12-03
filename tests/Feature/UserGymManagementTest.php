<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use App\Sync\SignedInUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Setting a user's gym from the Users page (#156).
 */
class UserGymManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $athlete;

    private Role $athleteRole;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::factory()->create(['name' => 'Admin']);
        $this->athleteRole = Role::factory()->create(['name' => 'Athlete']);

        $this->admin = User::factory()->create(['email' => 'admin@example.test']);
        $this->admin->roles()->attach($adminRole);

        $this->athlete = User::factory()->create(['email' => 'athlete@example.test']);
        $this->athlete->roles()->attach($this->athleteRole);

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Gym::create(['id' => 'north-barn', 'name' => 'North Barn']);
    }

    private function giveGym(User $user, ?string $gymId): void
    {
        $user->gym_id = $gymId;
        $user->save();
    }

    public function test_admin_creates_a_user_with_a_gym(): void
    {
        $response = $this->actingAs($this->admin)->post(route('users.store'), [
            'name' => 'New Coach',
            'email' => 'coach@example.test',
            'password' => 'password',
            'password_confirmation' => 'password',
            'roles' => [$this->athleteRole->id],
            'gym_id' => 'the-cove',
        ]);

        $response->assertRedirect(route('users.index'));
        $created = User::where('email', 'coach@example.test')->firstOrFail();
        $this->assertSame('the-cove', $created->gym_id);
        $this->assertSame('the-cove', (new SignedInUser($created))->capabilities()['gym']);
    }

    public function test_admin_creates_a_user_with_no_gym(): void
    {
        $this->actingAs($this->admin)->post(route('users.store'), [
            'name' => 'New Athlete',
            'email' => 'plain@example.test',
            'password' => 'password',
            'password_confirmation' => 'password',
            'roles' => [$this->athleteRole->id],
            'gym_id' => '',
        ])->assertRedirect(route('users.index'));

        $this->assertNull(User::where('email', 'plain@example.test')->firstOrFail()->gym_id);
    }

    public function test_create_refuses_an_unknown_gym(): void
    {
        $response = $this->actingAs($this->admin)->post(route('users.store'), [
            'name' => 'New Coach',
            'email' => 'coach@example.test',
            'password' => 'password',
            'password_confirmation' => 'password',
            'roles' => [$this->athleteRole->id],
            'gym_id' => 'no-such-gym',
        ]);

        $response->assertSessionHasErrors('gym_id');
        $this->assertDatabaseMissing('users', ['email' => 'coach@example.test']);
    }

    public function test_admin_moves_a_user_to_another_gym(): void
    {
        $this->giveGym($this->athlete, 'the-cove');

        $this->actingAs($this->admin)->put(route('users.update', $this->athlete), [
            'name' => $this->athlete->name,
            'email' => $this->athlete->email,
            'roles' => [$this->athleteRole->id],
            'gym_id' => 'north-barn',
        ])->assertRedirect(route('users.index'));

        $fresh = $this->athlete->fresh();
        $this->assertSame('north-barn', $fresh->gym_id);
        $this->assertSame('north-barn', (new SignedInUser($fresh))->capabilities()['gym']);
    }

    public function test_admin_sets_a_users_gym_to_none(): void
    {
        $this->giveGym($this->athlete, 'the-cove');

        $this->actingAs($this->admin)->put(route('users.update', $this->athlete), [
            'name' => $this->athlete->name,
            'email' => $this->athlete->email,
            'roles' => [$this->athleteRole->id],
            'gym_id' => '',
        ])->assertRedirect(route('users.index'));

        $fresh = $this->athlete->fresh();
        $this->assertNull($fresh->gym_id);
        $this->assertNull((new SignedInUser($fresh))->capabilities()['gym']);
    }

    public function test_update_refuses_an_unknown_gym(): void
    {
        $this->giveGym($this->athlete, 'the-cove');

        $response = $this->actingAs($this->admin)->put(route('users.update', $this->athlete), [
            'name' => $this->athlete->name,
            'email' => $this->athlete->email,
            'gym_id' => 'no-such-gym',
        ]);

        $response->assertSessionHasErrors('gym_id');
        $this->assertSame('the-cove', $this->athlete->fresh()->gym_id);
    }

    public function test_update_without_gym_field_keeps_the_gym(): void
    {
        $this->giveGym($this->athlete, 'the-cove');

        $this->actingAs($this->admin)->put(route('users.update', $this->athlete), [
            'name' => 'Renamed Athlete',
            'email' => $this->athlete->email,
        ])->assertRedirect(route('users.index'));

        $fresh = $this->athlete->fresh();
        $this->assertSame('Renamed Athlete', $fresh->name);
        $this->assertSame('the-cove', $fresh->gym_id);
    }

    public function test_password_only_update_keeps_the_gym(): void
    {
        $this->giveGym($this->athlete, 'the-cove');

        $this->actingAs($this->admin)->put(route('users.update', $this->athlete), [
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertRedirect(route('users.index'));

        $this->assertSame('the-cove', $this->athlete->fresh()->gym_id);
    }

    public function test_create_form_has_a_gym_select_with_none_and_every_gym(): void
    {
        $response = $this->actingAs($this->admin)->get(route('users.create'));

        $response->assertOk();
        $response->assertSee('name="gym_id"', false);
        $response->assertSeeInOrder(['None', 'North Barn', 'The Cove']);
    }

    public function test_edit_form_shows_the_current_gym_selected(): void
    {
        $this->giveGym($this->athlete, 'the-cove');

        $response = $this->actingAs($this->admin)->get(route('users.edit', $this->athlete));

        $response->assertOk();
        $response->assertSee('name="gym_id"', false);
        $this->assertMatchesRegularExpression('/<option value="the-cove"\s+selected>/', $response->getContent());
        $this->assertDoesNotMatchRegularExpression('/<option value="north-barn"\s+selected>/', $response->getContent());
    }

    public function test_edit_form_selects_none_for_a_user_without_a_gym(): void
    {
        $response = $this->actingAs($this->admin)->get(route('users.edit', $this->athlete));

        $response->assertOk();
        $this->assertMatchesRegularExpression('/<option value=""\s+selected>/', $response->getContent());
    }

    public function test_users_list_shows_the_gym_name(): void
    {
        $this->giveGym($this->athlete, 'the-cove');

        $response = $this->actingAs($this->admin)->get(route('users.index'));

        $response->assertOk();
        $response->assertSee('athlete@example.test • The Cove');
    }

    public function test_non_admin_cannot_set_a_gym(): void
    {
        $this->actingAs($this->athlete)->get(route('users.edit', $this->athlete))->assertForbidden();

        $this->actingAs($this->athlete)->put(route('users.update', $this->athlete), [
            'gym_id' => 'the-cove',
        ])->assertForbidden();

        $this->assertNull($this->athlete->fresh()->gym_id);
    }
}
