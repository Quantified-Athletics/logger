<?php

namespace Tests\Feature;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LiftLogLogTypeSnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    /**
     * @return array<string, mixed>
     */
    private function liftLogForm(Exercise $exercise, array $overrides = []): array
    {
        return array_merge([
            'exercise_id' => $exercise->id,
            'weight' => 135,
            'reps' => 8,
            'rounds' => 3,
            'date' => Carbon::today()->toDateString(),
            'logged_at' => '14:30',
        ], $overrides);
    }

    public function test_a_web_entered_log_stores_its_exercises_log_type(): void
    {
        $exercise = Exercise::factory()->create(['user_id' => $this->user->id, 'log_type' => 'dual-dumbbell']);

        $this->post(route('lift-logs.store'), $this->liftLogForm($exercise))->assertSessionHasNoErrors();

        $liftLog = LiftLog::query()->where('exercise_id', $exercise->id)->sole();
        $this->assertSame('dual-dumbbell', $liftLog->log_type);
    }

    public function test_a_web_entered_log_on_a_derived_standard_exercise_stores_the_resolved_log_type(): void
    {
        $exercise = Exercise::create([
            'name' => 'Goblet Squat',
            'canonical_name' => 'goblet_squat',
            'equipment' => ['kettlebell'],
            'motion' => 'grind',
        ]);
        $this->assertSame('kettlebell', $exercise->fresh()->log_type);

        $this->post(route('lift-logs.store'), $this->liftLogForm($exercise))->assertSessionHasNoErrors();

        $this->assertSame('kettlebell', LiftLog::query()->where('exercise_id', $exercise->id)->sole()->log_type);
    }

    public function test_a_later_change_of_the_exercises_log_type_leaves_the_logs_snapshot(): void
    {
        $exercise = Exercise::factory()->create(['user_id' => $this->user->id, 'log_type' => 'barbell']);
        $this->post(route('lift-logs.store'), $this->liftLogForm($exercise))->assertSessionHasNoErrors();

        $exercise->update(['log_type' => 'dual-dumbbell']);
        $this->assertSame('dual-dumbbell', $exercise->fresh()->log_type);

        $this->assertSame('barbell', LiftLog::query()->where('exercise_id', $exercise->id)->sole()->log_type);
    }

    public function test_a_web_update_fills_a_missing_log_type_from_the_exercise(): void
    {
        $exercise = Exercise::factory()->create(['user_id' => $this->user->id, 'log_type' => 'barbell']);
        $liftLog = LiftLog::factory()->create([
            'user_id' => $this->user->id,
            'exercise_id' => $exercise->id,
            'log_type' => null,
        ]);
        $this->assertNull($liftLog->fresh()->log_type);

        $this->put(route('lift-logs.update', $liftLog), $this->liftLogForm($exercise))->assertSessionHasNoErrors();

        $this->assertSame('barbell', $liftLog->fresh()->log_type);
    }

    public function test_a_web_update_keeps_the_logs_snapshot_when_the_exercise_is_unchanged(): void
    {
        $exercise = Exercise::factory()->create(['user_id' => $this->user->id, 'log_type' => 'dual-dumbbell']);
        $liftLog = LiftLog::factory()->create([
            'user_id' => $this->user->id,
            'exercise_id' => $exercise->id,
            'log_type' => 'barbell',
        ]);

        $this->put(route('lift-logs.update', $liftLog), $this->liftLogForm($exercise))->assertSessionHasNoErrors();

        $this->assertSame('barbell', $liftLog->fresh()->log_type);
    }

    public function test_a_web_update_that_moves_the_log_to_another_exercise_snapshots_the_new_exercises_log_type(): void
    {
        $from = Exercise::factory()->create(['user_id' => $this->user->id, 'log_type' => 'barbell']);
        $to = Exercise::factory()->create(['user_id' => $this->user->id, 'log_type' => 'dual-dumbbell']);
        $liftLog = LiftLog::factory()->create([
            'user_id' => $this->user->id,
            'exercise_id' => $from->id,
            'log_type' => 'barbell',
        ]);

        $this->put(route('lift-logs.update', $liftLog), $this->liftLogForm($to))->assertSessionHasNoErrors();

        $liftLog->refresh();
        $this->assertSame($to->id, $liftLog->exercise_id);
        $this->assertSame('dual-dumbbell', $liftLog->log_type);
    }
}
