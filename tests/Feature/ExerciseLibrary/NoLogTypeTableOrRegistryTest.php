<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\LogTypeRules;
use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #154 S4: Logger keeps no table from a log type back to facts and no list of log types. A synced log
 * for an exercise Logger hasn't seen creates it with no facts (decision 5), and `POST /exercises` writes
 * only the facts it is sent.
 */
class NoLogTypeTableOrRegistryTest extends TestCase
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
    public function a_synced_log_for_an_unknown_exercise_creates_it_with_no_facts(): void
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
        $this->assertNull($exercise->equipment);
        $this->assertNull($exercise->motion);
        $this->assertNull($exercise->kinds);
        $this->assertSame((new LogTypeRules)->resolve([]), $exercise->log_type);

        $log = LiftLog::where('exercise_id', $exercise->id)->firstOrFail();
        $this->assertSame('static-hold', $log->log_type, 'The log keeps the log type it was sent with.');
    }

    #[Test]
    public function a_sync_create_with_only_a_log_type_writes_no_facts(): void
    {
        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Wall Sit',
            'canonical_name' => 'wall_sit',
            'log_type' => 'static-hold',
        ])->assertStatus(201);

        $exercise = Exercise::where('canonical_name', 'wall_sit')->firstOrFail();
        $this->assertNull($exercise->equipment);
        $this->assertNull($exercise->motion);
        $this->assertNull($exercise->kinds);
        $this->assertSame((new LogTypeRules)->resolve([]), $exercise->log_type);
    }

    #[Test]
    public function a_sync_create_writes_the_equipment_it_is_sent_and_nothing_from_a_log_type(): void
    {
        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Banded Row',
            'canonical_name' => 'banded_row',
            'equipment' => ['band'],
            'log_type' => 'cardio',
            'show_in_feed' => true,
        ])->assertStatus(201);

        $exercise = Exercise::where('canonical_name', 'banded_row')->firstOrFail();
        $this->assertSame(['band'], $exercise->equipment);
        $this->assertNull($exercise->kinds);
        $this->assertSame('banded', $exercise->log_type);
    }

    #[Test]
    public function a_sync_update_with_only_a_log_type_leaves_the_facts_alone(): void
    {
        $exercise = Exercise::factory()->create([
            'user_id' => $this->user->id,
            'canonical_name' => 'pull_apart',
            'equipment' => ['bench'],
        ]);

        $this->withHeaders($this->syncHeaders)->postJson('/api/sync/exercises', [
            'title' => 'Pull Apart',
            'canonical_name' => 'pull_apart',
            'log_type' => 'banded',
        ])->assertOk();

        $this->assertSame(['bench'], $exercise->refresh()->equipment);
    }

    #[Test]
    public function nothing_names_the_log_type_table_or_the_registries(): void
    {
        $migration = 'database/migrations/2026_12_01_190000_convert_own_exercise_log_type_overrides_to_facts.php';
        $pattern = '/'.implode('|', ['LogType'.'Facts', 'LogType'.'Registry', 'Category'.'Registry', 'log_types\.'.'json', 'categories\.'.'json']).'/';
        $naming = [];

        foreach (['app', 'database', 'config', 'routes', 'tests'] as $directory) {
            foreach (File::allFiles(base_path($directory)) as $file) {
                $path = str_replace(base_path().'/', '', $file->getRealPath());
                if ($file->getRealPath() === __FILE__ || $path === $migration || $file->getExtension() !== 'php') {
                    continue;
                }
                if (preg_match($pattern, File::get($file->getRealPath()))) {
                    $naming[] = $path;
                }
            }
        }

        $this->assertSame([], $naming);
        $this->assertFileDoesNotExist(base_path('app/ExerciseLibrary/LogType'.'Facts.php'));
        $this->assertFileDoesNotExist(base_path('app/ExerciseLibrary/LogType'.'Registry.php'));
        $this->assertStringNotContainsString('use App\\ExerciseLibrary\\LogType'.'Facts', File::get(base_path($migration)));
    }
}
