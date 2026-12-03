<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PersonalRecord;
use App\Models\User;
use App\Services\PRRecalculationService;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #96 S2: every log is read through its exercise's resolved log type, on a gym exercise too. A log keeps
 * the `log_type` it was entered with as a record, and decides nothing: no page, form or PR reads it. A
 * synced log's sets are checked against the log type it was sent with, so no log is refused, and no page
 * crashes, because its type differs from its exercise's.
 */
class EveryLogReadsItsExerciseLogTypeTest extends TestCase
{
    use RefreshDatabase;

    private User $athlete;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        $this->athlete = User::factory()->create();
    }

    private function thinGymExercise(): Exercise
    {
        $exercise = Exercise::create([
            'name' => 'Copenhagen Plank',
            'canonical_name' => 'copenhagen_plank',
            'gym_id' => 'the-cove',
        ]);
        $this->assertSame('bodyweight', $exercise->fresh()->log_type, 'A thin gym row resolves bodyweight.');

        return $exercise;
    }

    #[Test]
    public function a_synced_hold_on_a_bodyweight_gym_exercise_is_stored_as_a_hold(): void
    {
        $gymExercise = $this->thinGymExercise();

        $log = $this->syncLog('Copenhagen Plank', 'copenhagen_plank', 'static-hold', [['duration' => 30]]);

        $this->assertSame($gymExercise->id, $log->exercise_id);
        $this->assertSame('static-hold', $log->log_type);
        $this->assertSame(30, $log->liftSets()->first()->time);
        $this->assertSame('bodyweight', $gymExercise->fresh()->log_type);
        $this->assertNull($gymExercise->fresh()->log_type_override);
    }

    #[Test]
    public function a_hold_log_on_a_gym_exercise_reads_the_exercises_log_type_lazily_and_eagerly(): void
    {
        $this->thinGymExercise();
        $log = $this->syncLog('Copenhagen Plank', 'copenhagen_plank', 'static-hold', [['duration' => 30]]);

        $this->assertSame('bodyweight', LiftLog::findOrFail($log->id)->exercise->log_type);
        $this->assertSame('bodyweight', LiftLog::with('exercise')->findOrFail($log->id)->exercise->log_type);
        $this->assertSame('bodyweight', $log->fresh()->load('exercise')->exercise->log_type);
    }

    #[Test]
    public function the_pages_of_a_hold_on_a_bodyweight_gym_exercise_render_and_read_the_exercises_type(): void
    {
        $gymExercise = $this->thinGymExercise();
        $log = $this->syncLog('Copenhagen Plank', 'copenhagen_plank', 'static-hold', [['duration' => 30]]);

        $this->openPage(route('mobile-entry.lifts', ['date' => $log->logged_at->toDateString()]))
            ->assertSee('Copenhagen Plank')
            ->assertSee('30s');
        $this->openPage(route('exercises.show-logs', $gymExercise))
            ->assertSee('Copenhagen Plank')
            ->assertSee('30s')
            ->assertDontSee('30s hold');

        $editFields = $this->formFields($this->openPage(route('lift-logs.edit', $log)), false);
        $this->assertArrayNotHasKey('time', $editFields, 'The edit form follows the bodyweight exercise, not the hold.');
        $this->assertArrayHasKey('reps', $editFields);

        $logNowFields = $this->formFields($this->openPage(route('lift-logs.create', ['exercise_id' => $gymExercise->id])), true);
        $this->assertArrayNotHasKey('time', $logNowFields, 'Log Now follows the bodyweight exercise, not the hold.');
        $this->assertArrayHasKey('reps', $logNowFields);
    }

    #[Test]
    public function log_again_on_a_gym_exercise_stores_the_exercises_log_type(): void
    {
        $gymExercise = $this->thinGymExercise();
        $this->syncLog('Copenhagen Plank', 'copenhagen_plank', 'static-hold', [['duration' => 30]]);

        $this->actingAs($this->athlete)
            ->post(route('lift-logs.store'), [
                'exercise_id' => $gymExercise->id,
                'reps' => 12,
                'rounds' => 2,
                'date' => now()->toDateString(),
                'logged_at' => '10:00',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $newLog = LiftLog::query()->where('user_id', $this->athlete->id)->latest('id')->firstOrFail();
        $this->assertSame($gymExercise->id, $newLog->exercise_id);
        $this->assertSame('bodyweight', $newLog->log_type);
        $this->assertSame([12, 12], $newLog->liftSets()->pluck('reps')->all());
    }

    #[Test]
    public function editing_a_gym_log_keeps_its_stored_log_type(): void
    {
        $this->thinGymExercise();
        $log = $this->syncLog('Copenhagen Plank', 'copenhagen_plank', 'static-hold', [['duration' => 30]]);

        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $log), [
                'exercise_id' => $log->exercise_id,
                'reps' => 10,
                'rounds' => 1,
                'date' => $log->logged_at->format('Y-m-d'),
                'logged_at' => '10:00',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('static-hold', $log->fresh()->log_type);
        $this->assertSame([10], $log->liftSets()->pluck('reps')->all());
    }

    #[Test]
    public function pr_recalculation_on_a_gym_exercise_whose_oldest_log_is_banded_rebuilds_in_the_exercises_family(): void
    {
        $gymExercise = Exercise::factory()->create([
            'name' => 'Pull Apart',
            'canonical_name' => 'pull_apart',
            'gym_id' => 'the-cove',
            'log_type' => 'barbell',
        ]);
        $this->assertSame('barbell', $gymExercise->fresh()->log_type);

        $this->logOn($gymExercise, 'banded', '2026-11-01 09:00:00', ['band_color' => 'red', 'reps' => 10, 'weight' => 0]);
        $this->logOn($gymExercise, 'barbell', '2026-11-02 09:00:00', ['weight' => 100, 'reps' => 5]);
        $this->logOn($gymExercise, 'barbell', '2026-11-03 09:00:00', ['weight' => 110, 'reps' => 5]);

        app(PRRecalculationService::class)->recalculateAllPRsForExercise($this->athlete->id, $gymExercise->id);

        $prTypes = PersonalRecord::query()->where('exercise_id', $gymExercise->id)->pluck('pr_type')->unique()->all();
        $this->assertContains('one_rm', $prTypes, 'The barbell family is rebuilt, though the oldest log is banded.');
    }

    #[Test]
    public function a_synced_log_that_fits_its_sent_type_but_not_a_standard_exercises_is_stored(): void
    {
        $standard = Exercise::factory()->create([
            'name' => 'Sled Push',
            'canonical_name' => 'sled_push',
            'user_id' => null,
            'gym_id' => null,
            'log_type' => 'sled',
        ]);
        $this->assertSame('sled', $standard->fresh()->log_type);

        $log = $this->syncLog('Sled Push', 'sled_push', 'barbell', [['weight' => 100, 'reps' => 5]]);

        $this->assertSame($standard->id, $log->exercise_id);
        $this->assertSame('barbell', $log->log_type);
        $this->assertSame(5, $log->liftSets()->first()->reps);
        $this->assertSame('sled', $standard->fresh()->log_type);
    }

    #[Test]
    public function a_synced_log_that_fits_its_sent_type_but_not_a_gym_exercises_is_stored(): void
    {
        $gymExercise = Exercise::factory()->create([
            'name' => 'Cove Sled',
            'canonical_name' => 'cove_sled',
            'gym_id' => 'the-cove',
            'log_type' => 'sled',
        ]);

        $log = $this->syncLog('Cove Sled', 'cove_sled', 'barbell', [['weight' => 100, 'reps' => 5]]);

        $this->assertSame($gymExercise->id, $log->exercise_id);
        $this->assertSame('barbell', $log->log_type);
    }

    #[Test]
    public function a_synced_log_whose_sets_fit_neither_type_is_still_refused(): void
    {
        Exercise::factory()->create([
            'name' => 'Sled Push',
            'canonical_name' => 'sled_push',
            'user_id' => null,
            'gym_id' => null,
            'log_type' => 'sled',
        ]);

        $this->sync('Sled Push', 'sled_push', 'timed-reps', [['weight' => 100]])->assertUnprocessable();
    }

    #[Test]
    public function a_rest_log_renders_on_the_history_pages_and_log_now(): void
    {
        $own = Exercise::factory()->create(['user_id' => $this->athlete->id, 'name' => 'Rest', 'log_type' => 'none']);
        $log = $this->logOn($own, 'none', now()->subDay()->setTime(9, 0)->toDateTimeString(), ['weight' => 0]);

        $this->openPage(route('mobile-entry.lifts', ['date' => $log->logged_at->toDateString()]));
        $this->openPage(route('exercises.show-logs', $own));
        $this->openPage(route('lift-logs.index'));
        $this->openPage(route('lift-logs.create', ['exercise_id' => $own->id]));
    }

    #[Test]
    public function a_rest_log_on_a_barbell_exercise_renders_on_the_history_pages_and_log_now(): void
    {
        $own = Exercise::factory()->create(['user_id' => $this->athlete->id, 'name' => 'Own Row', 'log_type' => 'barbell']);
        $log = $this->logOn($own, 'none', now()->subDay()->setTime(9, 0)->toDateTimeString(), ['weight' => 0]);

        $this->openPage(route('mobile-entry.lifts', ['date' => $log->logged_at->toDateString()]));
        $this->openPage(route('exercises.show-logs', $own));
        $this->openPage(route('lift-logs.index'));
        $this->openPage(route('lift-logs.create', ['exercise_id' => $own->id]));
    }

    #[Test]
    public function a_banded_set_on_a_lift_shows_its_band_color(): void
    {
        $own = Exercise::factory()->create(['user_id' => $this->athlete->id, 'log_type' => 'barbell']);
        $log = $this->logOn($own, 'banded', '2026-11-01 09:00:00', ['band_color' => 'red', 'reps' => 10, 'weight' => 0]);

        $summary = $own->fresh()->getTypeStrategy()->formatMobileSummaryDisplay($log->fresh());

        $this->assertSame('Red band · 10 reps', $summary['weight']);
        $this->assertSame('1 set', $summary['repsSets']);
    }

    #[Test]
    public function a_weighted_set_on_a_banded_exercise_shows_its_weight(): void
    {
        $own = Exercise::factory()->create(['user_id' => $this->athlete->id, 'log_type' => 'banded']);
        $log = $this->logOn($own, 'barbell', '2026-11-01 09:00:00', ['weight' => 100, 'reps' => 5]);

        $summary = $own->fresh()->getTypeStrategy()->formatMobileSummaryDisplay($log->fresh());

        $this->assertSame('100 lbs · 5 reps', $summary['weight']);
    }

    #[Test]
    public function a_cardio_exercises_table_cell_goes_by_its_type_and_the_sets_fields_not_the_logs_type(): void
    {
        $calories = Exercise::factory()->create(['user_id' => $this->athlete->id, 'log_type' => 'cardio-calories']);
        $distanceLog = $this->logOn($calories, 'cardio-distance', '2026-11-01 09:00:00', ['weight' => 0, 'distance' => 1000, 'distance_unit' => 'm']);
        $distance = Exercise::factory()->create(['user_id' => $this->athlete->id, 'log_type' => 'cardio-distance']);
        $caloriesLog = $this->logOn($distance, 'cardio-distance', '2026-11-02 09:00:00', ['weight' => 0, 'calories' => 15]);

        $this->assertSame(
            '1,000m × 1 round',
            $calories->fresh()->getTypeStrategy()->formatTableCellDisplay($distanceLog->fresh())['primary']
        );
        $this->assertSame(
            '15 cal × 1 round',
            $distance->fresh()->getTypeStrategy()->formatTableCellDisplay($caloriesLog->fresh())['primary']
        );
    }

    private function openPage(string $url): TestResponse
    {
        return $this->actingAs($this->athlete)->get($url)
            ->assertOk()
            ->assertDontSee('Unable to load the logging form');
    }

    /**
     * The numeric fields of the page's logging form, keyed by name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function formFields(TestResponse $response, bool $inTabs): array
    {
        $components = collect($response->viewData('data')['components']);

        if ($inTabs) {
            $components = $components->pluck('data.tabs')->filter()->flatten(1)->pluck('components')->flatten(1);
        }

        $form = $components->firstWhere('type', 'form');
        $this->assertNotNull($form, 'The page has a logging form.');

        return collect($form['data']['numericFields'])->keyBy('name')->all();
    }

    /**
     * @param  array<string, mixed>  $set
     */
    private function logOn(Exercise $exercise, string $logType, string $loggedAt, array $set): LiftLog
    {
        $log = LiftLog::create([
            'user_id' => $this->athlete->id,
            'exercise_id' => $exercise->id,
            'log_type' => $logType,
            'logged_at' => Carbon::parse($loggedAt),
        ]);
        LiftSet::create(['lift_log_id' => $log->id, 'unit' => 'lbs', ...$set]);

        return $log;
    }

    /**
     * @param  list<array<string, mixed>>  $sets
     */
    private function sync(string $name, string $canonicalName, string $logType, array $sets): TestResponse
    {
        $this->app['auth']->forgetGuards();

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$this->athlete->createToken('test-device')->plainTextToken,
            'X-Device-Id' => 'device-96',
        ])->postJson('/api/sync/logs', [
            'exercise_name' => $name,
            'canonical_name' => $canonicalName,
            'date' => now()->subDay()->toDateString(),
            'log_type' => $logType,
            'weight_unit' => 'lbs',
            'sets' => $sets,
        ]);

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $response;
    }

    /**
     * @param  list<array<string, mixed>>  $sets
     */
    private function syncLog(string $name, string $canonicalName, string $logType, array $sets): LiftLog
    {
        return LiftLog::findOrFail($this->sync($name, $canonicalName, $logType, $sets)->assertOk()->json('log_id'));
    }
}
