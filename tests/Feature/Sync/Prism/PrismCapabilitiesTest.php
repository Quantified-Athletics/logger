<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use App\Sync\Services\AppleJwtVerifier;
use App\Sync\SignedInUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * S3 (#150): the capabilities tell a sync client the user's Prism level and gym, as two more keys
 * beside `library_editor` and `admin`: `prism` is `"editor"` with `Programmer` (it wins over `Coach`),
 * `"viewer"` with `Coach`, else null; `gym` is the user's `gym_id`. The sign-in body, the Google
 * redirect query, `GET /me` and the `X-Capabilities` header carry the same object. Only a Google or
 * Apple sign-in makes a staff user a Coach; a password sign-in grants nothing (#152).
 */
class PrismCapabilitiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'prism_access.staff_domains' => ['staff-one.example.test' => 'gym-one'],
            'exercise_library.editors' => ['editor@example.test'],
        ]);
        Gym::query()->create(['id' => 'gym-one', 'name' => 'Gym One']);
        Gym::query()->create(['id' => 'gym-two', 'name' => 'Gym Two']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * @param  list<string>  $roles
     */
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

        return $user->fresh();
    }

    /**
     * @return array<string, array{0: list<string>, 1: ?string, 2: array{library_editor: bool, admin: bool, prism: ?string, gym: ?string}}>
     */
    public static function roleCombinations(): array
    {
        return [
            'no role' => [[], null, ['library_editor' => false, 'admin' => false, 'prism' => null, 'gym' => null]],
            'an Athlete' => [['Athlete'], null, ['library_editor' => false, 'admin' => false, 'prism' => null, 'gym' => null]],
            'a Coach' => [['Coach'], 'gym-one', ['library_editor' => false, 'admin' => false, 'prism' => 'viewer', 'gym' => 'gym-one']],
            'a Programmer' => [['Programmer'], 'gym-two', ['library_editor' => false, 'admin' => false, 'prism' => 'editor', 'gym' => 'gym-two']],
            'a Coach and Programmer' => [['Coach', 'Programmer'], 'gym-one', ['library_editor' => false, 'admin' => false, 'prism' => 'editor', 'gym' => 'gym-one']],
            'an Athlete Coach' => [['Athlete', 'Coach'], 'gym-one', ['library_editor' => false, 'admin' => false, 'prism' => 'viewer', 'gym' => 'gym-one']],
            'an Admin Programmer' => [['Admin', 'Programmer'], null, ['library_editor' => false, 'admin' => true, 'prism' => 'editor', 'gym' => null]],
            'an Admin alone' => [['Admin'], null, ['library_editor' => false, 'admin' => true, 'prism' => null, 'gym' => null]],
            'a gym but no Prism role' => [['Athlete'], 'gym-one', ['library_editor' => false, 'admin' => false, 'prism' => null, 'gym' => 'gym-one']],
        ];
    }

    /**
     * @param  list<string>  $roles
     * @param  array<string, mixed>  $expected
     */
    #[Test]
    #[DataProvider('roleCombinations')]
    public function capabilities_follow_the_roles_and_the_gym(array $roles, ?string $gymId, array $expected): void
    {
        $user = $this->user('sam@example.test', $roles, $gymId);

        $this->assertSame($expected, (new SignedInUser($user))->capabilities());
    }

    #[Test]
    public function the_existing_keys_keep_their_names_order_and_meaning(): void
    {
        $user = $this->user('editor@example.test', ['Admin', 'Programmer']);

        $capabilities = (new SignedInUser($user))->capabilities();

        $this->assertSame(['library_editor', 'admin', 'prism', 'gym'], array_keys($capabilities));
        $this->assertTrue($capabilities['library_editor']);
        $this->assertTrue($capabilities['admin']);
    }

    #[Test]
    public function the_header_me_and_the_password_sign_in_carry_the_same_object(): void
    {
        $user = $this->user('sam@example.test', ['Programmer'], 'gym-two');
        $expected = ['library_editor' => false, 'admin' => false, 'prism' => 'editor', 'gym' => 'gym-two'];

        $signIn = $this->postJson('/api/sync/login', [
            'email' => 'sam@example.test',
            'password' => 'secret123',
            'device_id' => 'test-device',
        ])->assertOk();
        $this->assertSame($expected, $signIn->json('capabilities'));

        $this->app['auth']->forgetGuards();
        $me = $this->withHeaders([
            'Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken,
            'X-Device-Id' => 'test-device',
        ])->getJson('/api/sync/me')->assertOk();

        $this->assertSame($expected, $me->json('capabilities'));
        $this->assertSame($expected, json_decode((string) $me->headers->get('X-Capabilities'), true));
    }

    #[Test]
    public function a_new_staff_password_registration_answers_with_no_prism_level(): void
    {
        $response = $this->postJson('/api/sync/register', [
            'email' => 'new@staff-one.example.test',
            'password' => 'secret123',
            'name' => 'New Coach',
            'device_id' => 'test-device',
        ])->assertOk();

        $this->assertSame(
            ['library_editor' => false, 'admin' => false, 'prism' => null, 'gym' => null],
            $response->json('capabilities'),
        );
    }

    #[Test]
    public function a_staff_password_login_answers_with_no_prism_level(): void
    {
        $this->user('sam@staff-one.example.test', ['Athlete']);

        $response = $this->postJson('/api/sync/login', [
            'email' => 'sam@staff-one.example.test',
            'password' => 'secret123',
            'device_id' => 'test-device',
        ])->assertOk();

        $this->assertSame(
            ['library_editor' => false, 'admin' => false, 'prism' => null, 'gym' => null],
            $response->json('capabilities'),
        );
    }

    #[Test]
    public function a_staff_apple_sign_in_answers_as_a_viewer_of_its_gym(): void
    {
        $this->mock(AppleJwtVerifier::class, function ($mock): void {
            $mock->shouldReceive('verify')->andReturn(['email' => 'new@staff-one.example.test', 'name' => 'New Coach', 'sub' => 'apple-sub']);
        });

        $response = $this->postJson('/api/sync/auth/apple', ['identity_token' => 'valid', 'device_id' => 'test-device'])
            ->assertOk();

        $this->assertSame(
            ['library_editor' => false, 'admin' => false, 'prism' => 'viewer', 'gym' => 'gym-one'],
            $response->json('capabilities'),
        );
    }

    #[Test]
    public function a_staff_google_sign_in_redirects_as_a_viewer_of_its_gym(): void
    {
        $googleUser = Mockery::mock(SocialiteUser::class);
        $googleUser->shouldReceive('getEmail')->andReturn('new@staff-one.example.test');
        $googleUser->shouldReceive('getName')->andReturn('New Coach');
        $googleUser->shouldReceive('getId')->andReturn('google-sub');
        Socialite::shouldReceive('driver')->with('google')->andReturnSelf();
        Socialite::shouldReceive('stateless')->andReturnSelf();
        Socialite::shouldReceive('redirectUrl')->andReturnSelf();
        Socialite::shouldReceive('user')->andReturn($googleUser);

        $state = base64_encode(json_encode(['device_id' => 'test-device', 'athlete_url' => 'https://squirby.app']));
        $response = $this->get('/api/sync/auth/google/callback?state='.$state.'&code=mock-code')->assertRedirect();

        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertSame(
            ['library_editor' => false, 'admin' => false, 'prism' => 'viewer', 'gym' => 'gym-one'],
            json_decode($params['capabilities'], true),
        );
    }
}
