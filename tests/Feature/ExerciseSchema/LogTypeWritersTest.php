<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Every writer stores a log_type and nothing writes exercise_type (#33 Step 3): the web UI form, the
 * sync endpoint (which ignores an `exercise_type`, #77, and since #128 S3 takes `log_type` as optional and
 * stores it as facts), the model itself, and the two migrations around the old column. The web form offers
 * an equipment choice in place of a log type (#128 S3). It is dropped (D1, #71), so a write to it fails with "no such
 * column"; the tests of those older migrations put it back first.
 */
class LogTypeWritersTest extends TestCase
{
    use RefreshDatabase;

    private const NULLABLE_MIGRATION = 'database/migrations/2026_11_27_230000_make_exercise_type_nullable_on_exercises_table.php';

    private const FILL_MIGRATION = 'database/migrations/2026_11_27_230100_fill_empty_log_types_on_exercises_table.php';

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
    public function a_sync_create_that_sends_only_exercise_type_ignores_it(): void
    {
        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Band Pull Apart',
            'canonical_name' => 'band_pull_apart',
            'exercise_type' => 'banded_resistance',
        ])->assertStatus(201);

        $exercise = Exercise::where('canonical_name', 'band_pull_apart')->firstOrFail();
        $this->assertSame('bodyweight-reps', $exercise->log_type);
    }

    #[Test]
    public function a_sync_client_that_sends_both_gets_the_log_type_its_equipment_gives(): void
    {
        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Goblet Squat',
            'canonical_name' => 'goblet_squat',
            'exercise_type' => 'banded_resistance',
            'log_type' => 'kettlebell',
            'equipment' => ['kettlebell'],
        ])->assertStatus(201);

        $exercise = Exercise::where('canonical_name', 'goblet_squat')->firstOrFail();
        $this->assertSame('kettlebell', $exercise->log_type);
    }

    #[Test]
    public function a_sync_create_without_log_type_resolves_by_the_rules(): void
    {
        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Mystery Lift',
            'canonical_name' => 'mystery_lift',
        ])->assertStatus(201);

        $exercise = Exercise::where('canonical_name', 'mystery_lift')->firstOrFail();
        $this->assertSame('bodyweight-reps', $exercise->log_type);
        $this->assertNull($exercise->log_type_override);
    }

    #[Test]
    public function a_sync_update_without_log_type_keeps_the_log_type(): void
    {
        $exercise = Exercise::factory()->create([
            'user_id' => $this->user->id,
            'canonical_name' => 'plank',
            'log_type' => 'static-hold',
        ]);

        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Plank',
            'canonical_name' => 'plank',
            'exercise_type' => 'static_hold',
        ])->assertOk();

        $this->assertSame('static-hold', $exercise->fresh()->log_type);
    }

    #[Test]
    public function the_sync_update_takes_the_clients_facts_and_drops_a_log_type_they_lead_away_from(): void
    {
        $exercise = Exercise::factory()->create([
            'user_id' => $this->user->id,
            'canonical_name' => 'row',
            'log_type' => 'barbell',
        ]);

        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Row',
            'canonical_name' => 'row',
            'exercise_type' => 'regular',
            'log_type' => 'dual-dumbbell',
        ])->assertOk();

        $this->assertSame('barbell', $exercise->fresh()->log_type, 'Its barbell leads elsewhere, so the log type alone is dropped (#132).');

        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Row',
            'canonical_name' => 'row',
            'equipment' => ['dumbbells'],
            'log_type' => 'dual-dumbbell',
        ])->assertOk();

        $this->assertSame('dual-dumbbell', $exercise->fresh()->log_type);
    }

    #[Test]
    public function the_ui_refuses_an_exercise_without_an_equipment_choice(): void
    {
        $this->actingAs($this->user)->post(route('exercises.store'), [
            'name' => 'No Type Lift',
        ])->assertSessionHasErrors('equipment_choice');

        $this->assertDatabaseMissing('exercises', ['name' => 'No Type Lift']);
    }

    #[Test]
    public function the_ui_refuses_an_equipment_choice_that_is_not_in_the_list(): void
    {
        $this->actingAs($this->user)->post(route('exercises.store'), [
            'name' => 'Odd Lift',
            'equipment_choice' => 'regular',
        ])->assertSessionHasErrors('equipment_choice');

        $this->assertDatabaseMissing('exercises', ['name' => 'Odd Lift']);
    }

    #[Test]
    public function the_ui_stores_the_chosen_equipment_and_no_exercise_type(): void
    {
        $this->actingAs($this->user)->post(route('exercises.store'), [
            'name' => 'Banded Dips',
            'equipment_choice' => 'band',
        ])->assertRedirect(route('exercises.index'));

        $exercise = Exercise::where('name', 'Banded Dips')->firstOrFail();
        $this->assertSame('banded', $exercise->log_type);
        $this->assertSame('banded_resistance', $exercise->strategyTypeName());
    }

    #[Test]
    public function the_ui_edit_stores_the_chosen_equipment(): void
    {
        $exercise = Exercise::factory()->create(['user_id' => $this->user->id, 'log_type' => null, 'equipment' => ['barbell']]);

        $this->actingAs($this->user)->put(route('exercises.update', $exercise), [
            'name' => $exercise->name,
            'equipment_choice' => 'machine',
        ])->assertRedirect(route('exercises.edit', $exercise));

        $this->assertSame('machine', $exercise->fresh()->log_type);
    }

    #[Test]
    public function the_ui_edit_refuses_to_remove_the_equipment_choice(): void
    {
        $exercise = Exercise::factory()->create(['user_id' => $this->user->id, 'log_type' => 'bodyweight']);

        $this->actingAs($this->user)->put(route('exercises.update', $exercise), [
            'name' => $exercise->name,
            'equipment_choice' => '',
        ])->assertSessionHasErrors('equipment_choice');

        $this->assertSame('bodyweight', $exercise->fresh()->log_type);
    }

    #[Test]
    public function the_form_offers_equipment_where_it_offered_exercise_types(): void
    {
        $response = $this->actingAs($this->user)->get(route('exercises.create'));

        $response->assertOk();
        $response->assertSee('name="equipment_choice"', false);
        $response->assertDontSee('name="exercise_type"', false);
        $response->assertSee('value="kettlebells"', false);
    }

    #[Test]
    public function an_exercise_saved_without_a_log_type_still_gets_one(): void
    {
        $exercise = Exercise::create(['name' => 'Bare Exercise']);

        $this->assertSame('bodyweight-reps', $exercise->fresh()->log_type);
    }

    #[Test]
    public function the_model_no_longer_accepts_exercise_type(): void
    {
        $exercise = new Exercise;

        $this->assertNotContains('exercise_type', $exercise->getFillable());
        $this->assertArrayNotHasKey('exercise_type', $exercise->getCasts());
        $this->assertNotContains('exercise_type', $exercise->getActivitylogOptions()->logAttributes);
    }

    #[Test]
    public function the_nullable_migration_rolls_back_by_filling_the_strategy_from_the_log_type(): void
    {
        $this->restoreTheDroppedExerciseTypeColumn();

        $id = DB::table('exercises')->insertGetId([
            'name' => 'Rolled Back Carry',
            'canonical_name' => 'rolled_back_carry',
            'log_type' => 'weighted-carry-2-kb',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $noLogTypeId = DB::table('exercises')->insertGetId([
            'name' => 'Rolled Back Unknown',
            'canonical_name' => 'rolled_back_unknown',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require base_path(self::NULLABLE_MIGRATION);
        $migration->down();

        $this->assertSame('load_output', DB::table('exercises')->where('id', $id)->value('exercise_type'));
        $this->assertSame('regular', DB::table('exercises')->where('id', $noLogTypeId)->value('exercise_type'));
    }

    #[Test]
    public function the_fill_migration_gives_every_exercise_a_log_type(): void
    {
        $this->restoreTheDroppedExerciseTypeColumn();

        $caloriesCardio = $this->exerciseWithoutLogType('Assault Bike', 'cardio');
        $distanceCardio = $this->exerciseWithoutLogType('Row Erg', 'cardio');
        $unloggedCardio = $this->exerciseWithoutLogType('Ski Erg', 'cardio');
        $regular = $this->exerciseWithoutLogType('Old Press', 'regular', $this->user->id);
        $nullLogType = $this->exerciseWithoutLogType('Old Curl', 'regular', $this->user->id, null);
        $untouched = Exercise::factory()->create(['log_type' => 'kettlebell']);

        $this->logSet($caloriesCardio, ['calories' => 20]);
        $this->logSet($caloriesCardio, ['calories' => 25]);
        $this->logSet($distanceCardio, ['distance' => 500, 'distance_unit' => 'm']);
        $deletedLogCardio = $this->exerciseWithoutLogType('Spin Bike', 'cardio');
        $this->logSet($deletedLogCardio, ['calories' => 30]);
        LiftLog::where('exercise_id', $deletedLogCardio)->firstOrFail()->delete();
        $this->logSet($deletedLogCardio, ['distance' => 800, 'distance_unit' => 'm']);
        $this->logSet($deletedLogCardio, ['calories' => 10]);
        LiftSet::where('calories', 10)->firstOrFail()->delete();
        $activitiesBefore = Activity::count();

        (require base_path(self::FILL_MIGRATION))->up();

        $this->assertSame('cardio-calories', $this->storedLogType($caloriesCardio));
        $this->assertSame('cardio-distance', $this->storedLogType($distanceCardio));
        $this->assertSame('cardio-distance', $this->storedLogType($unloggedCardio));
        $this->assertSame('cardio-distance', $this->storedLogType($deletedLogCardio));
        $this->assertSame('barbell', $this->storedLogType($regular));
        $this->assertSame('barbell', $this->storedLogType($nullLogType));
        $this->assertSame('kettlebell', $untouched->fresh()->log_type);
        $this->assertSame(0, DB::table('exercises')->whereNull('log_type')->orWhere('log_type', '')->count());
        $this->assertSame($activitiesBefore, Activity::count());
    }

    private function exerciseWithoutLogType(string $title, string $exerciseType, ?int $userId = null, ?string $logType = ''): int
    {
        return DB::table('exercises')->insertGetId([
            'name' => $title,
            'canonical_name' => str($title)->snake()->toString(),
            'exercise_type' => $exerciseType,
            'log_type' => $logType,
            'user_id' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function logSet(int $exerciseId, array $values): void
    {
        $liftLog = LiftLog::factory()->create(['exercise_id' => $exerciseId, 'user_id' => $this->user->id]);
        LiftSet::factory()->create(['lift_log_id' => $liftLog->id, 'weight' => 0, 'reps' => 0, ...$values]);
    }

    private function storedLogType(int $exerciseId): ?string
    {
        return DB::table('exercises')->where('id', $exerciseId)->value('log_type');
    }

    /**
     * Puts back the exercises.exercise_type column that D1 (#71) dropped, so a migration written
     * before the drop can be replayed against the schema it was written for.
     */
    /**
     * Put back, empty, the columns of these migrations' era: `exercise_type`, dropped by D1 (#71), and
     * `log_type`, dropped by #141 S6.
     */
    private function restoreTheDroppedExerciseTypeColumn(): void
    {
        Schema::table('exercises', function (Blueprint $table) {
            $table->string('exercise_type', 50)->nullable();
        });
        (require base_path('database/migrations/2026_12_02_220000_drop_log_type_from_exercises_table.php'))->down();
    }
}
