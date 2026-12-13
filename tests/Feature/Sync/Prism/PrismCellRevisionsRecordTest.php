<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\User;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismCellRevision;
use App\Sync\Models\PrismProgramCell;
use App\Sync\PrismCellFingerprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #174 S3: every cells push that changes a day appends a revision to `prism_cell_revisions`, in the same
 * transaction as today's write, while the day itself is written exactly as before.
 */
class PrismCellRevisionsRecordTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private const URL = '/api/sync/prism/the-cove/programs/prog-123/cells';

    private const STORED_UUID = '11111111-2222-4333-8444-555555555555';

    private const PUSHED_UUID = '0b6a7c2e-1f3d-4e5a-9b8c-7d6e5f4a3b2c';

    private const COMMIT_ID = '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        $this->user = $this->asPrismProgrammer(User::factory()->create(), 'the-cove');
        Sanctum::actingAs($this->user, ['*']);
    }

    private function storeDay(string $cellId, string $text, ?string $workoutUuid = self::STORED_UUID): void
    {
        PrismProgramCell::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-123',
            'cell_id' => $cellId,
            'text' => $text,
            'workout_uuid' => $workoutUuid,
            'device_id' => 'old-device',
        ]);
    }

    private function push(array $payload, string $device = 'dev-uuid-1'): TestResponse
    {
        return $this->withHeaders(['X-Device-Id' => $device])->postJson(self::URL, $payload + ['removals' => []]);
    }

    /**
     * @return array<string, string>
     */
    private static function commit(string $id = self::COMMIT_ID, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'at' => '2026-12-12T18:04:11.532Z',
            'source' => 'editor',
            'base' => '42e9ddb9d4d19fa1',
        ], $overrides);
    }

    /**
     * @return \Illuminate\Support\Collection<int, PrismCellRevision>
     */
    private function revisions(string $cellId = 'w2d1')
    {
        return PrismCellRevision::query()->where('cell_id', $cellId)->orderBy('id')->get();
    }

    #[Test]
    public function the_first_change_of_an_existing_day_writes_a_baseline_and_an_upsert(): void
    {
        $this->storeDay('w2d1', '10 Back Squat');

        $this->push(['cells' => [[
            'cell_id' => 'w2d1',
            'text' => '8 Back Squat',
            'workout_uuid' => self::PUSHED_UUID,
            'commit' => self::commit(),
        ]]])->assertOk();

        $revisions = $this->revisions();
        $this->assertSame(['baseline', 'upsert'], $revisions->pluck('kind')->all());

        $baseline = $revisions[0];
        $this->assertSame('the-cove', $baseline->gym_id);
        $this->assertSame('prog-123', $baseline->program_uuid);
        $this->assertSame('10 Back Squat', $baseline->text);
        $this->assertSame('42e9ddb9d4d19fa1', $baseline->fingerprint);
        $this->assertNull($baseline->prior_fingerprint);
        $this->assertSame(self::STORED_UUID, $baseline->workout_uuid);
        $this->assertNull($baseline->commit_id);
        $this->assertNull($baseline->committed_at);

        $upsert = $revisions[1];
        $this->assertSame('8 Back Squat', $upsert->text);
        $this->assertSame(PrismCellFingerprint::of('8 Back Squat'), $upsert->fingerprint);
        $this->assertSame('42e9ddb9d4d19fa1', $upsert->prior_fingerprint);
        $this->assertSame(self::PUSHED_UUID, $upsert->workout_uuid);
        $this->assertSame(self::COMMIT_ID, $upsert->commit_id);
        $this->assertSame('2026-12-12 18:04:11.532000', $upsert->committed_at->utc()->format('Y-m-d H:i:s.u'));
        $this->assertSame('editor', $upsert->source);
        $this->assertSame('42e9ddb9d4d19fa1', $upsert->base);
        $this->assertNull($upsert->expected);
        $this->assertNotNull($upsert->created_at);

        $this->assertSame('8 Back Squat', PrismProgramCell::where('cell_id', 'w2d1')->value('text'));
    }

    #[Test]
    public function a_later_change_writes_only_an_upsert(): void
    {
        $this->storeDay('w2d1', '10 Back Squat');

        $this->push(['cells' => [['cell_id' => 'w2d1', 'text' => '8 Back Squat']]])->assertOk();
        $this->push(['cells' => [['cell_id' => 'w2d1', 'text' => '6 Back Squat']]])->assertOk();

        $this->assertSame(['baseline', 'upsert', 'upsert'], $this->revisions()->pluck('kind')->all());
        $this->assertSame(PrismCellFingerprint::of('8 Back Squat'), $this->revisions()[2]->prior_fingerprint);
    }

    #[Test]
    public function an_unchanged_push_writes_nothing(): void
    {
        $this->storeDay('w2d1', '10 Back Squat');

        $this->push(['cells' => [
            ['cell_id' => 'w2d1', 'text' => "10 Back Squat\n", 'commit' => self::commit()],
        ]])->assertOk();

        $this->assertSame(0, PrismCellRevision::count());
        $this->assertSame('10 Back Squat', PrismProgramCell::where('cell_id', 'w2d1')->value('text'));
    }

    #[Test]
    public function a_removal_records_empty_text_with_the_prior_fingerprint_and_blanks_the_row_as_today(): void
    {
        $this->storeDay('w2d1', '10 Back Squat');

        $this->push(['cells' => [], 'removals' => [['cell_id' => 'w2d1', 'commit' => self::commit()]]])->assertOk();

        $revisions = $this->revisions();
        $this->assertSame(['baseline', 'removal'], $revisions->pluck('kind')->all());
        $this->assertSame('10 Back Squat', $revisions[0]->text);

        $removal = $revisions[1];
        $this->assertSame('', $removal->text);
        $this->assertSame('cbf29ce484222325', $removal->fingerprint);
        $this->assertSame('42e9ddb9d4d19fa1', $removal->prior_fingerprint);
        $this->assertSame(self::STORED_UUID, $removal->workout_uuid);
        $this->assertSame(self::COMMIT_ID, $removal->commit_id);

        $row = PrismProgramCell::where('cell_id', 'w2d1')->first();
        $this->assertSame('', $row->text);
        $this->assertNull($row->workout_uuid);
        $this->assertNotNull($row->deleted_at);
    }

    #[Test]
    public function removing_a_removed_day_writes_nothing_more(): void
    {
        $this->storeDay('w2d1', '10 Back Squat');

        $this->push(['cells' => [], 'removals' => [['cell_id' => 'w2d1']]])->assertOk();
        $this->push(['cells' => [], 'removals' => [['cell_id' => 'w2d1']]])->assertOk();

        $this->assertSame(['baseline', 'removal'], $this->revisions()->pluck('kind')->all());
    }

    #[Test]
    public function a_retried_push_with_the_same_commit_records_it_once(): void
    {
        $this->storeDay('w2d1', '10 Back Squat');
        $retried = ['cells' => [['cell_id' => 'w2d1', 'text' => '8 Back Squat', 'commit' => self::commit()]]];

        $this->push($retried)->assertOk();
        $this->push(['cells' => [['cell_id' => 'w2d1', 'text' => '6 Back Squat']]], 'dev-uuid-2')->assertOk();
        $this->push($retried)->assertOk();

        $this->assertSame(['baseline', 'upsert', 'upsert'], $this->revisions()->pluck('kind')->all());
        $this->assertSame(1, PrismCellRevision::where('commit_id', self::COMMIT_ID)->count());
        $this->assertSame('8 Back Squat', PrismProgramCell::where('cell_id', 'w2d1')->value('text'));
    }

    #[Test]
    public function a_retried_removal_with_the_same_commit_records_it_once(): void
    {
        $this->storeDay('w2d1', '10 Back Squat');
        $retried = ['cells' => [], 'removals' => [['cell_id' => 'w2d1', 'commit' => self::commit()]]];

        $this->push($retried)->assertOk();
        $this->push(['cells' => [['cell_id' => 'w2d1', 'text' => '6 Back Squat']]])->assertOk();
        $this->push($retried)->assertOk();

        $this->assertSame(['baseline', 'removal', 'upsert'], $this->revisions()->pluck('kind')->all());
        $this->assertNotNull(PrismProgramCell::where('cell_id', 'w2d1')->value('deleted_at'));
    }

    #[Test]
    public function a_push_without_a_commit_records_with_null_commit_fields(): void
    {
        $this->push(['cells' => [['cell_id' => 'w2d1', 'text' => '8 Back Squat']]])->assertOk();
        $this->push(['cells' => [['cell_id' => 'w2d1', 'text' => '6 Back Squat', 'commit' => 'not a commit']]])->assertOk();

        $revisions = $this->revisions();
        $this->assertSame(['upsert', 'upsert'], $revisions->pluck('kind')->all());
        foreach ($revisions as $revision) {
            $this->assertNull($revision->commit_id);
            $this->assertNull($revision->committed_at);
            $this->assertNull($revision->source);
            $this->assertNull($revision->base);
            $this->assertNull($revision->expected);
        }
    }

    #[Test]
    public function the_user_and_device_are_stored_on_the_change_but_not_on_the_baseline(): void
    {
        $this->storeDay('w2d1', '10 Back Squat');

        $this->push(['cells' => [['cell_id' => 'w2d1', 'text' => '8 Back Squat']]], 'dev-uuid-7')->assertOk();

        [$baseline, $upsert] = $this->revisions()->all();
        $this->assertSame($this->user->id, $upsert->user_id);
        $this->assertSame('dev-uuid-7', $upsert->device_id);
        $this->assertNull($baseline->user_id);
        $this->assertNull($baseline->device_id);
    }

    #[Test]
    public function a_day_that_never_existed_gets_no_baseline(): void
    {
        $this->push(['cells' => [['cell_id' => 'w2d1', 'text' => '8 Back Squat', 'workout_uuid' => self::PUSHED_UUID]]])->assertOk();

        $revisions = $this->revisions();
        $this->assertSame(['upsert'], $revisions->pluck('kind')->all());
        $this->assertNull($revisions[0]->prior_fingerprint);
        $this->assertSame(self::PUSHED_UUID, $revisions[0]->workout_uuid);
    }

    #[Test]
    public function a_day_in_both_cells_and_removals_records_the_upsert_then_the_removal(): void
    {
        $this->storeDay('w2d1', '10 Back Squat');

        $this->push([
            'cells' => [['cell_id' => 'w2d1', 'text' => '8 Back Squat', 'commit' => self::commit()]],
            'removals' => [['cell_id' => 'w2d1', 'commit' => self::commit('7a2d3b4c-5e6f-4a70-8b8c-9d0e1f2a3b4c')]],
        ])->assertOk();

        $revisions = $this->revisions();
        $this->assertSame(['baseline', 'upsert', 'removal'], $revisions->pluck('kind')->all());
        $this->assertSame(PrismCellFingerprint::of('8 Back Squat'), $revisions[2]->prior_fingerprint);
        $this->assertNotNull(PrismProgramCell::where('cell_id', 'w2d1')->value('deleted_at'));
    }

    #[Test]
    public function each_day_of_a_push_is_recorded_on_its_own(): void
    {
        $this->storeDay('w1d1', 'Bench');
        $this->storeDay('w1d2', 'Deadlift');

        $this->push(['cells' => [
            ['cell_id' => 'w1d1', 'text' => 'Bench'],
            ['cell_id' => 'w1d2', 'text' => 'Deadlift 5x5'],
            ['cell_id' => 'w1d3', 'text' => 'Row'],
        ]])->assertOk();

        $this->assertSame(0, $this->revisions('w1d1')->count());
        $this->assertSame(['baseline', 'upsert'], $this->revisions('w1d2')->pluck('kind')->all());
        $this->assertSame(['upsert'], $this->revisions('w1d3')->pluck('kind')->all());
    }

    #[Test]
    public function revisions_of_another_program_do_not_count_as_this_days_history(): void
    {
        $this->storeDay('w2d1', '10 Back Squat');
        PrismCellRevision::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'other-program',
            'cell_id' => 'w2d1',
            'kind' => 'upsert',
            'text' => 'x',
            'fingerprint' => PrismCellFingerprint::of('x'),
        ]);

        $this->push(['cells' => [['cell_id' => 'w2d1', 'text' => '8 Back Squat']]])->assertOk();

        $this->assertSame(
            ['baseline', 'upsert'],
            PrismCellRevision::where('program_uuid', 'prog-123')->orderBy('id')->pluck('kind')->all()
        );
    }
}
