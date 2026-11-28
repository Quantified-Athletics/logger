<?php

namespace Tests\Feature\ExerciseLibrary;

use App\Models\Exercise;
use App\Models\ExerciseAlias;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * M7b (#47): the record's `createdAt` (the date the exercise joined the library) lives in its own
 * column `record_created_at`, never in the row timestamp `created_at`, and the export reports it with
 * no row timestamps. A `category` outside `database/data/cue/categories.json` is refused.
 */
class RecordCreatedAtAndCategoryTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_11_28_125000_add_record_created_at_to_exercises_table.php';

    /**
     * @var list<string>
     */
    private array $opsFiles = [];

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        foreach ($this->opsFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    /**
     * @param  list<array<string, mixed>>  $ops
     */
    private function opsFile(array $ops): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ops').'.json';
        file_put_contents($path, json_encode(['ops' => $ops]));
        $this->opsFiles[] = $path;

        return $path;
    }

    private function standard(string $canonicalName, string $name): Exercise
    {
        return Exercise::factory()->create([
            'canonical_name' => $canonicalName,
            'name' => $name,
            'log_type' => 'barbell',
            'user_id' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function databaseSnapshot(): array
    {
        return [
            'exercises' => Exercise::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
            'aliases' => ExerciseAlias::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
            'activity' => Activity::query()->count(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function export(): array
    {
        $this->assertSame(0, Artisan::call('exercise-library:export', ['--no-interaction' => true]));

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    private function registryCategories(): array
    {
        $registry = json_decode((string) file_get_contents(base_path('database/data/cue/categories.json')), true, flags: JSON_THROW_ON_ERROR);

        return $registry['categories'];
    }

    private function rawColumn(Exercise $exercise, string $column): mixed
    {
        return Exercise::withTrashed()->toBase()->where('id', $exercise->id)->value($column);
    }

    #[Test]
    public function exercises_has_a_nullable_record_created_at_column(): void
    {
        $this->assertTrue(Schema::hasColumn('exercises', 'record_created_at'));

        $exercise = $this->standard('back_squat', 'Back Squat');
        $this->assertNull($exercise->fresh()->record_created_at);
    }

    #[Test]
    public function an_update_setting_created_at_writes_record_created_at_and_leaves_the_row_timestamp_alone(): void
    {
        Carbon::setTestNow('2026-11-01 08:00:00');
        $exercise = $this->standard('back_squat', 'Back Squat');
        $rowCreatedAt = $this->rawColumn($exercise, 'created_at');
        Carbon::setTestNow('2026-11-28 09:00:00');

        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([[
            'op' => 'update', 'id' => 'back_squat',
            'set' => ['createdAt' => '2026-04-24T17:13:53.635Z'],
            'reason' => 'the date it joined the library',
        ]])])->assertExitCode(0);

        $fresh = $exercise->fresh();
        $this->assertSame('2026-04-24T17:13:53.635Z', $fresh->record_created_at->copy()->utc()->format('Y-m-d\TH:i:s.v\Z'));
        $this->assertSame($rowCreatedAt, $this->rawColumn($exercise, 'created_at'));
    }

    #[Test]
    public function an_add_setting_created_at_writes_record_created_at_and_the_row_gets_its_own_timestamp(): void
    {
        Carbon::setTestNow('2026-11-28 09:00:00');

        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([[
            'op' => 'add', 'id' => 'sled_push',
            'set' => ['name' => 'Sled Push', 'logType' => 'bodyweight', 'createdAt' => '2026-10-18T23:19:17.925Z'],
            'reason' => 'new',
        ]])])->assertExitCode(0);

        $exercise = Exercise::query()->global()->where('canonical_name', 'sled_push')->sole();
        $this->assertSame('2026-10-18T23:19:17.925Z', $exercise->record_created_at->copy()->utc()->format('Y-m-d\TH:i:s.v\Z'));
        $this->assertSame('2026-11-28 09:00:00', $exercise->created_at->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function an_add_without_created_at_leaves_record_created_at_absent(): void
    {
        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([[
            'op' => 'add', 'id' => 'sled_push',
            'set' => ['name' => 'Sled Push', 'logType' => 'bodyweight'],
            'reason' => 'new',
        ]])])->assertExitCode(0);

        $this->assertNull(Exercise::query()->global()->where('canonical_name', 'sled_push')->sole()->record_created_at);
        $this->assertNull($this->export()[0]['record_created_at']);
    }

    #[Test]
    public function setting_created_at_to_null_clears_record_created_at(): void
    {
        $exercise = $this->standard('back_squat', 'Back Squat');
        $exercise->update(['record_created_at' => Carbon::parse('2026-04-24T17:13:53.635Z')]);

        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([[
            'op' => 'update', 'id' => 'back_squat', 'set' => ['createdAt' => null], 'reason' => 'absent',
        ]])])->assertExitCode(0);

        $this->assertNull($exercise->fresh()->record_created_at);
        $this->assertNotNull($this->rawColumn($exercise, 'created_at'));
    }

    #[Test]
    public function a_second_run_setting_created_at_changes_nothing(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $file = $this->opsFile([
            ['op' => 'update', 'id' => 'back_squat', 'set' => ['createdAt' => '2026-04-24T17:13:53.635Z'], 'reason' => 'r'],
            ['op' => 'add', 'id' => 'sled_push', 'set' => ['name' => 'Sled Push', 'logType' => 'bodyweight', 'createdAt' => '2026-10-18T23:19:17.925Z'], 'reason' => 'new'],
        ]);

        $this->artisan('exercise-library:apply', ['--ops' => $file])->assertExitCode(0);
        $afterFirst = $this->databaseSnapshot();

        $this->artisan('exercise-library:apply', ['--ops' => $file])
            ->expectsOutputToContain('0 added, 0 updated, 0 merged, 0 already merged, 2 unchanged')
            ->assertExitCode(0);

        $this->assertEquals($afterFirst, $this->databaseSnapshot());
    }

    #[Test]
    public function the_export_reports_record_created_at_and_no_row_timestamps(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([[
            'op' => 'update', 'id' => 'back_squat', 'set' => ['createdAt' => '2026-04-24T17:13:53.635Z'], 'reason' => 'r',
        ]])])->assertExitCode(0);

        $row = $this->export()[0];

        $this->assertSame('2026-04-24T17:13:53.635Z', $row['record_created_at']);
        $this->assertArrayNotHasKey('created_at', $row);
        $this->assertArrayNotHasKey('updated_at', $row);
    }

    #[Test]
    public function the_export_reports_no_record_created_at_for_a_row_that_has_none(): void
    {
        $this->standard('back_squat', 'Back Squat');

        $row = $this->export()[0];

        $this->assertArrayHasKey('record_created_at', $row);
        $this->assertNull($row['record_created_at']);
    }

    #[Test]
    public function a_category_outside_the_registry_is_refused_under_check(): void
    {
        $this->standard('back_squat', 'Back Squat');
        $before = $this->databaseSnapshot();

        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([[
            'op' => 'update', 'id' => 'back_squat',
            'set' => ['category' => 'Not A Registry Category'],
            'reason' => 'a category the registry lacks',
        ]]), '--check' => true])
            ->expectsOutputToContain('database/data/cue/categories.json')
            ->assertFailed();

        $this->assertEquals($before, $this->databaseSnapshot());
    }

    #[Test]
    public function a_category_outside_the_registry_is_refused_on_an_add_and_nothing_is_written(): void
    {
        $before = $this->databaseSnapshot();

        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([[
            'op' => 'add', 'id' => 'sled_push',
            'set' => ['name' => 'Sled Push', 'logType' => 'bodyweight', 'category' => 'compound · legs'],
            'reason' => 'new',
        ]])])->assertFailed();

        $this->assertEquals($before, $this->databaseSnapshot());
    }

    #[Test]
    public function a_category_in_the_registry_applies(): void
    {
        $exercise = $this->standard('back_squat', 'Back Squat');
        $category = $this->registryCategories()[0];

        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([[
            'op' => 'update', 'id' => 'back_squat', 'set' => ['category' => $category], 'reason' => 'r',
        ]]), '--check' => true])->assertExitCode(0);

        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([[
            'op' => 'update', 'id' => 'back_squat', 'set' => ['category' => $category], 'reason' => 'r',
        ]])])->assertExitCode(0);

        $this->assertSame($category, $exercise->fresh()->category);
    }

    #[Test]
    public function a_category_can_be_removed(): void
    {
        $exercise = $this->standard('back_squat', 'Back Squat');
        $exercise->update(['category' => $this->registryCategories()[0]]);

        $this->artisan('exercise-library:apply', ['--ops' => $this->opsFile([[
            'op' => 'update', 'id' => 'back_squat', 'set' => ['category' => null], 'reason' => 'absent',
        ]])])->assertExitCode(0);

        $this->assertNull($exercise->fresh()->category);
    }

    #[Test]
    public function every_category_the_data_file_sets_is_in_the_registry(): void
    {
        $document = json_decode(
            (string) file_get_contents(database_path('data/exercise-library/2026-12-canonical.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $outside = [];
        foreach ($document['ops'] as $op) {
            $category = $op['set']['category'] ?? null;
            if ($category !== null && ! in_array($category, $this->registryCategories(), true)) {
                $outside[] = "{$op['id']}: {$category}";
            }
        }

        $this->assertSame([], $outside);
    }

    #[Test]
    public function rolling_back_drops_record_created_at_and_keeps_the_rows(): void
    {
        $exercise = $this->standard('back_squat', 'Back Squat');

        $migration = require base_path(self::MIGRATION);
        $migration->down();

        $this->assertFalse(Schema::hasColumn('exercises', 'record_created_at'));
        $this->assertSame('Back Squat', Exercise::query()->toBase()->where('id', $exercise->id)->value('name'));

        $migration->up();
        $this->assertTrue(Schema::hasColumn('exercises', 'record_created_at'));
    }
}
