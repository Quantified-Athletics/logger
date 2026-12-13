<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #83 S3: every gym row's `log_type` is resolved through the materialiser, on its layered record,
 * so none is left holding only the mirror of its override. Nothing else moves: no override, no
 * `updated_at`, no activity entry. A removed gym row is resolved too and stays
 * removed. Rolling back puts `log_type` back to the override, the old mirror.
 *
 * The rows are written with the query builder, as the gym rows of before #83 S1 were left: a gym row's
 * `log_type` is its override, or null.
 *
 * #132 S3 drops the override column and #141 S6 drops `log_type`; each test first rolls both drops
 * back, so the columns are there again, empty.
 */
class GymLogTypeResolveMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_01_130000_resolve_gym_exercise_log_types.php';

    protected function setUp(): void
    {
        parent::setUp();

        (require base_path('database/migrations/2026_12_02_220000_drop_log_type_from_exercises_table.php'))->down();
        (require base_path('database/migrations/2026_12_02_100000_drop_log_type_override_from_exercises_table.php'))->down();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Gym::create(['id' => 'annex', 'name' => 'Annex']);
    }

    private function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function exercise(array $columns): int
    {
        foreach (['equipment', 'kinds'] as $listColumn) {
            if (isset($columns[$listColumn])) {
                $columns[$listColumn] = json_encode($columns[$listColumn]);
            }
        }

        return DB::table('exercises')->insertGetId(array_merge([
            'description' => null,
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ], $columns));
    }

    private function liftLog(int $exerciseId, string $logType, string $loggedAt = '2026-11-15 07:30:00'): void
    {
        DB::table('lift_logs')->insert([
            'exercise_id' => $exerciseId,
            'user_id' => User::factory()->create()->id,
            'logged_at' => $loggedAt,
            'log_type' => $logType,
            'created_at' => $loggedAt,
            'updated_at' => $loggedAt,
        ]);
    }

    /**
     * @return object{log_type: ?string, log_type_override: ?string, updated_at: string}
     */
    private function row(int $id): object
    {
        return DB::table('exercises')->where('id', $id)->first(['log_type', 'log_type_override', 'updated_at']);
    }

    #[Test]
    public function every_live_gym_row_resolves_on_its_layered_record(): void
    {
        $plainStandard = $this->exercise(['name' => 'Db Row', 'canonical_name' => 'db_row', 'equipment' => ['dumbbells'], 'log_type' => 'dual-dumbbell']);
        $holdStandard = $this->exercise(['name' => 'Db Hold', 'canonical_name' => 'db_hold', 'equipment' => ['dumbbells'], 'log_type' => 'static-hold', 'log_type_override' => 'static-hold']);

        $gymOnly = $this->exercise(['name' => 'Carry', 'canonical_name' => 'gym_carry', 'gym_id' => 'flagship', 'equipment' => ['kettlebells'], 'motion' => 'carry']);
        $diff = $this->exercise(['name' => null, 'canonical_name' => 'db_row', 'gym_id' => 'flagship', 'equipment' => ['dumbbell']]);
        $diffOnOverride = $this->exercise(['name' => null, 'canonical_name' => 'db_hold', 'gym_id' => 'flagship', 'equipment' => ['dumbbell']]);
        $diffWithOverride = $this->exercise(['name' => null, 'canonical_name' => 'db_row', 'gym_id' => 'annex', 'equipment' => ['dumbbell'], 'log_type' => 'sled', 'log_type_override' => 'sled']);
        $emptyDiff = $this->exercise(['name' => null, 'canonical_name' => 'db_hold', 'gym_id' => 'annex']);

        $this->migration()->up();

        $this->assertSame('weighted-carry-2-kb', $this->row($gymOnly)->log_type);
        $this->assertSame('single-dumbbell', $this->row($diff)->log_type);
        $this->assertSame('single-dumbbell', $this->row($diffOnOverride)->log_type, 'Since #132 the rules, never an override.');
        $this->assertSame('single-dumbbell', $this->row($diffWithOverride)->log_type, 'Since #132 the rules, never an override.');
        $this->assertSame('dual-dumbbell', $this->row($emptyDiff)->log_type, 'Since #132 the rules, never an override.');

        foreach ([$gymOnly, $diff, $diffOnOverride, $emptyDiff] as $id) {
            $this->assertNull($this->row($id)->log_type_override, "Row {$id} gains no override.");
        }
        $this->assertSame('sled', $this->row($diffWithOverride)->log_type_override);

        foreach ([$plainStandard, $holdStandard, $gymOnly, $diff, $diffOnOverride, $diffWithOverride, $emptyDiff] as $id) {
            $this->assertSame('2026-11-01 08:00:00', $this->row($id)->updated_at, "Row {$id} is not touched for the feed.");
        }
        $this->assertSame('dual-dumbbell', $this->row($plainStandard)->log_type);
        $this->assertSame(0, DB::table('activity_log')->count(), 'The migration writes no history.');
        $this->assertSame(0, DB::table('exercises')->whereNotNull('gym_id')->whereNull('deleted_at')->whereNull('log_type')->count());
    }

    #[Test]
    public function a_gym_diff_row_whose_standard_is_gone_resolves_as_gym_only(): void
    {
        $this->exercise(['name' => 'Db Row', 'canonical_name' => 'db_row', 'equipment' => ['dumbbells'], 'log_type' => 'static-hold', 'log_type_override' => 'static-hold', 'deleted_at' => '2026-11-10 09:00:00']);
        $orphan = $this->exercise(['name' => null, 'canonical_name' => 'db_row', 'gym_id' => 'flagship', 'equipment' => ['dumbbell']]);

        $this->migration()->up();

        $this->assertSame('single-dumbbell', $this->row($orphan)->log_type);
    }

    #[Test]
    public function a_removed_gym_row_is_resolved_and_stays_removed(): void
    {
        $removed = $this->exercise(['name' => 'Old Carry', 'canonical_name' => 'old_carry', 'gym_id' => 'flagship', 'equipment' => ['kettlebells'], 'motion' => 'carry', 'deleted_at' => '2026-11-10 09:00:00']);

        $this->migration()->up();

        $this->assertSame('weighted-carry-2-kb', $this->row($removed)->log_type);
        $this->assertNull($this->row($removed)->log_type_override);
        $this->assertSame('2026-11-01 08:00:00', $this->row($removed)->updated_at);
        $this->assertSame('2026-11-10 09:00:00', DB::table('exercises')->where('id', $removed)->value('deleted_at'));
    }

    #[Test]
    public function a_thin_gym_row_with_weighted_logs_resolves_on_its_record_not_its_logs(): void
    {
        $thin = $this->exercise(['name' => 'DB Press', 'canonical_name' => 'db_press', 'gym_id' => 'flagship', 'equipment' => []]);
        $this->liftLog($thin, 'dual-dumbbell', '2026-11-14 07:30:00');
        $this->liftLog($thin, 'dual-dumbbell', '2026-11-15 07:30:00');

        $this->migration()->up();

        $this->assertSame('bodyweight-reps', $this->row($thin)->log_type);
        $this->assertNull($this->row($thin)->log_type_override, 'Its logs write no override.');
    }

    #[Test]
    public function the_migration_reaches_every_chunk(): void
    {
        $rows = [];
        for ($i = 0; $i < 205; $i++) {
            $rows[] = [
                'name' => "Carry {$i}",
                'canonical_name' => "gym_carry_{$i}",
                'gym_id' => 'flagship',
                'equipment' => json_encode(['kettlebells']),
                'motion' => 'carry',
                'created_at' => '2026-11-01 08:00:00',
                'updated_at' => '2026-11-01 08:00:00',
            ];
        }
        DB::table('exercises')->insert($rows);

        $this->migration()->up();

        $this->assertSame(205, DB::table('exercises')->where('log_type', 'weighted-carry-2-kb')->count());
    }

    #[Test]
    public function rolling_back_puts_the_mirror_of_the_override_back(): void
    {
        $standard = $this->exercise(['name' => 'Db Row', 'canonical_name' => 'db_row', 'equipment' => ['dumbbells'], 'log_type' => 'dual-dumbbell', 'log_type_override' => 'dual-dumbbell']);
        $gymOnly = $this->exercise(['name' => 'Carry', 'canonical_name' => 'gym_carry', 'gym_id' => 'flagship', 'equipment' => ['kettlebells'], 'motion' => 'carry']);
        $withOverride = $this->exercise(['name' => null, 'canonical_name' => 'db_row', 'gym_id' => 'flagship', 'equipment' => ['dumbbell'], 'log_type' => 'sled', 'log_type_override' => 'sled']);

        $this->migration()->up();
        $this->migration()->down();

        $this->assertNull($this->row($gymOnly)->log_type);
        $this->assertSame('sled', $this->row($withOverride)->log_type);
        $this->assertSame('dual-dumbbell', $this->row($standard)->log_type, 'A standard row is never touched.');
    }
}
