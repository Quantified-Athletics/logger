<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #81 S1: `exercises.log_type_override` is added and every row's stored log type is copied into it, any
 * owner, so every row's resolved log type (the override when present) equals its `log_type` before the
 * migration. A lift log without a log type takes its exercise's. The rows are written with the query
 * builder so the model's saving hook plays no part in what the migration sees.
 *
 * #132 S3 drops the override column and #141 S6 drops `log_type`; each test first rolls both drops
 * back, so the columns are there again, empty.
 */
class LogTypeOverrideMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_01_120000_add_log_type_override_to_exercises_table.php';

    private User $athlete;

    protected function setUp(): void
    {
        parent::setUp();

        (require base_path('database/migrations/2026_12_02_220000_drop_log_type_from_exercises_table.php'))->down();
        (require base_path('database/migrations/2026_12_02_100000_drop_log_type_override_from_exercises_table.php'))->down();

        $this->athlete = User::factory()->create();
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);

        $this->migration()->down();
    }

    private function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function exercise(array $columns): int
    {
        return DB::table('exercises')->insertGetId(array_merge([
            'description' => null,
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ], $columns));
    }

    private function liftLog(int $exerciseId, ?string $logType, ?string $deletedAt = null): int
    {
        return DB::table('lift_logs')->insertGetId([
            'exercise_id' => $exerciseId,
            'user_id' => $this->athlete->id,
            'logged_at' => '2026-11-15 07:30:00',
            'log_type' => $logType,
            'deleted_at' => $deletedAt,
            'created_at' => '2026-11-15 07:30:00',
            'updated_at' => '2026-11-15 07:30:00',
        ]);
    }

    /**
     * @return array<int, object{log_type: ?string, log_type_override: ?string, updated_at: string}>
     */
    private function exerciseRows(): array
    {
        return DB::table('exercises')->orderBy('id')->get(['id', 'log_type', 'log_type_override', 'updated_at'])->keyBy('id')->all();
    }

    #[Test]
    public function the_migration_adds_a_nullable_override_column(): void
    {
        $this->assertFalse(Schema::hasColumn('exercises', 'log_type_override'));

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('exercises', 'log_type_override'));
        $column = collect(Schema::getColumns('exercises'))->firstWhere('name', 'log_type_override');
        $this->assertTrue($column['nullable']);
        $this->assertSame('varchar', $column['type_name'], 'SQLite keeps no length; the migration asks for 30.');
    }

    #[Test]
    public function every_row_keeps_its_resolved_log_type(): void
    {
        $standard = $this->exercise(['name' => 'Back Squat', 'canonical_name' => 'back_squat', 'log_type' => 'barbell']);
        $athletes = $this->exercise(['name' => 'My Carry', 'canonical_name' => 'my_carry', 'user_id' => $this->athlete->id, 'log_type' => 'weighted-carry-2-kb']);
        $gymOwn = $this->exercise(['name' => 'Gym Sled', 'canonical_name' => 'gym_sled', 'gym_id' => 'flagship', 'log_type' => 'sled']);
        $gymOnStandard = $this->exercise(['name' => null, 'canonical_name' => 'back_squat', 'gym_id' => 'flagship', 'log_type' => null]);
        $removed = $this->exercise(['name' => 'Old Lift', 'canonical_name' => 'old_lift', 'log_type' => 'machine', 'deleted_at' => '2026-11-10 09:00:00']);

        $before = $this->exerciseRows();

        $this->migration()->up();

        $after = $this->exerciseRows();

        foreach ([$standard, $athletes, $gymOwn, $gymOnStandard, $removed] as $id) {
            $resolved = $after[$id]->log_type_override ?? $after[$id]->log_type;
            $this->assertSame($before[$id]->log_type, $after[$id]->log_type, "Row {$id} keeps its log_type.");
            $this->assertSame($before[$id]->log_type, $resolved, "Row {$id} resolves to the log type it had.");
            $this->assertSame($before[$id]->updated_at, $after[$id]->updated_at, "Row {$id} is not touched for the feed.");
        }

        $this->assertSame('barbell', $after[$standard]->log_type_override);
        $this->assertSame('weighted-carry-2-kb', $after[$athletes]->log_type_override);
        $this->assertSame('sled', $after[$gymOwn]->log_type_override);
        $this->assertSame('machine', $after[$removed]->log_type_override);
        $this->assertNull($after[$gymOnStandard]->log_type_override, "A gym's row on a standard id still means the standard's.");
    }

    #[Test]
    public function a_lift_log_without_a_log_type_takes_its_exercises(): void
    {
        $squat = $this->exercise(['name' => 'Back Squat', 'canonical_name' => 'back_squat', 'log_type' => 'barbell']);
        $carry = $this->exercise(['name' => 'Farmer Carry', 'canonical_name' => 'farmer_carry', 'log_type' => 'weighted-carry-2-db']);

        $webLog = $this->liftLog($squat, null);
        $removedWebLog = $this->liftLog($carry, null, '2026-11-20 10:00:00');
        $syncLog = $this->liftLog($squat, 'static-hold');

        $this->migration()->up();

        $this->assertSame('barbell', DB::table('lift_logs')->where('id', $webLog)->value('log_type'));
        $this->assertSame('weighted-carry-2-db', DB::table('lift_logs')->where('id', $removedWebLog)->value('log_type'));
        $this->assertSame('static-hold', DB::table('lift_logs')->where('id', $syncLog)->value('log_type'), 'A stored snapshot never changes.');
    }

    #[Test]
    public function the_lift_log_fill_reaches_every_chunk(): void
    {
        $squat = $this->exercise(['name' => 'Back Squat', 'canonical_name' => 'back_squat', 'log_type' => 'barbell']);

        $rows = [];
        for ($i = 0; $i < 1205; $i++) {
            $rows[] = [
                'exercise_id' => $squat,
                'user_id' => $this->athlete->id,
                'logged_at' => '2026-11-15 07:30:00',
                'log_type' => null,
                'created_at' => '2026-11-15 07:30:00',
                'updated_at' => '2026-11-15 07:30:00',
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('lift_logs')->insert($chunk);
        }

        $this->migration()->up();

        $this->assertSame(0, DB::table('lift_logs')->whereNull('log_type')->count());
    }

    #[Test]
    public function rolling_back_drops_the_column_and_keeps_the_lift_log_fill(): void
    {
        $squat = $this->exercise(['name' => 'Back Squat', 'canonical_name' => 'back_squat', 'log_type' => 'barbell']);
        $webLog = $this->liftLog($squat, null);

        $this->migration()->up();
        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('exercises', 'log_type_override'));
        $this->assertSame('barbell', DB::table('exercises')->where('id', $squat)->value('log_type'));
        $this->assertSame('barbell', DB::table('lift_logs')->where('id', $webLog)->value('log_type'));
    }
}
