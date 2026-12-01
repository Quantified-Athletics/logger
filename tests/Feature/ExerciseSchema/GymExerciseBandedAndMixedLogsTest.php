<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #80 review, rewritten by #96 S2: a gym log reads its gym row's own log type, lazily too, and one
 * athlete's banded and weighted logs on one gym exercise break none of their pages.
 */
class GymExerciseBandedAndMixedLogsTest extends TestCase
{
    use RefreshDatabase;

    private const SETS = [
        'banded' => [['bandColor' => 'red', 'reps' => 10]],
        'barbell' => [['weight' => 100, 'reps' => 5]],
    ];

    private Exercise $gymExercise;

    private User $athlete;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);

        $this->gymExercise = Exercise::factory()->create([
            'name' => 'Pull Apart',
            'canonical_name' => 'pull_apart',
            'gym_id' => 'the-cove',
            'log_type' => null,
        ]);
        $this->athlete = User::factory()->create();
    }

    #[Test]
    public function the_first_lazy_read_of_a_logs_gym_exercise_carries_the_gym_rows_type(): void
    {
        $gymLogType = $this->gymExercise->fresh()->log_type;
        $this->assertNotSame('banded', $gymLogType);

        $logId = $this->syncLog('banded', 1);

        $this->assertSame($gymLogType, LiftLog::findOrFail($logId)->exercise->log_type);
        $this->assertSame('banded', LiftLog::findOrFail($logId)->log_type);
        $this->assertSame($gymLogType, $this->gymExercise->fresh()->log_type);
    }

    #[Test]
    public function banded_logs_on_a_thin_gym_exercise_leave_its_pages_and_log_now_working(): void
    {
        $this->syncLog('banded', 2);
        $this->syncLog('banded', 1);

        $this->openPage(route('exercises.show-logs', $this->gymExercise));
        $this->openPage(route('lift-logs.create', ['exercise_id' => $this->gymExercise->id]))
            ->assertDontSee('name="band_color"', false);
    }

    #[Test]
    public function a_weighted_log_after_a_banded_one_leaves_the_athletes_pages_working(): void
    {
        $this->syncLog('banded', 2);
        $this->syncLog('barbell', 1);

        $this->assertMixedPagesWork();
        $this->deleteOldestLog();
        $this->assertMixedPagesWork();
    }

    #[Test]
    public function a_banded_log_after_a_weighted_one_leaves_the_athletes_pages_working(): void
    {
        $this->syncLog('barbell', 2);
        $this->syncLog('banded', 1);

        $this->assertMixedPagesWork();
    }

    private function assertMixedPagesWork(): void
    {
        foreach ([2, 1] as $daysAgo) {
            $this->openPage(route('mobile-entry.lifts', ['date' => now()->subDays($daysAgo)->toDateString()]));
        }

        $this->openPage(route('exercises.show-logs', $this->gymExercise));
        $this->openPage(route('lift-logs.create', ['exercise_id' => $this->gymExercise->id]));
    }

    private function openPage(string $url): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->athlete)->get($url)
            ->assertOk()
            ->assertDontSee('Unable to load the logging form');
    }

    private function deleteOldestLog(): void
    {
        LiftLog::query()->orderBy('logged_at')->firstOrFail()->delete();
    }

    private function syncLog(string $logType, int $daysAgo): int
    {
        $this->app['auth']->forgetGuards();

        $logId = $this->withHeaders([
            'Authorization' => 'Bearer '.$this->athlete->createToken('test-device')->plainTextToken,
            'X-Device-Id' => 'device-80',
        ])->postJson('/api/sync/logs', [
            'exercise_name' => 'Pull Apart',
            'canonical_name' => 'pull_apart',
            'date' => now()->subDays($daysAgo)->toDateString(),
            'log_type' => $logType,
            'weight_unit' => 'lbs',
            'sets' => self::SETS[$logType],
        ])->assertOk()->json('log_id');

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $logId;
    }
}
