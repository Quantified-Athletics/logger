<?php

namespace Tests\Feature\Sync;

use App\Models\Exercise;
use App\Models\LiftSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A bodyweight set may carry a duration beside or instead of its reps, and a set on any log type may carry a
 * box height. Both reach the database through the sync push and come back on restore.
 */
class BodyweightDurationAndBoxHeightSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_bodyweight_sets_keep_reps_duration_and_box_height_through_push_and_restore(): void
    {
        $user = User::factory()->create();
        $headers = ['Authorization' => 'Bearer '.$user->createToken('test-device')->plainTextToken];

        $log = [
            'exercise_name' => 'Box Jump',
            'canonical_name' => 'box_jump_duration_test',
            'date' => '2026-12-11',
            'log_type' => 'bodyweight',
            'weight_unit' => 'lbs',
            'sets' => [
                ['reps' => 10, 'boxHeight' => 24],
                ['reps' => 12, 'duration' => 45, 'boxHeight' => 20],
                ['duration' => 60],
            ],
        ];
        $this->ownExerciseFor($user, $log);

        $this->withHeaders($headers)->postJson('/api/sync/logs', $log)
            ->assertStatus(200)->assertJson(['status' => 'ok']);

        $sets = LiftSet::query()->orderBy('id')->get();
        $this->assertSame([10, 12, null], $sets->pluck('reps')->all());
        $this->assertSame([null, 45, 60], $sets->pluck('time')->all());
        $this->assertSame([24, 20, null], $sets->pluck('box_height')->all());

        $restored = collect($this->withHeaders($headers)->getJson('/api/sync/restore')->json('logs'))
            ->firstWhere('exerciseId', 'box_jump_duration_test');

        $this->assertSame(['weight' => 0, 'reps' => 10, 'boxHeight' => 24], $restored['sets'][0]);
        $this->assertSame(['weight' => 0, 'reps' => 12, 'duration' => 45, 'boxHeight' => 20], $restored['sets'][1]);
        $this->assertSame(['weight' => 0, 'reps' => null, 'duration' => 60], $restored['sets'][2]);
    }

    public function test_a_box_height_out_of_range_is_refused(): void
    {
        $user = User::factory()->create();
        $headers = ['Authorization' => 'Bearer '.$user->createToken('test-device')->plainTextToken];

        $log = [
            'exercise_name' => 'Box Jump',
            'canonical_name' => 'box_jump_range_test',
            'date' => '2026-12-11',
            'log_type' => 'bodyweight',
            'weight_unit' => 'lbs',
            'sets' => [['reps' => 10, 'boxHeight' => 300]],
        ];

        $this->withHeaders($headers)->postJson('/api/sync/logs', $log)->assertStatus(422);
        $this->withHeaders($headers)->postJson('/api/sync/logs/batch', ['logs' => [$log]])->assertStatus(422);
        $this->assertSame(0, LiftSet::query()->count());
    }

    /**
     * @param  array<string, mixed>  $log
     */
    private function ownExerciseFor(User $user, array $log): void
    {
        Exercise::factory()->create([
            'user_id' => $user->id,
            'name' => $log['exercise_name'],
            'canonical_name' => $log['canonical_name'],
            'log_type' => $log['log_type'],
        ]);
    }
}
