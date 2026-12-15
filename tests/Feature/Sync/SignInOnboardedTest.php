<?php

namespace Tests\Feature\Sync;

use App\Models\User;
use App\Sync\Models\AthleteBlueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every sign-in says whether the user's saved Athlete profile holds onboarding answers (`onboarded`), so Athlete
 * can send a returning athlete on a new device past its onboarding.
 */
class SignInOnboardedTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: ?array<string, mixed>, 1: bool}>
     */
    public static function profiles(): array
    {
        return [
            'no saved profile' => [null, false],
            'a first name only' => [['firstName' => 'Sam', 'goals' => [], 'intensity' => null, 'availabilityConfirmed' => false], false],
            'an intensity' => [['firstName' => 'Sam', 'intensity' => 2], true],
            'an intensity of zero' => [['intensity' => 0], true],
            'confirmed days' => [['availabilityConfirmed' => true], true],
            'a goal' => [['goals' => ['strength']], true],
        ];
    }

    private function user(?array $blueprint): User
    {
        $user = User::factory()->create([
            'name' => 'Sam Athlete',
            'email' => 'sam@example.test',
            'password' => Hash::make('secret123'),
        ]);
        if ($blueprint !== null) {
            AthleteBlueprint::create(['user_id' => $user->id, 'blueprint_data' => $blueprint]);
        }

        return $user;
    }

    #[DataProvider('profiles')]
    public function test_login_says_whether_the_athlete_is_onboarded(?array $blueprint, bool $expected): void
    {
        $this->user($blueprint);

        $this->postJson('/api/sync/login', [
            'email' => 'sam@example.test',
            'password' => 'secret123',
            'device_id' => 'test-device',
        ])
            ->assertOk()
            ->assertJsonPath('onboarded', $expected);
    }

    #[DataProvider('profiles')]
    public function test_google_callback_redirect_says_whether_the_athlete_is_onboarded(?array $blueprint, bool $expected): void
    {
        $this->user($blueprint);
        $googleUser = Mockery::mock(SocialiteUser::class);
        $googleUser->shouldReceive('getEmail')->andReturn('sam@example.test');
        $googleUser->shouldReceive('getName')->andReturn('Sam Athlete');
        $googleUser->shouldReceive('getId')->andReturn('google-sub');
        Socialite::shouldReceive('driver')->with('google')->andReturnSelf();
        Socialite::shouldReceive('stateless')->andReturnSelf();
        Socialite::shouldReceive('redirectUrl')->andReturnSelf();
        Socialite::shouldReceive('user')->andReturn($googleUser);

        $state = base64_encode(json_encode(['device_id' => 'test-device', 'athlete_url' => 'https://squirby.app']));
        $response = $this->get('/api/sync/auth/google/callback?state='.$state.'&code=mock-code')->assertRedirect();

        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertSame($expected ? '1' : '0', $params['onboarded']);
    }

    public function test_a_new_google_user_is_not_onboarded(): void
    {
        $googleUser = Mockery::mock(SocialiteUser::class);
        $googleUser->shouldReceive('getEmail')->andReturn('new@example.test');
        $googleUser->shouldReceive('getName')->andReturn('New Athlete');
        $googleUser->shouldReceive('getId')->andReturn('google-new');
        Socialite::shouldReceive('driver')->with('google')->andReturnSelf();
        Socialite::shouldReceive('stateless')->andReturnSelf();
        Socialite::shouldReceive('redirectUrl')->andReturnSelf();
        Socialite::shouldReceive('user')->andReturn($googleUser);

        $state = base64_encode(json_encode(['device_id' => 'test-device', 'athlete_url' => 'https://squirby.app']));
        $response = $this->get('/api/sync/auth/google/callback?state='.$state.'&code=mock-code')->assertRedirect();

        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertSame('New Athlete', $params['athlete']);
        $this->assertSame('0', $params['onboarded']);
    }
}
