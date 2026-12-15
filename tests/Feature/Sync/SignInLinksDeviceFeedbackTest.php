<?php

namespace Tests\Feature\Sync;

use App\Models\User;
use App\Sync\Models\AthleteFeedback;
use App\Sync\Services\AppleJwtVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/**
 * Every sign-in that carries a device id links that device's anonymous feedback to the user (issue #179, S3).
 */
class SignInLinksDeviceFeedbackTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_ID = '6f1c2b8e-3d4a-4e5f-9a1b-2c3d4e5f6a7b';

    private const OTHER_DEVICE_ID = '0a9b8c7d-6e5f-4a3b-8c2d-1e0f9a8b7c6d';

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_login_links_the_devices_anonymous_feedback(): void
    {
        $user = $this->existingUser();
        $rows = $this->seedFeedback();

        $this->login(self::DEVICE_ID)->assertOk();

        $this->assertLinked($rows, $user);
    }

    public function test_register_links_the_devices_anonymous_feedback(): void
    {
        $rows = $this->seedFeedback();

        $this->postJson('/api/sync/register', [
            'name' => 'New Athlete',
            'email' => 'new@example.test',
            'password' => 'secret123',
            'device_id' => self::DEVICE_ID,
        ])->assertOk();

        $this->assertLinked($rows, User::query()->where('email', 'new@example.test')->firstOrFail());
    }

    public function test_apple_sign_in_links_the_devices_anonymous_feedback(): void
    {
        $user = $this->existingUser();
        $rows = $this->seedFeedback();
        $this->mockApple();

        $this->postJson('/api/sync/auth/apple', ['identity_token' => 'valid', 'device_id' => self::DEVICE_ID])
            ->assertOk();

        $this->assertLinked($rows, $user);
    }

    public function test_google_callback_links_the_devices_anonymous_feedback(): void
    {
        $user = $this->existingUser();
        $rows = $this->seedFeedback();

        $this->googleCallback(['device_id' => self::DEVICE_ID, 'athlete_url' => 'https://squirby.app'])
            ->assertRedirect();

        $this->assertLinked($rows, $user);
    }

    public function test_google_callback_without_a_device_id_links_nothing(): void
    {
        $this->existingUser();
        $defaultDeviceRow = AthleteFeedback::create($this->feedback(['device_id' => 'athlete-pwa']));
        $rows = $this->seedFeedback();

        $this->googleCallback(['athlete_url' => 'https://squirby.app'])->assertRedirect();

        $this->assertNull($defaultDeviceRow->fresh()->user_id);
        $this->assertNull($rows['anonymous']->fresh()->user_id);
        $this->assertNull($rows['otherDevice']->fresh()->user_id);
    }

    public function test_a_device_id_that_is_not_a_uuid_links_nothing(): void
    {
        $this->existingUser();
        $row = AthleteFeedback::create($this->feedback(['device_id' => 'test-device']));

        $this->login('test-device')->assertOk();

        $this->assertNull($row->fresh()->user_id);
    }

    public function test_a_failed_login_links_nothing(): void
    {
        $this->existingUser();
        $rows = $this->seedFeedback();

        $this->postJson('/api/sync/login', [
            'email' => 'sam@example.test',
            'password' => 'wrong-password',
            'device_id' => self::DEVICE_ID,
        ])->assertUnauthorized();

        $this->assertNull($rows['anonymous']->fresh()->user_id);
    }

    public function test_a_sign_in_never_fails_because_of_linking(): void
    {
        $this->existingUser();
        Schema::drop('athlete_feedback');

        $this->login(self::DEVICE_ID)->assertOk()->assertJsonStructure(['token']);
    }

    public function test_the_sign_in_answers_are_unchanged(): void
    {
        $this->existingUser();
        $this->seedFeedback();

        $keys = array_keys($this->login(self::DEVICE_ID)->assertOk()->json());
        sort($keys);
        $this->assertSame(['athlete', 'capabilities', 'email', 'onboarded', 'status', 'token'], $keys);

        $this->mockApple();
        $keys = array_keys($this->postJson('/api/sync/auth/apple', ['identity_token' => 'valid', 'device_id' => self::DEVICE_ID])->assertOk()->json());
        sort($keys);
        $this->assertSame(['athlete', 'capabilities', 'email', 'onboarded', 'status', 'token'], $keys);

        $response = $this->googleCallback(['device_id' => self::DEVICE_ID, 'athlete_url' => 'https://squirby.app'])->assertRedirect();
        $this->assertStringStartsWith('https://squirby.app/auth/callback?', $response->headers->get('Location'));
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertSame('Sam Athlete', $params['athlete']);
        $this->assertArrayHasKey('token', $params);
    }

    private function existingUser(): User
    {
        return User::factory()->create([
            'name' => 'Sam Athlete',
            'email' => 'sam@example.test',
            'password' => Hash::make('secret123'),
        ]);
    }

    private function otherUser(): User
    {
        return User::query()->where('email', 'other@example.test')->first()
            ?? User::factory()->create(['email' => 'other@example.test']);
    }

    /**
     * @return array{anonymous: AthleteFeedback, anonymousToo: AthleteFeedback, otherDevice: AthleteFeedback, ownedByOther: AthleteFeedback}
     */
    private function seedFeedback(): array
    {
        return [
            'anonymous' => AthleteFeedback::create($this->feedback()),
            'anonymousToo' => AthleteFeedback::create($this->feedback(['date' => '2026-12-14'])),
            'otherDevice' => AthleteFeedback::create($this->feedback(['device_id' => self::OTHER_DEVICE_ID])),
            'ownedByOther' => AthleteFeedback::create($this->feedback(['track' => 'engine', 'user_id' => $this->otherUser()->id])),
        ];
    }

    /**
     * @param  array{anonymous: AthleteFeedback, anonymousToo: AthleteFeedback, otherDevice: AthleteFeedback, ownedByOther: AthleteFeedback}  $rows
     */
    private function assertLinked(array $rows, User $user): void
    {
        $this->assertSame($user->id, $rows['anonymous']->fresh()->user_id);
        $this->assertSame($user->id, $rows['anonymousToo']->fresh()->user_id);
        $this->assertNull($rows['otherDevice']->fresh()->user_id);
        $this->assertSame($this->otherUser()->id, $rows['ownedByOther']->fresh()->user_id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function feedback(array $overrides = []): array
    {
        return array_merge([
            'device_id' => self::DEVICE_ID,
            'user_id' => null,
            'date' => '2026-12-15',
            'track' => 'strength',
            'comment' => 'Felt good',
        ], $overrides);
    }

    private function login(string $deviceId): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/sync/login', [
            'email' => 'sam@example.test',
            'password' => 'secret123',
            'device_id' => $deviceId,
        ]);
    }

    private function mockApple(): void
    {
        $this->mock(AppleJwtVerifier::class, function ($mock): void {
            $mock->shouldReceive('verify')->andReturn(['email' => 'sam@example.test', 'name' => 'Sam Athlete', 'sub' => 'apple-sub']);
        });
    }

    /**
     * @param  array<string, string>  $state
     */
    private function googleCallback(array $state): \Illuminate\Testing\TestResponse
    {
        $googleUser = Mockery::mock(SocialiteUser::class);
        $googleUser->shouldReceive('getEmail')->andReturn('sam@example.test');
        $googleUser->shouldReceive('getName')->andReturn('Sam Athlete');
        $googleUser->shouldReceive('getId')->andReturn('google-sub');
        Socialite::shouldReceive('driver')->with('google')->andReturnSelf();
        Socialite::shouldReceive('stateless')->andReturnSelf();
        Socialite::shouldReceive('redirectUrl')->andReturnSelf();
        Socialite::shouldReceive('user')->andReturn($googleUser);

        return $this->get('/api/sync/auth/google/callback?state='.base64_encode(json_encode($state)).'&code=mock-code');
    }
}
