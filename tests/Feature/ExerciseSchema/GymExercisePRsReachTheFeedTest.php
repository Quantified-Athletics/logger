<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\PersonalRecord;
use App\Models\User;
use App\Services\MenuBadges\UnreadPrFeedBadgeCounter;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #80 review: a gym row has no way to turn `show_in_feed` on, and a log never changes it. Its PRs reach
 * the feed all the same, as they did while a synced log made the athlete a copy with the flag on.
 */
class GymExercisePRsReachTheFeedTest extends TestCase
{
    use RefreshDatabase;

    private User $athlete;

    private User $follower;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);

        $this->athlete = User::factory()->create();
        $this->follower = User::factory()->create();
        $this->follower->following()->attach($this->athlete);
    }

    #[Test]
    public function a_pr_on_a_gym_exercise_shows_in_the_feed_and_on_the_athletes_page(): void
    {
        $this->recordPR(Exercise::factory()->create(['name' => 'Gym Face Pull', 'gym_id' => 'the-cove']));

        $this->actingAs($this->follower)->get(route('feed.index'))->assertOk()->assertSee('Gym Face Pull');
        $this->actingAs($this->follower)->get(route('feed.users.show', $this->athlete))->assertOk()->assertSee('Gym Face Pull');
    }

    #[Test]
    public function a_pr_on_a_gym_exercise_counts_toward_the_unread_feed_badge(): void
    {
        $this->recordPR(Exercise::factory()->create(['gym_id' => 'the-cove']));

        $this->actingAs($this->follower);

        $this->assertSame(1, app(UnreadPrFeedBadgeCounter::class)->count());
    }

    #[Test]
    public function a_standard_exercise_with_the_feed_off_stays_out_of_the_feed(): void
    {
        $this->recordPR(Exercise::factory()->create(['name' => 'Quiet Squat', 'show_in_feed' => false]));

        $this->actingAs($this->follower)->get(route('feed.index'))->assertOk()->assertDontSee('Quiet Squat');
        $this->assertSame(0, app(UnreadPrFeedBadgeCounter::class)->count());
    }

    private function recordPR(Exercise $exercise): void
    {
        $liftLog = LiftLog::factory()->create(['user_id' => $this->athlete->id, 'exercise_id' => $exercise->id]);

        PersonalRecord::factory()->create([
            'user_id' => $this->athlete->id,
            'exercise_id' => $exercise->id,
            'lift_log_id' => $liftLog->id,
            'achieved_at' => now()->subHour(),
        ]);
    }
}
