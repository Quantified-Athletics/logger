<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\LogTypeRules;
use App\Models\Exercise;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #84 S1: `exercise-library:log-types --ops=<file>` writes the data migration as one library-ops
 * document: first an `update` per row whose equipment takes the implement count (`set equipment`), then
 * an `update` per row whose override the rules now give anyway (`set logType: null`). It writes nothing
 * to the database, and applying the document changes no row's resolved log type.
 */
class LogTypeMigrationOpsTest extends TestCase
{
    use RefreshDatabase;

    private const RENAME_REASON = 'implement count in equipment (Cue §15.2)';

    private const TRIM_REASON = 'log type now derived (Cue L0)';

    private string $opsPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->opsPath = sys_get_temp_dir().'/log-type-ops-'.uniqid('', true).'.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->opsPath);

        parent::tearDown();
    }

    /**
     * One row per line of the renames table, an either-or group, an override the rules don't give, rows
     * that are only trimmed, rows without an override, and an athlete's and a gym's row left out.
     */
    private function seedLibrary(): void
    {
        $standard = fn (string $id, array $fields): Exercise => Exercise::create(
            ['name' => ucwords(str_replace('_', ' ', $id)), 'canonical_name' => $id, ...$fields],
        );

        $standard('db_row', ['equipment' => ['dumbbells', 'bench'], 'motion' => 'push', 'log_type_override' => 'single-dumbbell']);
        $standard('db_carry', ['equipment' => ['dumbbells'], 'motion' => 'carry', 'log_type_override' => 'weighted-carry-1-db']);
        $standard('kb_swing', ['equipment' => ['kettlebells'], 'motion' => 'hinge', 'log_type_override' => 'kettlebell']);
        $standard('kb_carry', ['equipment' => ['kettlebells'], 'motion' => 'carry', 'log_type_override' => 'weighted-carry-1-kb']);
        $standard('kb_farmer_carry', ['equipment' => ['kettlebell'], 'motion' => 'carry', 'log_type_override' => 'weighted-carry-2-kb']);
        $standard('either_or_row', ['equipment' => [['dumbbells', 'kettlebells'], 'bench'], 'motion' => 'pull', 'log_type_override' => 'single-dumbbell']);
        $standard('odd_press', ['equipment' => ['barbell'], 'motion' => 'push', 'log_type_override' => 'dual-dumbbell']);
        $standard('back_squat', ['equipment' => ['barbell'], 'motion' => 'squat', 'log_type_override' => 'barbell']);
        $standard('db_bench', ['equipment' => ['dumbbells', 'bench'], 'motion' => 'push', 'log_type_override' => 'dual-dumbbell']);
        $standard('kb_press', ['equipment' => ['kettlebells'], 'motion' => 'push']);
        $standard('farmer_carry', ['equipment' => ['kettlebells'], 'motion' => 'carry']);

        $athlete = User::factory()->create();
        Exercise::create(['name' => 'My Row', 'canonical_name' => 'my_row', 'user_id' => $athlete->id,
            'equipment' => ['dumbbells'], 'log_type_override' => 'single-dumbbell']);
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Exercise::create(['name' => 'Gym Row', 'canonical_name' => 'gym_row', 'gym_id' => 'flagship',
            'equipment' => ['dumbbells'], 'log_type_override' => 'single-dumbbell']);
    }

    /**
     * @return array<string, mixed>
     */
    private function writeOps(): array
    {
        $this->assertSame(0, Artisan::call('exercise-library:log-types', ['--ops' => $this->opsPath, '--no-interaction' => true]));
        $this->assertFileExists($this->opsPath);

        $document = json_decode((string) file_get_contents($this->opsPath), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);

        return $document;
    }

    /**
     * @return array<string, array{log_type: ?string, log_type_override: ?string, equipment: mixed}>
     */
    private function rows(): array
    {
        return Exercise::query()->withTrashed()->orderBy('canonical_name')->get()
            ->mapWithKeys(fn (Exercise $exercise): array => [$exercise->canonical_name => [
                'log_type' => $exercise->log_type,
                'log_type_override' => $exercise->log_type_override,
                'equipment' => $exercise->equipment,
            ]])
            ->all();
    }

    private function rename(string $id, array $equipment): array
    {
        return ['op' => 'update', 'id' => $id, 'set' => ['equipment' => $equipment], 'reason' => self::RENAME_REASON];
    }

    private function trim(string $id): array
    {
        return ['op' => 'update', 'id' => $id, 'set' => ['logType' => null], 'reason' => self::TRIM_REASON];
    }

    #[Test]
    public function the_document_has_the_renames_then_the_trims(): void
    {
        $this->seedLibrary();

        $document = $this->writeOps();

        $this->assertIsString($document['source'] ?? null);
        $this->assertSame([
            $this->rename('db_carry', ['dumbbell']),
            $this->rename('db_row', ['dumbbell', 'bench']),
            $this->rename('either_or_row', [['dumbbell', 'kettlebells'], 'bench']),
            $this->rename('kb_carry', ['kettlebell']),
            $this->rename('kb_farmer_carry', ['kettlebells']),
            $this->rename('kb_press', ['kettlebell']),
            $this->rename('kb_swing', ['kettlebell']),
            $this->trim('back_squat'),
            $this->trim('db_bench'),
            $this->trim('db_carry'),
            $this->trim('db_row'),
            $this->trim('kb_carry'),
            $this->trim('kb_farmer_carry'),
            $this->trim('kb_swing'),
        ], $document['ops']);
    }

    #[Test]
    public function writing_the_document_prints_the_counts_and_writes_nothing(): void
    {
        $this->seedLibrary();
        $before = $this->rows();
        $version = ExerciseLibraryChange::currentVersion();

        $this->artisan('exercise-library:log-types', ['--ops' => $this->opsPath, '--no-interaction' => true])
            ->expectsOutputToContain('Renames: 7')
            ->expectsOutputToContain('Trims: 7')
            ->expectsOutputToContain('Keeping their override: 2')
            ->assertExitCode(0);

        $this->assertSame($before, $this->rows());
        $this->assertSame($version, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function the_apply_check_accepts_the_document(): void
    {
        $this->seedLibrary();
        $this->writeOps();
        $before = $this->rows();

        $this->assertSame(0, Artisan::call('exercise-library:apply', ['--ops' => $this->opsPath, '--check' => true, '--no-interaction' => true]));
        $this->assertStringContainsString('Every op would apply', Artisan::output());
        $this->assertSame($before, $this->rows());
    }

    #[Test]
    public function applying_the_document_keeps_every_resolved_log_type_and_trims_only_the_trimmed_rows(): void
    {
        $this->seedLibrary();
        $this->writeOps();
        $before = $this->rows();
        $version = ExerciseLibraryChange::currentVersion();

        $this->assertSame(0, Artisan::call('exercise-library:apply', ['--ops' => $this->opsPath, '--no-interaction' => true]));
        $after = $this->rows();

        $this->assertSame(array_keys($before), array_keys($after));
        foreach ($before as $id => $row) {
            $this->assertSame($row['log_type'], $after[$id]['log_type'], "{$id}'s resolved log type changed");
        }

        $trimmed = ['back_squat', 'db_bench', 'db_carry', 'db_row', 'kb_carry', 'kb_farmer_carry', 'kb_swing'];
        foreach ($after as $id => $row) {
            $expected = in_array($id, $trimmed, true) ? null : $before[$id]['log_type_override'];
            $this->assertSame($expected, $row['log_type_override'], "{$id}'s override");
        }

        $this->assertSame(['dumbbells'], $after['my_row']['equipment']);
        $this->assertSame(['dumbbells'], $after['gym_row']['equipment']);
        $this->assertSame([['dumbbell', 'kettlebells'], 'bench'], $after['either_or_row']['equipment']);
        $this->assertGreaterThan($version, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function the_document_written_after_applying_it_is_empty(): void
    {
        $this->seedLibrary();
        $this->writeOps();
        $this->assertSame(0, Artisan::call('exercise-library:apply', ['--ops' => $this->opsPath, '--no-interaction' => true]));

        $this->assertSame([], $this->writeOps()['ops']);
    }

    #[Test]
    public function the_report_without_ops_writes_no_file(): void
    {
        $this->seedLibrary();
        @unlink($this->opsPath);

        $this->assertSame(0, Artisan::call('exercise-library:log-types', ['--no-interaction' => true]));
        $this->assertFileDoesNotExist($this->opsPath);
    }

    #[Test]
    public function a_rename_that_would_change_a_resolved_log_type_is_left_out(): void
    {
        $this->app->instance(LogTypeRules::class, new LogTypeRules([
            ['logType' => 'kettlebell', 'when' => [['field' => 'equipment', 'has' => 'kettlebells']]],
            ['logType' => 'barbell', 'when' => []],
        ]));
        Exercise::create(['name' => 'KB Press', 'canonical_name' => 'kb_press', 'equipment' => ['kettlebells']]);

        $this->artisan('exercise-library:log-types', ['--ops' => $this->opsPath, '--no-interaction' => true])
            ->expectsOutputToContain('Renames: 0')
            ->expectsOutputToContain('kb_press: its equipment is not renamed')
            ->assertExitCode(0);

        $document = json_decode((string) file_get_contents($this->opsPath), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $document['ops']);
    }

    #[Test]
    public function a_row_whose_stored_log_type_is_behind_the_rules_keeps_it(): void
    {
        Exercise::create(['name' => 'KB Swing', 'canonical_name' => 'kb_swing', 'equipment' => ['kettlebells'], 'motion' => 'hinge']);
        Exercise::query()->where('canonical_name', 'kb_swing')->toBase()->update(['log_type' => 'barbell']);
        $before = $this->rows();

        $this->assertSame([], $this->writeOps()['ops']);
        $this->assertSame(0, Artisan::call('exercise-library:apply', ['--ops' => $this->opsPath, '--no-interaction' => true]));

        $this->assertSame($before, $this->rows());
    }
}
