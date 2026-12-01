<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * M1 S2 (#74): a gym's exercises are rows of `exercises` owned by the gym. Prism's push and changes
 * feed keep their wire shape: a gym-only record goes in and comes back whole, a whole record pushed on a
 * standard id is stored and fed back as what differs from the standard record, and a removal
 * soft-deletes the row and feeds `record: null`.
 */
class GymExerciseRowsTest extends TestCase
{
    use RefreshDatabase;

    private Exercise $standard;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->standard = Exercise::factory()->create([
            'canonical_name' => 'banded_push_up',
            'name' => 'Push-Up (Banded)',
            'user_id' => null,
            'log_type' => 'banded_resistance',
            'equipment' => ['band'],
            'primary_muscles' => ['chest'],
            'primary_movements' => ['push'],
            'modalities' => ['strength'],
        ]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $this->standard->id, 'alias_name' => 'Banded Pushup']);
    }

    /**
     * @param  list<array{exercise_id: string, record: array<string, mixed>}>  $upserts
     * @param  list<array{exercise_id: string}>  $removals
     */
    private function push(string $gym, array $upserts, array $removals = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->postJson("/api/sync/prism/{$gym}/exercises", ['upserts' => $upserts, 'removals' => $removals]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function feedExercises(string $gym): array
    {
        return $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->getJson("/api/sync/prism/{$gym}/changes")
            ->assertOk()
            ->json('exercises');
    }

    /**
     * The raw JSON of the feed's one record, so key order and value types count.
     */
    private function feedRecordJson(string $gym, string $exerciseId): string
    {
        $raw = $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->getJson("/api/sync/prism/{$gym}/changes")
            ->assertOk()
            ->getContent();

        foreach (json_decode($raw)->exercises as $exercise) {
            if ($exercise->exercise_id === $exerciseId) {
                return json_encode($exercise->record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }

        $this->fail("The feed has no {$exerciseId}.");
    }

    #[Test]
    public function a_gym_only_record_goes_in_and_comes_back_byte_for_byte(): void
    {
        $record = [
            'id' => 'sandbag_shoulder',
            'name' => 'Sandbag Shoulder',
            'aliases' => ['Sandbag To Shoulder', 'SB Shoulder'],
            'equipment' => ['sandbag'],
            'primaryMuscles' => ['glutes', 'back'],
            'coreMuscles' => [],
            'primaryMovements' => ['hinge'],
            'coreMovements' => [],
            'modalities' => ['strength'],
            'video' => 'https://example.test/sandbag',
        ];

        $response = $this->push('flagship', [['exercise_id' => 'sandbag_shoulder', 'record' => $record]]);

        $response->assertOk()->assertJson(['status' => 'ok']);
        $this->assertSame(['status', 'updated_at'], array_keys($response->json()));

        $row = Exercise::query()->where('gym_id', 'flagship')->where('canonical_name', 'sandbag_shoulder')->sole();
        $this->assertSame('Sandbag Shoulder', $row->name);
        $this->assertSame(['sandbag'], $row->equipment);
        $this->assertNull($row->user_id);
        $this->assertSame('bodyweight', $row->log_type, 'A gym row resolves its log type on its record (#83).');
        $this->assertNull($row->log_type_override, 'A gym row takes no default override.');

        $this->assertSame(
            json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $this->feedRecordJson('flagship', 'sandbag_shoulder'),
        );

        $feed = $this->feedExercises('flagship');
        $this->assertCount(1, $feed);
        $this->assertSame(['exercise_id', 'record', 'deleted_at', 'updated_at'], array_keys($feed[0]));
        $this->assertNull($feed[0]['deleted_at']);
        $this->assertSame($row->updated_at->toIso8601String(), $feed[0]['updated_at']);
    }

    #[Test]
    public function a_whole_record_pushed_on_a_standard_id_is_stored_and_fed_back_as_its_diff(): void
    {
        $whole = [
            'id' => 'banded_push_up',
            'name' => 'Banded Push-Up',
            'aliases' => ['Banded Pushup', 'push-up (banded)', 'Band Push Up'],
            'logType' => 'banded_resistance',
            'equipment' => ['band'],
            'primaryMuscles' => ['chest', 'triceps'],
            'coreMuscles' => [],
            'primaryMovements' => ['push'],
            'modalities' => ['strength'],
        ];

        $this->push('flagship', [['exercise_id' => 'banded_push_up', 'record' => $whole]])->assertOk();

        $row = Exercise::query()->where('gym_id', 'flagship')->where('canonical_name', 'banded_push_up')->sole();
        $this->assertSame('Banded Push-Up', $row->name);
        $this->assertSame(['chest', 'triceps'], $row->primary_muscles);
        $this->assertNull($row->equipment, 'A field equal to the standard is not the gym\'s.');
        $this->assertNull($row->log_type_override);
        $this->assertSame('banded_resistance', $row->log_type, 'The standard\'s override, resolved on the gym row (#83).');
        $this->assertNull($row->modalities);
        $this->assertSame(['Band Push Up'], $row->aliases()->pluck('alias_name')->all());
        $this->assertSame(1, Exercise::query()->standard()->where('canonical_name', 'banded_push_up')->count());

        $this->assertSame([
            'id' => 'banded_push_up',
            'name' => 'Banded Push-Up',
            'aliases' => ['Band Push Up'],
            'primaryMuscles' => ['chest', 'triceps'],
        ], $this->feedExercises('flagship')[0]['record']);
    }

    #[Test]
    public function a_record_equal_to_the_standard_is_fed_back_as_its_id_and_no_aliases(): void
    {
        $whole = [
            'id' => 'banded_push_up',
            'name' => 'Push-Up (Banded)',
            'aliases' => ['Banded Pushup'],
            'logType' => 'banded_resistance',
            'equipment' => ['band'],
            'primaryMuscles' => ['chest'],
            'primaryMovements' => ['push'],
            'modalities' => ['strength'],
        ];

        $this->push('flagship', [['exercise_id' => 'banded_push_up', 'record' => $whole]])->assertOk();

        $row = Exercise::query()->where('gym_id', 'flagship')->sole();
        $this->assertNull($row->name);
        $this->assertSame(['id' => 'banded_push_up', 'aliases' => []], $this->feedExercises('flagship')[0]['record']);
    }

    #[Test]
    public function a_second_push_replaces_the_gyms_fields_and_spellings(): void
    {
        $this->push('flagship', [['exercise_id' => 'banded_push_up', 'record' => [
            'id' => 'banded_push_up', 'name' => 'Banded Push-Up', 'aliases' => ['Band Push Up'], 'equipment' => ['band', 'mat'],
        ]]])->assertOk();

        $this->push('flagship', [['exercise_id' => 'banded_push_up', 'record' => [
            'id' => 'banded_push_up', 'name' => 'Push-Up (Banded)', 'aliases' => ['BPU'], 'equipment' => ['band'],
        ]]])->assertOk();

        $row = Exercise::query()->where('gym_id', 'flagship')->sole();
        $this->assertNull($row->name);
        $this->assertNull($row->equipment);
        $this->assertSame(['id' => 'banded_push_up', 'aliases' => ['BPU']], $this->feedExercises('flagship')[0]['record']);
    }

    #[Test]
    public function a_removal_soft_deletes_the_row_and_the_feed_sends_a_null_record(): void
    {
        $this->push('flagship', [['exercise_id' => 'sandbag_shoulder', 'record' => ['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'aliases' => []]]])->assertOk();

        $response = $this->push('flagship', [], [['exercise_id' => 'sandbag_shoulder']]);
        $response->assertOk();

        $row = Exercise::withTrashed()->where('gym_id', 'flagship')->sole();
        $this->assertTrue($row->trashed());
        $this->assertSame($row->deleted_at->toIso8601String(), $response->json('updated_at'));

        $feed = $this->feedExercises('flagship');
        $this->assertCount(1, $feed);
        $this->assertSame('sandbag_shoulder', $feed[0]['exercise_id']);
        $this->assertNull($feed[0]['record']);
        $this->assertSame($row->deleted_at->toIso8601String(), $feed[0]['deleted_at']);
    }

    #[Test]
    public function removing_an_id_the_gym_never_pushed_still_sends_a_tombstone(): void
    {
        $this->push('flagship', [], [['exercise_id' => 'never_pushed']])->assertOk();

        $feed = $this->feedExercises('flagship');
        $this->assertCount(1, $feed);
        $this->assertSame('never_pushed', $feed[0]['exercise_id']);
        $this->assertNull($feed[0]['record']);
        $this->assertNotNull($feed[0]['deleted_at']);
    }

    #[Test]
    public function pushing_a_removed_exercise_again_restores_it(): void
    {
        $this->push('flagship', [], [['exercise_id' => 'sandbag_shoulder']])->assertOk();
        $this->push('flagship', [['exercise_id' => 'sandbag_shoulder', 'record' => ['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'aliases' => ['SB']]]])->assertOk();

        $row = Exercise::withTrashed()->where('gym_id', 'flagship')->sole();
        $this->assertFalse($row->trashed());

        $feed = $this->feedExercises('flagship');
        $this->assertNull($feed[0]['deleted_at']);
        $this->assertSame(['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'aliases' => ['SB']], $feed[0]['record']);
    }

    #[Test]
    public function the_answer_is_the_newest_timestamp_of_the_rows_it_touched(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $this->push('flagship', [['exercise_id' => 'a_lift', 'record' => ['id' => 'a_lift', 'name' => 'A Lift', 'aliases' => []]]])->assertOk();

        Carbon::setTestNow('2026-11-30 10:05:00');
        $response = $this->push('flagship', [['exercise_id' => 'b_lift', 'record' => ['id' => 'b_lift', 'name' => 'B Lift', 'aliases' => []]]]);

        $this->assertSame(Carbon::parse('2026-11-30 10:05:00')->toIso8601String(), $response->json('updated_at'));
        Carbon::setTestNow();
    }

    #[Test]
    public function a_record_key_that_is_not_a_record_field_refuses_the_batch_naming_the_key(): void
    {
        $response = $this->push('flagship', [
            ['exercise_id' => 'sandbag_shoulder', 'record' => ['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'aliases' => []]],
            ['exercise_id' => 'banded_push_up', 'record' => ['id' => 'banded_push_up', 'custom_notes' => 'Low bar']],
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('custom_notes', $response->getContent());
        $this->assertSame(0, Exercise::withTrashed()->whereNotNull('gym_id')->count());
    }

    #[Test]
    public function each_gym_has_its_own_rows_and_its_own_feed(): void
    {
        $this->push('flagship', [['exercise_id' => 'banded_push_up', 'record' => ['id' => 'banded_push_up', 'name' => 'Banded Push-Up', 'aliases' => []]]])->assertOk();
        $this->push('the-cove', [['exercise_id' => 'banded_push_up', 'record' => ['id' => 'banded_push_up', 'name' => 'Cove Push-Up', 'aliases' => []]]])->assertOk();

        $this->assertSame('Banded Push-Up', $this->feedExercises('flagship')[0]['record']['name']);
        $this->assertSame('Cove Push-Up', $this->feedExercises('the-cove')[0]['record']['name']);
        $this->assertCount(1, $this->feedExercises('the-cove'));
    }

    #[Test]
    public function the_feed_sends_only_rows_changed_since_the_cursor(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $this->push('flagship', [['exercise_id' => 'a_lift', 'record' => ['id' => 'a_lift', 'name' => 'A Lift', 'aliases' => []]]])->assertOk();
        Carbon::setTestNow('2026-11-30 11:00:00');
        $this->push('flagship', [['exercise_id' => 'b_lift', 'record' => ['id' => 'b_lift', 'name' => 'B Lift', 'aliases' => []]]])->assertOk();
        Carbon::setTestNow();

        $response = $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->getJson('/api/sync/prism/flagship/changes?since='.urlencode('2026-11-30T10:30:00+00:00'))
            ->assertOk();

        $this->assertSame(['b_lift'], array_column($response->json('exercises'), 'exercise_id'));
        $this->assertSame(Carbon::parse('2026-11-30 11:00:00')->toIso8601String(), $response->json('cursor'));
    }
}
