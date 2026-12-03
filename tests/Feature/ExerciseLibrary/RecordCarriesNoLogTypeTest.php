<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryExportService;
use App\ExerciseLibrary\ExerciseLibraryOpsRefusedException;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\ExerciseLibrary\RecordFields;
use App\Models\Exercise;
use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #132 S1 (M7d, Cue 3.0): the exercise record carries no `logType`. The rules derive the log type from
 * the facts, so `logType` is not a record field: the export, the library pull, the gym feed and the
 * change history carry none, and a library op, a gym form save or a Prism push that sends one is refused
 * with a message saying why. `exercises.log_type` keeps the resolved log type for the forms and the logs.
 */
class RecordCarriesNoLogTypeTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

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

    private function press(): Exercise
    {
        $this->apply([['op' => 'add', 'id' => 'press', 'set' => ['name' => 'Press', 'equipment' => ['barbell']], 'reason' => 'new']]);

        return $this->standardRow('press');
    }

    private function editor(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$user->email]]);

        return $user;
    }

    #[Test]
    public function log_type_is_not_a_record_field(): void
    {
        $this->assertArrayNotHasKey('logType', RecordFields::SETTABLE);
        $this->assertFalse(defined(RecordFields::class.'::RECORD_COLUMNS'));
        $this->assertNotContains('log_type', RecordFields::exportKeys());
        $this->assertNotContains('log_type_override', RecordFields::exportKeys());
    }

    #[Test]
    public function the_record_and_the_export_carry_no_log_type(): void
    {
        $press = $this->press();
        $this->assertSame('barbell', $press->log_type);

        $record = app(ExerciseLibraryExportService::class)->record($press);
        $this->assertArrayNotHasKey('logType', $record);
        $this->assertSame(['id', ...array_keys(RecordFields::SETTABLE)], array_keys($record));

        $this->assertSame(0, Artisan::call('exercise-library:export', ['--no-interaction' => true]));
        $rows = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('log_type', $rows[0]);
        $this->assertArrayNotHasKey('log_type_override', $rows[0]);
        $this->assertSame(['barbell'], $rows[0]['equipment']);
    }

    #[Test]
    public function the_library_pull_carries_no_log_type_and_keeps_its_other_fields(): void
    {
        $this->press();

        foreach (['/api/sync/library', '/api/sync/library?since=0'] as $url) {
            $record = collect($this->getJson($url)->assertOk()->json('records'))->keyBy('id')['press'];

            $this->assertArrayNotHasKey('logType', $record);
            $this->assertSame(['id', ...array_keys(RecordFields::SETTABLE)], array_keys($record));
            $this->assertSame('Press', $record['name']);
            $this->assertSame(['barbell'], $record['equipment']);
        }
    }

    #[Test]
    public function the_change_history_carries_no_log_type(): void
    {
        $this->press();

        $after = ExerciseLibraryChange::query()->sole()->after;

        $this->assertArrayNotHasKey('logType', $after);
        $this->assertSame('Press', $after['name']);
    }

    #[Test]
    public function the_gym_feed_carries_no_log_type(): void
    {
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        $records = app(GymExerciseRecordService::class);

        $row = $records->save('flagship', 'gym_press', ['id' => 'gym_press', 'name' => 'Gym Press', 'equipment' => ['barbell']], null, Carbon::now());

        $this->assertSame(['id' => 'gym_press', 'name' => 'Gym Press', 'aliases' => [], 'equipment' => ['barbell']], $records->feedRecord($row->refresh()));
        $this->assertSame('barbell', $row->log_type);
    }

    #[Test]
    public function an_op_that_sets_log_type_is_refused_with_a_clear_message(): void
    {
        try {
            $this->apply([['op' => 'add', 'id' => 'carry', 'set' => ['name' => 'Carry', 'logType' => 'weighted-carry'], 'reason' => 'new']]);
            $this->fail('An op that sets logType must be refused.');
        } catch (ExerciseLibraryOpsRefusedException $exception) {
            $this->assertCount(1, $exception->refusals);
            $this->assertStringContainsString('logType', $exception->refusals[0]);
            $this->assertStringContainsString('the rules derive the log type', $exception->refusals[0]);
        }

        $this->assertSame(0, Exercise::query()->global()->count());
    }

    #[Test]
    public function an_op_that_clears_log_type_is_refused_too(): void
    {
        $this->press();

        $this->expectException(ExerciseLibraryOpsRefusedException::class);
        $this->apply([['op' => 'update', 'id' => 'press', 'set' => ['logType' => null], 'reason' => 'clear']]);
    }

    #[Test]
    public function a_prism_push_whose_record_sends_log_type_is_refused(): void
    {
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'flagship'), ['*']);

        $response = $this->withHeaders(['X-Device-Id' => 'dev-1'])->postJson('/api/sync/prism/flagship/exercises', [
            'upserts' => [['exercise_id' => 'gym_carry', 'record' => ['id' => 'gym_carry', 'name' => 'Gym Carry', 'logType' => 'weighted-carry']]],
            'removals' => [],
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('logType is not a record field: the rules derive the log type', $response->getContent());
        $this->assertSame(0, Exercise::withTrashed()->where('gym_id', 'flagship')->count());
    }

    #[Test]
    public function a_gym_form_save_that_sends_a_log_type_is_refused(): void
    {
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        $row = app(GymExerciseRecordService::class)->save('flagship', 'gym_press', ['id' => 'gym_press', 'name' => 'Gym Press', 'equipment' => ['barbell']], null, Carbon::now());

        $this->actingAs($this->editor())
            ->put(route('exercises.update', $row), ['name' => 'Gym Press', 'equipment' => 'barbell', 'log_type' => 'static-hold'])
            ->assertSessionHasErrors(['log_type' => 'The log type is not set here: the rules derive the log type from the equipment, motion and kinds.']);

        $this->assertSame('barbell', $row->fresh()->log_type);
    }

    #[Test]
    public function a_standard_form_save_ignores_a_log_type_and_an_untouched_one_writes_no_history(): void
    {
        $press = $this->press();
        $version = ExerciseLibraryChange::currentVersion();
        $editor = $this->editor();

        foreach (['barbell', 'static-hold'] as $sentLogType) {
            $this->actingAs($editor)
                ->put(route('exercises.update', $press), ['name' => 'Press', 'log_type' => $sentLogType, 'reason' => 'nothing'])
                ->assertSessionHasNoErrors();

            $this->assertSame('barbell', $press->fresh()->log_type);
            $this->assertSame($version, ExerciseLibraryChange::currentVersion());
        }
    }

    #[Test]
    public function the_forms_still_show_logs_as(): void
    {
        $press = $this->press();
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        $gymRow = app(GymExerciseRecordService::class)->save('flagship', 'gym_press', ['id' => 'gym_press', 'name' => 'Gym Press', 'equipment' => ['barbell']], null, Carbon::now());
        $editor = $this->editor();

        $this->actingAs($editor)->get(route('exercises.edit', $press))->assertOk()->assertSee('Logs as: Barbell');
        $this->actingAs($editor)->get(route('exercises.edit', $gymRow))->assertOk()->assertSee('Logs as: Barbell');
    }
}
