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
 * #91 S4: the standard pull reads only standard history (rows whose `gym_id` is null). A gym change, even
 * one on a standard id, moves the library version (`max(id)` over the whole table) but never puts a
 * record into the standard pull: a standard client's next pull is an empty delta, and a pull since an
 * older version answers the same body as it would without the gym change, apart from `version`.
 */
class StandardPullIgnoresGymChangesTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);

        $pushUp = $this->standard('banded_push_up', 'Push-Up (Banded)');
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $pushUp->id, 'alias_name' => 'Banded Pushup']);
        $this->standard('back_squat', 'Back Squat');
        $this->standard('front_squat', 'Front Squat');
        $this->standard('strict_pull_up', 'Strict Pull-Up');
        $this->standard('pull_up', 'Pull-Up');

        $this->coach = User::factory()->create();
    }

    private function standard(string $canonicalName, string $name): Exercise
    {
        return Exercise::factory()->create([
            'canonical_name' => $canonicalName,
            'name' => $name,
            'log_type' => 'barbell',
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
     * @param  list<array{exercise_id: string, record: array<string, mixed>}>  $upserts
     * @param  list<array{exercise_id: string}>  $removals
     */
    private function pushGym(array $upserts, array $removals = []): void
    {
        Sanctum::actingAs($this->asPrismProgrammer($this->coach, 'flagship'), ['*']);

        $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->postJson('/api/sync/prism/flagship/exercises', ['upserts' => $upserts, 'removals' => $removals])
            ->assertOk();
    }

    /**
     * @return array{exercise_id: string, record: array<string, mixed>}
     */
    private function gymPushUp(string $extraAlias = 'Band PU'): array
    {
        return ['exercise_id' => 'banded_push_up', 'record' => ['id' => 'banded_push_up', 'name' => 'Push-Up (Banded)', 'aliases' => ['Banded Pushup', $extraAlias]]];
    }

    /**
     * @return array{exercise_id: string, record: array<string, mixed>}
     */
    private function gymSandbag(): array
    {
        return ['exercise_id' => 'sandbag_shoulder', 'record' => ['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'equipment' => ['sandbag']]];
    }

    /**
     * @return array<string, mixed>
     */
    private function pull(?int $since): array
    {
        $query = $since === null ? '' : "?since={$since}";

        return $this->getJson("/api/sync/library{$query}")->assertOk()->json();
    }

    private function gymChangeCount(): int
    {
        return ExerciseLibraryChange::query()->whereNotNull('gym_id')->count();
    }

    #[Test]
    public function a_gym_edit_moves_the_version_and_the_next_standard_pull_is_an_empty_delta(): void
    {
        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);
        $since = ExerciseLibraryChange::currentVersion();

        $this->pushGym([$this->gymPushUp(), $this->gymSandbag()]);

        $this->assertSame(2, $this->gymChangeCount());
        $version = ExerciseLibraryChange::currentVersion();
        $this->assertSame($since + 2, $version, 'A gym edit moves the library version.');

        $this->assertSame(
            ['version' => $version, 'mark' => ExerciseLibraryChange::historyMark(), 'full' => false, 'records' => [], 'merged' => []],
            $this->pull($since),
        );
    }

    #[Test]
    public function a_gym_update_and_removal_on_a_standard_id_stay_out_of_the_standard_pull(): void
    {
        $this->pushGym([$this->gymPushUp()]);
        $since = ExerciseLibraryChange::currentVersion();

        $this->pushGym([$this->gymPushUp('Band Push')]);
        $this->pushGym([], [['exercise_id' => 'banded_push_up']]);

        $changes = ExerciseLibraryChange::query()->where('id', '>', $since)->orderBy('id')->pluck('op')->all();
        $this->assertSame(['update', 'remove'], $changes);

        $this->assertSame(
            ['version' => ExerciseLibraryChange::currentVersion(), 'mark' => ExerciseLibraryChange::historyMark(), 'full' => false, 'records' => [], 'merged' => []],
            $this->pull($since),
        );
    }

    #[Test]
    public function a_pull_since_a_version_answers_the_same_body_with_or_without_gym_edits_apart_from_version(): void
    {
        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);
        $since = ExerciseLibraryChange::currentVersion();

        $this->apply([
            ['op' => 'update', 'id' => 'front_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat'],
            ['op' => 'merge', 'id' => 'pull_up', 'into' => 'strict_pull_up', 'reason' => 'one pull-up'],
        ]);

        $withoutGymEdits = $this->pull($since);
        $fullWithoutGymEdits = $this->pull(null);

        $this->pushGym([$this->gymPushUp(), $this->gymSandbag()]);
        $this->pushGym([], [['exercise_id' => 'banded_push_up']]);
        $this->assertSame(3, $this->gymChangeCount());

        $withGymEdits = $this->pull($since);
        $fullWithGymEdits = $this->pull(null);

        $this->assertSame(ExerciseLibraryChange::currentVersion(), $withGymEdits['version']);
        $this->assertGreaterThan($withoutGymEdits['version'], $withGymEdits['version']);

        // The mark names the version's history, so it moves with the version.
        foreach (['version', 'mark'] as $key) {
            unset($withoutGymEdits[$key], $withGymEdits[$key], $fullWithoutGymEdits[$key], $fullWithGymEdits[$key]);
        }
        $this->assertSame($withoutGymEdits, $withGymEdits);
        $this->assertSame($fullWithoutGymEdits, $fullWithGymEdits);

        $export = app(ExerciseLibraryExportService::class);
        $this->assertSame(
            [
                $export->record(Exercise::query()->global()->where('canonical_name', 'front_squat')->sole()),
                $export->record(Exercise::query()->global()->where('canonical_name', 'strict_pull_up')->sole()),
            ],
            $withGymEdits['records'],
        );
        $this->assertSame([['id' => 'pull_up', 'into' => 'strict_pull_up']], $withGymEdits['merged']);
    }

    #[Test]
    public function a_standard_change_after_a_gym_edit_on_the_same_id_is_still_pulled(): void
    {
        $this->apply([['op' => 'update', 'id' => 'back_squat', 'set' => ['motion' => 'squat'], 'reason' => 'squats squat']]);
        $since = ExerciseLibraryChange::currentVersion();
        $this->pushGym([$this->gymPushUp()]);

        $this->apply([['op' => 'update', 'id' => 'banded_push_up', 'set' => ['motion' => 'push'], 'reason' => 'pushes push']]);

        $body = $this->pull($since);

        $this->assertFalse($body['full']);
        $this->assertSame(['banded_push_up'], array_column($body['records'], 'id'));
    }
}
