<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryExportService;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * L2 step 2 (#53): the library version (the latest change-history id, 0 when empty) in both changes
 * answers, and `GET /api/sync/library?since=<version>` to pull the standard library in full or since a
 * version.
 */
class ExerciseLibraryPullTest extends TestCase
{
    use GrantsPrismAccess, RefreshDatabase;

    private function standard(string $canonicalName, string $name, string $logType = 'barbell'): Exercise
    {
        return Exercise::factory()->create([
            'canonical_name' => $canonicalName,
            'name' => $name,
            'log_type' => $logType,
            'user_id' => null,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $ops
     */
    private function apply(array $ops): void
    {
        app(ExerciseLibraryOpsService::class)->apply(['ops' => $ops], false, ExerciseLibraryChangeSource::Command);
    }

    /**
     * @return array<string, mixed>
     */
    private function recordOf(string $canonicalName): array
    {
        $exercise = Exercise::query()->global()->where('canonical_name', $canonicalName)->firstOrFail();

        return app(ExerciseLibraryExportService::class)->record($exercise);
    }

    private function actingAsAthlete(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    #[Test]
    public function a_pull_without_since_answers_every_standard_record_in_full(): void
    {
        $squat = $this->standard('back_squat', 'Back Squat');
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $squat->id, 'alias_name' => 'Squat']);
        $this->standard('strict_pull_up', 'Strict Pull-Up', 'bodyweight');
        $this->standard('pull_up', 'Pull-Up', 'bodyweight');
        $user = $this->actingAsAthlete();
        Exercise::factory()->create(['canonical_name' => 'my_squat', 'name' => 'My Squat', 'user_id' => $user->id]);

        $this->apply([['op' => 'merge', 'id' => 'pull_up', 'into' => 'strict_pull_up', 'reason' => 'one pull-up']]);

        $response = $this->getJson('/api/sync/library')->assertOk();

        $response->assertExactJson([
            'version' => ExerciseLibraryChange::currentVersion(),
            'mark' => ExerciseLibraryChange::historyMark(),
            'full' => true,
            'records' => [$this->recordOf('back_squat'), $this->recordOf('strict_pull_up')],
            'merged' => [],
        ]);
        $this->assertSame(['Squat'], $response->json('records.0.aliases'));
    }

    #[Test]
    public function a_pull_since_zero_is_full(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->actingAsAthlete();

        $this->getJson('/api/sync/library?since=0')
            ->assertOk()
            ->assertExactJson([
                'version' => 0,
                'mark' => ExerciseLibraryChange::historyMark(),
                'full' => true,
                'records' => [$this->recordOf('back_squat')],
                'merged' => [],
            ]);
    }

    #[Test]
    public function a_pull_since_a_version_answers_the_records_changed_and_merged_after_it(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->standard('front_squat', 'Front Squat');
        $this->standard('strict_pull_up', 'Strict Pull-Up', 'bodyweight');
        $this->standard('pull_up', 'Pull-Up', 'bodyweight');
        $this->standard('bench_press', 'Bench Press');
        $this->actingAsAthlete();

        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);
        $since = ExerciseLibraryChange::currentVersion();

        $this->apply([
            ['op' => 'update', 'id' => 'front_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat'],
            ['op' => 'merge', 'id' => 'pull_up', 'into' => 'strict_pull_up', 'reason' => 'one pull-up'],
        ]);

        $this->getJson("/api/sync/library?since={$since}")
            ->assertOk()
            ->assertExactJson([
                'version' => ExerciseLibraryChange::currentVersion(),
                'mark' => ExerciseLibraryChange::historyMark(),
                'full' => false,
                'records' => [$this->recordOf('front_squat'), $this->recordOf('strict_pull_up')],
                'merged' => [['id' => 'pull_up', 'into' => 'strict_pull_up']],
            ]);
    }

    #[Test]
    public function a_pull_at_the_current_version_answers_nothing_changed(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->actingAsAthlete();
        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);
        $version = ExerciseLibraryChange::currentVersion();

        $this->getJson("/api/sync/library?since={$version}")
            ->assertOk()
            ->assertExactJson(['version' => $version, 'mark' => ExerciseLibraryChange::historyMark(), 'full' => false, 'records' => [], 'merged' => []]);
    }

    #[Test]
    public function a_pull_since_a_version_the_library_never_reached_is_full(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->actingAsAthlete();
        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);

        $this->getJson('/api/sync/library?since=99')
            ->assertOk()
            ->assertJsonPath('full', true)
            ->assertJsonPath('version', ExerciseLibraryChange::currentVersion())
            ->assertJsonPath('records', [$this->recordOf('back_squat')]);
    }

    #[Test]
    public function a_pull_since_something_other_than_a_version_is_refused(): void
    {
        $this->actingAsAthlete();

        $this->getJson('/api/sync/library?since=yesterday')->assertStatus(422);
        $this->getJson('/api/sync/library?since=-1')->assertStatus(422);
    }

    #[Test]
    public function a_pull_needs_no_signed_in_user(): void
    {
        $this->getJson('/api/sync/library')->assertOk()->assertJsonPath('full', true);
    }

    #[Test]
    public function the_athlete_changes_answer_carries_the_library_version(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->actingAsAthlete();

        $this->getJson('/api/sync/changes')->assertOk()->assertJsonPath('libraryVersion', 0);

        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);

        $this->getJson('/api/sync/changes')
            ->assertOk()
            ->assertJsonPath('libraryVersion', ExerciseLibraryChange::currentVersion())
            ->assertJsonStructure(['status', 'cursor', 'logs', 'deleted_ids', 'userExercises', 'libraryVersion']);
    }

    #[Test]
    public function the_prism_changes_answer_carries_the_library_version(): void
    {
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        $this->standard('back_squat', 'Back Squat');
        $this->asPrismProgrammer($this->actingAsAthlete(), 'the-cove');

        $this->getJson('/api/sync/prism/the-cove/changes')->assertOk()->assertJsonPath('libraryVersion', 0);

        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);

        $this->getJson('/api/sync/prism/the-cove/changes')
            ->assertOk()
            ->assertJsonPath('libraryVersion', ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function the_prism_changes_answer_carries_the_library_mark(): void
    {
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        $this->standard('back_squat', 'Back Squat');
        $this->asPrismProgrammer($this->actingAsAthlete(), 'the-cove');

        $this->getJson('/api/sync/prism/the-cove/changes')->assertOk()->assertJsonPath('libraryMark', '0');

        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);

        $this->getJson('/api/sync/prism/the-cove/changes')
            ->assertOk()
            ->assertJsonPath('libraryMark', ExerciseLibraryChange::historyMark());
    }

    /**
     * A restored database reuses change ids. A client names the version it holds with the mark Logger sent
     * with it; when Logger's history at that version is another one, the pull answers the whole library.
     */
    #[Test]
    public function a_pull_carries_the_mark_of_its_version(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);

        $this->getJson('/api/sync/library?since=0')->assertOk()->assertJsonPath('mark', ExerciseLibraryChange::historyMark());
    }

    #[Test]
    public function a_pull_with_the_mark_of_its_version_is_a_delta(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->standard('front_squat', 'Front Squat');
        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);
        $since = ExerciseLibraryChange::currentVersion();
        $mark = ExerciseLibraryChange::historyMark();
        $this->apply([['op' => 'update', 'id' => 'front_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);

        $response = $this->getJson('/api/sync/library?since='.$since.'&mark='.urlencode($mark))->assertOk();

        $response->assertJsonPath('full', false);
        $this->assertSame(['front_squat'], array_column($response->json('records'), 'id'));
    }

    #[Test]
    public function a_pull_whose_mark_is_not_the_history_at_its_version_is_full(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->standard('front_squat', 'Front Squat');
        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);
        $since = ExerciseLibraryChange::currentVersion();
        $this->apply([['op' => 'update', 'id' => 'front_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);

        $response = $this->getJson('/api/sync/library?since='.$since.'&mark='.urlencode($since.'@2020-01-01T00:00:00.000000+00:00'))->assertOk();

        $response->assertJsonPath('full', true)->assertJsonPath('version', ExerciseLibraryChange::currentVersion());
        $this->assertSame(['back_squat', 'front_squat'], array_column($response->json('records'), 'id'));
    }

    #[Test]
    public function a_pull_without_a_mark_is_a_delta_as_before(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->standard('front_squat', 'Front Squat');
        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);
        $since = ExerciseLibraryChange::currentVersion();
        $this->apply([['op' => 'update', 'id' => 'front_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);

        $this->getJson("/api/sync/library?since={$since}")->assertOk()->assertJsonPath('full', false);
    }

    #[Test]
    public function the_etag_differs_per_mark(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);
        $since = ExerciseLibraryChange::currentVersion();

        $matching = $this->getJson('/api/sync/library?since='.$since.'&mark='.urlencode(ExerciseLibraryChange::historyMark()))->headers->get('ETag');
        $other = $this->getJson('/api/sync/library?since='.$since.'&mark=other')->headers->get('ETag');

        $this->assertNotSame($matching, $other);
    }
}
