<?php

namespace Tests\Unit\Sync;

use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\User;
use App\Sync\Services\ExerciseResolverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ExerciseResolverServiceTest extends TestCase
{
    use RefreshDatabase;

    private ExerciseResolverService $resolver;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new ExerciseResolverService;
        $this->user = User::factory()->create();
    }

    public function test_exact_canonical_name_match(): void
    {
        $exercise = Exercise::factory()->create([
            'name' => 'Bench Press',
            'canonical_name' => 'bench_press',
            'log_type' => 'barbell',
        ]);

        $resolved = $this->resolver->resolve('Bench Press', $this->user);
        $this->assertEquals($exercise->id, $resolved->id);

        $resolvedSnake = $this->resolver->resolve('bench_press', $this->user);
        $this->assertEquals($exercise->id, $resolvedSnake->id);
    }

    public function test_case_insensitive_title_match(): void
    {
        $exercise = Exercise::factory()->create([
            'name' => 'Deadlift',
            'canonical_name' => 'deadlift',
            'log_type' => 'barbell',
        ]);

        $resolved = $this->resolver->resolve('deadlift', $this->user);
        $this->assertEquals($exercise->id, $resolved->id);

        $resolvedUpper = $this->resolver->resolve('DEADLIFT', $this->user);
        $this->assertEquals($exercise->id, $resolvedUpper->id);
    }

    public function test_case_insensitive_alias_match(): void
    {
        $exercise = Exercise::factory()->create([
            'name' => 'Back Squat',
            'canonical_name' => 'back_squat',
            'log_type' => 'barbell',
        ]);

        ExerciseAlias::create([
            'exercise_id' => $exercise->id,
            'alias_name' => 'Squats',
            'user_id' => null, // Sync aliases must be global
        ]);

        $resolved = $this->resolver->resolve('squats', $this->user);
        $this->assertEquals($exercise->id, $resolved->id);

        $resolvedCaps = $this->resolver->resolve('SQUATS', $this->user);
        $this->assertEquals($exercise->id, $resolvedCaps->id);
    }

    public function test_never_reads_or_changes_another_users_exercise(): void
    {
        $ownExercise = Exercise::factory()->create([
            'name' => 'User Push Up',
            'canonical_name' => 'user_push_up',
            'log_type' => 'bodyweight',
            'user_id' => $this->user->id,
        ]);

        $otherUser = User::factory()->create();
        $otherExercise = Exercise::factory()->create([
            'name' => 'Other Push Up',
            'canonical_name' => 'other_push_up',
            'log_type' => 'bodyweight',
            'user_id' => $otherUser->id,
        ]);

        $resolved = $this->resolver->resolve('user_push_up', $this->user);
        $this->assertEquals($ownExercise->id, $resolved->id);
        $this->assertSame($this->user->id, $resolved->fresh()->user_id);

        $resolvedOther = $this->resolver->resolve('other_push_up', $this->user);
        $this->assertNotEquals($otherExercise->id, $resolvedOther->id);
        $this->assertSame($this->user->id, $resolvedOther->user_id);
        $this->assertSame($otherUser->id, $otherExercise->fresh()->user_id);
        $this->assertSame('Other Push Up', $otherExercise->fresh()->name);
    }

    public function test_resolve_with_canonical_name_param(): void
    {
        $exercise = Exercise::factory()->create([
            'name' => 'Barbell Bench Press',
            'canonical_name' => 'bb_bench_press',
            'log_type' => 'barbell',
        ]);

        $resolved = $this->resolver->resolve('Mismatched Title', $this->user, 'barbell', 'bb_bench_press');
        $this->assertEquals($exercise->id, $resolved->id);
        $this->assertEquals('Barbell Bench Press', $resolved->fresh()->name);
    }

    public function test_resolve_leaves_a_standard_exercise_unchanged(): void
    {
        $this->travelTo(now()->subDay());
        $exercise = Exercise::factory()->create([
            'name' => 'Old Title',
            'canonical_name' => 'bench_press',
            'log_type' => 'barbell',
        ]);
        $updatedAt = $exercise->fresh()->updated_at;
        $this->travelBack();

        $resolved = $this->resolver->resolve('New Title', $this->user, 'barbell-complex', 'bench_press');

        $this->assertEquals($exercise->id, $resolved->id);
        $fresh = $exercise->fresh();
        $this->assertSame('Old Title', $fresh->name);
        $this->assertSame('barbell', $fresh->log_type);
        $this->assertEquals($updatedAt, $fresh->updated_at);
    }

    public function test_athletes_own_soft_deleted_exercise_is_restored_and_used(): void
    {
        $own = Exercise::factory()->create([
            'name' => 'Zercher Squat',
            'canonical_name' => 'zercher_squat',
            'log_type' => 'barbell',
            'user_id' => $this->user->id,
        ]);
        $own->delete();

        $resolved = $this->resolver->resolve('Zercher Squats', $this->user, 'barbell-complex', 'zercher_squat');

        $this->assertEquals($own->id, $resolved->id);
        $fresh = $own->fresh();
        $this->assertNull($fresh->deleted_at);
        $this->assertSame('Zercher Squats', $fresh->name);
        $this->assertSame('barbell', $fresh->log_type, 'A log never decides its exercise\'s log type (#96).');
        $this->assertSame(1, Exercise::withTrashed()->count());
    }

    public function test_soft_deleted_exclusion(): void
    {
        $exercise = Exercise::factory()->create([
            'name' => 'Soft Deleted Pull Up',
            'canonical_name' => 'soft_deleted_pull_up',
            'log_type' => 'bodyweight',
        ]);

        $exercise->delete(); // Soft delete

        // Should auto-create a new one instead of returning soft-deleted
        $resolved = $this->resolver->resolve('Soft Deleted Pull Up', $this->user);
        $this->assertNotEquals($exercise->id, $resolved->id);
        $this->assertNull($resolved->deleted_at);
    }

    public function test_auto_creation_with_type_derivation(): void
    {
        // cardio log type should derive cardio exercise type
        $cardio = $this->resolver->resolve('Super Run', $this->user, 'cardio');
        $this->assertEquals('Super Run', $cardio->name);
        $this->assertEquals('cardio', $cardio->strategyTypeName());

        // bodyweight log type should derive bodyweight exercise type
        $bodyweight = $this->resolver->resolve('Super Push', $this->user, 'bodyweight');
        $this->assertEquals('bodyweight', $bodyweight->strategyTypeName());

        // barbell log type should derive regular exercise type
        $regular = $this->resolver->resolve('Super Press', $this->user, 'barbell');
        $this->assertEquals('regular', $regular->strategyTypeName());

        // no facts reach barbell-complex without members: it is dropped and the rules decide (#132)
        $barbellComplex = $this->resolver->resolve('Bear Complex', $this->user, 'barbell-complex');
        $this->assertEquals('bodyweight', $barbellComplex->log_type);

        // weighted-carry 5 logTypes should derive load_output exercise type
        foreach (['weighted-carry-1-kb', 'weighted-carry-2-kb', 'weighted-carry-1-db', 'weighted-carry-2-db', 'weighted-carry-ball'] as $logType) {
            $carry = $this->resolver->resolve("Farmer Carry $logType", $this->user, $logType);
            $this->assertEquals('load_output', $carry->strategyTypeName());
        }

        // static-hold should derive static_hold exercise type
        $hold = $this->resolver->resolve('L-Sit Hold', $this->user, 'static-hold');
        $this->assertEquals('static_hold', $hold->strategyTypeName());

        // timed-reps should derive timed_output exercise type
        $timedReps = $this->resolver->resolve('Glute Bridge March', $this->user, 'timed-reps');
        $this->assertEquals('timed_output', $timedReps->strategyTypeName());
    }

    public function test_former_id_resolves_to_its_standard_exercise_without_creating_one(): void
    {
        $exercise = Exercise::factory()->create([
            'name' => 'Pull-up',
            'canonical_name' => 'pull_up_bodyweight',
            'log_type' => 'bodyweight',
            'former_ids' => ['pull_up', 'pullup'],
        ]);
        $countBefore = Exercise::withTrashed()->count();

        $resolved = $this->resolver->resolve('Pull Up', $this->user, 'bodyweight', 'pull_up');

        $this->assertEquals($exercise->id, $resolved->id);
        $this->assertSame($countBefore, Exercise::withTrashed()->count());
        $this->assertSame('pull_up_bodyweight', $resolved->fresh()->canonical_name);
        $this->assertSame('Pull-up', $resolved->fresh()->name);
    }

    public function test_former_id_derived_from_exercise_name_resolves(): void
    {
        $exercise = Exercise::factory()->create([
            'name' => 'Pull-up',
            'canonical_name' => 'pull_up_bodyweight',
            'log_type' => 'bodyweight',
            'former_ids' => ['pullup'],
        ]);

        $resolved = $this->resolver->resolve('Pullup', $this->user);

        $this->assertEquals($exercise->id, $resolved->id);
        $this->assertSame(1, Exercise::withTrashed()->count());
    }

    public function test_exact_canonical_name_wins_over_former_id(): void
    {
        $holder = Exercise::factory()->create([
            'name' => 'Front Squat',
            'canonical_name' => 'front_squat_barbell',
            'log_type' => 'barbell',
            'former_ids' => ['front_squat'],
        ]);
        $exact = Exercise::factory()->create([
            'name' => 'Front Squat',
            'canonical_name' => 'front_squat',
            'log_type' => 'barbell',
        ]);

        $resolved = $this->resolver->resolve('Front Squat', $this->user, 'barbell', 'front_squat');

        $this->assertEquals($exact->id, $resolved->id);
        $this->assertNotEquals($holder->id, $resolved->id);
    }

    public function test_former_id_ignores_user_owned_and_soft_deleted_rows(): void
    {
        $userOwned = Exercise::factory()->create([
            'name' => 'Ring Row',
            'canonical_name' => 'ring_row_custom',
            'log_type' => 'bodyweight',
            'user_id' => $this->user->id,
            'former_ids' => ['ring_row'],
        ]);
        $trashed = Exercise::factory()->create([
            'name' => 'Ring Row',
            'canonical_name' => 'ring_row_old',
            'log_type' => 'bodyweight',
            'former_ids' => ['ring_row'],
        ]);
        $trashed->delete();

        $resolved = $this->resolver->resolve('Ring Rows', $this->user, 'bodyweight', 'ring_row');

        $this->assertNotEquals($userOwned->id, $resolved->id);
        $this->assertNotEquals($trashed->id, $resolved->id);
        $this->assertSame('ring_row', $resolved->canonical_name);
    }

    public function test_two_rows_claiming_a_former_id_take_the_lowest_id_and_warn(): void
    {
        Log::spy();
        $first = Exercise::factory()->create([
            'name' => 'Dip',
            'canonical_name' => 'dip_bodyweight',
            'log_type' => 'bodyweight',
            'former_ids' => ['dip'],
        ]);
        Exercise::factory()->create([
            'name' => 'Dip Bars',
            'canonical_name' => 'dip_bars',
            'log_type' => 'bodyweight',
            'former_ids' => ['dip'],
        ]);

        $resolved = $this->resolver->resolve('Dips', $this->user, 'bodyweight', 'dip');

        $this->assertEquals($first->id, $resolved->id);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_unknown_name_still_creates_a_new_exercise(): void
    {
        Exercise::factory()->create([
            'name' => 'Pull-up',
            'canonical_name' => 'pull_up_bodyweight',
            'log_type' => 'bodyweight',
            'former_ids' => ['pull_up'],
        ]);

        $resolved = $this->resolver->resolve('Totally New Move', $this->user, 'bodyweight');

        $this->assertTrue($resolved->wasRecentlyCreated);
        $this->assertSame('totally_new_move', $resolved->canonical_name);
        $this->assertSame($this->user->id, $resolved->user_id);
        $this->assertSame(2, Exercise::count());
    }
}
