<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Sync\Models\Gym;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * M1 S2 (#74): the migration moves every `prism_exercise_overlay` row, live and tombstoned, into
 * `exercises` as a row of its gym. A row on a standard id keeps only what differs from the standard
 * record; a gym-only row keeps its whole record. Every moved row's `updated_at` is the migration's time,
 * so every Prism device takes the moved rows from the feed. The overlay table stays, unread.
 */
class MoveGymExerciseOverlayMigrationTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private const MIGRATION = 'database/migrations/2026_11_30_130000_move_gym_exercise_overlay_into_exercises.php';

    private Exercise $standard;

    protected function setUp(): void
    {
        parent::setUp();

        // D2 drops the overlay table after this migration; its rollback recreates it, empty, for these tests.
        (require base_path('database/migrations/2026_11_30_140000_drop_prism_exercise_overlay_table.php'))->down();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);

        $this->standard = Exercise::factory()->create([
            'canonical_name' => 'banded_push_up',
            'name' => 'Push-Up (Banded)',
            'user_id' => null,
            'log_type' => 'banded_resistance',
            'equipment' => ['band'],
            'primary_muscles' => ['chest'],
            'primary_movements' => ['push'],
            'modalities' => ['strength'],
        ]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $this->standard->id, 'alias_name' => 'Banded Pushup']);
    }

    private function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    /**
     * @param  array<string, mixed>|null  $record
     */
    private function overlay(string $gymId, string $exerciseId, ?array $record, ?string $deletedAt = null): void
    {
        DB::table('prism_exercise_overlay')->insert([
            'gym_id' => $gymId,
            'exercise_id' => $exerciseId,
            'record' => $record === null ? null : json_encode($record),
            'device_id' => 'dev-1',
            'deleted_at' => $deletedAt,
            'created_at' => '2026-10-21 08:00:00',
            'updated_at' => $deletedAt ?? '2026-10-21 08:00:00',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function standardWhole(array $changes = []): array
    {
        return array_merge([
            'id' => 'banded_push_up',
            'name' => 'Push-Up (Banded)',
            'aliases' => ['Banded Pushup'],
            'equipment' => ['band'],
            'primaryMuscles' => ['chest'],
            'coreMuscles' => [],
            'primaryMovements' => ['push'],
            'coreMovements' => [],
            'modalities' => ['strength'],
        ], $changes);
    }

    private function gymRow(string $gymId, string $exerciseId): Exercise
    {
        return Exercise::withTrashed()->where('gym_id', $gymId)->where('canonical_name', $exerciseId)->sole();
    }

    /**
     * @return list<string>
     */
    private function aliasesOf(Exercise $row): array
    {
        return ExerciseAlias::query()->where('exercise_id', $row->id)->orderBy('id')->pluck('alias_name')->all();
    }

    #[Test]
    public function every_kind_of_overlay_row_becomes_the_expected_gym_row(): void
    {
        $this->overlay('the-cove', 'sandbag_shoulder', [
            'id' => 'sandbag_shoulder',
            'name' => 'Sandbag Shoulder',
            'aliases' => ['Sandbag To Shoulder'],
            'equipment' => ['sandbag'],
            'primaryMuscles' => ['glutes'],
            'coreMuscles' => [],
            'modalities' => ['strength'],
        ]);
        $this->overlay('the-cove', 'banded_push_up', $this->standardWhole(['aliases' => ['Banded Pushup', 'Band PU']]));
        $this->overlay('flagship', 'banded_push_up', $this->standardWhole(['name' => 'Banded Push-Up']));

        Gym::firstOrCreate(['id' => 'maurits'], ['name' => 'Maurits PT']);
        $this->overlay('maurits', 'banded_push_up', $this->standardWhole(['primaryMuscles' => ['chest', 'triceps']]));
        $this->overlay('maurits', 'sandbag_shoulder', null, '2026-10-25 09:30:00');
        Gym::create(['id' => 'same', 'name' => 'Same Gym']);
        $this->overlay('same', 'banded_push_up', $this->standardWhole());

        Carbon::setTestNow('2026-11-30 12:00:00');
        $this->migration()->up();
        Carbon::setTestNow();

        $migratedAt = Carbon::parse('2026-11-30 12:00:00');

        $gymOnly = $this->gymRow('the-cove', 'sandbag_shoulder');
        $this->assertSame('Sandbag Shoulder', $gymOnly->name);
        $this->assertSame(['sandbag'], $gymOnly->equipment);
        $this->assertSame(['glutes'], $gymOnly->primary_muscles);
        $this->assertSame([], $gymOnly->core_muscles);
        $this->assertSame(['strength'], $gymOnly->modalities);
        $this->assertSame('bodyweight-reps', $gymOnly->log_type, 'A gym row resolves its log type (#83).');
        $this->assertNull($gymOnly->log_type_override);
        $this->assertSame(['Sandbag To Shoulder'], $this->aliasesOf($gymOnly));

        $aliasesOnly = $this->gymRow('the-cove', 'banded_push_up');
        $this->assertNull($aliasesOnly->name);
        foreach (Exercise::RECORD_FIELD_COLUMNS as $column) {
            $this->assertNull($aliasesOnly->getAttribute($column), "{$column} equals the standard and stays null.");
        }
        $this->assertNull($aliasesOnly->log_type_override);
        $this->assertSame('banded', $aliasesOnly->log_type, 'The rules on the layered record: no override since #132.');
        $this->assertSame(['Band PU'], $this->aliasesOf($aliasesOnly));

        $renamed = $this->gymRow('flagship', 'banded_push_up');
        $this->assertSame('Banded Push-Up', $renamed->name);
        $this->assertNull($renamed->equipment);
        $this->assertSame([], $this->aliasesOf($renamed));

        $listChanged = $this->gymRow('maurits', 'banded_push_up');
        $this->assertNull($listChanged->name);
        $this->assertSame(['chest', 'triceps'], $listChanged->primary_muscles);
        $this->assertNull($listChanged->equipment);

        $identical = $this->gymRow('same', 'banded_push_up');
        $this->assertNull($identical->name);
        foreach (Exercise::RECORD_FIELD_COLUMNS as $column) {
            $this->assertNull($identical->getAttribute($column));
        }
        $this->assertSame([], $this->aliasesOf($identical));

        $tombstone = $this->gymRow('maurits', 'sandbag_shoulder');
        $this->assertTrue($tombstone->trashed());
        $this->assertSame('2026-10-25 09:30:00', $tombstone->deleted_at->format('Y-m-d H:i:s'));

        $this->assertSame(6, Exercise::withTrashed()->whereNotNull('gym_id')->count());
        foreach (Exercise::withTrashed()->whereNotNull('gym_id')->get() as $row) {
            $this->assertTrue($row->updated_at->equalTo($migratedAt), "{$row->owner_key} {$row->canonical_name} takes the migration's time.");
        }

        $standard = $this->standard->fresh();
        $this->assertSame('Push-Up (Banded)', $standard->name);
        $this->assertSame(['band'], $standard->equipment);
        $this->assertSame(['Banded Pushup'], $this->aliasesOf($standard));

        $this->assertSame(6, DB::table('prism_exercise_overlay')->count(), 'The overlay table stays as it was.');
    }

    #[Test]
    public function the_feed_sends_the_moved_rows_with_their_diff(): void
    {
        $this->overlay('flagship', 'banded_push_up', $this->standardWhole(['name' => 'Banded Push-Up', 'aliases' => ['Banded Pushup', 'BPU']]));

        $this->migration()->up();

        \Laravel\Sanctum\Sanctum::actingAs($this->asPrismProgrammer(\App\Models\User::factory()->create(), 'flagship'), ['*']);
        $feed = $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->getJson('/api/sync/prism/flagship/changes')
            ->assertOk()
            ->json('exercises');

        $this->assertSame([
            'id' => 'banded_push_up',
            'name' => 'Banded Push-Up',
            'aliases' => ['BPU'],
        ], $feed[0]['record']);
    }

    #[Test]
    public function an_overlay_record_key_that_is_not_a_record_field_stops_the_migration_before_it_writes(): void
    {
        $this->overlay('flagship', 'sandbag_shoulder', ['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'aliases' => []]);
        $this->overlay('flagship', 'banded_push_up', $this->standardWhole(['custom_notes' => 'Low bar']));

        try {
            $this->migration()->up();
            $this->fail('The migration should refuse an overlay record key that is not a record field.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('custom_notes', $exception->getMessage());
        }

        $this->assertSame(0, Exercise::withTrashed()->whereNotNull('gym_id')->count());
    }

    /**
     * The standard's own aliases surviving `name` going back to NOT NULL can't be shown here: SQLite
     * rebuilds the table for it, and inside the test's transaction it can't switch foreign keys off.
     * The migration runs outside a transaction for that reason.
     */
    #[Test]
    public function down_deletes_the_gym_rows_and_their_spellings_and_leaves_the_rest(): void
    {
        $this->overlay('flagship', 'banded_push_up', $this->standardWhole(['aliases' => ['BPU']]));
        $this->overlay('flagship', 'sandbag_shoulder', null, '2026-10-25 09:30:00');

        $migration = $this->migration();
        $migration->up();
        $migration->down();

        $this->assertSame(0, Exercise::withTrashed()->whereNotNull('gym_id')->count());
        $this->assertSame(0, ExerciseAlias::withTrashed()->where('alias_name', 'BPU')->count());
        $this->assertNotNull($this->standard->fresh(), 'The standard row stays.');
        $this->assertSame(2, DB::table('prism_exercise_overlay')->count());
        $this->assertFalse(Schema::getColumns('exercises')[array_search('name', array_column(Schema::getColumns('exercises'), 'name'))]['nullable']);
    }
}
