<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLogTypes;
use App\Models\Exercise;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #141 S1: an exercise's log type is worked out from its record when it is read (`Exercise::logType()`,
 * `ExerciseLogTypes`), never read from a stored copy. A gym row resolves on its layered record: its own
 * fields over those of the live standard row on its `canonical_name`.
 */
class ComputedLogTypeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function row(array $attributes): Exercise
    {
        $exercise = new Exercise;
        $exercise->forceFill(['name' => ucwords(str_replace('_', ' ', $attributes['canonical_name'])), ...$attributes]);
        $exercise->save();

        return $exercise;
    }

    /**
     * Put a stale value in the stored column, as a rules update would leave it, without any model event.
     * #141 S6 drops the column, so it is first put back, empty, as rolling that drop back leaves it.
     */
    private function staleColumn(Exercise $exercise, string $logType): void
    {
        (require base_path('database/migrations/2026_12_02_220000_drop_log_type_from_exercises_table.php'))->down();
        DB::table('exercises')->where('id', $exercise->id)->update(['log_type' => $logType]);
    }

    #[Test]
    public function a_standard_row_gives_the_rules_answer_on_its_record(): void
    {
        $standard = $this->row(['canonical_name' => 'goblet_squat', 'equipment' => ['kettlebell']]);
        $this->staleColumn($standard, 'barbell');

        $this->assertSame('kettlebell', Exercise::query()->findOrFail($standard->id)->log_type);
    }

    #[Test]
    public function a_gym_row_resolves_on_its_layered_record_while_a_live_standard_row_is_under_it(): void
    {
        $this->row(['canonical_name' => 'bench_press', 'equipment' => ['dumbbells']]);
        $gymRow = $this->row(['canonical_name' => 'bench_press', 'gym_id' => 'flagship', 'equipment' => []]);
        $this->staleColumn($gymRow, 'bodyweight');

        $read = Exercise::query()->findOrFail($gymRow->id);

        $this->assertSame('dual-dumbbell', $read->log_type);
        $this->assertSame('dual-dumbbell', app(ExerciseLogTypes::class)->for($read));
    }

    #[Test]
    public function a_gym_row_with_its_own_equipment_keeps_it_over_the_standard_row(): void
    {
        $this->row(['canonical_name' => 'row', 'equipment' => ['dumbbells']]);
        $gymRow = $this->row(['canonical_name' => 'row', 'gym_id' => 'flagship', 'equipment' => ['machine']]);

        $this->assertSame('machine', Exercise::query()->findOrFail($gymRow->id)->log_type);
    }

    #[Test]
    public function a_gym_only_row_resolves_on_its_own_record(): void
    {
        $gymOnly = $this->row(['canonical_name' => 'sled_drag', 'gym_id' => 'flagship', 'equipment' => ['sled-push']]);
        $this->staleColumn($gymOnly, 'barbell');

        $this->assertSame('sled', Exercise::query()->findOrFail($gymOnly->id)->log_type);
    }

    #[Test]
    public function an_athletes_own_row_resolves_on_its_own_record(): void
    {
        $user = User::factory()->create();
        $own = $this->row(['canonical_name' => 'my_carry', 'user_id' => $user->id, 'equipment' => ['kettlebell'], 'motion' => 'carry']);
        $this->staleColumn($own, 'barbell');

        $this->assertSame('weighted-carry-1-kb', Exercise::query()->findOrFail($own->id)->log_type);
    }

    #[Test]
    public function a_row_with_no_facts_still_has_a_log_type(): void
    {
        $bare = $this->row(['canonical_name' => 'air_squat']);
        $this->staleColumn($bare, 'barbell');

        $this->assertSame('bodyweight-reps', Exercise::query()->findOrFail($bare->id)->log_type);
        $this->assertSame('bodyweight-reps', (new Exercise)->log_type);
    }

    #[Test]
    public function a_gym_row_follows_its_standard_rows_equipment_change_on_the_next_read(): void
    {
        $standard = $this->row(['canonical_name' => 'curl', 'equipment' => ['dumbbell']]);
        $gymRow = Exercise::query()->findOrFail($this->row(['canonical_name' => 'curl', 'gym_id' => 'flagship', 'equipment' => []])->id);
        $this->assertSame('single-dumbbell', $gymRow->log_type);

        $standard->update(['equipment' => ['barbell']]);

        $this->assertSame('barbell', $gymRow->log_type);
        $this->assertSame('barbell', Exercise::query()->findOrFail($gymRow->id)->log_type);
    }

    #[Test]
    public function a_save_clears_the_exercises_remembered_log_type(): void
    {
        $own = $this->row(['canonical_name' => 'press', 'user_id' => User::factory()->create()->id, 'equipment' => ['barbell']]);
        $this->assertSame('barbell', app(ExerciseLogTypes::class)->for($own));

        $own->update(['equipment' => ['kettlebell']]);

        $this->assertSame('kettlebell', app(ExerciseLogTypes::class)->for($own));
        $this->assertSame('kettlebell', Exercise::query()->findOrFail($own->id)->log_type);
    }

    #[Test]
    public function an_unsaved_change_to_the_facts_is_read_as_it_stands(): void
    {
        $own = $this->row(['canonical_name' => 'swing', 'user_id' => User::factory()->create()->id, 'equipment' => ['kettlebell']]);
        $this->assertSame('kettlebell', $own->log_type);

        $own->equipment = ['dumbbell'];

        $this->assertSame('single-dumbbell', $own->log_type);
    }

    #[Test]
    public function for_many_over_fifty_gym_rows_reads_their_standard_rows_in_one_query(): void
    {
        $ids = [];
        for ($i = 0; $i < 50; $i++) {
            $this->row(['canonical_name' => "lift_{$i}", 'equipment' => ['kettlebell']]);
            $ids[] = $this->row(['canonical_name' => "lift_{$i}", 'gym_id' => 'flagship', 'equipment' => []])->id;
        }
        $gymRows = Exercise::query()->whereIn('id', $ids)->get();
        app()->forgetScopedInstances();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $logTypes = app(ExerciseLogTypes::class)->forMany($gymRows);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(1, $queries);
        $this->assertCount(50, $logTypes);
        $this->assertSame(['kettlebell'], array_values(array_unique($logTypes)));
        $this->assertEqualsCanonicalizing($ids, array_keys($logTypes));
    }

    #[Test]
    public function reading_the_log_type_of_every_gym_row_in_a_list_runs_one_query(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->row(['canonical_name' => "move_{$i}", 'equipment' => ['machine']]);
            $this->row(['canonical_name' => "move_{$i}", 'gym_id' => 'flagship', 'equipment' => []]);
        }
        app()->forgetScopedInstances();
        $gymRows = Exercise::query()->whereNotNull('gym_id')->get();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $logTypes = $gymRows->map(fn (Exercise $gymRow): string => $gymRow->log_type)->unique()->values()->all();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(['machine'], $logTypes);
        $this->assertSame(1, $queries);
    }

    #[Test]
    public function the_model_neither_casts_nor_logs_a_stored_log_type(): void
    {
        $exercise = new Exercise;

        $this->assertArrayNotHasKey('log_type', $exercise->getCasts());
        $this->assertNotContains('log_type', $exercise->getActivitylogOptions()->logAttributes);
    }
}
