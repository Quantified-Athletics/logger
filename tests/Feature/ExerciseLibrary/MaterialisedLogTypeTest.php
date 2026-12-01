<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryExportService;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * #81 S3: `exercises.log_type` holds the resolved log type, materialised on every save: the override in
 * `log_type_override` when there is one, else the first log type rule that holds for the row. Library
 * ops write the override; a writer that sets `log_type` itself writes it as the override. A derivation
 * change that would move a row with lift logs into another PR family keeps the old log type as the
 * override, and the save reports it. A gym's row is resolved too (#83; `GymLogTypeResolutionTest`).
 */
class MaterialisedLogTypeTest extends TestCase
{
    use RefreshDatabase;

    private function ops(): ExerciseLibraryOpsService
    {
        return app(ExerciseLibraryOpsService::class);
    }

    /**
     * @param  list<array<string, mixed>>  $ops
     * @return array<string, mixed>
     */
    private function apply(array $ops): array
    {
        return $this->ops()->apply(['ops' => $ops], false, ExerciseLibraryChangeSource::Command);
    }

    private function standardRow(string $canonicalName): Exercise
    {
        return Exercise::query()->global()->where('canonical_name', $canonicalName)->sole();
    }

    /**
     * A standard row with no override, its log type derived from its equipment.
     *
     * @param  list<mixed>  $equipment
     */
    private function derivedStandard(string $canonicalName, array $equipment): Exercise
    {
        $this->apply([[
            'op' => 'add', 'id' => $canonicalName,
            'set' => ['name' => ucwords(str_replace('_', ' ', $canonicalName)), 'equipment' => $equipment],
            'reason' => 'new',
        ]]);

        return $this->standardRow($canonicalName);
    }

    private function logOn(Exercise $exercise): LiftLog
    {
        return LiftLog::create([
            'user_id' => User::factory()->create()->id,
            'exercise_id' => $exercise->id,
            'logged_at' => Carbon::parse('2026-11-01 09:00:00'),
        ]);
    }

    #[Test]
    public function a_prism_standard_add_without_a_log_type_gets_a_derived_one_and_no_override(): void
    {
        $editor = User::factory()->create();
        config(['exercise_library.editors' => [$editor->email]]);
        Sanctum::actingAs($editor, ['*']);

        $this->postJson('/api/sync/library/ops', [
            'source' => 'prism',
            'ops' => [[
                'op' => 'add', 'id' => 'double_kb_carry',
                'set' => ['name' => 'Double Kettlebell Carry', 'equipment' => ['kettlebells'], 'motion' => 'carry'],
                'reason' => 'new carry',
            ]],
        ])->assertOk()->assertJson(['applied' => 1]);

        $row = $this->standardRow('double_kb_carry');
        $this->assertSame('weighted-carry-2-kb', $row->log_type);
        $this->assertNull($row->log_type_override);

        $record = $this->getJson('/api/sync/library')->assertOk()->json('records.0');
        $this->assertNull($record['logType']);
    }

    #[Test]
    public function an_add_still_refuses_a_log_type_outside_the_registry(): void
    {
        $this->expectException(\App\ExerciseLibrary\ExerciseLibraryOpsRefusedException::class);

        $this->apply([['op' => 'add', 'id' => 'sled_push', 'set' => ['name' => 'Sled Push', 'logType' => 'sledge'], 'reason' => 'new']]);
    }

    #[Test]
    public function an_add_with_a_log_type_stores_it_as_the_override(): void
    {
        $this->apply([[
            'op' => 'add', 'id' => 'kb_carry',
            'set' => ['name' => 'KB Carry', 'logType' => 'weighted-carry', 'equipment' => ['kettlebells'], 'motion' => 'carry'],
            'reason' => 'new',
        ]]);

        $row = $this->standardRow('kb_carry');
        $this->assertSame('weighted-carry', $row->log_type);
        $this->assertSame('weighted-carry', $row->log_type_override);
    }

    #[Test]
    public function setting_equipment_on_a_row_without_an_override_derives_the_log_type_again(): void
    {
        $row = $this->derivedStandard('press', ['barbell']);
        $this->assertSame('barbell', $row->log_type);

        $report = $this->apply([['op' => 'update', 'id' => 'press', 'set' => ['equipment' => ['kettlebell']], 'reason' => 'kettlebell now']]);

        $row->refresh();
        $this->assertSame('kettlebell', $row->log_type);
        $this->assertNull($row->log_type_override);
        $this->assertSame(1, $report['updated']);
        $this->assertSame([], $report['log_types_kept']);

        $activity = Activity::query()->where('subject_id', $row->id)->where('description', 'kettlebell now')->sole();
        $this->assertSame('barbell', $activity->properties['old']['log_type']);
        $this->assertSame('kettlebell', $activity->properties['attributes']['log_type']);
    }

    #[Test]
    public function setting_equipment_on_a_row_with_an_override_changes_no_log_type(): void
    {
        Exercise::factory()->create(['canonical_name' => 'carry', 'name' => 'Carry', 'user_id' => null, 'log_type' => 'barbell']);

        $this->apply([['op' => 'update', 'id' => 'carry', 'set' => ['equipment' => ['kettlebells'], 'motion' => 'carry'], 'reason' => 'kettlebells']]);

        $row = $this->standardRow('carry');
        $this->assertSame('barbell', $row->log_type);
        $this->assertSame('barbell', $row->log_type_override);
    }

    #[Test]
    public function a_derivation_moving_a_row_with_logs_into_another_pr_family_keeps_the_old_log_type_as_the_override(): void
    {
        $row = $this->derivedStandard('pause_squat', ['barbell']);
        $this->logOn($row);

        $file = tempnam(sys_get_temp_dir(), 'ops').'.json';
        file_put_contents($file, json_encode(['ops' => [
            ['op' => 'update', 'id' => 'pause_squat', 'set' => ['motion' => 'isometric'], 'reason' => 'held at the bottom'],
        ]]));

        try {
            $this->artisan('exercise-library:apply', ['--ops' => $file])
                ->expectsOutputToContain('pause_squat keeps barbell')
                ->assertExitCode(0);
        } finally {
            @unlink($file);
        }

        $row->refresh();
        $this->assertSame('isometric', $row->motion);
        $this->assertSame('barbell', $row->log_type);
        $this->assertSame('barbell', $row->log_type_override);
    }

    #[Test]
    public function the_ops_report_names_each_log_type_the_guard_kept(): void
    {
        $row = $this->derivedStandard('pause_squat', ['barbell']);
        $this->logOn($row);

        $report = $this->apply([['op' => 'update', 'id' => 'pause_squat', 'set' => ['motion' => 'isometric'], 'reason' => 'held']]);

        $this->assertSame(
            [['id' => 'pause_squat', 'kept' => 'barbell', 'derived' => 'static-hold']],
            $report['log_types_kept'],
        );
    }

    #[Test]
    public function a_derivation_into_another_family_applies_on_a_row_without_logs(): void
    {
        $this->derivedStandard('pause_squat', ['barbell']);

        $report = $this->apply([['op' => 'update', 'id' => 'pause_squat', 'set' => ['motion' => 'isometric'], 'reason' => 'held']]);

        $row = $this->standardRow('pause_squat');
        $this->assertSame('static-hold', $row->log_type);
        $this->assertNull($row->log_type_override);
        $this->assertSame([], $report['log_types_kept']);
    }

    #[Test]
    public function a_derivation_within_the_same_family_applies_on_a_row_with_logs(): void
    {
        $row = $this->derivedStandard('press', ['barbell']);
        $this->logOn($row);

        $this->apply([['op' => 'update', 'id' => 'press', 'set' => ['equipment' => ['kettlebell']], 'reason' => 'kettlebell']]);

        $row->refresh();
        $this->assertSame('kettlebell', $row->log_type);
        $this->assertNull($row->log_type_override);
    }

    #[Test]
    public function an_override_written_in_the_save_crosses_a_family_on_a_row_with_logs(): void
    {
        $row = $this->derivedStandard('pause_squat', ['barbell']);
        $this->logOn($row);

        $report = $this->apply([['op' => 'update', 'id' => 'pause_squat', 'set' => ['logType' => 'static-hold'], 'reason' => 'a hold']]);

        $row->refresh();
        $this->assertSame('static-hold', $row->log_type);
        $this->assertSame('static-hold', $row->log_type_override);
        $this->assertSame([], $report['log_types_kept']);
    }

    #[Test]
    public function setting_log_type_to_null_clears_the_override_and_resolves_from_the_rules(): void
    {
        Exercise::factory()->create([
            'canonical_name' => 'carry', 'name' => 'Carry', 'user_id' => null, 'log_type' => 'barbell',
            'equipment' => ['kettlebells'], 'motion' => 'carry',
        ]);

        $this->apply([['op' => 'update', 'id' => 'carry', 'set' => ['logType' => null], 'reason' => 'let the rules decide']]);

        $row = $this->standardRow('carry');
        $this->assertNull($row->log_type_override);
        $this->assertSame('weighted-carry-2-kb', $row->log_type);
    }

    #[Test]
    public function a_derivation_change_outside_the_ops_is_guarded_and_logged(): void
    {
        $row = $this->derivedStandard('pause_squat', ['barbell']);
        $this->logOn($row);
        Log::spy();

        $row->update(['motion' => 'isometric']);

        $row->refresh();
        $this->assertSame('barbell', $row->log_type);
        $this->assertSame('barbell', $row->log_type_override);
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message): bool => str_contains($message, 'pause_squat') && str_contains($message, 'barbell') && str_contains($message, 'static-hold'),
        )->once();
    }

    #[Test]
    public function a_writer_setting_log_type_itself_writes_the_override(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::create([
            'name' => 'My Sled', 'user_id' => $user->id, 'log_type' => 'sled', 'equipment' => ['barbell'],
        ]);

        $this->assertSame('sled', $exercise->fresh()->log_type);
        $this->assertSame('sled', $exercise->fresh()->log_type_override);

        $exercise->update(['log_type' => 'timed-reps']);

        $this->assertSame('timed-reps', $exercise->fresh()->log_type);
        $this->assertSame('timed-reps', $exercise->fresh()->log_type_override);
    }

    #[Test]
    public function the_sync_exercise_create_writes_its_log_type_as_the_override(): void
    {
        $athlete = User::factory()->create();
        Sanctum::actingAs($athlete, ['*']);

        $this->postJson('/api/sync/exercises', ['title' => 'My Hold', 'canonical_name' => 'my_hold', 'log_type' => 'static-hold'])
            ->assertSuccessful();

        $row = Exercise::query()->where('user_id', $athlete->id)->where('canonical_name', 'my_hold')->sole();
        $this->assertSame('static-hold', $row->log_type);
        $this->assertSame('static-hold', $row->log_type_override);
    }

    #[Test]
    public function an_exercise_saved_with_no_log_type_and_no_record_fields_derives_bodyweight(): void
    {
        $exercise = Exercise::create(['name' => 'Bare Exercise']);

        $this->assertSame('bodyweight', $exercise->fresh()->log_type);
        $this->assertNull($exercise->fresh()->log_type_override);
    }

    #[Test]
    public function an_exercise_saved_with_record_fields_and_no_log_type_derives_from_them(): void
    {
        $exercise = Exercise::create(['name' => 'Suitcase Carry', 'equipment' => ['dumbbell'], 'motion' => 'carry']);

        $this->assertSame('weighted-carry-1-db', $exercise->fresh()->log_type);
        $this->assertNull($exercise->fresh()->log_type_override);
    }

    #[Test]
    public function a_gyms_row_keeps_its_log_type_in_the_override_and_is_resolved_too(): void
    {
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        $records = app(GymExerciseRecordService::class);

        $carry = $records->save('flagship', 'gym_carry', [
            'id' => 'gym_carry', 'name' => 'Gym Carry', 'equipment' => ['kettlebells'], 'motion' => 'carry',
        ], null, Carbon::now());

        $carry->refresh();
        $this->assertSame('weighted-carry-2-kb', $carry->log_type);
        $this->assertNull($carry->log_type_override);
        $this->assertArrayNotHasKey('logType', $records->feedRecord($carry));

        $sled = $records->save('flagship', 'gym_sled', ['id' => 'gym_sled', 'name' => 'Gym Sled', 'logType' => 'sled'], null, Carbon::now());

        $sled->refresh();
        $this->assertSame('sled', $sled->log_type_override);
        $this->assertSame('sled', $sled->log_type);
        $this->assertSame('sled', $records->feedRecord($sled)['logType']);
    }

    #[Test]
    public function changes_and_restore_send_an_athletes_resolved_log_type_when_there_is_no_override(): void
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::create(['name' => 'My Carry', 'user_id' => $athlete->id, 'equipment' => ['kettlebells'], 'motion' => 'carry']);
        $this->assertNull($exercise->fresh()->log_type_override);
        Sanctum::actingAs($athlete, ['*']);

        foreach (['/api/sync/changes', '/api/sync/restore'] as $endpoint) {
            $response = $this->getJson($endpoint)->assertOk();

            $this->assertStringContainsString('"logType":"weighted-carry-2-kb"', $response->getContent(), $endpoint);
        }
    }

    #[Test]
    public function the_export_sends_the_override_under_log_type_and_never_the_override_column(): void
    {
        $this->derivedStandard('goblet_squat', ['kettlebell']);
        $this->assertSame('kettlebell', $this->standardRow('goblet_squat')->log_type);

        $rows = app(ExerciseLibraryExportService::class)->standardExercises();

        $this->assertNull($rows[0]['log_type']);
        $this->assertArrayNotHasKey('log_type_override', $rows[0]);
        $this->assertNull(app(ExerciseLibraryExportService::class)->standardRecords()[0]['logType']);
    }
}
