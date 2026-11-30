<?php

namespace Tests\Feature\Console;

use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * M1 S2 (#74): `prism:import-exercise-overlay` writes a gym's rows of `exercises` through the push's
 * service: it inserts a missing exercise, merges new aliases into an existing one, never resurrects a
 * removed one, and refuses a record key that is not a record field.
 */
class ImportPrismExerciseOverlayTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        $standard = Exercise::factory()->create([
            'canonical_name' => 'banded_push_up',
            'name' => 'Push-Up (Banded)',
            'user_id' => null,
            'equipment' => ['band'],
        ]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $standard->id, 'alias_name' => 'Banded Pushup']);

        $this->path = tempnam(sys_get_temp_dir(), 'gym-import');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    /**
     * @param  list<array{exercise_id: string, record: array<string, mixed>}>  $exercises
     */
    private function payload(array $exercises): void
    {
        file_put_contents($this->path, json_encode(['gym' => 'the-cove', 'exercises' => $exercises]));
    }

    private function feedRecord(string $exerciseId): ?array
    {
        $row = Exercise::withTrashed()->where('gym_id', 'the-cove')->where('canonical_name', $exerciseId)->sole();

        return app(GymExerciseRecordService::class)->feedRecord($row);
    }

    #[Test]
    public function it_inserts_missing_exercises_as_gym_rows(): void
    {
        $this->payload([
            ['exercise_id' => 'sandbag_shoulder', 'record' => ['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'aliases' => [' SB Shoulder ', 'sb shoulder'], 'equipment' => ['sandbag']]],
            ['exercise_id' => 'banded_push_up', 'record' => ['id' => 'banded_push_up', 'name' => 'Push-Up (Banded)', 'aliases' => ['Banded Pushup', 'Band PU'], 'equipment' => ['band']]],
        ]);

        $this->artisan('prism:import-exercise-overlay', ['path' => $this->path, '--no-interaction' => true])->assertSuccessful();

        $this->assertSame(['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'aliases' => ['SB Shoulder'], 'equipment' => ['sandbag']], $this->feedRecord('sandbag_shoulder'));
        $this->assertSame(['id' => 'banded_push_up', 'aliases' => ['Band PU']], $this->feedRecord('banded_push_up'));
    }

    #[Test]
    public function it_merges_new_aliases_into_existing_rows_and_leaves_everything_else(): void
    {
        $service = app(GymExerciseRecordService::class);
        $service->save('the-cove', 'banded_push_up', ['name' => 'Banded Push-Up', 'aliases' => ['Band PU'], 'equipment' => ['band', 'mat']], $service->standardRecordsFor(['banded_push_up'])['banded_push_up'], Carbon::now());

        $this->payload([
            ['exercise_id' => 'banded_push_up', 'record' => ['id' => 'banded_push_up', 'name' => 'Other Name', 'aliases' => ['band pu', 'banded pushup', 'BPU'], 'equipment' => ['band']]],
        ]);

        $this->artisan('prism:import-exercise-overlay', ['path' => $this->path, '--no-interaction' => true])->assertSuccessful();

        $this->assertSame(
            ['id' => 'banded_push_up', 'name' => 'Banded Push-Up', 'aliases' => ['Band PU', 'BPU'], 'equipment' => ['band', 'mat']],
            $this->feedRecord('banded_push_up'),
        );
    }

    #[Test]
    public function it_never_resurrects_a_removed_exercise(): void
    {
        app(GymExerciseRecordService::class)->remove('the-cove', 'sandbag_shoulder', Carbon::now());
        $this->payload([
            ['exercise_id' => 'sandbag_shoulder', 'record' => ['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'aliases' => ['SB']]],
        ]);

        $this->artisan('prism:import-exercise-overlay', ['path' => $this->path, '--no-interaction' => true])->assertSuccessful();

        $this->assertNull($this->feedRecord('sandbag_shoulder'));
    }

    #[Test]
    public function a_record_key_that_is_not_a_record_field_refuses_the_import(): void
    {
        $this->payload([
            ['exercise_id' => 'sandbag_shoulder', 'record' => ['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'aliases' => []]],
            ['exercise_id' => 'odd_lift', 'record' => ['id' => 'odd_lift', 'custom_notes' => 'x']],
        ]);

        $this->artisan('prism:import-exercise-overlay', ['path' => $this->path, '--no-interaction' => true])
            ->expectsOutputToContain('custom_notes')
            ->assertFailed();

        $this->assertSame(0, Exercise::withTrashed()->whereNotNull('gym_id')->count());
    }
}
