<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryExportService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #94: `GET /api/sync/library?gym=<gym>` adds the gym's own records under `gym`, after the standard part:
 * every live gym record on a full answer, else the gym's records changed after `since` and the ids it
 * removed after it. Without `gym` the answer is the standard pull alone.
 */
class GymLibraryPullTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);

        $pushUp = Exercise::factory()->create(['canonical_name' => 'banded_push_up', 'name' => 'Push-Up (Banded)', 'log_type' => 'barbell', 'user_id' => null]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $pushUp->id, 'alias_name' => 'Banded Pushup']);
        Exercise::factory()->create(['canonical_name' => 'back_squat', 'name' => 'Back Squat', 'log_type' => 'barbell', 'user_id' => null]);

        $this->coach = User::factory()->create();
    }

    /**
     * @param  list<array{exercise_id: string, record: array<string, mixed>}>  $upserts
     * @param  list<array{exercise_id: string}>  $removals
     */
    private function pushGym(array $upserts, array $removals = [], string $gym = 'flagship'): void
    {
        Sanctum::actingAs($this->asPrismProgrammer($this->coach, $gym), ['*']);

        $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->postJson("/api/sync/prism/{$gym}/exercises", ['upserts' => $upserts, 'removals' => $removals])
            ->assertOk();

        $this->app['auth']->forgetGuards();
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
    private function gymCarry(string $name = 'Carry'): array
    {
        return ['exercise_id' => 'carry', 'record' => ['id' => 'carry', 'name' => $name, 'equipment' => ['sandbag']]];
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
    private function feedRecord(string $gym, string $id): array
    {
        $row = Exercise::query()->where('gym_id', $gym)->where('canonical_name', $id)->sole();

        return app(GymExerciseRecordService::class)->feedRecord($row);
    }

    /**
     * @return array<string, mixed>
     */
    private function pull(string $query): array
    {
        return $this->withHeaders(['X-Device-Id' => 'dev-athlete'])->getJson("/api/sync/library?{$query}")->assertOk()->json();
    }

    #[Test]
    public function a_pull_without_gym_is_the_standard_answer_alone_even_with_gym_records_stored(): void
    {
        $this->pushGym([$this->gymPushUp(), $this->gymCarry()]);
        $version = ExerciseLibraryChange::currentVersion();

        $expected = json_encode([
            'version' => $version,
            'mark' => ExerciseLibraryChange::historyMark(),
            'full' => true,
            'records' => app(ExerciseLibraryExportService::class)->standardRecords(),
            'merged' => [],
        ]);

        foreach (['', 'since=0', 'gym='] as $query) {
            $response = $this->withHeaders(['X-Device-Id' => 'dev-athlete'])->getJson("/api/sync/library?{$query}")->assertOk();
            $this->assertSame($expected, $response->getContent(), "Query '{$query}' must answer the standard body alone.");
        }

        $delta = $this->withHeaders(['X-Device-Id' => 'dev-athlete'])->getJson('/api/sync/library?since=1')->assertOk();
        $this->assertSame(['version', 'mark', 'full', 'records', 'merged'], array_keys($delta->json()));
    }

    #[Test]
    public function a_full_gym_pull_lists_every_live_gym_record_after_the_standard_part(): void
    {
        $this->pushGym([$this->gymSandbag(), $this->gymPushUp(), $this->gymCarry()]);
        $this->pushGym([], [['exercise_id' => 'sandbag_shoulder']]);
        $this->pushGym([['exercise_id' => 'carry', 'record' => ['id' => 'carry', 'name' => 'Cove Carry']]], [], 'the-cove');

        foreach (['gym=flagship', 'since=0&gym=flagship', 'since=99999&gym=flagship'] as $query) {
            $body = $this->pull($query);

            $this->assertSame(['version', 'mark', 'full', 'records', 'merged', 'gym'], array_keys($body));
            $this->assertTrue($body['full']);
            $this->assertSame(['back_squat', 'banded_push_up'], array_column($body['records'], 'id'));
            $this->assertSame([
                'id' => 'flagship',
                'full' => true,
                'records' => [$this->feedRecord('flagship', 'banded_push_up'), $this->feedRecord('flagship', 'carry')],
                'removed' => [],
            ], $body['gym'], "Query '{$query}'");
        }

        $pushUp = $this->pull('gym=flagship')['gym']['records'][0];
        $this->assertSame(['id' => 'banded_push_up', 'aliases' => ['Band PU']], $pushUp, 'A record on a standard id is sparse: only the gym\'s own spellings.');
        $this->assertArrayNotHasKey('logType', $this->pull('gym=flagship')['gym']['records'][1]);
    }

    #[Test]
    public function a_since_pull_lists_exactly_the_changed_record_and_the_removed_id(): void
    {
        $this->pushGym([$this->gymPushUp(), $this->gymCarry(), $this->gymSandbag()]);
        $since = ExerciseLibraryChange::currentVersion();

        $this->pushGym([$this->gymCarry('Farmer Carry')], [['exercise_id' => 'sandbag_shoulder']]);
        $this->pushGym([$this->gymCarry('Farmer Carry')], [], 'the-cove');

        $version = ExerciseLibraryChange::currentVersion();
        $this->assertSame($since + 3, $version, 'A gym change moves the version.');

        $body = $this->pull("since={$since}&gym=flagship");

        $this->assertSame(['version' => $version, 'mark' => ExerciseLibraryChange::historyMark(), 'full' => false, 'records' => [], 'merged' => []], array_diff_key($body, ['gym' => true]));
        $this->assertSame([
            'id' => 'flagship',
            'full' => false,
            'records' => [$this->feedRecord('flagship', 'carry')],
            'removed' => ['sandbag_shoulder'],
        ], $body['gym']);
        $this->assertSame('Farmer Carry', $body['gym']['records'][0]['name']);

        $this->assertSame(
            ['version' => $version, 'mark' => ExerciseLibraryChange::historyMark(), 'full' => false, 'records' => [], 'merged' => []],
            $this->pull("since={$since}"),
            'A standard-only client\'s delta stays empty.',
        );

        $this->assertSame(
            ['id' => 'flagship', 'full' => false, 'records' => [], 'removed' => []],
            $this->pull("since={$version}&gym=flagship")['gym'],
        );
    }

    #[Test]
    public function an_id_removed_and_brought_back_after_since_is_a_record_not_a_removal(): void
    {
        $this->pushGym([$this->gymCarry()]);
        $since = ExerciseLibraryChange::currentVersion();

        $this->pushGym([], [['exercise_id' => 'carry']]);
        $this->pushGym([$this->gymCarry('Farmer Carry')]);

        $gym = $this->pull("since={$since}&gym=flagship")['gym'];

        $this->assertSame([$this->feedRecord('flagship', 'carry')], $gym['records']);
        $this->assertSame([], $gym['removed']);
    }

    #[Test]
    public function an_unknown_gym_is_a_404(): void
    {
        $this->withHeaders(['X-Device-Id' => 'dev-athlete'])->getJson('/api/sync/library?gym=nowhere')->assertNotFound();
        $this->withHeaders(['X-Device-Id' => 'dev-athlete'])->getJson('/api/sync/library?since=0&gym=nowhere')->assertNotFound();
    }

    #[Test]
    public function the_etag_hashes_the_gym_and_a_matching_one_is_a_304_from_one_query(): void
    {
        $this->pushGym([$this->gymCarry()]);

        $standard = $this->withHeaders(['X-Device-Id' => 'dev-athlete'])->getJson('/api/sync/library?since=0')->headers->get('ETag');
        $flagship = $this->withHeaders(['X-Device-Id' => 'dev-athlete'])->getJson('/api/sync/library?since=0&gym=flagship')->headers->get('ETag');
        $cove = $this->withHeaders(['X-Device-Id' => 'dev-athlete'])->getJson('/api/sync/library?since=0&gym=the-cove')->headers->get('ETag');

        $this->assertCount(3, array_unique([$standard, $flagship, $cove]));

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $response = $this->withHeaders(['X-Device-Id' => 'dev-athlete', 'If-None-Match' => $flagship])->getJson('/api/sync/library?since=0&gym=flagship');

        $response->assertStatus(304);
        $this->assertSame('', $response->getContent());
        $this->assertSame(1, $queries);

        $this->pushGym([$this->gymCarry('Farmer Carry')]);

        $this->withHeaders(['X-Device-Id' => 'dev-athlete', 'If-None-Match' => $flagship])
            ->getJson('/api/sync/library?since=0&gym=flagship')
            ->assertOk();
    }
}
