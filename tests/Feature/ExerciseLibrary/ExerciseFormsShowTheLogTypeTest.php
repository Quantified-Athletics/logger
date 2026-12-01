<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Logger's web forms show the log type and edit the facts (#128 S4, M7b). The standard, gym and own
 * exercise forms show the resolved log type as a read-only "Logs as" line; editing equipment, motion or
 * kinds changes it on save. A request that still sends `log_type` writes no override. An existing
 * override can still be cleared, until M7d removes the column.
 */
class ExerciseFormsShowTheLogTypeTest extends TestCase
{
    use RefreshDatabase;

    private function editor(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$user->email]]);

        return $user;
    }

    private function standard(array $attributes = []): Exercise
    {
        return Exercise::factory()->create([
            'canonical_name' => 'back_squat',
            'name' => 'Back Squat',
            'user_id' => null,
            'log_type' => null,
            'equipment' => ['barbell'],
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function gymRecord(string $exerciseId, array $record): Exercise
    {
        Gym::firstOrCreate(['id' => 'flagship'], ['name' => 'Flagship']);
        $service = app(GymExerciseRecordService::class);

        return $service->save('flagship', $exerciseId, ['id' => $exerciseId, ...$record], $service->standardRecordsFor([$exerciseId])[$exerciseId] ?? null, Carbon::now());
    }

    /**
     * Every input name the page's form holds.
     *
     * @return list<string>
     */
    private function inputNames(User $user, Exercise $exercise): array
    {
        $components = $this->actingAs($user)->get(route('exercises.edit', $exercise))->assertOk()->viewData('data')['components'];
        $form = collect($components)->firstWhere('type', 'form')['data'];
        $fields = $form['numericFields'] ?? [];
        foreach ($form['sections'] ?? [] as $section) {
            $fields = [...$fields, ...$section['fields']];
        }

        return array_values(array_filter(array_map(fn (array $field): ?string => $field['name'] ?? null, $fields)));
    }

    #[Test]
    public function the_standard_form_shows_the_log_type_read_only(): void
    {
        $exercise = $this->standard();
        $editor = $this->editor();

        $this->actingAs($editor)->get(route('exercises.edit', $exercise))->assertSee('Logs as: Barbell');
        $names = $this->inputNames($editor, $exercise);
        $this->assertNotContains('log_type', $names);
        $this->assertContains('equipment', $names);
        $this->assertContains('motion', $names);
        $this->assertContains('kinds', $names);
        $this->assertNotContains('clear_log_type_override', $names, 'A row with no override has nothing to clear.');
    }

    #[Test]
    public function a_standard_save_that_sends_a_log_type_writes_no_override(): void
    {
        $exercise = $this->standard();

        $this->actingAs($this->editor())->put(route('exercises.update', $exercise), [
            'name' => 'Back Squat',
            'log_type' => 'kettlebell',
            'reason' => 'old form',
        ])->assertSessionHasNoErrors();

        $exercise->refresh();
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('barbell', $exercise->log_type);
    }

    #[Test]
    public function a_standard_save_that_changes_the_facts_changes_the_log_type(): void
    {
        $exercise = $this->standard();
        $editor = $this->editor();

        $this->actingAs($editor)->put(route('exercises.update', $exercise), [
            'name' => 'Back Squat',
            'equipment' => 'kettlebells',
            'motion' => 'carry',
            'reason' => 'it is a carry',
        ])->assertSessionHasNoErrors();

        $exercise->refresh();
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('weighted-carry-2-kb', $exercise->log_type);
        $this->actingAs($editor)->get(route('exercises.edit', $exercise))->assertSee('Logs as: '.config('log_types.labels.weighted-carry-2-kb'));
    }

    #[Test]
    public function a_standard_override_can_still_be_cleared(): void
    {
        $exercise = $this->standard(['log_type_override' => 'machine']);
        $editor = $this->editor();
        $this->assertSame('machine', $exercise->fresh()->log_type);

        $this->actingAs($editor)->get(route('exercises.edit', $exercise))->assertSee('Logs as: Machine');
        $this->assertContains('clear_log_type_override', $this->inputNames($editor, $exercise));

        $this->actingAs($editor)->put(route('exercises.update', $exercise), [
            'name' => 'Back Squat',
            'clear_log_type_override' => '1',
            'reason' => 'retire the override',
        ])->assertSessionHasNoErrors();

        $exercise->refresh();
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('barbell', $exercise->log_type);
    }

    #[Test]
    public function a_standard_save_without_the_clear_box_keeps_the_override(): void
    {
        $exercise = $this->standard(['log_type_override' => 'machine']);

        $this->actingAs($this->editor())->put(route('exercises.update', $exercise), [
            'name' => 'Back Squat',
            'log_type' => 'barbell',
            'description' => 'kept',
            'reason' => 'description only',
        ])->assertSessionHasNoErrors();

        $this->assertSame('machine', $exercise->fresh()->log_type_override);
    }

    #[Test]
    public function the_gym_form_shows_the_log_type_read_only(): void
    {
        $this->standard();
        $row = $this->gymRecord('back_squat', ['name' => 'Back Squat', 'equipment' => ['dumbbells']]);
        $editor = $this->editor();

        $this->actingAs($editor)->get(route('exercises.edit', $row))->assertSee('Logs as: Two Dumbbells');
        $names = $this->inputNames($editor, $row);
        $this->assertNotContains('log_type', $names);
        $this->assertNotContains('use_standard_log_type', $names);
        $this->assertNotContains('clear_log_type_override', $names);
        $this->assertContains('equipment', $names);
    }

    #[Test]
    public function a_gym_save_that_sends_a_log_type_writes_no_override(): void
    {
        $row = $this->gymRecord('sandbag_shoulder', ['name' => 'Sandbag Shoulder', 'equipment' => ['barbell']]);

        $this->actingAs($this->editor())->put(route('exercises.update', $row), [
            'name' => 'Sandbag Shoulder',
            'equipment' => 'barbell',
            'log_type' => 'kettlebell',
        ])->assertSessionHasNoErrors();

        $row->refresh();
        $this->assertNull($row->log_type_override);
        $this->assertSame('barbell', $row->log_type);
    }

    #[Test]
    public function a_gym_save_that_changes_the_facts_changes_the_log_type(): void
    {
        $row = $this->gymRecord('sandbag_shoulder', ['name' => 'Sandbag Shoulder', 'equipment' => ['barbell']]);

        $this->actingAs($this->editor())->put(route('exercises.update', $row), [
            'name' => 'Sandbag Shoulder',
            'equipment' => 'band',
        ])->assertSessionHasNoErrors();

        $row->refresh();
        $this->assertNull($row->log_type_override);
        $this->assertSame('banded', $row->log_type);
    }

    #[Test]
    public function a_gym_override_can_still_be_cleared_and_is_kept_otherwise(): void
    {
        $row = $this->gymRecord('sandbag_shoulder', ['name' => 'Sandbag Shoulder', 'equipment' => ['barbell'], 'logType' => 'machine']);
        $editor = $this->editor();
        $this->assertSame('machine', $row->fresh()->log_type);

        $this->actingAs($editor)->get(route('exercises.edit', $row))->assertSee('Logs as: Machine');
        $this->assertContains('clear_log_type_override', $this->inputNames($editor, $row));

        $this->actingAs($editor)->put(route('exercises.update', $row), [
            'name' => 'Sandbag Shoulder',
            'equipment' => 'barbell',
        ])->assertSessionHasNoErrors();
        $this->assertSame('machine', $row->fresh()->log_type_override, 'A save without the box keeps the override.');

        $this->actingAs($editor)->put(route('exercises.update', $row), [
            'name' => 'Sandbag Shoulder',
            'equipment' => 'barbell',
            'clear_log_type_override' => '1',
        ])->assertSessionHasNoErrors();

        $row->refresh();
        $this->assertNull($row->log_type_override);
        $this->assertSame('barbell', $row->log_type);
    }

    #[Test]
    public function the_own_form_shows_the_log_type_read_only_and_the_equipment_changes_it(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => $user->id, 'name' => 'My Lift', 'log_type' => null, 'equipment' => ['barbell']]);

        $this->actingAs($user)->get(route('exercises.edit', $exercise))->assertSee('Logs as: Barbell');
        $names = $this->inputNames($user, $exercise);
        $this->assertNotContains('log_type', $names);
        $this->assertContains('equipment_choice', $names);
        $this->assertNotContains('clear_log_type_override', $names);

        $this->actingAs($user)->put(route('exercises.update', $exercise), [
            'name' => 'My Lift',
            'equipment_choice' => 'band',
            'log_type' => 'machine',
        ])->assertSessionHasNoErrors();

        $exercise->refresh();
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('banded', $exercise->log_type);
        $this->actingAs($user)->get(route('exercises.edit', $exercise))->assertSee('Logs as: '.config('log_types.labels.banded'));
    }

    #[Test]
    public function an_own_override_can_still_be_cleared_and_is_kept_otherwise(): void
    {
        $user = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => $user->id, 'name' => 'My Lift', 'log_type' => null, 'equipment' => ['barbell'], 'log_type_override' => 'barbell-complex']);

        $this->actingAs($user)->get(route('exercises.edit', $exercise))->assertSee('Logs as: Barbell Complex');
        $this->assertContains('clear_log_type_override', $this->inputNames($user, $exercise));

        $this->actingAs($user)->put(route('exercises.update', $exercise), ['name' => 'My Lift'])->assertSessionHasNoErrors();
        $this->assertSame('barbell-complex', $exercise->fresh()->log_type_override);

        $this->actingAs($user)->put(route('exercises.update', $exercise), [
            'name' => 'My Lift',
            'clear_log_type_override' => '1',
        ])->assertSessionHasNoErrors();

        $exercise->refresh();
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('barbell', $exercise->log_type);
    }

    #[Test]
    public function the_create_form_has_no_log_type_line(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('exercises.create'))->assertOk()->assertDontSee('Logs as:')->assertDontSee('name="log_type"', false);
    }
}
