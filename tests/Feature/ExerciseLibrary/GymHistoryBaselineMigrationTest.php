<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * #91 S3: a data migration writes one `add` change row per live gym row that exists before gym writes
 * recorded history: `after` its `feedRecord()`, `before` null, source `migration`, no reason, no user.
 * A removed gym row gets none, and the migration says how many rows it wrote.
 */
class GymHistoryBaselineMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_01_150000_write_gym_exercise_history_baseline.php';

    private BufferedOutput $output;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Gym::create(['id' => 'annex', 'name' => 'Annex']);
        $standard = Exercise::factory()->create([
            'canonical_name' => 'banded_push_up',
            'name' => 'Push-Up (Banded)',
            'user_id' => null,
            'equipment' => ['band'],
        ]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $standard->id, 'alias_name' => 'Banded Pushup']);

        $this->output = new BufferedOutput;
    }

    private function migration(): Migration
    {
        $migration = require base_path(self::MIGRATION);
        $migration->output = $this->output;

        return $migration;
    }

    private function gymExercises(): GymExerciseRecordService
    {
        return app(GymExerciseRecordService::class);
    }

    /**
     * Gym rows as they stand before #91: written with no source, so with no history.
     */
    private function seedGymRowsWithoutHistory(): void
    {
        $gymExercises = $this->gymExercises();
        $standardRecords = $gymExercises->standardRecordsFor(['banded_push_up']);
        $at = Carbon::parse('2026-11-30 12:00:00');

        $gymExercises->save('flagship', 'sandbag_shoulder', ['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'aliases' => ['SB Shoulder'], 'equipment' => ['sandbag']], null, $at);
        $gymExercises->save('flagship', 'banded_push_up', ['id' => 'banded_push_up', 'name' => 'Push-Up (Banded)', 'aliases' => ['Banded Pushup', 'Band PU'], 'equipment' => ['band']], $standardRecords['banded_push_up'], $at);
        $gymExercises->save('annex', 'yoke_walk', ['id' => 'yoke_walk', 'name' => 'Yoke Walk', 'aliases' => []], null, $at);
        $gymExercises->save('annex', 'old_drill', ['id' => 'old_drill', 'name' => 'Old Drill', 'aliases' => ['Drill']], null, $at);
        $gymExercises->remove('annex', 'old_drill', $at);
    }

    private function gymRow(string $gymId, string $exerciseId): Exercise
    {
        return Exercise::withTrashed()->where('gym_id', $gymId)->where('canonical_name', $exerciseId)->sole();
    }

    /**
     * @return \Illuminate\Support\Collection<int, ExerciseLibraryChange>
     */
    private function gymChanges()
    {
        return ExerciseLibraryChange::query()->whereNotNull('gym_id')->orderBy('id')->get();
    }

    #[Test]
    public function it_writes_one_add_row_per_live_gym_row(): void
    {
        $this->seedGymRowsWithoutHistory();
        $this->assertCount(0, $this->gymChanges());

        $this->migration()->up();

        $changes = $this->gymChanges();
        $this->assertEqualsCanonicalizing(
            ['flagship/sandbag_shoulder', 'flagship/banded_push_up', 'annex/yoke_walk'],
            $changes->map(fn (ExerciseLibraryChange $change) => "{$change->gym_id}/{$change->canonical_name}")->all(),
        );

        foreach ($changes as $change) {
            $this->assertSame('add', $change->op);
            $this->assertNull($change->before);
            $this->assertSame($this->gymExercises()->feedRecord($this->gymRow($change->gym_id, $change->canonical_name)), $change->after);
            $this->assertSame(ExerciseLibraryChangeSource::Migration->value, $change->source);
            $this->assertNull($change->reason);
            $this->assertNull($change->user_id);
            $this->assertNull($change->into);
        }
    }

    #[Test]
    public function the_after_holds_the_gyms_own_record_not_the_layered_one(): void
    {
        $this->seedGymRowsWithoutHistory();

        $this->migration()->up();

        $pushUp = $this->gymChanges()->firstWhere('canonical_name', 'banded_push_up');
        $this->assertSame(['id' => 'banded_push_up', 'aliases' => ['Banded Pushup', 'Band PU']], $pushUp->after);

        $sandbag = $this->gymChanges()->firstWhere('canonical_name', 'sandbag_shoulder');
        $this->assertSame('Sandbag Shoulder', $sandbag->after['name']);
        $this->assertSame(['SB Shoulder'], $sandbag->after['aliases']);
    }

    #[Test]
    public function a_removed_gym_row_gets_no_row(): void
    {
        $this->seedGymRowsWithoutHistory();

        $this->migration()->up();

        $this->assertNull($this->gymChanges()->firstWhere('canonical_name', 'old_drill'));
    }

    #[Test]
    public function it_says_how_many_rows_it_wrote(): void
    {
        $this->seedGymRowsWithoutHistory();

        $this->migration()->up();

        $this->assertStringContainsString('3 gym exercise', $this->output->fetch());
    }

    #[Test]
    public function standard_history_is_left_alone(): void
    {
        $standard = ExerciseLibraryChange::create([
            'canonical_name' => 'banded_push_up', 'op' => 'update', 'before' => ['id' => 'banded_push_up'],
            'after' => ['id' => 'banded_push_up'], 'reason' => 'kept', 'source' => 'command',
        ]);
        $this->seedGymRowsWithoutHistory();

        $this->migration()->up();

        $this->assertSame(1, ExerciseLibraryChange::query()->whereNull('gym_id')->count());
        $this->assertSame('kept', ExerciseLibraryChange::query()->whereKey($standard->id)->value('reason'));
    }

    #[Test]
    public function a_gym_row_that_already_has_history_gets_no_second_baseline(): void
    {
        $this->seedGymRowsWithoutHistory();
        $coach = User::factory()->create();
        $this->gymExercises()->save('flagship', 'battle_rope', ['id' => 'battle_rope', 'name' => 'Battle Rope', 'aliases' => []], null, now(), ExerciseLibraryChangeSource::Prism, $coach);

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(1, $this->gymChanges()->where('canonical_name', 'battle_rope')->count());
        $this->assertSame(1, $this->gymChanges()->where('canonical_name', 'sandbag_shoulder')->count());
        $this->assertCount(4, $this->gymChanges());
    }

    #[Test]
    public function a_database_with_no_gym_rows_writes_nothing(): void
    {
        $this->migration()->up();

        $this->assertCount(0, $this->gymChanges());
        $this->assertStringContainsString('0 gym exercise', $this->output->fetch());
    }

    #[Test]
    public function rolling_back_removes_only_the_baseline_rows(): void
    {
        $this->seedGymRowsWithoutHistory();
        $coach = User::factory()->create();
        $this->gymExercises()->save('flagship', 'battle_rope', ['id' => 'battle_rope', 'name' => 'Battle Rope', 'aliases' => []], null, now(), ExerciseLibraryChangeSource::Prism, $coach);
        DB::table('exercise_library_changes')->insert([
            'canonical_name' => 'banded_push_up', 'op' => 'update', 'after' => '{}', 'reason' => 'kept',
            'source' => 'migration', 'gym_id' => null, 'created_at' => now(),
        ]);

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame(['battle_rope'], $this->gymChanges()->pluck('canonical_name')->all());
        $this->assertSame(1, ExerciseLibraryChange::query()->whereNull('gym_id')->count());
    }
}
