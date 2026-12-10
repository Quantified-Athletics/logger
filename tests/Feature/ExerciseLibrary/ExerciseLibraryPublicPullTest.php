<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\Models\Exercise;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * L1 Phase 4 (#64): `GET /api/sync/library` is public, throttled per device, and answers a 304 to a
 * matching `If-None-Match`. `POST /api/sync/library/ops` still needs a full-access token.
 */
class ExerciseLibraryPublicPullTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Exercise::factory()->create([
            'canonical_name' => 'back_squat',
            'name' => 'Back Squat',
            'log_type' => 'barbell',
            'user_id' => null,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $ops
     */
    private function apply(array $ops): void
    {
        app(ExerciseLibraryOpsService::class)->apply(['ops' => $ops], false, ExerciseLibraryChangeSource::Command);
    }

    private function addFrontSquat(): void
    {
        $this->apply([['op' => 'add', 'id' => 'front_squat', 'set' => ['name' => 'Front Squat', 'equipment' => ['barbell']], 'reason' => 'a new squat']]);
    }

    public function test_no_token_gets_the_full_library_for_since_zero(): void
    {
        $response = $this->getJson('/api/sync/library?since=0')->assertOk();

        $this->assertSame(['version', 'mark', 'full', 'records', 'merged'], array_keys($response->json()));
        $response->assertJsonPath('version', 0)->assertJsonPath('full', true)->assertJsonPath('merged', []);
        $this->assertSame(['back_squat'], array_column($response->json('records'), 'id'));
    }

    public function test_no_token_gets_the_delta_for_a_later_since(): void
    {
        $this->addFrontSquat();
        $since = ExerciseLibraryChange::currentVersion();
        $this->apply([['op' => 'update', 'id' => 'front_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);

        $response = $this->getJson("/api/sync/library?since={$since}")->assertOk();

        $response->assertJsonPath('full', false)
            ->assertJsonPath('version', ExerciseLibraryChange::currentVersion())
            ->assertJsonPath('merged', []);
        $this->assertSame(['front_squat'], array_column($response->json('records'), 'id'));
    }

    public function test_relays_read_token_still_reads_the_library(): void
    {
        $owner = User::factory()->create(['email' => 'relay@example.test']);
        Artisan::call('exercise-library:read-token', ['email' => $owner->email, '--no-interaction' => true]);
        preg_match('/^(\d+\|\S+)$/m', Artisan::output(), $matches);

        $this->withHeaders(['Authorization' => "Bearer {$matches[1]}"])
            ->getJson('/api/sync/library')
            ->assertOk()
            ->assertJsonPath('full', true);
    }

    public function test_a_matching_if_none_match_is_304_with_no_body(): void
    {
        $etag = $this->getJson('/api/sync/library?since=0')->assertOk()->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $response = $this->withHeaders(['If-None-Match' => $etag])->getJson('/api/sync/library?since=0');

        $response->assertStatus(304);
        $this->assertSame('', $response->getContent());
        $this->assertSame($etag, $response->headers->get('ETag'));
    }

    public function test_a_library_change_gives_a_new_etag_and_a_200(): void
    {
        $etag = $this->getJson('/api/sync/library?since=0')->headers->get('ETag');

        $this->addFrontSquat();

        $response = $this->withHeaders(['If-None-Match' => $etag])->getJson('/api/sync/library?since=0');
        $response->assertOk();
        $this->assertNotSame($etag, $response->headers->get('ETag'));
        $this->assertContains('front_squat', array_column($response->json('records'), 'id'));
    }

    /**
     * A restored database reuses change ids, so the same version number can stand for another history. A
     * client that cached an answer from before the restore must get the new one, not a 304.
     */
    public function test_a_rewound_history_at_the_same_version_gives_a_new_etag(): void
    {
        $this->addFrontSquat();
        $version = ExerciseLibraryChange::currentVersion();
        $etag = $this->getJson('/api/sync/library?since=0')->headers->get('ETag');

        ExerciseLibraryChange::query()->whereKey($version)->update([
            'canonical_name' => 'back_squat',
            'created_at' => now()->addMinute(),
        ]);

        $response = $this->withHeaders(['If-None-Match' => $etag])->getJson('/api/sync/library?since=0');
        $response->assertOk()->assertJsonPath('version', $version);
        $this->assertNotSame($etag, $response->headers->get('ETag'));
    }

    public function test_the_etag_differs_per_since(): void
    {
        $this->addFrontSquat();

        $full = $this->getJson('/api/sync/library?since=0')->headers->get('ETag');
        $delta = $this->getJson('/api/sync/library?since=1')->headers->get('ETag');

        $this->assertNotSame($full, $delta);
    }

    public function test_library_ops_without_a_token_is_still_401(): void
    {
        $this->postJson('/api/sync/library/ops', ['ops' => []])->assertUnauthorized();
    }

    public function test_the_throttle_keys_by_device(): void
    {
        config(['rate_limits.library.per_minute' => 2]);

        foreach (['dev-a', 'dev-b'] as $device) {
            for ($request = 0; $request < 2; $request++) {
                $this->withHeaders(['X-Device-Id' => $device])->getJson('/api/sync/library')->assertOk();
            }
        }

        $this->withHeaders(['X-Device-Id' => 'dev-a'])->getJson('/api/sync/library')->assertStatus(429);
        $this->withHeaders(['X-Device-Id' => 'dev-c'])->getJson('/api/sync/library')->assertOk();
    }

    public function test_the_route_takes_no_sign_in(): void
    {
        $route = collect(app('router')->getRoutes()->getRoutes())
            ->first(fn ($route): bool => $route->uri() === 'api/sync/library' && in_array('GET', $route->methods(), true));

        $this->assertNotNull($route, 'Missing GET api/sync/library');
        $middleware = $route->gatherMiddleware();
        $this->assertContains('device-id', $middleware);
        $this->assertContains('throttle:library', $middleware);
        $this->assertNotContains('auth:sanctum', $middleware);
    }
}
