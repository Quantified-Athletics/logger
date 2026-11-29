<?php

namespace Tests\Feature\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P1 Phase 3 (#60): a token with only `exercise-library:read` reads `GET /api/sync/library` and
 * nothing else, and `exercise-library:read-token` mints one.
 */
class ExerciseLibraryReadTokenTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['email' => 'relay@example.test']);
        config(['exercise_library.editors' => ['relay@example.test']]);
        Exercise::factory()->create([
            'canonical_name' => 'back_squat',
            'name' => 'Back Squat',
            'log_type' => 'barbell',
            'user_id' => null,
        ]);
    }

    private function mintToken(string $email = 'relay@example.test'): string
    {
        $exitCode = Artisan::call('exercise-library:read-token', ['email' => $email, '--no-interaction' => true]);
        $this->assertSame(0, $exitCode);
        $this->assertSame(1, preg_match('/^(\d+\|\S+)$/m', Artisan::output(), $matches), 'the command prints the token');

        return $matches[1];
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $body
     */
    private function asToken(string $token, string $method, string $uri, array $headers = [], array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$token}", ...$headers])->json($method, $uri, $body);
    }

    public function test_command_mints_a_token_whose_only_ability_is_reading_the_library(): void
    {
        $token = $this->mintToken();

        $stored = PersonalAccessToken::findToken($token);
        $this->assertNotNull($stored);
        $this->assertSame(['exercise-library:read'], $stored->abilities);
        $this->assertTrue($stored->tokenable->is($this->owner));
    }

    public function test_command_refuses_an_unknown_email_and_mints_nothing(): void
    {
        $exitCode = Artisan::call('exercise-library:read-token', ['email' => 'nobody@example.test', '--no-interaction' => true]);

        $this->assertNotSame(0, $exitCode);
        $this->assertStringContainsString('No user has that email.', Artisan::output());
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_read_token_reads_the_library_without_a_device_id(): void
    {
        $response = $this->asToken($this->mintToken(), 'GET', '/api/sync/library');

        $response->assertOk()->assertJsonPath('full', true);
        $this->assertSame(['back_squat'], array_column($response->json('records'), 'id'));
    }

    public function test_read_token_gets_the_same_answer_as_a_full_access_token(): void
    {
        $fullToken = $this->owner->createToken('device-a')->plainTextToken;

        $full = $this->asToken($fullToken, 'GET', '/api/sync/library?since=0', ['X-Device-Id' => 'dev-a'])->assertOk();
        $read = $this->asToken($this->mintToken(), 'GET', '/api/sync/library?since=0')->assertOk();

        $this->assertSame($full->json(), $read->json());
    }

    public function test_full_access_token_still_reads_the_library_with_its_device_id(): void
    {
        $fullToken = $this->owner->createToken('device-a')->plainTextToken;

        $this->asToken($fullToken, 'GET', '/api/sync/library', ['X-Device-Id' => 'dev-a'])
            ->assertOk()
            ->assertJsonPath('full', true);
    }

    public function test_guest_gets_401_on_the_library(): void
    {
        $this->getJson('/api/sync/library')->assertStatus(401);
    }

    public function test_a_token_with_another_narrow_ability_gets_403_on_the_library(): void
    {
        $publicationsToken = $this->owner->createToken('athlete-publications-read', ['athlete-publications:read'])->plainTextToken;

        $this->asToken($publicationsToken, 'GET', '/api/sync/library')->assertStatus(403);
    }

    /**
     * An empty ops list is refused by validation (422), past the token and editor checks.
     */
    public function test_the_owners_full_access_token_reaches_the_ops_endpoint(): void
    {
        $fullToken = $this->owner->createToken('device-a')->plainTextToken;

        $this->asToken($fullToken, 'POST', '/api/sync/library/ops', ['X-Device-Id' => 'dev-a'], ['ops' => []])
            ->assertStatus(422);
    }

    /**
     * The token's owner is an editor, so on the ops endpoint only the token itself is refused.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function otherRouteProvider(): array
    {
        return [
            'library ops' => ['POST', '/api/sync/library/ops'],
            'changes' => ['GET', '/api/sync/changes'],
            'whoami' => ['GET', '/api/sync/me'],
            'athlete publications' => ['GET', '/api/sync/athlete-publications'],
        ];
    }

    #[DataProvider('otherRouteProvider')]
    public function test_read_token_gets_403_on_every_other_route(string $method, string $uri): void
    {
        $this->asToken($this->mintToken(), $method, $uri, ['X-Device-Id' => 'relay'], ['ops' => []])
            ->assertStatus(403);
    }
}
