<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\Exercise;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

class PrismExercisesStoreTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    protected function setUp(): void
    {
        parent::setUp();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
    }

    public function test_upserts_creates_gym_exercise_rows_with_deleted_at_null(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($this->asPrismProgrammer($user, 'the-cove'), ['*']);

        $payload = [
            'upserts' => [
                [
                    'exercise_id' => 'back-squat',
                    'record' => ['id' => 'back-squat', 'name' => 'Low Bar Squat', 'aliases' => [], 'category' => 'squat'],
                ],
            ],
            'removals' => [],
        ];

        $response = $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])
            ->postJson('/api/sync/prism/the-cove/exercises', $payload);

        $response->assertStatus(200)
            ->assertJson(['status' => 'ok'])
            ->assertJsonStructure(['status', 'updated_at']);

        $row = Exercise::withTrashed()->where('gym_id', 'the-cove')->sole();
        $this->assertEquals('back-squat', $row->canonical_name);
        $this->assertEquals('Low Bar Squat', $row->name);
        $this->assertEquals('squat', $row->category);
        $this->assertNull($row->user_id);
        $this->assertNull($row->deleted_at);
    }

    public function test_removals_writes_tombstone(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($this->asPrismProgrammer($user, 'the-cove'), ['*']);

        $this->withHeaders(['X-Device-Id' => 'dev-uuid-old'])
            ->postJson('/api/sync/prism/the-cove/exercises', [
                'upserts' => [['exercise_id' => 'back-squat', 'record' => ['id' => 'back-squat', 'name' => 'Low Bar Squat', 'aliases' => []]]],
                'removals' => [],
            ])->assertStatus(200);

        $payload = [
            'upserts' => [],
            'removals' => [
                ['exercise_id' => 'back-squat'],
            ],
        ];

        $response = $this->withHeaders(['X-Device-Id' => 'dev-uuid-2'])
            ->postJson('/api/sync/prism/the-cove/exercises', $payload);

        $response->assertStatus(200)
            ->assertJson(['status' => 'ok']);

        $row = Exercise::withTrashed()->where('gym_id', 'the-cove')->sole();
        $this->assertNotNull($row->deleted_at);
    }

    public function test_re_upserting_tombstoned_exercise_clears_deleted_at(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($this->asPrismProgrammer($user, 'the-cove'), ['*']);

        // First remove (tombstone)
        $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])
            ->postJson('/api/sync/prism/the-cove/exercises', [
                'upserts' => [],
                'removals' => [
                    ['exercise_id' => 'back-squat'],
                ],
            ])->assertStatus(200);

        $row = Exercise::withTrashed()->where('gym_id', 'the-cove')->sole();
        $this->assertNotNull($row->deleted_at);

        // Re-upsert
        $response = $this->withHeaders(['X-Device-Id' => 'dev-uuid-2'])
            ->postJson('/api/sync/prism/the-cove/exercises', [
                'upserts' => [
                    [
                        'exercise_id' => 'back-squat',
                        'record' => ['id' => 'back-squat', 'name' => 'Restored Squat', 'aliases' => []],
                    ],
                ],
                'removals' => [],
            ]);

        $response->assertStatus(200);

        $row = Exercise::withTrashed()->where('gym_id', 'the-cove')->sole();
        $this->assertNull($row->deleted_at);
        $this->assertEquals('Restored Squat', $row->name);
    }

    public function test_unknown_gym_returns_404(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($this->asPrismProgrammerOnAnyGym($user), ['*']);

        $response = $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])
            ->postJson('/api/sync/prism/nonexistent-gym/exercises', [
                'upserts' => [],
                'removals' => [],
            ]);

        $response->assertStatus(404)
            ->assertJson([
                'status' => 'error',
                'message' => 'Gym not found.',
            ]);
    }

    public function test_unauthenticated_request_returns_401(): void
    {
        $response = $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])
            ->postJson('/api/sync/prism/the-cove/exercises', [
                'upserts' => [],
                'removals' => [],
            ]);

        $response->assertStatus(401)
            ->assertJson([
                'status' => 'error',
                'message' => 'Unauthenticated.',
            ]);
    }

    public function test_missing_upserts_and_removals_returns_422(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($this->asPrismProgrammer($user, 'the-cove'), ['*']);

        $response = $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])
            ->postJson('/api/sync/prism/the-cove/exercises', []);

        $response->assertStatus(422)
            ->assertJson([
                'status' => 'error',
            ]);
    }
}
