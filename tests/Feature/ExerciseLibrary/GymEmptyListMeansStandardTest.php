<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #106 (G2b): on a standard id, an empty list in a gym's record means "the standard value", as null
 * does. A Prism push stores no difference for it, the layered record and the resolved log type keep the
 * standard's list, and a migration clears the empty lists gym rows already hold on standard ids,
 * writing change rows and re-materialising `log_type`. A gym-only row keeps its empty lists.
 */
class GymEmptyListMeansStandardTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private const MIGRATION = 'database/migrations/2026_12_01_170000_clear_empty_lists_on_gym_exercise_rows.php';

    private BufferedOutput $output;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'flagship'), ['*']);

        Exercise::factory()->create([
            'canonical_name' => 'row',
            'name' => 'Row',
            'user_id' => null,
            'log_type' => null,
            'primary_muscles' => ['back', 'quads'],
            'modalities' => ['cardio'],
        ]);
        Exercise::factory()->create([
            'canonical_name' => 'seesaw_bench_press_2_db',
            'name' => 'Seesaw Bench Press (2 DB)',
            'user_id' => null,
            'log_type' => null,
            'equipment' => ['dumbbells', 'bench'],
            'primary_movements' => ['push'],
            'modalities' => ['strength'],
        ]);

        $this->output = new BufferedOutput;
    }

    private function gymExercises(): GymExerciseRecordService
    {
        return app(GymExerciseRecordService::class);
    }

    private function migration(): Migration
    {
        $migration = require base_path(self::MIGRATION);
        $migration->output = $this->output;

        return $migration;
    }

    private function gymRow(string $exerciseId): Exercise
    {
        return Exercise::withTrashed()->where('gym_id', 'flagship')->where('canonical_name', $exerciseId)->sole();
    }

    /**
     * A gym row as Prism's own copy left it before #106: an empty list stored over the standard's.
     *
     * @param  array<string, mixed>  $columns
     */
    private function legacyGymRow(string $exerciseId, array $columns, ?string $staleLogType = null): Exercise
    {
        $row = Exercise::create(['gym_id' => 'flagship', 'canonical_name' => $exerciseId, ...$columns]);

        if ($staleLogType !== null) {
            (require base_path('database/migrations/2026_12_02_220000_drop_log_type_from_exercises_table.php'))->down();
            DB::table('exercises')->where('id', $row->id)->update(['log_type' => $staleLogType]);
        }

        return $row->refresh();
    }

    private function standardLogType(string $exerciseId): string
    {
        return Exercise::query()->standard()->where('canonical_name', $exerciseId)->sole()->log_type;
    }

    #[Test]
    public function a_prism_push_of_an_empty_list_over_a_standard_list_stores_no_difference(): void
    {
        $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->postJson('/api/sync/prism/flagship/exercises', [
                'upserts' => [['exercise_id' => 'row', 'record' => [
                    'id' => 'row', 'name' => 'Row', 'aliases' => [], 'primaryMuscles' => [], 'modalities' => ['cardio'],
                ]]],
                'removals' => [],
            ])
            ->assertOk();

        $row = $this->gymRow('row');
        $this->assertNull($row->primary_muscles);
        $this->assertSame(['id' => 'row', 'aliases' => []], $this->gymExercises()->feedRecord($row));
    }

    #[Test]
    public function a_gym_row_holding_an_empty_list_resolves_the_standards_log_type(): void
    {
        $standardLogType = $this->standardLogType('seesaw_bench_press_2_db');
        $this->assertNotSame('bodyweight', $standardLogType, 'The fixture needs a standard log type an empty equipment list would lose.');

        $gymRow = $this->legacyGymRow('seesaw_bench_press_2_db', ['equipment' => []]);

        $this->assertSame($standardLogType, $gymRow->log_type);
    }

    #[Test]
    public function the_migration_clears_empty_lists_on_gym_rows_over_standard_ids(): void
    {
        $this->legacyGymRow('row', ['primary_muscles' => [], 'kinds' => [], 'motion' => 'pull']);
        $this->legacyGymRow('seesaw_bench_press_2_db', ['equipment' => []], 'bodyweight');

        $this->migration()->up();

        $row = $this->gymRow('row');
        $this->assertNull($row->primary_muscles);
        $this->assertNull($row->kinds);
        $this->assertSame('pull', $row->motion);
        $this->assertSame(['id' => 'row', 'aliases' => [], 'motion' => 'pull'], $this->gymExercises()->feedRecord($row));

        $seesaw = $this->gymRow('seesaw_bench_press_2_db');
        $this->assertNull($seesaw->equipment);
        $this->assertSame($this->standardLogType('seesaw_bench_press_2_db'), $seesaw->log_type, 'The migration re-materialises log_type.');
        $this->assertSame(['id' => 'seesaw_bench_press_2_db', 'aliases' => []], $this->gymExercises()->feedRecord($seesaw));

        $this->assertStringContainsString('cleared 3 empty list field(s) on 2 gym exercise row(s)', $this->output->fetch());
    }

    #[Test]
    public function the_migration_writes_one_update_change_row_and_an_activity_entry_per_row(): void
    {
        $gymRow = $this->legacyGymRow('row', ['primary_muscles' => [], 'motion' => 'pull']);
        $before = $this->gymExercises()->feedRecord($gymRow);

        $this->migration()->up();

        $change = ExerciseLibraryChange::query()->whereNotNull('gym_id')->sole();
        $this->assertSame('update', $change->op);
        $this->assertSame('row', $change->canonical_name);
        $this->assertSame('flagship', $change->gym_id);
        $this->assertSame($before, $change->before);
        $this->assertSame(['id' => 'row', 'aliases' => [], 'motion' => 'pull'], $change->after);
        $this->assertSame(ExerciseLibraryChangeSource::Migration->value, $change->source);
        $this->assertNull($change->reason);
        $this->assertNull($change->user_id);

        $activity = Activity::query()->where('subject_type', Exercise::class)->where('subject_id', $gymRow->id)->latest('id')->first();
        $this->assertSame('updated', $activity->event);
        $this->assertNull($activity->properties['attributes']['primary_muscles']);
    }

    #[Test]
    public function the_migration_leaves_a_gym_only_rows_empty_lists_alone(): void
    {
        $gymOnly = $this->legacyGymRow('sandbag_shoulder', ['name' => 'Sandbag Shoulder', 'equipment' => [], 'core_muscles' => []]);

        $this->migration()->up();

        $gymOnly = $this->gymRow('sandbag_shoulder');
        $this->assertSame([], $gymOnly->equipment);
        $this->assertSame([], $gymOnly->core_muscles);
        $this->assertSame(0, ExerciseLibraryChange::query()->whereNotNull('gym_id')->count());
        $this->assertStringContainsString('cleared 0 empty list field(s) on 0 gym exercise row(s)', $this->output->fetch());
    }

    #[Test]
    public function a_removed_gym_row_is_cleaned_without_a_change_row(): void
    {
        $gymRow = $this->legacyGymRow('row', ['primary_muscles' => []]);
        $gymRow->delete();

        $this->migration()->up();

        $this->assertNull($this->gymRow('row')->primary_muscles);
        $this->assertTrue($this->gymRow('row')->trashed());
        $this->assertSame(0, ExerciseLibraryChange::query()->whereNotNull('gym_id')->count());
    }

    #[Test]
    public function a_second_run_clears_nothing(): void
    {
        $this->legacyGymRow('row', ['primary_muscles' => []]);

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(1, ExerciseLibraryChange::query()->whereNotNull('gym_id')->count());
    }

    #[Test]
    public function rolling_back_removes_only_its_change_rows(): void
    {
        $this->legacyGymRow('row', ['primary_muscles' => []]);
        $this->gymExercises()->save('flagship', 'battle_rope', ['id' => 'battle_rope', 'name' => 'Battle Rope', 'aliases' => []], null, now(), ExerciseLibraryChangeSource::Prism);
        ExerciseLibraryChange::create([
            'canonical_name' => 'row', 'op' => 'update', 'before' => ['id' => 'row'], 'after' => ['id' => 'row'],
            'reason' => 'kept', 'source' => ExerciseLibraryChangeSource::Migration->value,
        ]);

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame(['battle_rope'], ExerciseLibraryChange::query()->whereNotNull('gym_id')->pluck('canonical_name')->all());
        $this->assertSame(1, ExerciseLibraryChange::query()->whereNull('gym_id')->count());
    }
}
