<?php

namespace Tests\Feature\Sync;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use App\Services\ExerciseMergeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #110 S1: an athlete's copy merged away never comes back from a sync. The device still holds the copy's
 * old id, so a synced log on it lands on the merge's live target, through a chain of merges, and the copy
 * stays deleted. A soft-deleted copy that was never merged is restored as before.
 */
class MergedAwayCopyStaysMergedTest extends TestCase
{
    use RefreshDatabase;

    private User $athlete;

    private User $admin;

    private Exercise $copy;

    private Exercise $standard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->athlete = User::factory()->create();
        $this->admin = User::factory()->create();

        $this->standard = Exercise::factory()->create(['name' => 'Dumbbell Curl', 'canonical_name' => 'db_curl', 'log_type' => 'dumbbell']);
        $this->copy = Exercise::factory()->create([
            'name' => 'My Curl',
            'canonical_name' => 'my_curl',
            'log_type' => 'dumbbell',
            'user_id' => $this->athlete->id,
        ]);
        LiftLog::factory()->create(['user_id' => $this->athlete->id, 'exercise_id' => $this->copy->id]);

        app(ExerciseMergeService::class)->mergeExercises($this->copy, $this->standard, $this->admin);
        $this->assertTrue($this->copy->fresh()->trashed());
    }

    #[Test]
    public function a_synced_log_on_the_merged_away_id_lands_on_the_merge_target(): void
    {
        $exercise = $this->exerciseOf($this->pushLog('My Curl', 'my_curl'));

        $this->assertSame($this->standard->id, $exercise->id);
        $this->assertTrue($this->copy->fresh()->trashed(), 'The merged-away copy stays deleted.');
        $this->assertSame(0, Exercise::where('user_id', $this->athlete->id)->count(), 'No new copy is made either.');
    }

    #[Test]
    public function a_synced_log_follows_a_chain_of_two_merges_to_the_live_target(): void
    {
        $final = Exercise::factory()->create(['name' => 'Curl', 'canonical_name' => 'curl', 'log_type' => 'dumbbell']);
        app(ExerciseMergeService::class)->mergeStandardExercise($this->standard, $final, 'Duplicate of curl.', false);

        $exercise = $this->exerciseOf($this->pushLog('My Curl', 'my_curl'));

        $this->assertSame($final->id, $exercise->id);
        $this->assertTrue($this->copy->fresh()->trashed());
        $this->assertSame(0, Exercise::where('user_id', $this->athlete->id)->count());
    }

    #[Test]
    public function a_soft_deleted_copy_that_was_never_merged_is_restored(): void
    {
        $deleted = Exercise::factory()->create([
            'name' => 'Zercher Squat',
            'canonical_name' => 'zercher_squat',
            'log_type' => 'barbell',
            'user_id' => $this->athlete->id,
        ]);
        $deleted->delete();

        $exercise = $this->exerciseOf($this->pushLog('Zercher Squat', 'zercher_squat', 'barbell'));

        $this->assertSame($deleted->id, $exercise->id);
        $this->assertFalse($deleted->fresh()->trashed());
    }

    #[Test]
    public function a_synced_log_by_the_merged_away_name_under_a_new_id_lands_on_the_merge_target(): void
    {
        $exercise = $this->exerciseOf($this->pushLog('My Curl', 'my_curl_2'));

        $this->assertSame($this->standard->id, $exercise->id);
        $this->assertTrue($this->copy->fresh()->trashed());
    }

    private function exerciseOf(TestResponse $response): Exercise
    {
        return Exercise::findOrFail(LiftLog::findOrFail($response->json('log_id'))->exercise_id);
    }

    private function pushLog(string $name, string $canonicalName, string $logType = 'dumbbell'): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$this->athlete->createToken('test-device')->plainTextToken,
            'X-Device-Id' => 'device-110',
        ])->postJson('/api/sync/logs', [
            'exercise_name' => $name,
            'canonical_name' => $canonicalName,
            'date' => '2026-11-29',
            'log_type' => $logType,
            'weight_unit' => 'lbs',
            'sets' => [['weight' => 25, 'reps' => 10]],
        ])->assertOk();
    }
}
