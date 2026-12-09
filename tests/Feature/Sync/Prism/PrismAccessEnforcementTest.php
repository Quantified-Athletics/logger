<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\Role;
use App\Models\User;
use App\Sync\Middleware\EnsurePrismAccess;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * S4 (#150): every `/prism/{gym}/…` route needs a Prism role and the user's own gym (an Admin may open
 * any). `GET …/changes` and `POST …/comments` need `viewer`, every other `POST` needs `editor`. A
 * refusal is `403 {"status":"forbidden"}` and writes nothing.
 */
class PrismAccessEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private const COMMENT = '6f1c2d3e-4a5b-4c6d-8e7f-9a0b1c2d3e4f';

    private const WORKOUT = '7d9f2c1e-8a4b-4c3d-9e2f-1a2b3c4d5e6f';

    protected function setUp(): void
    {
        parent::setUp();
        Gym::query()->create(['id' => 'gym-one', 'name' => 'Gym One']);
        Gym::query()->create(['id' => 'gym-two', 'name' => 'Gym Two']);
    }

    /**
     * @param  list<string>  $roles
     */
    private function signIn(array $roles, ?string $gymId): User
    {
        $user = User::factory()->create();
        foreach ($roles as $role) {
            $user->roles()->attach(Role::firstOrCreate(['name' => $role]));
        }
        $user->forceFill(['gym_id' => $gymId])->save();
        Sanctum::actingAs($user->fresh(), ['*']);

        return $user;
    }

    private function postCells(string $gym): TestResponse
    {
        return $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->postJson("/api/sync/prism/{$gym}/programs/prog-1/cells", [
                'cells' => [['cell_id' => 'w1d1', 'text' => 'Back Squat 3x5']],
            ]);
    }

    private function postComment(string $gym): TestResponse
    {
        return $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->postJson("/api/sync/prism/{$gym}/programs/prog-1/comments", [
                'upserts' => [['uuid' => self::COMMENT, 'workout_uuid' => self::WORKOUT, 'body' => 'Too much volume']],
            ]);
    }

    private function getChanges(string $gym): TestResponse
    {
        return $this->withHeaders(['X-Device-Id' => 'dev-1'])->getJson("/api/sync/prism/{$gym}/changes");
    }

    private function assertForbidden(TestResponse $response): void
    {
        $response->assertStatus(403);
        $this->assertSame(['status' => 'forbidden'], $response->json());
    }

    #[Test]
    public function a_coach_cannot_write_cells_and_nothing_is_written(): void
    {
        $this->signIn(['Coach'], 'gym-one');

        $this->assertForbidden($this->postCells('gym-one'));
        $this->assertDatabaseCount('prism_program_cells', 0);
    }

    #[Test]
    public function a_coach_reads_changes_and_comments_on_their_own_gym(): void
    {
        $this->signIn(['Coach'], 'gym-one');

        $this->getChanges('gym-one')->assertOk();
        $this->postComment('gym-one')->assertOk();
        $this->assertDatabaseCount('prism_program_comments', 1);
    }

    #[Test]
    public function a_coach_is_refused_on_another_gym(): void
    {
        $this->signIn(['Coach'], 'gym-one');

        $this->assertForbidden($this->getChanges('gym-two'));
        $this->assertForbidden($this->postComment('gym-two'));
        $this->assertDatabaseCount('prism_program_comments', 0);
    }

    #[Test]
    public function a_programmer_writes_their_own_gym_and_is_refused_on_another(): void
    {
        $this->signIn(['Programmer'], 'gym-one');

        $this->postCells('gym-one')->assertOk();
        $this->getChanges('gym-one')->assertOk();
        $this->postComment('gym-one')->assertOk();

        $this->assertForbidden($this->postCells('gym-two'));
        $this->assertForbidden($this->getChanges('gym-two'));
        $this->assertDatabaseCount('prism_program_cells', 1);
    }

    #[Test]
    public function a_programmer_who_is_also_a_coach_is_an_editor(): void
    {
        $this->signIn(['Coach', 'Programmer'], 'gym-one');

        $this->postCells('gym-one')->assertOk();
    }

    #[Test]
    public function a_programmer_with_no_gym_is_refused_everywhere(): void
    {
        $this->signIn(['Programmer'], null);

        $this->assertForbidden($this->postCells('gym-one'));
        $this->assertForbidden($this->getChanges('gym-one'));
    }

    #[Test]
    public function an_admin_programmer_with_no_gym_passes_on_any_gym(): void
    {
        $this->signIn(['Admin', 'Programmer'], null);

        $this->postCells('gym-one')->assertOk();
        $this->postCells('gym-two')->assertOk();
        $this->getChanges('gym-two')->assertOk();
    }

    #[Test]
    public function an_admin_coach_may_read_any_gym_but_not_write(): void
    {
        $this->signIn(['Admin', 'Coach'], 'gym-one');

        $this->getChanges('gym-two')->assertOk();
        $this->assertForbidden($this->postCells('gym-two'));
    }

    #[Test]
    public function an_admin_with_no_prism_role_is_refused(): void
    {
        $this->signIn(['Admin'], null);

        $this->assertForbidden($this->getChanges('gym-one'));
        $this->assertForbidden($this->postCells('gym-one'));
    }

    #[Test]
    public function an_admin_programmer_still_gets_404_for_an_unknown_gym(): void
    {
        $this->signIn(['Admin', 'Programmer'], null);

        $this->getChanges('no-such-gym')->assertNotFound();
    }

    #[Test]
    public function a_user_with_neither_role_is_refused_on_every_prism_route(): void
    {
        $this->signIn([], 'gym-one');

        foreach ($this->prismRoutes() as $route) {
            $uri = str_replace(
                ['{gym}', '{program_uuid}', '{exerciseId}'],
                ['gym-one', 'prog-1', 'ex-1'],
                '/'.$route->uri()
            );
            $method = in_array('POST', $route->methods(), true) ? 'POST' : 'GET';
            $response = $this->withHeaders(['X-Device-Id' => 'dev-1'])->json($method, $uri, []);

            $response->assertStatus(403);
            $this->assertSame(['status' => 'forbidden'], $response->json(), "{$method} {$uri}");
        }
        $this->assertDatabaseCount('prism_program_cells', 0);
        $this->assertDatabaseCount('prism_program_comments', 0);
    }

    #[Test]
    public function a_refusal_still_carries_the_capabilities_header(): void
    {
        $this->signIn(['Coach'], 'gym-one');

        $response = $this->postCells('gym-one');

        $this->assertForbidden($response);
        $this->assertSame(
            ['library_editor' => false, 'admin' => false, 'prism' => 'viewer', 'gym' => 'gym-one'],
            json_decode($response->headers->get('X-Capabilities'), true)
        );
    }

    /** The one public Prism route: a gym display reads it without sign-in (#172, `PrismDisplayChangesTest`). */
    private const PUBLIC_DISPLAY_URI = 'api/sync/prism/{gym}/display/changes';

    #[Test]
    public function every_prism_route_carries_the_middleware_at_its_level(): void
    {
        $routes = $this->prismRoutes();
        $this->assertGreaterThanOrEqual(13, count($routes));

        foreach ($routes as $route) {
            $readable = in_array('GET', $route->methods(), true)
                || str_ends_with($route->uri(), '/comments');
            $expected = EnsurePrismAccess::class.':'.($readable ? 'viewer' : 'editor');
            $prismMiddleware = array_values(array_filter(
                $route->gatherMiddleware(),
                fn ($middleware) => is_string($middleware) && str_starts_with($middleware, EnsurePrismAccess::class)
            ));

            $this->assertSame([$expected], $prismMiddleware, $route->uri());
        }
    }

    #[Test]
    public function the_comment_route_keeps_the_write_throttle_and_the_rest_of_its_middleware(): void
    {
        $comments = $this->routeFor('api/sync/prism/{gym}/programs/{program_uuid}/comments');
        $cells = $this->routeFor('api/sync/prism/{gym}/programs/{program_uuid}/cells');

        $withoutPrism = fn (RoutingRoute $route) => array_values(array_filter(
            $route->gatherMiddleware(),
            fn ($middleware) => ! (is_string($middleware) && str_starts_with($middleware, EnsurePrismAccess::class))
        ));

        $this->assertSame($withoutPrism($cells), $withoutPrism($comments));
        $this->assertContains('throttle:prism-write', $comments->gatherMiddleware());
    }

    /**
     * @return list<RoutingRoute>
     */
    private function prismRoutes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/sync/prism/')
                && $route->uri() !== self::PUBLIC_DISPLAY_URI
        ));
    }

    private function routeFor(string $uri): RoutingRoute
    {
        foreach ($this->prismRoutes() as $route) {
            if ($route->uri() === $uri) {
                return $route;
            }
        }
        $this->fail("No route {$uri}");
    }
}
