<?php

namespace Tests\Feature\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\FactoryFactsForLogType;
use Tests\TestCase;

/**
 * #128 S2 (M7b): athletes' own exercises carry facts, not overrides. A migration merges its log type table's
 * facts into every own row holding an override, clears the override and re-materialises `log_type`. A row
 * whose facts would resolve to a different log type keeps its override, as does a log type with no facts
 * (`barbell-complex`, `added-weight`). Standard and gym rows are left alone.
 *
 * The migration has run; since #132 nothing in `app/` reads the override, so the fixtures write it with
 * the query builder, and a save takes the rules' answer whatever the override holds.
 *
 * #132 S3 drops the override column and #141 S6 drops `log_type`; each test first rolls both drops
 * back, so the columns are there again, empty.
 */
class OwnExerciseOverridesToFactsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_01_190000_convert_own_exercise_log_type_overrides_to_facts.php';

    /**
     * Every log type the migration's table has a row for whose facts resolve it under today's rules. Its
     * bodyweight row (no facts) resolves bodyweight-reps since Cue 0.33.0, so a bodyweight row is no longer
     * converted on a fresh database (`it_keeps_the_override_on_a_bodyweight_row`).
     */
    private const CONVERTIBLE = [
        'barbell', 'single-dumbbell', 'dual-dumbbell', 'kettlebell', 'machine', 'ball', 'banded', 'sled',
        'bodyweight-reps', 'static-hold', 'timed-reps', 'weighted-carry', 'weighted-carry-1-kb',
        'weighted-carry-2-kb', 'weighted-carry-1-db', 'weighted-carry-2-db', 'weighted-carry-ball', 'cardio',
        'cardio-calories', 'cardio-distance', 'none',
    ];

    private BufferedOutput $output;

    private User $athlete;

    protected function setUp(): void
    {
        parent::setUp();

        (require base_path('database/migrations/2026_12_02_220000_drop_log_type_from_exercises_table.php'))->down();
        (require base_path('database/migrations/2026_12_02_100000_drop_log_type_override_from_exercises_table.php'))->down();

        $this->athlete = User::factory()->create();
        $this->output = new BufferedOutput;
    }

    private function migration(): Migration
    {
        $migration = require base_path(self::MIGRATION);
        $migration->output = $this->output;

        return $migration;
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function ownRow(string $override, array $columns = []): Exercise
    {
        $row = Exercise::factory()->create(['user_id' => $this->athlete->id, 'log_type' => null, ...$columns]);
        Exercise::withTrashed()->whereKey($row->id)->toBase()->update(['log_type' => $override, 'log_type_override' => $override]);

        return $row->refresh();
    }

    /**
     * The row's stored `log_type` column, which this migration's era read as the row's log type; the
     * model works it out on read now (#141).
     */
    private function stored(Exercise $exercise): ?string
    {
        return $exercise->getAttributes()['log_type'] ?? null;
    }

    #[Test]
    public function it_converts_an_own_row_per_log_type_to_facts_and_keeps_its_log_type(): void
    {
        $rows = [];
        foreach (self::CONVERTIBLE as $logType) {
            $rows[$logType] = $this->ownRow($logType);
            $this->assertSame($logType, $this->stored($rows[$logType]));
        }

        $this->migration()->up();

        foreach ($rows as $logType => $row) {
            $row->refresh();
            $facts = FactoryFactsForLogType::TABLE[$logType];

            $this->assertNull($row->log_type_override, "{$logType}: the override is cleared.");
            $this->assertSame($logType, $row->log_type, "{$logType}: the facts resolve the same log type.");
            $this->assertSame($facts['equipment'] ?? null, $row->equipment, "{$logType}: equipment.");
            $this->assertSame($facts['motion'] ?? null, $row->motion, "{$logType}: motion.");
            $this->assertSame($facts['kinds'] ?? null, $row->kinds, "{$logType}: kinds.");
        }

        $this->assertStringContainsString('converted '.count(self::CONVERTIBLE).' own exercise row(s)', $this->output->fetch());
    }

    /**
     * Catches the migration converting a row whose facts no longer resolve its override: the table gives
     * bodyweight no facts, and since Cue 0.33.0 no facts resolve bodyweight-reps.
     */
    #[Test]
    public function it_keeps_the_override_on_a_bodyweight_row(): void
    {
        $row = $this->ownRow('bodyweight');

        $this->migration()->up();

        $this->assertSame('bodyweight', $row->refresh()->log_type_override);
        $this->assertSame('bodyweight', $this->stored($row));
    }

    #[Test]
    public function it_keeps_the_override_on_a_barbell_complex_and_an_added_weight_row(): void
    {
        $complex = $this->ownRow('barbell-complex');
        $addedWeight = $this->ownRow('added-weight');

        $this->migration()->up();

        $this->assertSame('barbell-complex', $complex->refresh()->log_type_override);
        $this->assertSame('barbell-complex', $this->stored($complex));
        $this->assertSame('added-weight', $addedWeight->refresh()->log_type_override);
        $this->assertSame('added-weight', $this->stored($addedWeight));

        $printed = $this->output->fetch();
        $this->assertStringContainsString('converted 0 own exercise row(s)', $printed);
        $this->assertStringContainsString('kept 2 override(s)', $printed);
        $this->assertStringContainsString('added-weight 1', $printed);
        $this->assertStringContainsString('barbell-complex 1', $printed);
    }

    #[Test]
    public function it_merges_the_facts_into_the_facts_a_row_already_has(): void
    {
        $row = $this->ownRow('barbell', ['equipment' => ['bench'], 'kinds' => ['strength']]);

        $this->migration()->up();

        $row->refresh();
        $this->assertNull($row->log_type_override);
        $this->assertSame(['bench', 'barbell'], $row->equipment);
        $this->assertSame(['strength'], $row->kinds);
        $this->assertSame('barbell', $row->log_type);
    }

    #[Test]
    public function it_keeps_the_override_when_the_merged_facts_resolve_a_different_log_type(): void
    {
        $carry = $this->ownRow('barbell', ['motion' => 'carry', 'equipment' => ['trap-bar']]);

        $this->migration()->up();

        $carry->refresh();
        $this->assertSame('barbell', $carry->log_type_override);
        $this->assertSame('barbell', $this->stored($carry));
        $this->assertSame(['trap-bar'], $carry->equipment, 'A kept row keeps its facts as they were.');

        $printed = $this->output->fetch();
        $this->assertStringContainsString('converted 0 own exercise row(s)', $printed);
        $this->assertStringContainsString('kept 1 override(s) (barbell 1)', $printed);
    }

    #[Test]
    public function it_prints_the_converted_rows_by_log_type(): void
    {
        $this->ownRow('barbell');
        $this->ownRow('barbell');
        $this->ownRow('banded');

        $this->migration()->up();

        $this->assertStringContainsString('converted 3 own exercise row(s) (banded 1, barbell 2)', $this->output->fetch());
    }

    #[Test]
    public function it_converts_removed_own_rows_and_leaves_them_removed(): void
    {
        $removed = $this->ownRow('dual-dumbbell');
        $removed->delete();

        $this->migration()->up();

        $removed = Exercise::withTrashed()->findOrFail($removed->id);
        $this->assertTrue($removed->trashed());
        $this->assertNull($removed->log_type_override);
        $this->assertSame(['dumbbells'], $removed->equipment);
        $this->assertSame('dual-dumbbell', $removed->log_type);
    }

    #[Test]
    public function it_leaves_standard_and_gym_rows_alone(): void
    {
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        $standard = Exercise::factory()->create(['user_id' => null, 'log_type' => null]);
        Exercise::query()->whereKey($standard->id)->toBase()->update(['log_type' => 'machine', 'log_type_override' => 'machine']);
        $gymRow = Exercise::factory()->create(['gym_id' => 'flagship', 'log_type' => null]);
        Exercise::query()->whereKey($gymRow->id)->toBase()->update(['log_type' => 'kettlebell', 'log_type_override' => 'kettlebell']);

        $this->migration()->up();

        $this->assertSame('machine', $standard->refresh()->log_type_override);
        $this->assertNull($standard->equipment);
        $this->assertSame('kettlebell', $gymRow->refresh()->log_type_override);
        $this->assertNull($gymRow->equipment);
    }

    #[Test]
    public function a_row_without_an_override_is_left_alone(): void
    {
        $row = Exercise::factory()->create(['user_id' => $this->athlete->id, 'log_type' => null, 'equipment' => ['dumbbell']])->refresh();
        $updatedAt = $row->updated_at;

        $this->migration()->up();

        $row->refresh();
        $this->assertNull($row->log_type_override);
        $this->assertSame('single-dumbbell', $row->log_type);
        $this->assertEquals($updatedAt, $row->updated_at);
    }

    #[Test]
    public function the_conversion_is_logged_as_activity_and_a_second_run_converts_nothing(): void
    {
        $row = $this->ownRow('kettlebell');
        $activityBefore = Activity::query()->where('subject_id', $row->id)->count();

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame($activityBefore + 1, Activity::query()->where('subject_id', $row->id)->count());
        $this->assertStringContainsString('converted 0 own exercise row(s)', $this->output->fetch());
    }

    /**
     * `down()` puts back what the activity log recorded under `log_type_override`. Since #132 the
     * activity log records no override, so a run under today's code has nothing to put back and leaves
     * the rows as `up()` left them.
     */
    #[Test]
    public function down_has_no_override_to_put_back_since_the_activity_log_records_none(): void
    {
        $converted = $this->ownRow('barbell', ['equipment' => ['bench']]);

        $this->migration()->up();
        $this->migration()->down();

        $converted->refresh();
        $this->assertNull($converted->log_type_override);
        $this->assertSame(['bench', 'barbell'], $converted->equipment);
        $this->assertSame('barbell', $converted->log_type);
    }
}
