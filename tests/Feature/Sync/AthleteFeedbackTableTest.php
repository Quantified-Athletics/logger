<?php

namespace Tests\Feature\Sync;

use App\Models\User;
use App\Sync\Models\AthleteFeedback;
use App\Sync\Models\Gym;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Athlete feedback is kept per device, day and track (issue #179, S1).
 */
class AthleteFeedbackTableTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_ID = '6f1c2b8e-3d4a-4e5f-9a1b-2c3d4e5f6a7b';

    public function test_table_has_the_frozen_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('athlete_feedback', [
            'id', 'device_id', 'user_id', 'gym_id', 'program_uuid', 'workout_id', 'workout_uuid',
            'date', 'track', 'comment', 'reactions', 'context', 'created_at', 'updated_at',
        ]));
    }

    public function test_device_date_and_track_are_unique_together(): void
    {
        $uniqueColumns = array_map(
            fn (array $index): array => $index['columns'],
            array_filter(Schema::getIndexes('athlete_feedback'), fn (array $index): bool => $index['unique'] && ! $index['primary']),
        );

        $this->assertContains(['device_id', 'date', 'track'], $uniqueColumns);
    }

    public function test_user_and_gym_program_workout_are_indexed(): void
    {
        $indexedColumns = array_map(fn (array $index): array => $index['columns'], Schema::getIndexes('athlete_feedback'));

        $this->assertContains(['user_id'], $indexedColumns);
        $this->assertContains(['gym_id', 'program_uuid', 'workout_uuid'], $indexedColumns);
    }

    public function test_a_second_row_for_the_same_device_date_and_track_is_refused(): void
    {
        $this->createFeedback();

        $this->expectException(QueryException::class);

        $this->createFeedback(['comment' => 'Again']);
    }

    public function test_another_track_date_or_device_may_hold_its_own_row(): void
    {
        $this->createFeedback();
        $this->createFeedback(['track' => 'endurance']);
        $this->createFeedback(['date' => '2026-12-16']);
        $this->createFeedback(['device_id' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d']);

        $this->assertSame(4, AthleteFeedback::query()->count());
    }

    public function test_casts_date_reactions_and_context(): void
    {
        $reactions = [
            '0' => ['exerciseName' => 'Back Squat', 'originalName' => null, 'reaction' => 'up'],
            '3' => ['exerciseName' => 'Row', 'originalName' => 'Erg Row', 'reaction' => 'down'],
        ];
        $context = ['app' => 'athlete', 'version' => '1.2.3', 'nested' => ['a' => 1]];

        $feedback = $this->createFeedback(['reactions' => $reactions, 'context' => $context])->fresh();

        $this->assertInstanceOf(CarbonInterface::class, $feedback->date);
        $this->assertSame('2026-12-15', $feedback->date->toDateString());
        $this->assertSame($reactions, $feedback->reactions);
        $this->assertSame($context, $feedback->context);
    }

    public function test_optional_columns_may_be_null(): void
    {
        $feedback = AthleteFeedback::query()->create([
            'device_id' => self::DEVICE_ID,
            'date' => '2026-12-15',
            'track' => 'strength',
        ])->fresh();

        $this->assertNull($feedback->user_id);
        $this->assertNull($feedback->gym_id);
        $this->assertNull($feedback->program_uuid);
        $this->assertNull($feedback->workout_id);
        $this->assertNull($feedback->workout_uuid);
        $this->assertNull($feedback->comment);
        $this->assertNull($feedback->reactions);
        $this->assertNull($feedback->context);
    }

    public function test_deleting_a_user_nulls_the_link_and_keeps_the_feedback(): void
    {
        $user = User::factory()->create();
        $feedback = $this->createFeedback(['user_id' => $user->id]);

        $this->assertTrue($feedback->user->is($user));

        $user->forceDelete();

        $this->assertNull($feedback->fresh()->user_id);
    }

    public function test_deleting_a_gym_nulls_the_link_and_keeps_the_feedback(): void
    {
        $gym = Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        $feedback = $this->createFeedback(['gym_id' => $gym->id]);

        $this->assertTrue($feedback->gym->is($gym));

        $gym->delete();

        $this->assertNull($feedback->fresh()->gym_id);
    }

    /** MySQL refuses a longer identifier, and SQLite, which these tests run on, does not. */
    public function test_index_names_fit_the_mysql_identifier_limit(): void
    {
        foreach (Schema::getIndexes('athlete_feedback') as $index) {
            $this->assertLessThanOrEqual(64, strlen($index['name']), "{$index['name']} is too long for MySQL");
        }
        foreach (Schema::getForeignKeys('athlete_feedback') as $foreignKey) {
            $this->assertLessThanOrEqual(64, strlen((string) $foreignKey['name']), "{$foreignKey['name']} is too long for MySQL");
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createFeedback(array $overrides = []): AthleteFeedback
    {
        return AthleteFeedback::query()->create(array_merge([
            'device_id' => self::DEVICE_ID,
            'date' => '2026-12-15',
            'track' => 'strength',
            'comment' => 'Felt strong',
        ], $overrides));
    }
}
