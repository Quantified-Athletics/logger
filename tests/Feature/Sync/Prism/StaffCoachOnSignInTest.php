<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\Role;
use App\Models\User;
use App\Sync\Actions\GrantStaffCoachRoleAction;
use App\Sync\Models\Gym;
use App\Sync\Services\AppleJwtVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * S2 (#150): a user on a staff domain who has neither `Programmer` nor `Coach` becomes a `Coach` of
 * that gym on every successful Google or Apple sign-in. A password login or registration never grants
 * a role: it doesn't prove the address (#152). No role is ever removed or changed, and nobody on
 * another domain is touched.
 */
class StaffCoachOnSignInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['prism_access.staff_domains' => [
            'staff-one.example.test' => 'gym-one',
            'staff-two.example.test' => 'gym-two',
        ]]);
        Gym::query()->create(['id' => 'gym-one', 'name' => 'Gym One']);
        Gym::query()->create(['id' => 'gym-two', 'name' => 'Gym Two']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function user(string $email, array $roles = [], ?string $gymId = null): User
    {
        $user = User::factory()->create([
            'name' => 'Sam',
            'email' => $email,
            'password' => Hash::make('secret123'),
        ]);
        foreach ($roles as $role) {
            $user->roles()->attach(Role::firstOrCreate(['name' => $role]));
        }
        if ($gymId !== null) {
            $user->forceFill(['gym_id' => $gymId])->save();
        }

        return $user;
    }

    /**
     * @return list<string>
     */
    private function rolesOf(string $email): array
    {
        $roles = User::query()->where('email', $email)->firstOrFail()->roles()->pluck('name')->all();
        sort($roles);

        return $roles;
    }

    private function gymOf(string $email): ?string
    {
        return User::query()->where('email', $email)->firstOrFail()->gym_id;
    }

    private function login(string $email): void
    {
        $this->postJson('/api/sync/login', [
            'email' => $email,
            'password' => 'secret123',
            'device_id' => 'test-device',
        ])->assertOk();
    }

    private function googleSignIn(string $email): void
    {
        $googleUser = Mockery::mock(SocialiteUser::class);
        $googleUser->shouldReceive('getEmail')->andReturn($email);
        $googleUser->shouldReceive('getName')->andReturn('Sam');
        $googleUser->shouldReceive('getId')->andReturn('google-sub');
        Socialite::shouldReceive('driver')->with('google')->andReturnSelf();
        Socialite::shouldReceive('stateless')->andReturnSelf();
        Socialite::shouldReceive('redirectUrl')->andReturnSelf();
        Socialite::shouldReceive('user')->andReturn($googleUser);

        $state = base64_encode(json_encode(['device_id' => 'test-device', 'athlete_url' => 'https://squirby.app']));
        $response = $this->get('/api/sync/auth/google/callback?state='.$state.'&code=mock-code')->assertRedirect();

        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertNotEmpty($params['token'] ?? null, 'the Google sign-in succeeded');
    }

    private function appleSignIn(string $email): void
    {
        $this->mock(AppleJwtVerifier::class, function ($mock) use ($email): void {
            $mock->shouldReceive('verify')->andReturn(['email' => $email, 'name' => 'Sam', 'sub' => 'apple-sub']);
        });

        $this->postJson('/api/sync/auth/apple', ['identity_token' => 'valid', 'device_id' => 'test-device'])
            ->assertOk();
    }

    #[Test]
    public function a_new_staff_password_registration_gets_no_role(): void
    {
        $this->postJson('/api/sync/register', [
            'email' => 'new.coach@staff-one.example.test',
            'password' => 'secret123',
            'name' => 'New Coach',
            'device_id' => 'test-device',
        ])->assertOk()->assertJsonPath('capabilities.prism', null);

        $this->assertSame([], $this->rolesOf('new.coach@staff-one.example.test'));
        $this->assertNull($this->gymOf('new.coach@staff-one.example.test'));
    }

    #[Test]
    public function a_new_staff_google_sign_in_becomes_a_coach_of_its_gym(): void
    {
        $this->googleSignIn('new.coach@staff-two.example.test');

        $this->assertSame(['Coach'], $this->rolesOf('new.coach@staff-two.example.test'));
        $this->assertSame('gym-two', $this->gymOf('new.coach@staff-two.example.test'));
    }

    #[Test]
    public function an_existing_staff_athlete_signing_in_with_a_password_gets_no_role(): void
    {
        $this->user('Sam@Staff-One.Example.Test', ['Athlete']);

        $this->postJson('/api/sync/login', [
            'email' => 'Sam@Staff-One.Example.Test',
            'password' => 'secret123',
            'device_id' => 'test-device',
        ])->assertOk()->assertJsonPath('capabilities.prism', null);

        $this->assertSame(['Athlete'], $this->rolesOf('Sam@Staff-One.Example.Test'));
        $this->assertNull($this->gymOf('Sam@Staff-One.Example.Test'));
    }

    #[Test]
    public function an_existing_staff_athlete_signing_in_with_google_becomes_a_coach_and_keeps_athlete(): void
    {
        $this->user('Sam@Staff-One.Example.Test', ['Athlete']);

        $this->googleSignIn('Sam@Staff-One.Example.Test');

        $this->assertSame(['Athlete', 'Coach'], $this->rolesOf('Sam@Staff-One.Example.Test'));
        $this->assertSame('gym-one', $this->gymOf('Sam@Staff-One.Example.Test'));
    }

    #[Test]
    public function a_staff_apple_sign_in_becomes_a_coach_of_its_gym(): void
    {
        $this->appleSignIn('apple.coach@staff-one.example.test');

        $this->assertSame(['Coach'], $this->rolesOf('apple.coach@staff-one.example.test'));
        $this->assertSame('gym-one', $this->gymOf('apple.coach@staff-one.example.test'));
    }

    #[Test]
    public function a_programmer_signing_in_stays_a_programmer_on_every_path(): void
    {
        $this->user('prog@staff-one.example.test', ['Programmer'], 'gym-one');

        $this->login('prog@staff-one.example.test');
        $this->googleSignIn('prog@staff-one.example.test');
        $this->appleSignIn('prog@staff-one.example.test');

        $this->assertSame(['Programmer'], $this->rolesOf('prog@staff-one.example.test'));
        $this->assertSame('gym-one', $this->gymOf('prog@staff-one.example.test'));
    }

    #[Test]
    public function a_programmer_of_another_gym_is_not_moved(): void
    {
        $this->user('prog@staff-one.example.test', ['Programmer', 'Admin'], null);

        $this->googleSignIn('prog@staff-one.example.test');

        $this->assertSame(['Admin', 'Programmer'], $this->rolesOf('prog@staff-one.example.test'));
        $this->assertNull($this->gymOf('prog@staff-one.example.test'));
    }

    #[Test]
    public function a_coach_signing_in_again_gets_nothing_twice(): void
    {
        $this->user('coach@staff-one.example.test', ['Coach'], 'gym-one');

        $this->googleSignIn('coach@staff-one.example.test');
        $this->appleSignIn('coach@staff-one.example.test');

        $this->assertSame(['Coach'], $this->rolesOf('coach@staff-one.example.test'));
        $this->assertSame('gym-one', $this->gymOf('coach@staff-one.example.test'));
    }

    #[Test]
    public function an_athlete_on_another_domain_signing_in_gets_nothing(): void
    {
        $this->user('athlete@other.example.test', ['Athlete']);

        $this->login('athlete@other.example.test');
        $this->googleSignIn('athlete@other.example.test');
        $this->appleSignIn('athlete@other.example.test');
        $this->postJson('/api/sync/register', [
            'email' => 'fresh@other.example.test',
            'password' => 'secret123',
            'name' => 'Fresh',
            'device_id' => 'test-device',
        ])->assertOk();

        $this->assertSame(['Athlete'], $this->rolesOf('athlete@other.example.test'));
        $this->assertNull($this->gymOf('athlete@other.example.test'));
        $this->assertSame([], $this->rolesOf('fresh@other.example.test'));
        $this->assertNull($this->gymOf('fresh@other.example.test'));
    }

    #[Test]
    public function a_lookalike_address_gets_nothing(): void
    {
        $this->user('staff-one.example.test@other.example.test');

        $this->googleSignIn('staff-one.example.test@other.example.test');

        $this->assertSame([], $this->rolesOf('staff-one.example.test@other.example.test'));
    }

    #[Test]
    public function a_failed_sign_in_grants_nothing(): void
    {
        $this->user('sam@staff-one.example.test');

        $this->postJson('/api/sync/login', [
            'email' => 'sam@staff-one.example.test',
            'password' => 'wrong-password',
            'device_id' => 'test-device',
        ])->assertUnauthorized();

        $this->assertSame([], $this->rolesOf('sam@staff-one.example.test'));
        $this->assertNull($this->gymOf('sam@staff-one.example.test'));
    }

    #[Test]
    public function the_grant_shows_at_once_on_the_user_the_answer_is_built_from(): void
    {
        $user = $this->user('sam@staff-one.example.test', ['Athlete']);
        $user->load('roles');
        $this->assertFalse($user->hasRole('Coach'));

        app(GrantStaffCoachRoleAction::class)->execute($user);

        $this->assertTrue($user->hasRole('Coach'), 'preloaded roles do not lag the grant');
        $this->assertTrue($user->hasRole('Athlete'));
        $this->assertSame('gym-one', $user->gym_id);
    }
}
