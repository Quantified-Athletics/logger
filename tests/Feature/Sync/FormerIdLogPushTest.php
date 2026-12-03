<?php

namespace Tests\Feature\Sync;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FormerIdLogPushTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_log_pushed_under_a_former_id_lands_on_its_standard_exercise(): void
    {
        $exercise = Exercise::factory()->create([
            'name' => 'Pull-up',
            'canonical_name' => 'pull_up_bodyweight',
            'log_type' => 'bodyweight',
            'former_ids' => ['pull_up'],
        ]);
        $user = User::factory()->create();
        $headers = [
            'Authorization' => 'Bearer '.$user->createToken('test-device')->plainTextToken,
            'X-Device-Id' => 'device-former-id',
        ];

        $response = $this->withHeaders($headers)->postJson('/api/sync/logs', [
            'exercise_name' => 'Pull Up',
            'canonical_name' => 'pull_up',
            'date' => '2026-11-28',
            'log_type' => 'bodyweight',
            'weight_unit' => 'lbs',
            'sets' => [['reps' => 10]],
        ]);

        $response->assertStatus(200);
        $this->assertSame(1, Exercise::withTrashed()->count());
        $this->assertSame($exercise->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
    }
}
