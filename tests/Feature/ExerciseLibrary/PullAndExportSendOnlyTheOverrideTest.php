<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #88 S2: the library pull and `exercise-library:export` send `logType` only as the override, null for
 * a row without one, while `log_type` keeps the resolved value. The readers inside Logger that compare
 * or display the record (the standard edit form and its save, the gym comparison against the standard)
 * keep reading the resolved value, so an untouched save adds no override.
 */
class PullAndExportSendOnlyTheOverrideTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<array<string, mixed>>  $ops
     */
    private function apply(array $ops): void
    {
        app(ExerciseLibraryOpsService::class)->apply(['ops' => $ops], false, ExerciseLibraryChangeSource::Command);
    }

    private function standardRow(string $canonicalName): Exercise
    {
        return Exercise::query()->global()->where('canonical_name', $canonicalName)->sole();
    }

    /**
     * One standard row with no override (`press`, derived `barbell`) and one with (`carry`, `weighted-carry`).
     */
    private function derivedAndOverridden(): void
    {
        $this->apply([
            ['op' => 'add', 'id' => 'press', 'set' => ['name' => 'Press', 'equipment' => ['barbell']], 'reason' => 'new'],
            [
                'op' => 'add', 'id' => 'carry',
                'set' => ['name' => 'Carry', 'logType' => 'weighted-carry', 'equipment' => ['kettlebells'], 'motion' => 'carry'],
                'reason' => 'new',
            ],
        ]);
    }

    private function assertResolvedInTheDatabase(): void
    {
        $this->assertSame('barbell', $this->standardRow('press')->log_type);
        $this->assertNull($this->standardRow('press')->log_type_override);
        $this->assertSame('weighted-carry', $this->standardRow('carry')->log_type);
        $this->assertSame('weighted-carry', $this->standardRow('carry')->log_type_override);
    }

    private function editor(): User
    {
        $user = User::factory()->create();
        config(['exercise_library.editors' => [$user->email]]);

        return $user;
    }

    #[Test]
    public function the_pull_sends_the_override_or_null(): void
    {
        $this->derivedAndOverridden();
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $records = collect($this->getJson('/api/sync/library')->assertOk()->json('records'))->keyBy('id');

        $this->assertArrayHasKey('logType', $records['press']);
        $this->assertNull($records['press']['logType']);
        $this->assertSame('weighted-carry', $records['carry']['logType']);
        $this->assertResolvedInTheDatabase();
    }

    #[Test]
    public function a_pull_since_a_version_sends_the_override_or_null(): void
    {
        $this->derivedAndOverridden();
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $records = collect($this->getJson('/api/sync/library?since=0')->assertOk()->json('records'))->keyBy('id');

        $this->assertNull($records['press']['logType']);
        $this->assertSame('weighted-carry', $records['carry']['logType']);
    }

    #[Test]
    public function the_export_command_sends_the_override_or_null_under_log_type(): void
    {
        $this->derivedAndOverridden();

        $this->assertSame(0, Artisan::call('exercise-library:export', ['--no-interaction' => true]));
        $rows = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR))->keyBy('canonical_name');

        $this->assertArrayHasKey('log_type', $rows['press']);
        $this->assertArrayNotHasKey('log_type_override', $rows['press']);
        $this->assertNull($rows['press']['log_type']);
        $this->assertSame('weighted-carry', $rows['carry']['log_type']);
        $this->assertResolvedInTheDatabase();
    }

    #[Test]
    public function the_standard_edit_form_selects_the_resolved_log_type(): void
    {
        $this->derivedAndOverridden();

        $this->actingAs($this->editor())
            ->get(route('exercises.edit', $this->standardRow('press')))
            ->assertOk()
            ->assertSee('<option value="barbell" selected>', false);
    }

    #[Test]
    public function an_untouched_standard_form_save_adds_no_override_and_no_history(): void
    {
        $this->derivedAndOverridden();
        $version = ExerciseLibraryChange::currentVersion();
        $press = $this->standardRow('press');

        $this->actingAs($this->editor())
            ->put(route('exercises.update', $press), ['name' => 'Press', 'log_type' => 'barbell', 'reason' => 'nothing'])
            ->assertSessionHasNoErrors();

        $this->assertNull($press->fresh()->log_type_override);
        $this->assertSame('barbell', $press->fresh()->log_type);
        $this->assertSame($version, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function a_standard_form_save_that_changes_the_log_type_adds_the_override(): void
    {
        $this->derivedAndOverridden();
        $press = $this->standardRow('press');

        $this->actingAs($this->editor())
            ->put(route('exercises.update', $press), ['name' => 'Press', 'log_type' => 'static-hold', 'reason' => 'held'])
            ->assertSessionHasNoErrors();

        $this->assertSame('static-hold', $press->fresh()->log_type_override);
        $this->assertSame('static-hold', $press->fresh()->log_type);
        $row = ExerciseLibraryChange::query()->latest('id')->first();
        $this->assertNull($row->before['logType']);
        $this->assertSame('static-hold', $row->after['logType']);
    }

    #[Test]
    public function the_gym_comparison_reads_the_standards_resolved_log_type(): void
    {
        $this->derivedAndOverridden();
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        $records = app(GymExerciseRecordService::class);

        $standardRecord = $records->standardRecordsFor(['press'])['press'];
        $this->assertSame('barbell', $standardRecord['logType']);

        $row = $records->save('flagship', 'press', [...$standardRecord, 'logType' => 'barbell'], $standardRecord, Carbon::now())->refresh();

        $this->assertNull($row->log_type_override);
        $this->assertSame(['id' => 'press', 'aliases' => []], $records->feedRecord($row));
    }
}
