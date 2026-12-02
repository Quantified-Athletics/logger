<?php

namespace Tests\Feature\Sync;

use App\Models\Exercise;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FormerIdExerciseCreateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, string>
     */
    private function headersFor(User $user): array
    {
        return [
            'Authorization' => 'Bearer '.$user->createToken('test-device')->plainTextToken,
            'X-Device-Id' => 'device-former-id-create',
        ];
    }

    public function test_a_create_call_with_a_former_id_returns_the_standard_exercise_and_creates_nothing(): void
    {
        $standard = Exercise::factory()->create([
            'name' => 'Pull-up',
            'canonical_name' => 'pull_up_bodyweight',
            'log_type' => 'bodyweight',
            'former_ids' => ['pull_up'],
        ]);
        $user = User::factory()->create();

        $response = $this->withHeaders($this->headersFor($user))->postJson('/api/sync/exercises', [
            'title' => 'Pull Up',
            'canonical_name' => 'pull_up',
            'log_type' => 'bodyweight',
        ]);

        $response->assertStatus(200)->assertJson([
            'status' => 'ok',
            'exercise_id' => $standard->id,
            'canonical_name' => 'pull_up_bodyweight',
        ]);
        $this->assertSame(1, Exercise::withTrashed()->count());
        $standard->refresh();
        $this->assertNull($standard->user_id);
        $this->assertSame('Pull-up', $standard->name);
    }

    public function test_a_former_id_derived_from_the_title_is_matched_too(): void
    {
        $standard = Exercise::factory()->create([
            'name' => 'Pull-up',
            'canonical_name' => 'pull_up_bodyweight',
            'log_type' => 'bodyweight',
            'former_ids' => ['pull_up'],
        ]);
        $user = User::factory()->create();

        $response = $this->withHeaders($this->headersFor($user))->postJson('/api/sync/exercises', [
            'title' => 'Pull Up',
            'log_type' => 'bodyweight',
        ]);

        $response->assertStatus(200)->assertJson(['exercise_id' => $standard->id]);
        $this->assertSame(1, Exercise::withTrashed()->count());
    }

    public function test_a_name_that_is_no_former_id_still_creates_a_user_exercise(): void
    {
        Exercise::factory()->create([
            'name' => 'Pull-up',
            'canonical_name' => 'pull_up_bodyweight',
            'log_type' => 'bodyweight',
            'former_ids' => ['pull_up'],
        ]);
        $user = User::factory()->create();

        $response = $this->withHeaders($this->headersFor($user))->postJson('/api/sync/exercises', [
            'title' => 'Chin Up',
            'canonical_name' => 'chin_up',
            'log_type' => 'bodyweight',
        ]);

        $response->assertStatus(201)->assertJson(['canonical_name' => 'chin_up']);
        $this->assertDatabaseHas('exercises', ['canonical_name' => 'chin_up', 'user_id' => $user->id]);
    }

    public function test_a_user_exercise_carrying_a_former_id_is_not_matched(): void
    {
        $other = User::factory()->create();
        Exercise::factory()->create([
            'name' => 'Pull-up',
            'canonical_name' => 'my_pull_up',
            'log_type' => 'bodyweight',
            'user_id' => $other->id,
            'former_ids' => ['pull_up'],
        ]);
        $user = User::factory()->create();

        $response = $this->withHeaders($this->headersFor($user))->postJson('/api/sync/exercises', [
            'title' => 'Pull Up',
            'canonical_name' => 'pull_up',
            'log_type' => 'bodyweight',
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('exercises', ['canonical_name' => 'pull_up', 'user_id' => $user->id]);
    }
}
