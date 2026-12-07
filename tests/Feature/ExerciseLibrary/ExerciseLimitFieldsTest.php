<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\RecordFields;
use App\Models\Exercise;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use App\Sync\Models\Gym;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #160 S1: the record carries the four limit fields of Cue 4.0 (`docs/cue.md` §15.2): `weeklyLimit` and
 * `programLimit` (1–99), `minWeeksBetween` (0–99) and `suggestable`, under their snake_case columns. An op
 * or the standard edit form sets them; the export and the pull carry them. The four limit fields of Cue
 * 3.0 are no longer record fields: an op that sets one is refused as an unknown field.
 */
class ExerciseLimitFieldsTest extends TestCase
{
    use GrantsPrismAccess, RefreshDatabase;

    private function standard(): Exercise
    {
        return Exercise::factory()->create([
            'canonical_name' => 'back_squat',
            'name' => 'Back Squat',
            'log_type' => 'barbell',
            'user_id' => null,
        ]);
    }

    private function editor(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$user->email]]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $set
     */
    private function postUpdate(array $set): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->editor(), ['*']);

        return $this->postJson('/api/sync/library/ops', [
            'source' => 'prism',
            'ops' => [['op' => 'update', 'id' => 'back_squat', 'set' => $set, 'reason' => 'limits']],
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function export(): array
    {
        $this->assertSame(0, Artisan::call('exercise-library:export', ['--no-interaction' => true]));

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function the_record_fields_are_the_cue_4_limits_in_the_records_order(): void
    {
        $fields = array_keys(RecordFields::SETTABLE);

        $categoryAt = array_search('category', $fields, true);
        $this->assertSame(
            ['weeklyLimit', 'programLimit', 'minWeeksBetween', 'suggestable', 'video'],
            array_slice($fields, $categoryAt + 1, 5),
        );
        $this->assertSame('weekly_limit', RecordFields::SETTABLE['weeklyLimit']['column']);
        $this->assertSame('program_limit', RecordFields::SETTABLE['programLimit']['column']);
        $this->assertSame('min_weeks_between', RecordFields::SETTABLE['minWeeksBetween']['column']);
        $this->assertSame('suggestable', RecordFields::SETTABLE['suggestable']['column']);

        foreach (['maxPerWeek', 'repeatCooldown', 'suggestionCount', 'suggestionPeriod'] as $old) {
            $this->assertArrayNotHasKey($old, RecordFields::SETTABLE);
        }
    }

    #[Test]
    public function an_op_setting_each_limit_field_is_applied_exported_and_pulled(): void
    {
        $exercise = $this->standard();

        $this->postUpdate([
            'weeklyLimit' => 2,
            'programLimit' => 99,
            'minWeeksBetween' => 0,
            'suggestable' => false,
        ])->assertOk();

        $exercise->refresh();
        $this->assertSame(2, $exercise->weekly_limit);
        $this->assertSame(99, $exercise->program_limit);
        $this->assertSame(0, $exercise->min_weeks_between);
        $this->assertFalse($exercise->suggestable);

        $row = collect($this->export())->firstWhere('canonical_name', 'back_squat');
        $this->assertSame(2, $row['weekly_limit']);
        $this->assertSame(99, $row['program_limit']);
        $this->assertSame(0, $row['min_weeks_between']);
        $this->assertFalse($row['suggestable']);
        foreach (['max_per_week', 'repeat_cooldown', 'suggestion_count', 'suggestion_period'] as $old) {
            $this->assertArrayNotHasKey($old, $row);
        }

        $record = $this->getJson('/api/sync/library')->assertOk()->json('records.0');
        $this->assertSame('back_squat', $record['id']);
        $this->assertSame(2, $record['weeklyLimit']);
        $this->assertSame(99, $record['programLimit']);
        $this->assertSame(0, $record['minWeeksBetween']);
        $this->assertFalse($record['suggestable']);
        foreach (['maxPerWeek', 'repeatCooldown', 'suggestionCount', 'suggestionPeriod'] as $old) {
            $this->assertArrayNotHasKey($old, $record);
        }
    }

    #[Test]
    public function an_unset_limit_field_is_absent_from_the_record(): void
    {
        $this->standard();

        $record = $this->getJson('/api/sync/library')->assertOk()->json('records.0');

        foreach (['weeklyLimit', 'programLimit', 'minWeeksBetween', 'suggestable'] as $field) {
            $this->assertArrayHasKey($field, $record);
            $this->assertNull($record[$field]);
        }
    }

    #[Test]
    public function null_removes_a_limit_field(): void
    {
        $exercise = $this->standard();
        $exercise->forceFill(['weekly_limit' => 3, 'suggestable' => false])->save();

        $this->postUpdate(['weeklyLimit' => null, 'suggestable' => null])->assertOk();

        $exercise->refresh();
        $this->assertNull($exercise->weekly_limit);
        $this->assertNull($exercise->suggestable);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function outOfRange(): array
    {
        return [
            'weeklyLimit 0' => [['weeklyLimit' => 0]],
            'weeklyLimit 100' => [['weeklyLimit' => 100]],
            'weeklyLimit as text' => [['weeklyLimit' => '2']],
            'weeklyLimit a fraction' => [['weeklyLimit' => 1.5]],
            'programLimit 0' => [['programLimit' => 0]],
            'programLimit 100' => [['programLimit' => 100]],
            'minWeeksBetween -1' => [['minWeeksBetween' => -1]],
            'minWeeksBetween 100' => [['minWeeksBetween' => 100]],
            'suggestable as text' => [['suggestable' => 'no']],
            'suggestable as a number' => [['suggestable' => 0]],
        ];
    }

    /**
     * @param  array<string, mixed>  $set
     */
    #[Test]
    #[DataProvider('outOfRange')]
    public function an_op_with_a_value_out_of_range_is_refused(array $set): void
    {
        $exercise = $this->standard();

        $this->postUpdate($set)->assertUnprocessable();

        $exercise->refresh();
        $this->assertNull($exercise->weekly_limit);
        $this->assertNull($exercise->program_limit);
        $this->assertNull($exercise->min_weeks_between);
        $this->assertNull($exercise->suggestable);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function oldFields(): array
    {
        return [
            'maxPerWeek' => ['maxPerWeek', 2],
            'repeatCooldown' => ['repeatCooldown', 1],
            'suggestionCount' => ['suggestionCount', 1],
            'suggestionPeriod' => ['suggestionPeriod', 'week'],
        ];
    }

    #[Test]
    #[DataProvider('oldFields')]
    public function an_op_setting_an_old_limit_field_is_refused_as_unknown(string $field, mixed $value): void
    {
        $this->standard();

        $response = $this->postUpdate([$field => $value]);

        $response->assertUnprocessable();
        $this->assertStringContainsString("{$field} is not a field an op can set", $response->json('refused.0.reason'));
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function the_edit_form_shows_the_limit_fields_with_their_values(): void
    {
        $exercise = $this->standard();
        $exercise->forceFill(['weekly_limit' => 2, 'program_limit' => 6, 'min_weeks_between' => 1, 'suggestable' => false])->save();

        $response = $this->actingAs($this->editor())->get(route('exercises.edit', $exercise))->assertOk();

        foreach (['weekly_limit', 'program_limit', 'min_weeks_between', 'suggestable'] as $input) {
            $response->assertSee('name="'.$input.'"', false);
        }
        foreach (['max_per_week', 'repeat_cooldown', 'suggestion_count', 'suggestion_period'] as $old) {
            $response->assertDontSee('name="'.$old.'"', false);
        }
        $response->assertSee('value="6"', false);
        $response->assertSee('value="false"', false);
    }

    #[Test]
    public function the_edit_form_saves_the_limit_fields(): void
    {
        $exercise = $this->standard();

        $this->actingAs($this->editor())->put(route('exercises.update', $exercise), [
            'name' => 'Back Squat',
            'weekly_limit' => '2',
            'program_limit' => '8',
            'min_weeks_between' => '0',
            'suggestable' => 'false',
            'reason' => 'limits',
        ])->assertSessionHasNoErrors();

        $exercise->refresh();
        $this->assertSame(2, $exercise->weekly_limit);
        $this->assertSame(8, $exercise->program_limit);
        $this->assertSame(0, $exercise->min_weeks_between);
        $this->assertFalse($exercise->suggestable);

        $row = ExerciseLibraryChange::query()->sole();
        $this->assertSame(2, $row->after['weeklyLimit']);
        $this->assertFalse($row->after['suggestable']);
    }

    #[Test]
    public function the_edit_form_refuses_a_limit_out_of_range(): void
    {
        $exercise = $this->standard();

        $this->actingAs($this->editor())->put(route('exercises.update', $exercise), [
            'name' => 'Back Squat',
            'weekly_limit' => '100',
            'reason' => 'too many',
        ])->assertSessionHasErrors('library');

        $this->assertStringContainsString('weeklyLimit', session('errors')->first('library'));
        $this->assertNull($exercise->fresh()->weekly_limit);
        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }

    /**
     * An un-updated Prism still sends the Cue 3.0 limit fields in a gym record. They are dropped, not
     * refused, so its queue never jams; the rest of the record is saved.
     */
    #[Test]
    public function a_gym_push_drops_the_old_limit_fields_and_keeps_the_new_ones(): void
    {
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'the-cove'), ['*']);

        $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])->postJson('/api/sync/prism/the-cove/exercises', [
            'upserts' => [[
                'exercise_id' => 'cove_carry',
                'record' => [
                    'id' => 'cove_carry',
                    'name' => 'Cove Carry',
                    'maxPerWeek' => 3,
                    'repeatCooldown' => 1,
                    'suggestionCount' => 0,
                    'suggestionPeriod' => 'week',
                    'weeklyLimit' => 2,
                ],
            ]],
            'removals' => [],
        ])->assertOk();

        $row = Exercise::query()->where('gym_id', 'the-cove')->sole();
        $this->assertSame('Cove Carry', $row->name);
        $this->assertSame(2, $row->weekly_limit);
        foreach (['max_per_week', 'repeat_cooldown', 'suggestion_count', 'suggestion_period'] as $old) {
            $this->assertArrayNotHasKey($old, $row->getAttributes());
        }
    }

    #[Test]
    public function a_gym_push_still_refuses_a_key_that_was_never_a_field(): void
    {
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'the-cove'), ['*']);

        $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])->postJson('/api/sync/prism/the-cove/exercises', [
            'upserts' => [['exercise_id' => 'cove_carry', 'record' => ['id' => 'cove_carry', 'name' => 'Cove Carry', 'maxPerMonth' => 3]]],
            'removals' => [],
        ])->assertUnprocessable();
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function unfitGymLimits(): array
    {
        return [
            'weekly limit 0' => ['weeklyLimit', 0],
            'weekly limit 500' => ['weeklyLimit', 500],
            'program limit 100' => ['programLimit', 100],
            'weeks between -1' => ['minWeeksBetween', -1],
            'weekly limit as text' => ['weeklyLimit', 'twice'],
            'suggestable as text' => ['suggestable', 'no'],
        ];
    }

    /**
     * The limit columns are small unsigned integers, so MySQL fails the write of a value SQLite would keep.
     */
    #[Test]
    #[DataProvider('unfitGymLimits')]
    public function a_gym_push_with_a_limit_that_does_not_fit_is_refused(string $field, mixed $value): void
    {
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'the-cove'), ['*']);

        $this->withHeaders(['X-Device-Id' => 'dev-uuid-1'])->postJson('/api/sync/prism/the-cove/exercises', [
            'upserts' => [['exercise_id' => 'cove_carry', 'record' => ['id' => 'cove_carry', 'name' => 'Cove Carry', $field => $value]]],
            'removals' => [],
        ])->assertUnprocessable()->assertSee($field);

        $this->assertSame(0, Exercise::query()->where('gym_id', 'the-cove')->count());
    }

    /**
     * The 2026-11-28 data migrations replay these files through the ops service, which refuses the Cue
     * 3.0 limit fields, so the files carry their values as Cue 4.0 limits (#160, decision 5).
     */
    #[Test]
    public function the_historical_ops_files_set_no_old_limit_field(): void
    {
        foreach (['2026-12-canonical.json', '2026-12-library-all.json'] as $file) {
            $document = json_decode((string) file_get_contents(database_path("data/exercise-library/{$file}")), true, flags: JSON_THROW_ON_ERROR);

            foreach ($document['ops'] as $op) {
                foreach (['maxPerWeek', 'repeatCooldown', 'suggestionCount', 'suggestionPeriod'] as $old) {
                    $this->assertArrayNotHasKey($old, $op['set'] ?? [], "{$file}: {$op['id']} still sets {$old}.");
                }
            }
        }
    }
}
