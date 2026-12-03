<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #81 S3: materialising the log type on save changes no payload. For one seeded library, the output of
 * `exercise-library:export`, the library pull (full and since a version) and the `/changes` and
 * `/restore` payloads are byte-equal to the snapshot taken with the code from before #81 S3. Since #132
 * (Cue 3.0) the export and the pull carry no `log_type`/`logType`: the snapshot was written again with only
 * those keys gone. Since #132 S2 a log type set on a standard row is no override: Farmers Carry's
 * `weighted-carry` gave way to the rules' `weighted-carry-2-kb` in `/changes` and `/restore`, the one change.
 *
 * The snapshot is `fixtures/log_type_wire_snapshot.json`. Run the test with
 * `UPDATE_LOG_TYPE_WIRE_SNAPSHOT=1` to write it again, only on code whose payloads are known good.
 */
class LogTypeWireSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private const SNAPSHOT_PATH = __DIR__.'/fixtures/log_type_wire_snapshot.json';

    #[Test]
    public function the_export_the_pull_and_the_sync_payloads_are_unchanged(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-30T12:00:00Z'));

        $athlete = $this->seedLibrary();

        $payloads = [
            'export' => $this->export(),
            'pull_full' => $this->getJson('/api/sync/library')->assertOk()->getContent(),
            'pull_since_1' => $this->getJson('/api/sync/library?since=1')->assertOk()->getContent(),
        ];

        Sanctum::actingAs($athlete, ['*']);
        $payloads['changes'] = $this->getJson('/api/sync/changes')->assertOk()->getContent();
        $payloads['changes_since'] = $this->getJson('/api/sync/changes?since='.urlencode('2026-11-30T11:00:00+00:00'))->assertOk()->getContent();
        $payloads['restore'] = $this->getJson('/api/sync/restore')->assertOk()->getContent();

        $snapshot = json_encode($payloads, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

        if (getenv('UPDATE_LOG_TYPE_WIRE_SNAPSHOT') === '1') {
            if (! is_dir(dirname(self::SNAPSHOT_PATH))) {
                mkdir(dirname(self::SNAPSHOT_PATH), 0755, true);
            }
            file_put_contents(self::SNAPSHOT_PATH, $snapshot);
        }

        $this->assertFileExists(self::SNAPSHOT_PATH);
        $this->assertSame(file_get_contents(self::SNAPSHOT_PATH), $snapshot);
    }

    private function seedLibrary(): User
    {
        $squat = $this->standard('back_squat', 'Back Squat', 'barbell', ['equipment' => ['barbell'], 'motion' => 'squat']);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $squat->id, 'alias_name' => 'Squat']);
        $this->standard('farmers_carry', 'Farmers Carry', 'weighted-carry', ['equipment' => ['kettlebells'], 'motion' => 'carry']);
        $this->standard('plank', 'Plank', 'static-hold', ['motion' => 'isometric']);
        $this->standard('banded_row', 'Banded Row', 'machine', ['equipment' => [['band', 'cable-machine']]]);
        $this->standard('push_up', 'Push-Up', 'bodyweight-reps');
        $this->standard('row_erg', 'Row Erg', 'cardio-calories', ['equipment' => ['rower'], 'motion' => 'cyclical', 'kinds' => ['cardio']]);

        app(ExerciseLibraryOpsService::class)->apply(['ops' => [
            ['op' => 'add', 'id' => 'goblet_squat', 'set' => ['name' => 'Goblet Squat', 'equipment' => ['kettlebell']], 'reason' => 'new'],
            ['op' => 'update', 'id' => 'back_squat', 'set' => ['primaryMuscles' => ['quads']], 'reason' => 'muscles'],
        ]], false, ExerciseLibraryChangeSource::Prism);

        $athlete = User::factory()->create();
        Sanctum::actingAs($athlete, ['*']);
        $this->postJson('/api/sync/exercises', [
            'title' => 'My Sled Drag', 'canonical_name' => 'my_sled_drag', 'equipment' => ['sled-push'], 'show_in_feed' => false,
        ])->assertSuccessful();
        $ownCurl = Exercise::factory()->create([
            'name' => 'My Curl', 'canonical_name' => 'my_curl', 'user_id' => $athlete->id, 'log_type' => 'dual-dumbbell',
        ]);

        $this->logOn($athlete, $squat, null, '2026-11-28 09:00:00', ['weight' => 100, 'reps' => 5, 'unit' => 'kg']);
        $this->logOn($athlete, $ownCurl, 'dual-dumbbell', '2026-11-29 09:00:00', ['weight' => 12.5, 'reps' => 10, 'unit' => 'kg']);
        $this->logOn($athlete, Exercise::query()->global()->where('canonical_name', 'farmers_carry')->sole(), null, '2026-11-30 09:00:00', ['weight' => 24, 'distance' => 40, 'distance_unit' => 'm', 'unit' => 'kg']);

        return $athlete;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function standard(string $canonicalName, string $name, string $logType, array $fields = []): Exercise
    {
        return Exercise::factory()->create([
            'canonical_name' => $canonicalName,
            'name' => $name,
            'description' => null,
            'log_type' => null,
            'user_id' => null,
            ...$fields,
        ]);
    }

    /**
     * @param  array<string, mixed>  $set
     */
    private function logOn(User $athlete, Exercise $exercise, ?string $logType, string $loggedAt, array $set): void
    {
        $log = LiftLog::create([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'log_type' => $logType,
            'logged_at' => Carbon::parse($loggedAt),
            'comments' => 'note '.$exercise->canonical_name,
        ]);
        LiftSet::create(['lift_log_id' => $log->id, ...$set]);
    }

    private function export(): string
    {
        Artisan::call('exercise-library:export', ['--no-interaction' => true]);

        return Artisan::output();
    }
}
