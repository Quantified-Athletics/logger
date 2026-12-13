<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\LogTypeRules;
use App\Models\Exercise;
use App\Models\User;
use App\Services\ExerciseTypes\LogTypeTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Creating an exercise writes facts, never a log type (#128 S3, M7b). The sync API takes `equipment`,
 * `motion` and `kinds`, and ignores a `log_type` an older client still sends (#154): the rules decide. The web forms offer an equipment
 * choice instead of a log type select. The materialiser alone writes `log_type`.
 */
class CreatingAnExerciseWritesFactsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** @var array<string, string> */
    private array $syncHeaders;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $token = $this->user->createToken('device-a')->plainTextToken;
        $this->syncHeaders = ['Authorization' => 'Bearer '.$token, 'X-Device-Id' => 'device-a'];
    }

    #[Test]
    public function a_sync_create_with_barbell_equipment_stores_it_and_no_override(): void
    {
        $response = $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Back Squat',
            'canonical_name' => 'back_squat',
            'equipment' => ['barbell'],
            'show_in_feed' => true,
        ]);

        $response->assertStatus(201);
        $this->assertSame(['status', 'exercise_id', 'canonical_name'], array_keys($response->json()));

        $exercise = Exercise::where('canonical_name', 'back_squat')->firstOrFail();
        $this->assertSame(['barbell'], $exercise->equipment);
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('barbell', $exercise->log_type);
    }

    #[Test]
    public function a_sync_create_with_facts_resolves_from_them(): void
    {
        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Double KB Farmer Carry',
            'canonical_name' => 'double_kb_farmer_carry',
            'equipment' => ['kettlebells'],
            'motion' => 'carry',
        ])->assertStatus(201);

        $exercise = Exercise::where('canonical_name', 'double_kb_farmer_carry')->firstOrFail();
        $this->assertSame(['kettlebells'], $exercise->equipment);
        $this->assertSame('carry', $exercise->motion);
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('weighted-carry-2-kb', $exercise->log_type);
    }

    #[Test]
    public function a_sync_create_with_kinds_resolves_from_them(): void
    {
        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Trail Run',
            'canonical_name' => 'trail_run',
            'equipment' => ['open-space'],
            'kinds' => ['cardio'],
        ])->assertStatus(201);

        $exercise = Exercise::where('canonical_name', 'trail_run')->firstOrFail();
        $this->assertSame(['cardio'], $exercise->kinds);
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('cardio-distance', $exercise->log_type);
    }

    #[Test]
    public function a_sync_create_with_no_log_type_and_no_facts_resolves_by_the_rules(): void
    {
        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Air Squat',
            'canonical_name' => 'air_squat',
        ])->assertStatus(201);

        $exercise = Exercise::where('canonical_name', 'air_squat')->firstOrFail();
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('bodyweight-reps', $exercise->log_type);
    }

    #[Test]
    public function a_sync_create_ignores_any_log_type_it_is_sent(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $emptyRecordLogType = (new LogTypeRules)->resolve([]);

        foreach (LogTypeTable::logTypes() as $logType) {
            $canonicalName = 'lift_'.str_replace('-', '_', $logType);

            $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
                'title' => 'Lift '.$logType,
                'canonical_name' => $canonicalName,
                'log_type' => $logType,
            ])->assertStatus(201);

            $exercise = Exercise::where('canonical_name', $canonicalName)->firstOrFail();
            $this->assertNull($exercise->equipment, $logType);
            $this->assertNull($exercise->motion, $logType);
            $this->assertNull($exercise->kinds, $logType);
            $this->assertSame($emptyRecordLogType, $exercise->log_type, $logType);
        }
    }

    #[Test]
    public function a_sync_create_with_a_log_type_that_has_no_facts_drops_it_and_the_rules_decide(): void
    {
        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Bear Complex',
            'canonical_name' => 'bear_complex',
            'log_type' => 'barbell-complex',
        ])->assertStatus(201);

        $exercise = Exercise::where('canonical_name', 'bear_complex')->firstOrFail();
        $this->assertSame('bodyweight-reps', $exercise->log_type, 'No facts reach barbell-complex without members (#132).');
    }

    #[Test]
    public function a_sync_update_with_a_log_type_leaves_the_facts_as_they_were(): void
    {
        $exercise = Exercise::factory()->create([
            'user_id' => $this->user->id,
            'canonical_name' => 'pull_apart',
            'log_type' => null,
            'equipment' => ['bench'],
        ]);

        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Pull Apart',
            'canonical_name' => 'pull_apart',
            'log_type' => 'banded',
        ])->assertOk();

        $exercise->refresh();
        $this->assertSame(['bench'], $exercise->equipment);
        $this->assertNull($exercise->log_type_override);
        $this->assertSame((new LogTypeRules)->resolve(['equipment' => ['bench']]), $exercise->log_type);
    }

    #[Test]
    public function a_sync_update_whose_facts_cannot_reach_the_log_type_drops_it(): void
    {
        $exercise = Exercise::factory()->create([
            'user_id' => $this->user->id,
            'canonical_name' => 'suitcase_walk',
            'log_type' => null,
            'motion' => 'carry',
        ]);

        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Suitcase Walk',
            'canonical_name' => 'suitcase_walk',
            'log_type' => 'barbell',
        ])->assertOk();

        $exercise->refresh();
        $this->assertNull($exercise->equipment);
        $this->assertSame('weighted-carry', $exercise->log_type);
    }

    #[Test]
    public function sent_facts_win_over_a_log_type_they_disagree_with(): void
    {
        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Farmer Carry',
            'canonical_name' => 'farmer_carry',
            'equipment' => ['kettlebells'],
            'motion' => 'carry',
            'log_type' => 'barbell',
        ])->assertStatus(201);

        $exercise = Exercise::where('canonical_name', 'farmer_carry')->firstOrFail();
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('weighted-carry-2-kb', $exercise->log_type);
    }

    #[Test]
    public function the_sync_api_refuses_facts_of_the_wrong_shape(): void
    {
        foreach ([
            ['equipment' => 'barbell'],
            ['equipment' => ['Bar Bell']],
            ['motion' => ['carry']],
            ['motion' => 'Carry!'],
            ['kinds' => 'cardio'],
            ['kinds' => [['cardio']]],
        ] as $index => $facts) {
            $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
                'title' => 'Odd '.$index,
                'canonical_name' => 'odd_'.$index,
                'log_type' => 'barbell',
                ...$facts,
            ])->assertStatus(422);

            $this->assertDatabaseMissing('exercises', ['canonical_name' => 'odd_'.$index]);
        }
    }

    #[Test]
    public function a_log_sync_that_creates_an_exercise_stores_no_facts(): void
    {
        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/logs', [
            'exercise_name' => 'Wall Sit',
            'canonical_name' => 'wall_sit',
            'date' => '2026-11-30',
            'log_type' => 'static-hold',
            'weight_unit' => 'lbs',
            'sets' => [['duration' => 60]],
        ])->assertOk();

        $exercise = Exercise::where('canonical_name', 'wall_sit')->firstOrFail();
        $this->assertNull($exercise->motion);
        $this->assertNull($exercise->log_type_override);
        $this->assertSame((new LogTypeRules)->resolve([]), $exercise->log_type, 'Decision 5 (#154): no facts until POST /exercises.');
    }

    /**
     * @return array<string, array{string, list<string>|null, string}>
     */
    public static function equipmentChoices(): array
    {
        return [
            'barbell' => ['barbell', ['barbell'], 'barbell'],
            'dumbbells' => ['dumbbells', ['dumbbells'], 'dual-dumbbell'],
            'dumbbell' => ['dumbbell', ['dumbbell'], 'single-dumbbell'],
            'kettlebell' => ['kettlebell', ['kettlebell'], 'kettlebell'],
            'kettlebells' => ['kettlebells', ['kettlebells'], 'kettlebell'],
            'bodyweight' => ['bodyweight', null, 'bodyweight-reps'],
            'machine' => ['machine', ['machine'], 'machine'],
            'band' => ['band', ['band'], 'banded'],
        ];
    }

    /**
     * @param  list<string>|null  $equipment
     */
    #[Test]
    #[DataProvider('equipmentChoices')]
    public function the_web_create_form_stores_the_equipment_choice_as_facts(string $choice, ?array $equipment, string $logType): void
    {
        $this->actingAs($this->user)->post(route('exercises.store'), [
            'name' => 'Choice '.$choice,
            'equipment_choice' => $choice,
        ])->assertRedirect(route('exercises.index'));

        $exercise = Exercise::where('name', 'Choice '.$choice)->firstOrFail();
        $this->assertSame($equipment, $exercise->equipment);
        $this->assertNull($exercise->log_type_override);
        $this->assertSame($logType, $exercise->log_type);
    }

    #[Test]
    public function the_web_create_form_requires_a_known_equipment_choice(): void
    {
        $this->actingAs($this->user)->post(route('exercises.store'), [
            'name' => 'No Choice',
        ])->assertSessionHasErrors('equipment_choice');

        $this->actingAs($this->user)->post(route('exercises.store'), [
            'name' => 'Odd Choice',
            'equipment_choice' => 'sled-push',
        ])->assertSessionHasErrors('equipment_choice');

        $this->assertDatabaseMissing('exercises', ['name' => 'No Choice']);
        $this->assertDatabaseMissing('exercises', ['name' => 'Odd Choice']);
    }

    #[Test]
    public function the_web_create_form_ignores_a_log_type(): void
    {
        $this->actingAs($this->user)->post(route('exercises.store'), [
            'name' => 'Old Form Row',
            'equipment_choice' => 'barbell',
            'log_type' => 'cardio',
        ])->assertRedirect(route('exercises.index'));

        $exercise = Exercise::where('name', 'Old Form Row')->firstOrFail();
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('barbell', $exercise->log_type);
    }

    #[Test]
    public function the_web_edit_form_swaps_the_implement_and_keeps_other_equipment(): void
    {
        $exercise = Exercise::factory()->create([
            'user_id' => $this->user->id,
            'log_type' => null,
            'equipment' => ['bench', 'barbell'],
        ]);

        $this->actingAs($this->user)->put(route('exercises.update', $exercise), [
            'name' => $exercise->name,
            'equipment_choice' => 'dumbbells',
        ])->assertRedirect(route('exercises.edit', $exercise));

        $exercise->refresh();
        $this->assertSame(['bench', 'dumbbells'], $exercise->equipment);
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('dual-dumbbell', $exercise->log_type);
    }

    #[Test]
    public function the_web_edit_form_does_not_write_a_log_type_it_is_sent(): void
    {
        $exercise = Exercise::factory()->create([
            'user_id' => $this->user->id,
            'log_type' => null,
            'equipment' => ['barbell'],
        ]);

        $this->actingAs($this->user)->put(route('exercises.update', $exercise), [
            'name' => 'Renamed Lift',
            'log_type' => 'cardio-calories',
        ])->assertRedirect(route('exercises.edit', $exercise));

        $exercise->refresh();
        $this->assertSame('Renamed Lift', $exercise->name);
        $this->assertSame(['barbell'], $exercise->equipment);
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('barbell', $exercise->log_type);
    }

    #[Test]
    public function the_web_forms_offer_an_equipment_choice_and_no_log_type_select(): void
    {
        $create = $this->actingAs($this->user)->get(route('exercises.create'));
        $create->assertOk();
        $create->assertSee('name="equipment_choice"', false);
        $create->assertDontSee('name="log_type"', false);
        $create->assertSee('Dumbbell (1)');
        $create->assertSee('Kettlebells');

        $exercise = Exercise::factory()->create([
            'user_id' => $this->user->id,
            'log_type' => null,
            'equipment' => ['bench', 'kettlebell'],
        ]);

        $edit = $this->actingAs($this->user)->get(route('exercises.edit', $exercise));
        $edit->assertOk();
        $edit->assertSee('name="equipment_choice"', false);
        $edit->assertDontSee('name="log_type"', false);
        $edit->assertSee('value="kettlebell" selected', false);
    }

    #[Test]
    public function the_mobile_create_path_stores_barbell_as_facts(): void
    {
        $this->actingAs($this->user)
            ->post(route('mobile-entry.create-exercise'), ['exercise_name' => 'Mobile Lift'])
            ->assertRedirect();

        $exercise = Exercise::where('name', 'Mobile Lift')->firstOrFail();
        $this->assertSame(['barbell'], $exercise->equipment);
        $this->assertNull($exercise->log_type_override);
        $this->assertSame('barbell', $exercise->log_type);
    }
}
