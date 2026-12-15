<?php

namespace Tests\Feature\Sync;

use App\Models\Role;
use App\Models\User;
use App\Sync\Models\PrismAthletePublication;
use App\Sync\Services\AppleJwtVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #138 S2: every sign-in tells the client what the user may do, as one `capabilities` object
 * (`{"library_editor": bool, "admin": bool, "prism": ?string, "gym": ?string}`; the last two from #150), and every authenticated sync answer repeats it in the
 * `X-Capabilities` header.
 */
class SignInCapabilitiesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: array{library_editor: bool, admin: bool, prism: ?string, gym: ?string}}>
     */
    public static function users(): array
    {
        return [
            'a plain user' => [false, false, ['library_editor' => false, 'admin' => false, 'prism' => null, 'gym' => null]],
            'a plain user on the editor list' => [false, true, ['library_editor' => false, 'admin' => false, 'prism' => null, 'gym' => null]],
            'an Admin' => [true, false, ['library_editor' => false, 'admin' => true, 'prism' => null, 'gym' => null]],
            'an Admin on the editor list' => [true, true, ['library_editor' => true, 'admin' => true, 'prism' => null, 'gym' => null]],
        ];
    }

    private function user(bool $admin, bool $listed): User
    {
        $user = User::factory()->create([
            'name' => 'Sam Coach',
            'email' => 'sam@example.test',
            'password' => Hash::make('secret123'),
        ]);
        if ($admin) {
            $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        }
        config(['exercise_library.editors' => [$listed ? 'SAM@example.test' : 'someone-else@example.test']]);

        return $user;
    }

    /**
     * @return array<string, string>
     */
    private function bearer(User $user, array $abilities = ['*']): array
    {
        return [
            'Authorization' => 'Bearer '.$user->createToken('test', $abilities)->plainTextToken,
            'X-Device-Id' => 'test-device',
        ];
    }

    private function assertCapabilitiesHeader(array $expected, ?string $header): void
    {
        $this->assertNotNull($header, 'the answer carries X-Capabilities');
        $this->assertSame($expected, json_decode($header, true));
    }

    #[DataProvider('users')]
    public function test_login_answers_with_capabilities(bool $admin, bool $listed, array $expected): void
    {
        $this->user($admin, $listed);

        $this->postJson('/api/sync/login', [
            'email' => 'sam@example.test',
            'password' => 'secret123',
            'device_id' => 'test-device',
        ])
            ->assertOk()
            ->assertJsonPath('athlete', 'Sam Coach')
            ->assertJsonPath('email', 'sam@example.test')
            ->assertJsonPath('capabilities', $expected);
    }

    public function test_register_answers_with_capabilities_of_a_new_user(): void
    {
        config(['exercise_library.editors' => ['new@example.test']]);

        $response = $this->postJson('/api/sync/register', [
            'email' => 'new@example.test',
            'password' => 'secret123',
            'name' => 'New Athlete',
            'device_id' => 'test-device',
        ])->assertOk();

        $this->assertSame(['library_editor' => false, 'admin' => false, 'prism' => null, 'gym' => null], $response->json('capabilities'));
        $keys = array_keys($response->json());
        sort($keys);
        $this->assertSame(['athlete', 'capabilities', 'email', 'onboarded', 'status', 'token'], $keys);
    }

    #[DataProvider('users')]
    public function test_apple_sign_in_answers_with_capabilities(bool $admin, bool $listed, array $expected): void
    {
        $this->user($admin, $listed);
        $this->mock(AppleJwtVerifier::class, function ($mock): void {
            $mock->shouldReceive('verify')->andReturn(['email' => 'sam@example.test', 'name' => 'Sam Coach', 'sub' => 'apple-sub']);
        });

        $this->postJson('/api/sync/auth/apple', ['identity_token' => 'valid', 'device_id' => 'test-device'])
            ->assertOk()
            ->assertJsonPath('capabilities', $expected);
    }

    #[DataProvider('users')]
    public function test_google_callback_redirect_carries_capabilities(bool $admin, bool $listed, array $expected): void
    {
        $this->user($admin, $listed);
        $googleUser = Mockery::mock(SocialiteUser::class);
        $googleUser->shouldReceive('getEmail')->andReturn('sam@example.test');
        $googleUser->shouldReceive('getName')->andReturn('Sam Coach');
        $googleUser->shouldReceive('getId')->andReturn('google-sub');
        Socialite::shouldReceive('driver')->with('google')->andReturnSelf();
        Socialite::shouldReceive('stateless')->andReturnSelf();
        Socialite::shouldReceive('redirectUrl')->andReturnSelf();
        Socialite::shouldReceive('user')->andReturn($googleUser);

        $state = base64_encode(json_encode(['device_id' => 'test-device', 'athlete_url' => 'https://squirby.app']));
        $response = $this->get('/api/sync/auth/google/callback?state='.$state.'&code=mock-code')->assertRedirect();

        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertSame('Sam Coach', $params['athlete']);
        $this->assertSame('sam@example.test', $params['email']);
        $this->assertNotEmpty($params['token']);
        $this->assertSame($expected, json_decode($params['capabilities'], true));
    }

    #[DataProvider('users')]
    public function test_me_answers_with_capabilities_and_the_header(bool $admin, bool $listed, array $expected): void
    {
        $user = $this->user($admin, $listed);

        $response = $this->withHeaders($this->bearer($user))->getJson('/api/sync/me')
            ->assertOk()
            ->assertExactJson([
                'id' => $user->id,
                'name' => 'Sam Coach',
                'admin' => $admin,
                'capabilities' => $expected,
            ]);

        $this->assertCapabilitiesHeader($expected, $response->headers->get('X-Capabilities'));
    }

    #[DataProvider('users')]
    public function test_an_authenticated_sync_answer_carries_the_header(bool $admin, bool $listed, array $expected): void
    {
        $user = $this->user($admin, $listed);

        $response = $this->withHeaders($this->bearer($user))->getJson('/api/sync/restore')->assertOk();

        $this->assertCapabilitiesHeader($expected, $response->headers->get('X-Capabilities'));
    }

    public function test_a_refused_sync_answer_carries_the_header_too(): void
    {
        $user = $this->user(false, true);

        $response = $this->withHeaders($this->bearer($user))->postJson('/api/sync/library/ops', ['ops' => []])
            ->assertForbidden();

        $this->assertCapabilitiesHeader(['library_editor' => false, 'admin' => false, 'prism' => null, 'gym' => null], $response->headers->get('X-Capabilities'));
    }

    public function test_every_authenticated_sync_group_carries_the_header(): void
    {
        $user = $this->user(true, true);
        $expected = ['library_editor' => true, 'admin' => true, 'prism' => null, 'gym' => null];

        foreach ([['POST', '/api/sync/logs/batch'], ['POST', '/api/sync/prism/no-such-gym/preferences'], ['GET', '/api/sync/prism/no-such-gym/changes']] as [$method, $uri]) {
            $this->app['auth']->forgetGuards();
            $response = $this->withHeaders($this->bearer($user))->json($method, $uri, []);
            $this->assertCapabilitiesHeader($expected, $response->headers->get('X-Capabilities'));
        }

        $this->app['auth']->forgetGuards();
        $response = $this->withHeaders($this->bearer($user, [PrismAthletePublication::READ_ABILITY]))
            ->getJson('/api/sync/athlete-publications')
            ->assertOk();
        $this->assertCapabilitiesHeader($expected, $response->headers->get('X-Capabilities'));
    }

    public function test_an_unauthenticated_answer_carries_no_header(): void
    {
        $this->getJson('/api/sync/me')->assertUnauthorized()->assertHeaderMissing('X-Capabilities');
        $this->getJson('/api/sync/library', ['X-Device-Id' => 'test-device'])->assertHeaderMissing('X-Capabilities');
    }

    public function test_a_browser_may_read_the_capabilities_header(): void
    {
        $user = $this->user(false, false);

        $response = $this->withHeaders($this->bearer($user) + ['Origin' => 'http://localhost:5173'])->getJson('/api/sync/me');

        $this->assertStringContainsStringIgnoringCase('X-Capabilities', (string) $response->headers->get('Access-Control-Expose-Headers'));
    }
}
