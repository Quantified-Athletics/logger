<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #83 S1: a gym row's `log_type` holds its resolved log type, worked out on its layered record (Cue
 * Y2). A gym-only row resolves on its own record; a gym diff row on the gym's fields over the standard
 * row's, with the gym's override, else the standard's override (never the standard's resolved value),
 * else the rules. `log_type_override` keeps holding only the gym's override, so the gym feed is
 * unchanged. The PR family guard applies to gym rows; with no stored log type it compares with the log
 * type its logs fit (Cue L3.3). A lift log landing in another PR family than its exercise's resolved
 * log type re-resolves an athlete's exercise without an override the same way; it never changes a gym
 * row (#80).
 */
class GymLogTypeResolutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
    }

    private function records(): GymExerciseRecordService
    {
        return app(GymExerciseRecordService::class);
    }

    /**
     * @param  array<string, mixed>  $set
     */
    private function standard(string $id, array $set): Exercise
    {
        app(ExerciseLibraryOpsService::class)->apply(
            ['ops' => [['op' => 'add', 'id' => $id, 'set' => ['name' => ucwords(str_replace('_', ' ', $id)), ...$set], 'reason' => 'new']]],
            false,
            ExerciseLibraryChangeSource::Command,
        );

        return Exercise::query()->standard()->where('canonical_name', $id)->sole();
    }

    /**
     * Save a gym's whole record, as Prism's exercise push does: as a diff on a standard id.
     *
     * @param  array<string, mixed>  $record
     */
    private function saveGym(string $id, array $record): Exercise
    {
        $standardRecord = $this->records()->standardRecordsFor([$id])[$id] ?? null;

        return $this->records()->save('flagship', $id, ['id' => $id, ...$record], $standardRecord, Carbon::now())->refresh();
    }

    private function logOn(Exercise $exercise, ?string $logType = null, string $loggedAt = '2026-11-01 09:00:00'): LiftLog
    {
        return LiftLog::create([
            'user_id' => User::factory()->create()->id,
            'exercise_id' => $exercise->id,
            'log_type' => $logType,
            'logged_at' => Carbon::parse($loggedAt),
        ]);
    }

    #[Test]
    public function a_gym_only_row_resolves_on_its_own_record(): void
    {
        $row = $this->saveGym('gym_carry', ['name' => 'Carry', 'equipment' => ['kettlebells'], 'motion' => 'carry']);

        $this->assertSame('weighted-carry-2-kb', $row->log_type);
        $this->assertNull($row->log_type_override);
        $this->assertSame(
            ['id' => 'gym_carry', 'name' => 'Carry', 'aliases' => [], 'equipment' => ['kettlebells'], 'motion' => 'carry'],
            $this->records()->feedRecord($row),
        );
    }

    #[Test]
    public function a_gym_diff_row_resolves_on_its_fields_over_the_standards(): void
    {
        $this->standard('db_row', ['equipment' => ['dumbbells']]);

        $row = $this->saveGym('db_row', ['name' => 'Db Row', 'equipment' => ['dumbbell']]);

        $this->assertSame(['dumbbell'], $row->equipment);
        $this->assertNull($row->name);
        $this->assertSame('single-dumbbell', $row->log_type);
        $this->assertNull($row->log_type_override);
        $this->assertSame(['id' => 'db_row', 'aliases' => [], 'equipment' => ['dumbbell']], $this->records()->feedRecord($row));
    }

    #[Test]
    public function a_gym_diff_row_takes_the_standards_override_not_its_resolved_value(): void
    {
        $standard = $this->standard('db_row', ['equipment' => ['dumbbells'], 'logType' => 'static-hold']);
        $this->assertSame('static-hold', $standard->log_type_override);

        $row = $this->saveGym('db_row', ['name' => 'Db Row', 'equipment' => ['dumbbell'], 'logType' => 'static-hold']);

        $this->assertSame('static-hold', $row->log_type);
        $this->assertNull($row->log_type_override);
        $this->assertSame(['id' => 'db_row', 'aliases' => [], 'equipment' => ['dumbbell']], $this->records()->feedRecord($row));
    }

    #[Test]
    public function a_gym_diff_row_ignores_the_standards_resolved_value_when_it_has_no_override(): void
    {
        $standard = $this->standard('db_carry', ['equipment' => ['dumbbells'], 'motion' => 'carry']);
        $this->assertSame('weighted-carry-2-db', $standard->log_type);
        $this->assertNull($standard->log_type_override);

        $row = $this->saveGym('db_carry', ['name' => 'Db Carry', 'equipment' => ['dumbbells'], 'motion' => 'isometric']);

        $this->assertSame('static-hold', $row->log_type);
    }

    #[Test]
    public function a_gym_diff_row_keeps_its_own_override(): void
    {
        $this->standard('db_row', ['equipment' => ['dumbbells'], 'logType' => 'static-hold']);

        $row = $this->saveGym('db_row', ['name' => 'Db Row', 'equipment' => ['dumbbell'], 'logType' => 'sled']);

        $this->assertSame('sled', $row->log_type_override);
        $this->assertSame('sled', $row->log_type);
        $this->assertSame(['id' => 'db_row', 'aliases' => [], 'logType' => 'sled', 'equipment' => ['dumbbell']], $this->records()->feedRecord($row));
    }

    #[Test]
    public function a_gym_diff_row_with_no_fields_of_its_own_stores_the_standards_resolved_value(): void
    {
        $this->standard('kb_carry', ['equipment' => ['kettlebells'], 'motion' => 'carry']);

        $row = $this->saveGym('kb_carry', ['name' => 'Kb Carry', 'equipment' => ['kettlebells'], 'motion' => 'carry', 'logType' => 'weighted-carry-2-kb']);

        $this->assertNull($row->equipment);
        $this->assertNull($row->log_type_override);
        $this->assertSame('weighted-carry-2-kb', $row->log_type);
        $this->assertSame(['id' => 'kb_carry', 'aliases' => []], $this->records()->feedRecord($row));
    }

    #[Test]
    public function a_gym_diff_row_on_a_deleted_standard_resolves_on_its_own_fields(): void
    {
        $standard = $this->standard('kb_carry', ['equipment' => ['dumbbells'], 'motion' => 'carry', 'logType' => 'static-hold']);
        $row = $this->saveGym('kb_carry', ['name' => 'Kb Carry', 'equipment' => ['kettlebells'], 'motion' => 'carry']);
        $this->assertSame('static-hold', $row->log_type);

        $standard->delete();
        $row->update(['video' => 'https://example.test/carry']);

        $this->assertSame('kettlebell', $row->fresh()->log_type);
    }

    #[Test]
    public function the_family_guard_keeps_a_gym_rows_stored_log_type_when_it_has_lift_logs(): void
    {
        $row = $this->saveGym('gym_squat', ['name' => 'Squat', 'equipment' => ['barbell']]);
        $this->assertSame('barbell', $row->log_type);
        $this->logOn($row);
        Log::spy();

        $row = $this->saveGym('gym_squat', ['name' => 'Squat', 'equipment' => ['barbell'], 'motion' => 'isometric']);

        $this->assertSame('barbell', $row->log_type);
        $this->assertSame('barbell', $row->log_type_override);
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message): bool => str_contains($message, 'gym_squat') && str_contains($message, 'static-hold'),
        )->once();
    }

    #[Test]
    public function a_gym_row_without_lift_logs_takes_the_new_derivation(): void
    {
        $this->saveGym('gym_squat', ['name' => 'Squat', 'equipment' => ['barbell']]);

        $row = $this->saveGym('gym_squat', ['name' => 'Squat', 'equipment' => ['barbell'], 'motion' => 'isometric']);

        $this->assertSame('static-hold', $row->log_type);
        $this->assertNull($row->log_type_override);
    }

    #[Test]
    public function a_gym_row_with_no_stored_log_type_keeps_the_log_type_its_logs_fit(): void
    {
        $row = $this->saveGym('gym_db_press', ['name' => 'DB Press', 'equipment' => []]);
        Exercise::query()->whereKey($row->id)->update(['log_type' => null]);
        LiftLog::withoutEvents(function () use ($row): void {
            $this->logOn($row, 'dual-dumbbell', '2026-11-01 09:00:00');
            $this->logOn($row, 'dual-dumbbell', '2026-11-02 09:00:00');
            $this->logOn($row, 'bodyweight', '2026-11-03 09:00:00');
        });

        $row = $this->saveGym('gym_db_press', ['name' => 'DB Press', 'equipment' => [], 'video' => 'https://example.test/press']);

        $this->assertSame('dual-dumbbell', $row->log_type);
        $this->assertSame('dual-dumbbell', $row->log_type_override);
    }

    #[Test]
    public function on_a_tie_the_log_type_of_the_most_recent_log_wins(): void
    {
        $row = $this->saveGym('gym_db_press', ['name' => 'DB Press']);
        Exercise::query()->whereKey($row->id)->update(['log_type' => null]);
        LiftLog::withoutEvents(function () use ($row): void {
            $this->logOn($row, 'barbell', '2026-11-01 09:00:00');
            $this->logOn($row, 'dual-dumbbell', '2026-11-03 09:00:00');
            $this->logOn($row, 'barbell', '2026-11-02 09:00:00');
            $this->logOn($row, 'dual-dumbbell', '2026-11-04 09:00:00');
        });

        $row = $this->saveGym('gym_db_press', ['name' => 'DB Press', 'video' => 'https://example.test/press']);

        $this->assertSame('dual-dumbbell', $row->log_type_override);
    }

    #[Test]
    public function a_gym_row_with_no_stored_log_type_and_no_logs_takes_the_derivation(): void
    {
        $row = $this->saveGym('gym_db_press', ['name' => 'DB Press', 'equipment' => []]);
        Exercise::query()->whereKey($row->id)->update(['log_type' => null]);

        $row = $this->saveGym('gym_db_press', ['name' => 'DB Press', 'video' => 'https://example.test/press']);

        $this->assertSame('bodyweight', $row->log_type);
        $this->assertNull($row->log_type_override);
    }

    #[Test]
    public function a_weighted_log_on_a_gym_row_that_derives_bodyweight_leaves_the_row_unchanged(): void
    {
        $this->travelTo(now()->subDay());
        $row = $this->saveGym('gym_db_press', ['name' => 'DB Press', 'equipment' => []]);
        $this->travelBack();
        $this->assertSame('bodyweight', $row->log_type);
        $before = $row->fresh()->getAttributes();
        $feedRecord = $this->records()->feedRecord($row->fresh());
        Log::spy();

        $this->logOn($row, 'dual-dumbbell');

        $row->refresh();
        $this->assertSame('bodyweight', $row->log_type);
        $this->assertNull($row->log_type_override);
        $this->assertEquals($before, $row->getAttributes(), 'Nothing on the gym row, updated_at included, changes.');
        $this->assertSame($feedRecord, $this->records()->feedRecord($row));
        Log::shouldNotHaveReceived('warning');
    }

    #[Test]
    public function a_log_in_the_rows_own_family_changes_nothing(): void
    {
        $row = Exercise::create(['name' => 'My Push-Up', 'canonical_name' => 'my_push_up',
            'user_id' => User::factory()->create()->id, 'equipment' => []]);
        $this->assertSame('bodyweight', $row->log_type);

        $this->logOn($row, 'bodyweight');

        $row->refresh();
        $this->assertSame('bodyweight', $row->log_type);
        $this->assertNull($row->log_type_override);
    }

    #[Test]
    public function a_log_on_a_row_with_an_override_changes_nothing(): void
    {
        $row = Exercise::create(['name' => 'My Sled', 'canonical_name' => 'my_sled',
            'user_id' => User::factory()->create()->id, 'log_type' => 'sled']);
        $this->assertSame('sled', $row->log_type_override);

        $this->logOn($row, 'dual-dumbbell');

        $row->refresh();
        $this->assertSame('sled', $row->log_type);
        $this->assertSame('sled', $row->log_type_override);
    }

    #[Test]
    public function a_weighted_log_on_a_standard_row_is_only_reported(): void
    {
        $standard = $this->standard('db_press', ['equipment' => []]);
        $this->assertSame('bodyweight', $standard->log_type);
        $this->assertNull($standard->log_type_override);
        $version = ExerciseLibraryChange::currentVersion();
        $before = $standard->fresh()->getAttributes();
        Log::spy();

        $this->logOn($standard, 'dual-dumbbell');

        $this->assertSame($before, $standard->fresh()->getAttributes());
        $this->assertSame($version, ExerciseLibraryChange::currentVersion());
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message): bool => str_contains($message, 'db_press')
                && str_contains($message, 'bodyweight') && str_contains($message, 'dual-dumbbell'),
        )->once();
    }

    #[Test]
    public function a_weighted_log_on_an_athletes_row_makes_its_log_type_the_override(): void
    {
        $row = Exercise::create(['name' => 'My DB Press', 'canonical_name' => 'my_db_press',
            'user_id' => User::factory()->create()->id, 'equipment' => []]);
        $this->assertSame('bodyweight', $row->log_type);

        $this->logOn($row, 'dual-dumbbell');

        $row->refresh();
        $this->assertSame('dual-dumbbell', $row->log_type);
        $this->assertSame('dual-dumbbell', $row->log_type_override);
    }
}
