<?php

namespace Tests\Feature\ExerciseSchema;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\Models\Exercise;
use App\Sync\Models\Gym;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * #160 S4 (decisions 5 and 6): the Cue 3.0 limits move onto the records. A standard record's
 * `max_per_week`, `repeat_cooldown` and `suggestion_count`/`suggestion_period` become `weekly_limit`,
 * `min_weeks_between` and `suggestable`; a gym's `prism_exercise_caps` and `prism_exercise_family_members`
 * rows move into that gym's record for the exercise, as a diff on a standard id. A merged-away id applies to
 * the record it merged into, an unknown id and a tombstone are skipped, and the migration prints each
 * skipped row and a count of rows moved per gym.
 *
 * The rows are seeded with the query builder, the old columns and tables as they are before the migration:
 * each test first rolls back S5's drops (`DROPS`), which re-add them empty.
 */
class ExerciseLimitsDataMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_07_130000_move_exercise_limits_into_records.php';

    /**
     * #160 S5's migrations, newest first, which drop what this migration reads.
     */
    private const DROPS = [
        'database/migrations/2026_12_07_140200_drop_gym_exercise_cap_and_membership_tables.php',
        'database/migrations/2026_12_07_140100_drop_cap_columns_from_prism_exercise_families_table.php',
        'database/migrations/2026_12_07_140000_drop_old_limit_columns_from_exercises_table.php',
    ];

    private BufferedOutput $output;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::DROPS as $drop) {
            (require base_path($drop))->down();
        }

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Gym::create(['id' => 'north-yard', 'name' => 'North Yard']);
        $this->output = new BufferedOutput;
    }

    private function migrate(): void
    {
        /** @var Migration $migration */
        $migration = require base_path(self::MIGRATION);
        $migration->output = $this->output;
        $migration->up();
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function standard(string $id, array $columns = []): int
    {
        return DB::table('exercises')->insertGetId(array_merge([
            'name' => ucwords(str_replace('_', ' ', $id)),
            'canonical_name' => $id,
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ], $this->encoded($columns)));
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function gymRow(string $gymId, string $id, array $columns = []): int
    {
        return DB::table('exercises')->insertGetId(array_merge([
            'name' => null,
            'canonical_name' => $id,
            'gym_id' => $gymId,
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ], $this->encoded($columns)));
    }

    /**
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    private function encoded(array $columns): array
    {
        return array_map(fn (mixed $value): mixed => is_array($value) ? json_encode($value) : $value, $columns);
    }

    private function cap(string $gymId, string $exerciseId, ?int $count, ?string $period, ?string $deletedAt = null): void
    {
        DB::table('prism_exercise_caps')->insert([
            'gym_id' => $gymId,
            'exercise_id' => $exerciseId,
            'cap_count' => $count,
            'cap_period' => $period,
            'device_id' => 'dev-1',
            'deleted_at' => $deletedAt,
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ]);
    }

    private function member(string $gymId, string $exerciseId, string $familyId, bool $isMember, ?string $deletedAt = null): void
    {
        DB::table('prism_exercise_family_members')->insert([
            'gym_id' => $gymId,
            'exercise_id' => $exerciseId,
            'family_id' => $familyId,
            'is_member' => $isMember,
            'device_id' => 'dev-1',
            'deleted_at' => $deletedAt,
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ]);
    }

    /**
     * The new limit fields, `families` and `cleared_fields` of a row, decoded.
     *
     * @return array{weekly_limit: int|null, program_limit: int|null, min_weeks_between: int|null, suggestable: bool|null, families: mixed, cleared_fields: mixed}
     */
    private function limitsOf(object $row): array
    {
        return [
            'weekly_limit' => $row->weekly_limit === null ? null : (int) $row->weekly_limit,
            'program_limit' => $row->program_limit === null ? null : (int) $row->program_limit,
            'min_weeks_between' => $row->min_weeks_between === null ? null : (int) $row->min_weeks_between,
            'suggestable' => $row->suggestable === null ? null : (bool) $row->suggestable,
            'families' => $row->families === null ? null : json_decode($row->families, true),
            'cleared_fields' => $row->cleared_fields === null ? null : json_decode($row->cleared_fields, true),
        ];
    }

    private function standardRow(string $id): object
    {
        return DB::table('exercises')->whereNull('gym_id')->whereNull('user_id')->where('canonical_name', $id)->sole();
    }

    private function gymRowOf(string $gymId, string $id): ?object
    {
        return DB::table('exercises')->where('gym_id', $gymId)->where('canonical_name', $id)->first();
    }

    /**
     * @param  array<string, mixed>  $expected
     * @return array{weekly_limit: int|null, program_limit: int|null, min_weeks_between: int|null, suggestable: bool|null, families: mixed, cleared_fields: mixed}
     */
    private function nothingBut(array $expected): array
    {
        return array_merge([
            'weekly_limit' => null,
            'program_limit' => null,
            'min_weeks_between' => null,
            'suggestable' => null,
            'families' => null,
            'cleared_fields' => null,
        ], $expected);
    }

    /**
     * Decision 5, row by row.
     *
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    public static function standardMappings(): array
    {
        return [
            'max_per_week 1 becomes weekly_limit 1' => [['max_per_week' => 1], ['weekly_limit' => 1]],
            'max_per_week 5 becomes not suggestable' => [['max_per_week' => 5], ['suggestable' => false]],
            'max_per_week 7 becomes not suggestable' => [['max_per_week' => 7], ['suggestable' => false]],
            'max_per_week 2 becomes nothing' => [['max_per_week' => 2], []],
            'max_per_week 3 becomes nothing' => [['max_per_week' => 3], []],
            'max_per_week 4 becomes nothing' => [['max_per_week' => 4], []],
            'repeat_cooldown 2 becomes min_weeks_between 2' => [['repeat_cooldown' => 2], ['min_weeks_between' => 2]],
            'repeat_cooldown 0 becomes min_weeks_between 0' => [['repeat_cooldown' => 0], ['min_weeks_between' => 0]],
            'suggestion_count 3 a week becomes weekly_limit 3' => [['suggestion_count' => 3, 'suggestion_period' => 'week'], ['weekly_limit' => 3]],
            'suggestion_count 0 a week becomes not suggestable' => [['suggestion_count' => 0, 'suggestion_period' => 'week'], ['suggestable' => false]],
        ];
    }

    /**
     * @param  array<string, mixed>  $oldColumns
     * @param  array<string, mixed>  $expected
     */
    #[Test]
    #[DataProvider('standardMappings')]
    public function a_standard_records_old_limits_move_as_decision_5_says(array $oldColumns, array $expected): void
    {
        $this->standard('jump_rope', $oldColumns);

        $this->migrate();

        $this->assertSame($this->nothingBut($expected), $this->limitsOf($this->standardRow('jump_rope')));
    }

    #[Test]
    public function a_changed_standard_record_writes_a_change_row_so_a_pull_takes_it(): void
    {
        $this->standard('jump_rope', ['max_per_week' => 1]);
        $this->standard('back_squat', ['max_per_week' => 3]);

        $this->migrate();

        $change = ExerciseLibraryChange::query()->whereNull('gym_id')->where('canonical_name', 'jump_rope')->sole();
        $this->assertSame('update', $change->op);
        $this->assertSame('migration', $change->source);
        $this->assertSame(1, $change->after['weeklyLimit']);
        $this->assertNull($change->before['weeklyLimit']);
        $this->assertFalse(ExerciseLibraryChange::query()->where('canonical_name', 'back_squat')->exists());
    }

    /**
     * Decision 6, the caps rows. The standard record holds `weeklyLimit` 1, `programLimit` 4 and is
     * suggestable, and the gym has no record for it yet.
     *
     * @return array<string, array{0: int|null, 1: string|null, 2: array<string, mixed>}>
     */
    public static function capMappings(): array
    {
        return [
            'cap count 0 becomes not suggestable' => [0, 'week', ['suggestable' => false]],
            'cap count n a week becomes weekly_limit n' => [2, 'week', ['weekly_limit' => 2]],
            'cap count n a program becomes program_limit n' => [3, 'program', ['program_limit' => 3]],
            'a live cap with no count clears both limits' => [null, null, ['cleared_fields' => ['programLimit', 'weeklyLimit']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    #[Test]
    #[DataProvider('capMappings')]
    public function a_gyms_cap_row_moves_into_its_record_as_decision_6_says(?int $count, ?string $period, array $expected): void
    {
        $this->standard('jump_rope', ['weekly_limit' => 1, 'program_limit' => 4, 'suggestable' => true]);
        $this->cap('the-cove', 'jump_rope', $count, $period);

        $this->migrate();

        $gymRow = $this->gymRowOf('the-cove', 'jump_rope');
        $this->assertNotNull($gymRow, 'A gym with no record for the exercise gets a gym row.');
        $this->assertSame($this->nothingBut($expected), $this->limitsOf($gymRow));
        $this->assertNull($gymRow->name, 'The new row is a diff: it holds only the limits.');
        $this->assertNull($gymRow->deleted_at);
        $this->assertSame(
            $this->nothingBut(['weekly_limit' => 1, 'program_limit' => 4, 'suggestable' => true]),
            $this->limitsOf($this->standardRow('jump_rope')),
            'The standard record is left as it is.',
        );
    }

    #[Test]
    public function a_cap_equal_to_the_standard_value_is_no_difference(): void
    {
        $this->standard('jump_rope', ['weekly_limit' => 2]);
        $this->cap('the-cove', 'jump_rope', 2, 'week');

        $this->migrate();

        $this->assertNull($this->gymRowOf('the-cove', 'jump_rope'));
    }

    #[Test]
    public function membership_rows_take_the_standard_families_minus_the_false_rows_plus_the_true_rows(): void
    {
        $this->standard('jump_rope', ['families' => ['conditioning', 'rope']]);
        $this->member('the-cove', 'jump_rope', 'rope', false);
        $this->member('the-cove', 'jump_rope', 'plyometrics', true);

        $this->migrate();

        $this->assertSame(
            $this->nothingBut(['families' => ['conditioning', 'plyometrics']]),
            $this->limitsOf($this->gymRowOf('the-cove', 'jump_rope')),
        );
    }

    #[Test]
    public function membership_rows_that_leave_no_family_clear_families(): void
    {
        $this->standard('jump_rope', ['families' => ['conditioning', 'rope']]);
        $this->member('the-cove', 'jump_rope', 'rope', false);
        $this->member('the-cove', 'jump_rope', 'conditioning', false);

        $this->migrate();

        $this->assertSame(
            $this->nothingBut(['cleared_fields' => ['families']]),
            $this->limitsOf($this->gymRowOf('the-cove', 'jump_rope')),
        );
    }

    #[Test]
    public function membership_rows_that_change_nothing_add_no_field(): void
    {
        $this->standard('jump_rope', ['families' => ['conditioning', 'rope']]);
        $this->member('the-cove', 'jump_rope', 'rope', true);

        $this->migrate();

        $this->assertNull($this->gymRowOf('the-cove', 'jump_rope'));
    }

    #[Test]
    public function a_gyms_existing_record_keeps_its_fields_and_gains_the_limits(): void
    {
        $this->standard('jump_rope', ['families' => ['conditioning']]);
        $this->gymRow('the-cove', 'jump_rope', ['name' => 'Rope Skips', 'category' => 'warmup']);
        $this->cap('the-cove', 'jump_rope', 2, 'week');
        $this->member('the-cove', 'jump_rope', 'rope', true);

        $this->migrate();

        $gymRow = $this->gymRowOf('the-cove', 'jump_rope');
        $this->assertSame('Rope Skips', $gymRow->name);
        $this->assertSame('warmup', $gymRow->category);
        $this->assertSame(
            $this->nothingBut(['weekly_limit' => 2, 'families' => ['conditioning', 'rope']]),
            $this->limitsOf($gymRow),
        );
        $this->assertNotSame('2026-11-01 08:00:00', $gymRow->updated_at, 'Its updated_at moves, so Prism pulls the record.');
        $this->assertSame(1, DB::table('exercises')->where('gym_id', 'the-cove')->count());
    }

    #[Test]
    public function a_moved_gym_record_writes_a_gym_change_row(): void
    {
        $this->standard('jump_rope');
        $this->cap('the-cove', 'jump_rope', 2, 'week');

        $this->migrate();

        $change = ExerciseLibraryChange::query()->where('gym_id', 'the-cove')->where('canonical_name', 'jump_rope')->sole();
        $this->assertSame('add', $change->op);
        $this->assertSame('migration', $change->source);
        $this->assertSame(['id' => 'jump_rope', 'aliases' => [], 'weeklyLimit' => 2], $change->after);
    }

    #[Test]
    public function a_row_under_a_merged_away_id_applies_to_the_record_it_merged_into(): void
    {
        $this->standard('jump_rope', ['former_ids' => ['skipping', 'rope_skip']]);
        $this->cap('the-cove', 'rope_skip', 2, 'week');
        $this->member('the-cove', 'rope_skip', 'rope', true);

        $this->migrate();

        $this->assertSame(
            $this->nothingBut(['weekly_limit' => 2, 'families' => ['rope']]),
            $this->limitsOf($this->gymRowOf('the-cove', 'jump_rope')),
        );
        $this->assertNull($this->gymRowOf('the-cove', 'rope_skip'));
    }

    #[Test]
    public function a_row_for_an_id_no_record_has_is_skipped_with_a_line(): void
    {
        $this->cap('the-cove', 'moon_walk', 2, 'week');
        $this->member('the-cove', 'moon_walk', 'rope', true);

        $this->migrate();

        $this->assertSame(0, DB::table('exercises')->count());
        $printed = $this->output->fetch();
        $this->assertStringContainsString('the-cove', $printed);
        $this->assertSame(2, substr_count($printed, 'moon_walk'), 'One line per skipped row.');
    }

    #[Test]
    public function tombstoned_rows_are_skipped(): void
    {
        $this->standard('jump_rope', ['families' => ['conditioning']]);
        $this->cap('the-cove', 'jump_rope', 2, 'week', '2026-11-02 08:00:00');
        $this->member('the-cove', 'jump_rope', 'conditioning', false, '2026-11-02 08:00:00');

        $this->migrate();

        $this->assertNull($this->gymRowOf('the-cove', 'jump_rope'));
    }

    #[Test]
    public function a_gym_only_exercise_takes_the_rows_in_its_own_record(): void
    {
        $this->gymRow('the-cove', 'cove_sled_push', ['name' => 'Sled Push', 'families' => ['sled']]);
        $this->cap('the-cove', 'cove_sled_push', 3, 'program');
        $this->member('the-cove', 'cove_sled_push', 'sled', false);
        $this->member('the-cove', 'cove_sled_push', 'push', true);
        $this->gymRow('the-cove', 'cove_rope_climb', ['name' => 'Rope Climb', 'families' => ['climb'], 'weekly_limit' => 2]);
        $this->cap('the-cove', 'cove_rope_climb', null, null);
        $this->member('the-cove', 'cove_rope_climb', 'climb', false);

        $this->migrate();

        $this->assertSame(
            $this->nothingBut(['program_limit' => 3, 'families' => ['push']]),
            $this->limitsOf($this->gymRowOf('the-cove', 'cove_sled_push')),
        );
        $this->assertSame(
            $this->nothingBut([]),
            $this->limitsOf($this->gymRowOf('the-cove', 'cove_rope_climb')),
            'A gym-only record clears nothing: it holds its whole record, so no limit and no family are null.',
        );
    }

    #[Test]
    public function each_gym_moves_into_its_own_record_and_the_counts_are_printed(): void
    {
        $this->standard('jump_rope', ['max_per_week' => 1, 'families' => ['conditioning']]);
        $this->cap('the-cove', 'jump_rope', 3, 'week');
        $this->member('the-cove', 'jump_rope', 'rope', true);
        $this->cap('north-yard', 'jump_rope', 0, 'week');

        $this->migrate();

        $this->assertSame(
            $this->nothingBut(['weekly_limit' => 3, 'families' => ['conditioning', 'rope']]),
            $this->limitsOf($this->gymRowOf('the-cove', 'jump_rope')),
        );
        $this->assertSame(
            $this->nothingBut(['suggestable' => false]),
            $this->limitsOf($this->gymRowOf('north-yard', 'jump_rope')),
        );
        $printed = $this->output->fetch();
        $this->assertMatchesRegularExpression('/the-cove\D*2 row/', $printed);
        $this->assertMatchesRegularExpression('/north-yard\D*1 row/', $printed);
    }

    #[Test]
    public function a_removed_gym_record_on_a_standard_id_comes_back_holding_only_the_limits(): void
    {
        $this->standard('jump_rope');
        $this->gymRow('the-cove', 'jump_rope', ['name' => 'Old Name', 'deleted_at' => '2026-11-02 08:00:00']);
        $this->cap('the-cove', 'jump_rope', 2, 'week');

        $this->migrate();

        $gymRow = $this->gymRowOf('the-cove', 'jump_rope');
        $this->assertNull($gymRow->deleted_at);
        $this->assertNull($gymRow->name);
        $this->assertSame($this->nothingBut(['weekly_limit' => 2]), $this->limitsOf($gymRow));
    }

    #[Test]
    public function a_removed_gym_record_with_nothing_to_hold_stays_removed(): void
    {
        $this->standard('jump_rope', ['max_per_week' => 1]);
        $this->gymRow('the-cove', 'jump_rope', ['name' => 'Old Name', 'deleted_at' => '2026-11-02 08:00:00']);
        $this->cap('the-cove', 'jump_rope', 1, 'week');

        $this->migrate();

        $gymRow = $this->gymRowOf('the-cove', 'jump_rope');
        $this->assertNotNull($gymRow->deleted_at);
        $this->assertSame('Old Name', $gymRow->name);
    }

    #[Test]
    public function the_migrated_records_read_through_the_model(): void
    {
        $this->standard('jump_rope', ['max_per_week' => 1, 'repeat_cooldown' => 2]);

        $this->migrate();

        $exercise = Exercise::query()->where('canonical_name', 'jump_rope')->sole();
        $this->assertSame(1, $exercise->weekly_limit);
        $this->assertSame(2, $exercise->min_weeks_between);
    }

    #[Test]
    public function a_gym_rows_old_limits_convert_too_keeping_only_what_differs_from_the_standard(): void
    {
        $this->standard('jump_rope', ['max_per_week' => 1, 'repeat_cooldown' => 1]);
        $this->gymRow('the-cove', 'jump_rope', ['max_per_week' => 1, 'repeat_cooldown' => 2]);

        $this->migrate();

        $this->assertSame(
            $this->nothingBut(['min_weeks_between' => 2]),
            $this->limitsOf($this->gymRowOf('the-cove', 'jump_rope')),
        );
    }

    #[Test]
    public function a_second_run_changes_nothing(): void
    {
        $this->standard('jump_rope', ['max_per_week' => 1, 'families' => ['conditioning']]);
        $this->cap('the-cove', 'jump_rope', 3, 'week');
        $this->cap('north-yard', 'jump_rope', null, null);
        $this->member('the-cove', 'jump_rope', 'conditioning', false);

        $this->migrate();
        $rows = DB::table('exercises')->orderBy('id')->get()->toArray();
        $changes = ExerciseLibraryChange::query()->count();

        $this->migrate();

        $this->assertEquals($rows, DB::table('exercises')->orderBy('id')->get()->toArray());
        $this->assertSame($changes, ExerciseLibraryChange::query()->count());
    }

    #[Test]
    public function the_migration_s_down_takes_back_its_change_rows(): void
    {
        $this->standard('jump_rope', ['max_per_week' => 1]);
        $this->cap('the-cove', 'jump_rope', 3, 'week');
        $this->migrate();
        $this->assertSame(2, ExerciseLibraryChange::query()->count());

        (require base_path(self::MIGRATION))->down();

        $this->assertSame(0, ExerciseLibraryChange::query()->count());
    }
}
