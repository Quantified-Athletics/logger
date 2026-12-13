<?php

namespace Tests\Feature\Sync\Prism;

use App\Sync\Models\Gym;
use App\Sync\Models\PrismCellRevision;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #174 S1: one additive migration creates `prism_cell_revisions` with the frozen spec's columns and short
 * index names, touches no other table, and `down()` drops it again.
 */
class PrismCellRevisionsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_12_120000_create_prism_cell_revisions_table.php';

    private const COLUMNS = [
        'id',
        'gym_id',
        'program_uuid',
        'cell_id',
        'workout_uuid',
        'kind',
        'text',
        'fingerprint',
        'prior_fingerprint',
        'commit_id',
        'committed_at',
        'source',
        'base',
        'expected',
        'user_id',
        'device_id',
        'created_at',
    ];

    private function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    /**
     * @return array<string, list<string>>
     */
    private function otherTablesAndColumns(): array
    {
        $tables = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if ($table === 'prism_cell_revisions') {
                continue;
            }
            $tables[$table] = Schema::getColumnListing($table);
        }
        ksort($tables);

        return $tables;
    }

    #[Test]
    public function the_table_has_the_spec_columns(): void
    {
        $this->assertTrue(Schema::hasTable('prism_cell_revisions'));
        $this->assertEqualsCanonicalizing(self::COLUMNS, Schema::getColumnListing('prism_cell_revisions'));
    }

    #[Test]
    public function nullable_columns_are_the_spec_ones(): void
    {
        $nullable = collect(Schema::getColumns('prism_cell_revisions'))
            ->filter(fn (array $column): bool => $column['nullable'])
            ->pluck('name')
            ->all();

        $this->assertEqualsCanonicalizing([
            'workout_uuid', 'prior_fingerprint', 'commit_id', 'committed_at', 'source', 'base', 'expected',
            'user_id', 'device_id',
        ], $nullable);
    }

    #[Test]
    public function every_multi_column_index_has_a_short_explicit_name(): void
    {
        $indexes = collect(Schema::getIndexes('prism_cell_revisions'))->keyBy('name');

        $this->assertTrue($indexes->has('prism_cell_revisions_commit_unique'));
        $unique = $indexes['prism_cell_revisions_commit_unique'];
        $this->assertTrue($unique['unique']);
        $this->assertSame(['gym_id', 'program_uuid', 'cell_id', 'commit_id'], $unique['columns']);

        foreach ($indexes as $name => $index) {
            $this->assertLessThanOrEqual(64, strlen($name), "index {$name} is too long for MySQL");
        }
    }

    #[Test]
    public function a_commit_is_recorded_once_per_day_but_rows_without_a_commit_are_not_deduplicated(): void
    {
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        $row = [
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-1',
            'cell_id' => 'w1d1',
            'kind' => 'upsert',
            'text' => '10 Back Squat',
            'fingerprint' => '42e9ddb9d4d19fa1',
        ];

        PrismCellRevision::create($row);
        PrismCellRevision::create($row);
        $this->assertSame(2, PrismCellRevision::count());

        $commit = '6f1c2a8e-4b1d-4c3e-9f00-0a1b2c3d4e5f';
        PrismCellRevision::create($row + ['commit_id' => $commit]);
        PrismCellRevision::create(['cell_id' => 'w1d2'] + $row + ['commit_id' => $commit]);

        $this->expectException(QueryException::class);
        PrismCellRevision::create($row + ['commit_id' => $commit]);
    }

    #[Test]
    public function the_model_casts_committed_at_with_milliseconds(): void
    {
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);

        $revision = PrismCellRevision::create([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-1',
            'cell_id' => 'w1d1',
            'kind' => 'upsert',
            'text' => '10 Back Squat',
            'fingerprint' => '42e9ddb9d4d19fa1',
            'committed_at' => '2026-12-12 18:04:11.532',
        ])->fresh();

        $this->assertSame('2026-12-12T18:04:11.532Z', $revision->committed_at->utc()->format('Y-m-d\TH:i:s.v\Z'));
        $this->assertNotNull($revision->created_at);
        $this->assertFalse(Schema::hasColumn('prism_cell_revisions', 'updated_at'));
    }

    #[Test]
    public function down_drops_the_table_and_up_restores_it_without_touching_any_other_table(): void
    {
        $before = $this->otherTablesAndColumns();

        $this->migration()->down();
        $this->assertFalse(Schema::hasTable('prism_cell_revisions'));
        $this->assertSame($before, $this->otherTablesAndColumns());

        $this->migration()->up();
        $this->assertTrue(Schema::hasTable('prism_cell_revisions'));
        $this->assertSame($before, $this->otherTablesAndColumns());
    }
}
