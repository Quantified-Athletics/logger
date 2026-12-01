<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryHistoryService;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #91 S1: `exercise_library_changes` takes a gym's changes. A nullable, indexed `gym_id` names the gym,
 * `reason` becomes nullable, and `ExerciseLibraryHistoryService::write()` takes the gym id and a nullable
 * reason. Only a gym change may leave its reason empty; a standard change without one is still refused.
 * A new op `remove` records a gym's removal.
 */
class GymChangeHistoryTableTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_01_140000_add_gym_id_to_exercise_library_changes_table.php';

    private function history(): ExerciseLibraryHistoryService
    {
        return app(ExerciseLibraryHistoryService::class);
    }

    private function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    #[Test]
    public function the_table_has_a_nullable_indexed_gym_id_and_a_nullable_reason(): void
    {
        $this->assertTrue(Schema::hasColumn('exercise_library_changes', 'gym_id'));
        $this->assertTrue(Schema::hasIndex('exercise_library_changes', ['gym_id']));

        $columns = collect(Schema::getColumns('exercise_library_changes'))->keyBy('name');
        $this->assertTrue($columns['gym_id']['nullable']);
        $this->assertTrue($columns['reason']['nullable']);
    }

    #[Test]
    public function a_gym_change_is_written_with_its_gym_and_no_reason(): void
    {
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        $coach = User::factory()->create();

        $change = $this->history()->write(
            'add',
            'goblet_squat',
            null,
            ['id' => 'goblet_squat', 'name' => 'Goblet Squat', 'aliases' => []],
            null,
            null,
            ExerciseLibraryChangeSource::Prism,
            $coach,
            'flagship',
        );

        $row = ExerciseLibraryChange::query()->findOrFail($change->id);
        $this->assertSame('flagship', $row->gym_id);
        $this->assertSame('add', $row->op);
        $this->assertNull($row->reason);
        $this->assertSame('prism', $row->source);
        $this->assertSame($coach->id, $row->user_id);
    }

    #[Test]
    public function a_gym_change_keeps_a_reason_when_it_has_one(): void
    {
        $change = $this->history()->write('update', 'goblet_squat', ['id' => 'goblet_squat'], ['id' => 'goblet_squat', 'name' => 'Goblet'], null, 'shorter name', ExerciseLibraryChangeSource::Admin, null, 'flagship');

        $this->assertSame('shorter name', $change->fresh()->reason);
    }

    #[Test]
    public function a_gym_removal_is_written_with_the_remove_op(): void
    {
        $removed = ['id' => 'goblet_squat', 'name' => 'Goblet Squat', 'aliases' => []];

        $change = $this->history()->write('remove', 'goblet_squat', $removed, $removed, null, null, ExerciseLibraryChangeSource::Prism, null, 'flagship');

        $this->assertSame('remove', $change->fresh()->op);
        $this->assertSame($removed, $change->fresh()->after);
    }

    #[Test]
    public function a_standard_change_is_still_written_with_no_gym(): void
    {
        $change = $this->history()->write('update', 'back_squat', ['id' => 'back_squat'], ['id' => 'back_squat', 'motion' => 'squat'], null, 'squats squat', ExerciseLibraryChangeSource::Command, null);

        $this->assertNull($change->fresh()->gym_id);
        $this->assertSame('squats squat', $change->fresh()->reason);
    }

    #[Test]
    public function a_standard_change_without_a_reason_is_refused(): void
    {
        foreach ([null, '', '   '] as $reason) {
            try {
                $this->history()->write('update', 'back_squat', ['id' => 'back_squat'], ['id' => 'back_squat'], null, $reason, ExerciseLibraryChangeSource::Command, null);
                $this->fail('A standard change without a reason was written.');
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function a_standard_change_cannot_be_a_removal(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->history()->write('remove', 'back_squat', ['id' => 'back_squat'], ['id' => 'back_squat'], null, 'gone', ExerciseLibraryChangeSource::Command, null);
    }

    #[Test]
    public function an_unknown_op_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->history()->write('delete', 'goblet_squat', null, ['id' => 'goblet_squat'], null, null, ExerciseLibraryChangeSource::Prism, null, 'flagship');
    }

    #[Test]
    public function the_migration_rolls_back_to_the_standard_only_table(): void
    {
        DB::table('exercise_library_changes')->insert([
            ['canonical_name' => 'back_squat', 'op' => 'update', 'after' => '{}', 'reason' => 'kept', 'source' => 'command', 'gym_id' => null, 'created_at' => now()],
            ['canonical_name' => 'goblet_squat', 'op' => 'add', 'after' => '{}', 'reason' => null, 'source' => 'prism', 'gym_id' => 'flagship', 'created_at' => now()],
        ]);

        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('exercise_library_changes', 'gym_id'));
        $columns = collect(Schema::getColumns('exercise_library_changes'))->keyBy('name');
        $this->assertFalse($columns['reason']['nullable']);
        $this->assertSame(['back_squat'], DB::table('exercise_library_changes')->pluck('canonical_name')->all());

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('exercise_library_changes', 'gym_id'));
        $this->assertSame('kept', DB::table('exercise_library_changes')->value('reason'));
    }
}
