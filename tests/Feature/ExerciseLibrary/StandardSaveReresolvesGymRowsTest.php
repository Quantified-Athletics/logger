<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * #83 S2: a standard row and its gym rows stay consistent. Saving a standard row re-resolves the live
 * gym diff rows on its `canonical_name`, in any gym. The activity log records the new log type (#91). A gym row with its own override keeps it.
 */
class StandardSaveReresolvesGymRowsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Gym::create(['id' => 'eastside', 'name' => 'Eastside']);
    }

    /**
     * @param  list<array<string, mixed>>  $ops
     */
    private function apply(array $ops): void
    {
        app(ExerciseLibraryOpsService::class)->apply(['ops' => $ops], false, ExerciseLibraryChangeSource::Command);
    }

    /**
     * @param  array<string, mixed>  $set
     */
    private function standard(string $id, array $set): Exercise
    {
        $this->apply([['op' => 'add', 'id' => $id, 'set' => ['name' => ucwords(str_replace('_', ' ', $id)), ...$set], 'reason' => 'new']]);

        return Exercise::query()->standard()->where('canonical_name', $id)->sole();
    }

    /**
     * Save a gym's whole record, as Prism's exercise push does: as a diff on a standard id.
     *
     * @param  array<string, mixed>  $record
     */
    private function saveGym(string $gymId, string $id, array $record): Exercise
    {
        $records = app(GymExerciseRecordService::class);
        $standardRecord = $records->standardRecordsFor([$id])[$id] ?? null;

        return $records->save($gymId, $id, ['id' => $id, ...$record], $standardRecord, Carbon::now())->refresh();
    }

    #[Test]
    public function changing_a_standard_rows_equipment_re_resolves_its_gym_diff_rows(): void
    {
        $this->standard('carry', ['equipment' => ['dumbbells'], 'motion' => 'carry']);
        $flagship = $this->saveGym('flagship', 'carry', ['name' => 'Carry', 'equipment' => ['dumbbells'], 'motion' => 'carry', 'video' => 'https://example.test/a']);
        $eastside = $this->saveGym('eastside', 'carry', ['name' => 'Carry', 'equipment' => ['dumbbells'], 'motion' => 'carry', 'video' => 'https://example.test/b']);
        $this->assertSame('weighted-carry-2-db', $flagship->log_type);
        $this->assertSame('weighted-carry-2-db', $eastside->log_type);

        $this->apply([['op' => 'update', 'id' => 'carry', 'set' => ['equipment' => ['kettlebells']], 'reason' => 'kettlebells now']]);

        $this->assertSame('weighted-carry-2-kb', $flagship->fresh()->log_type);
        $this->assertSame('weighted-carry-2-kb', $eastside->fresh()->log_type);
        $this->assertNull($flagship->fresh()->log_type_override);
    }

    #[Test]
    public function a_gym_diff_row_with_its_own_override_is_left_alone(): void
    {
        $this->standard('carry', ['equipment' => ['dumbbells'], 'motion' => 'carry']);
        $row = $this->saveGym('flagship', 'carry', ['name' => 'Carry', 'equipment' => ['dumbbells'], 'motion' => 'carry']);
        $row->forceFill(['log_type_override' => 'sled'])->save();
        $updatedAt = $row->refresh()->updated_at;
        $this->travel(5)->minutes();

        $this->apply([['op' => 'update', 'id' => 'carry', 'set' => ['equipment' => ['kettlebells']], 'reason' => 'kettlebells now']]);

        $row = $row->fresh();
        $this->assertSame('sled', $row->log_type);
        $this->assertSame('sled', $row->log_type_override);
        $this->assertEquals($updatedAt, $row->updated_at);
    }

    #[Test]
    public function the_re_resolved_gym_row_gets_an_activity_log_entry(): void
    {
        $this->standard('carry', ['equipment' => ['dumbbells'], 'motion' => 'carry']);
        $row = $this->saveGym('flagship', 'carry', ['name' => 'Carry', 'equipment' => ['dumbbells'], 'motion' => 'carry', 'video' => 'https://example.test/a']);

        $this->apply([['op' => 'update', 'id' => 'carry', 'set' => ['equipment' => ['kettlebells']], 'reason' => 'kettlebells now']]);

        $this->assertSame('weighted-carry-2-kb', $row->fresh()->log_type);
        $updates = Activity::query()->where('subject_type', Exercise::class)->where('subject_id', $row->id)->where('event', 'updated')->get();
        $this->assertTrue($updates->contains(fn (Activity $activity): bool => ($activity->properties['attributes']['log_type'] ?? null) === 'weighted-carry-2-kb'), 'Gym rows have history (#91).');
    }

    #[Test]
    public function a_new_standard_override_reaches_the_gym_diff_rows(): void
    {
        $this->standard('db_row', ['equipment' => ['dumbbells']]);
        $row = $this->saveGym('flagship', 'db_row', ['name' => 'Db Row', 'equipment' => ['dumbbell']]);
        $this->assertSame('single-dumbbell', $row->log_type);

        Exercise::query()->standard()->where('canonical_name', 'db_row')->sole()->forceFill(['log_type_override' => 'static-hold'])->save();

        $this->assertSame('static-hold', $row->fresh()->log_type);
        $this->assertNull($row->fresh()->log_type_override);
    }

    #[Test]
    public function a_gym_diff_row_follows_when_its_standard_row_is_merged_away(): void
    {
        $this->standard('kb_carry', ['equipment' => ['dumbbells'], 'motion' => 'carry'])->forceFill(['log_type_override' => 'static-hold'])->save();
        $this->standard('farmer_carry', ['equipment' => ['dumbbells'], 'motion' => 'carry']);
        $row = $this->saveGym('flagship', 'kb_carry', ['name' => 'Kb Carry', 'equipment' => ['kettlebells'], 'motion' => 'carry']);
        $this->assertSame('static-hold', $row->log_type);

        $this->apply([['op' => 'merge', 'id' => 'kb_carry', 'into' => 'farmer_carry', 'reason' => 'one carry']]);

        $this->assertSame('kettlebell', $row->fresh()->log_type);
    }

    #[Test]
    public function promoting_an_athletes_exercise_re_resolves_the_gym_rows_on_its_id(): void
    {
        $athletes = Exercise::create(['name' => 'Db Row', 'canonical_name' => 'db_row',
            'user_id' => User::factory()->create()->id, 'equipment' => ['dumbbells'], 'log_type' => 'static-hold']);
        $row = $this->saveGym('flagship', 'db_row', ['name' => 'Db Row', 'equipment' => ['dumbbell']]);
        $this->assertSame('single-dumbbell', $row->log_type);

        app(ExerciseLibraryOpsService::class)->promote(Exercise::findOrFail($athletes->id), 'everyone rows', ExerciseLibraryChangeSource::Admin);

        $this->assertSame('static-hold', $row->fresh()->log_type);
        $this->assertNull($row->fresh()->log_type_override);
    }

    #[Test]
    public function a_gym_row_in_no_relation_to_the_standard_row_is_not_touched(): void
    {
        $this->standard('carry', ['equipment' => ['dumbbells'], 'motion' => 'carry']);
        $row = $this->saveGym('flagship', 'gym_press', ['name' => 'Press', 'equipment' => ['barbell']]);
        $updatedAt = $row->updated_at;
        $this->travel(5)->minutes();

        $this->apply([['op' => 'update', 'id' => 'carry', 'set' => ['equipment' => ['kettlebells']], 'reason' => 'kettlebells now']]);

        $this->assertEquals($updatedAt, $row->fresh()->updated_at);
        $this->assertSame('barbell', $row->fresh()->log_type);
    }
}
