<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\User;
use App\Sync\Actions\UpsertPrismCellsAction;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismProgramCell;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #174 S2: each entry of a cells push's `cells` and `removals` may carry an optional `commit`. A well-formed
 * commit reaches the action; a malformed one is never a reason to refuse the push (Prism drops a push that
 * gets a 4xx): the day is written exactly as today and the commit reaches the action as null.
 */
class PrismCellsCommitTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private const URL = '/api/sync/prism/the-cove/programs/prog-123/cells';

    private const WORKOUT_UUID = '0b6a7c2e-1f3d-4e5a-9b8c-7d6e5f4a3b2c';

    /** @var list<array{array<int, array<string, mixed>>, array<int, array<string, mixed>>}> */
    private array $received = [];

    protected function setUp(): void
    {
        parent::setUp();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'the-cove'), ['*']);

        $this->partialMock(UpsertPrismCellsAction::class, function (MockInterface $mock): void {
            $mock->shouldReceive('execute')
                ->withArgs(function (string $gymId, string $programUuid, array $cells, array $removals): bool {
                    $this->received[] = [$cells, $removals];

                    return true;
                })
                ->passthru();
        });
    }

    /**
     * @return array<string, string|null>
     */
    private static function commit(array $overrides = []): array
    {
        return array_merge([
            'id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b',
            'at' => '2026-12-12T18:04:11.532Z',
            'source' => 'editor',
            'base' => '42e9ddb9d4d19fa1',
        ], $overrides);
    }

    #[Test]
    public function a_well_formed_commit_on_a_cell_reaches_the_action(): void
    {
        $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])->postJson(self::URL, [
            'cells' => [[
                'cell_id' => 'w2d1',
                'text' => '8 Back Squat',
                'workout_uuid' => self::WORKOUT_UUID,
                'commit' => self::commit(['source' => 'redo', 'expected' => 'cbf29ce484222325']),
            ]],
        ])->assertOk()->assertJson(['status' => 'ok']);

        $this->assertCount(1, $this->received);
        [$cells, $removals] = $this->received[0];
        $this->assertSame([
            'id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b',
            'at' => '2026-12-12T18:04:11.532Z',
            'source' => 'redo',
            'base' => '42e9ddb9d4d19fa1',
            'expected' => 'cbf29ce484222325',
        ], $cells[0]['commit']);
        $this->assertSame('8 Back Squat', $cells[0]['text']);
        $this->assertSame(self::WORKOUT_UUID, $cells[0]['workout_uuid']);
        $this->assertSame([], $removals);

        $this->assertSame('8 Back Squat', PrismProgramCell::where('cell_id', 'w2d1')->value('text'));
    }

    #[Test]
    public function a_well_formed_commit_on_a_removal_reaches_the_action(): void
    {
        $this->postJson(self::URL, [
            'cells' => [],
            'removals' => [['cell_id' => 'w2d1', 'commit' => self::commit()]],
        ])->assertOk();

        [, $removals] = $this->received[0];
        $this->assertSame('6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b', $removals[0]['commit']['id']);
        $this->assertNull($removals[0]['commit']['expected']);
    }

    #[Test]
    public function an_entry_without_a_commit_reaches_the_action_with_a_null_commit(): void
    {
        $this->postJson(self::URL, [
            'cells' => [['cell_id' => 'w1d1', 'text' => 'Squat']],
            'removals' => [['cell_id' => 'w1d2']],
        ])->assertOk();

        [$cells, $removals] = $this->received[0];
        $this->assertNull($cells[0]['commit']);
        $this->assertNull($removals[0]['commit']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function malformedCommits(): array
    {
        return [
            'bad uuid' => [self::commit(['id' => 'not-a-uuid'])],
            '40-char source' => [self::commit(['source' => str_repeat('x', 40)])],
            'non-hex base' => [self::commit(['base' => 'zzzzzzzzzzzzzzzz'])],
            'commit a string' => ['6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b'],
            'commit a number' => [42],
            'commit an empty object' => [[]],
            'commit a list' => [['editor', 'redo']],
            'partial commit' => [['id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b']],
            'bad at' => [self::commit(['at' => 'yesterday'])],
            'bad expected' => [self::commit(['expected' => 'nope'])],
            'commit null' => [null],
        ];
    }

    #[Test]
    #[DataProvider('malformedCommits')]
    public function a_malformed_commit_on_a_cell_still_writes_the_day(mixed $commit): void
    {
        $response = $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])->postJson(self::URL, [
            'cells' => [[
                'cell_id' => 'w1d1',
                'text' => 'Back Squat 3x5',
                'workout_uuid' => self::WORKOUT_UUID,
                'commit' => $commit,
            ]],
        ]);

        $response->assertOk()->assertJson(['status' => 'ok'])->assertJsonStructure(['status', 'updated_at']);

        $cell = PrismProgramCell::where('cell_id', 'w1d1')->firstOrFail();
        $this->assertSame('Back Squat 3x5', $cell->text);
        $this->assertSame(self::WORKOUT_UUID, $cell->workout_uuid);
        $this->assertSame('dev-uuid-1', $cell->device_id);

        [$cells] = $this->received[0];
        $this->assertNull($cells[0]['commit']);
    }

    #[Test]
    #[DataProvider('malformedCommits')]
    public function a_malformed_commit_on_a_removal_still_removes_the_day(mixed $commit): void
    {
        $this->postJson(self::URL, ['cells' => [['cell_id' => 'w1d1', 'text' => 'Squat']]])->assertOk();

        $this->postJson(self::URL, [
            'cells' => [],
            'removals' => [['cell_id' => 'w1d1', 'commit' => $commit]],
        ])->assertOk()->assertJson(['status' => 'ok']);

        $cell = PrismProgramCell::where('cell_id', 'w1d1')->firstOrFail();
        $this->assertSame('', $cell->text);
        $this->assertNotNull($cell->deleted_at);

        [, $removals] = $this->received[1];
        $this->assertNull($removals[0]['commit']);
    }

    #[Test]
    public function a_malformed_commit_on_one_day_leaves_a_well_formed_one_on_another(): void
    {
        $this->postJson(self::URL, [
            'cells' => [
                ['cell_id' => 'w1d1', 'text' => 'Squat', 'commit' => 'garbage'],
                ['cell_id' => 'w1d2', 'text' => 'Bench', 'commit' => self::commit()],
            ],
        ])->assertOk();

        [$cells] = $this->received[0];
        $this->assertNull($cells[0]['commit']);
        $this->assertSame('6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b', $cells[1]['commit']['id']);
        $this->assertSame(2, PrismProgramCell::count());
    }

    #[Test]
    public function the_existing_rules_still_refuse_a_cell_without_an_id_whatever_its_commit(): void
    {
        $this->postJson(self::URL, [
            'cells' => [['text' => 'Squat', 'commit' => self::commit()]],
        ])->assertStatus(422)->assertJson(['status' => 'error']);

        $this->assertSame(0, PrismProgramCell::count());
    }
}
