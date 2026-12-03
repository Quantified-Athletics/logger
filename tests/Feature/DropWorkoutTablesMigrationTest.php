<?php

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #148 S3: workouts are retired, so their tables go. One migration drops `lift_logs.workout_id` with its
 * foreign key, then `workout_exercises`, `exercise_matching_aliases` and `workouts`. A lift log that was
 * logged from a workout stays and only loses the link. Rolling back recreates the tables and the column empty.
 *
 * Tests that seed workout rows roll the migration back first, so the tables are there, and write the rows
 * with the query builder: the models are gone.
 */
class DropWorkoutTablesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_03_180000_drop_workout_tables.php';

    private const DROPPED_TABLES = ['workout_exercises', 'exercise_matching_aliases', 'workouts'];

    private function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    private function user(): int
    {
        return DB::table('users')->insertGetId([
            'name' => 'Athlete',
            'email' => 'athlete@example.com',
            'password' => 'secret',
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ]);
    }

    private function exercise(int $userId): int
    {
        return DB::table('exercises')->insertGetId([
            'name' => 'Back Squat',
            'canonical_name' => 'back_squat',
            'user_id' => $userId,
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ]);
    }

    #[Test]
    public function the_tables_and_the_column_are_gone_once_the_migrations_have_run(): void
    {
        foreach (self::DROPPED_TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} is still there.");
        }
        $this->assertFalse(Schema::hasColumn('lift_logs', 'workout_id'));
        $this->assertTrue(Schema::hasTable('lift_logs'));
    }

    #[Test]
    public function a_lift_log_logged_from_a_workout_stays_and_loses_only_the_link(): void
    {
        $this->migration()->down();
        $userId = $this->user();
        $exerciseId = $this->exercise($userId);
        $workoutId = DB::table('workouts')->insertGetId([
            'user_id' => $userId,
            'name' => 'Leg Day',
            'wod_syntax' => '[[Back Squat]]: 5x5',
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ]);
        DB::table('workout_exercises')->insert([
            'workout_id' => $workoutId,
            'exercise_id' => $exerciseId,
            'order' => 1,
            'scheme' => '5x5',
        ]);
        DB::table('exercise_matching_aliases')->insert(['exercise_id' => $exerciseId, 'alias' => 'BS']);
        $logId = DB::table('lift_logs')->insertGetId([
            'user_id' => $userId,
            'exercise_id' => $exerciseId,
            'workout_id' => $workoutId,
            'comments' => 'From the workout',
            'logged_at' => '2026-11-20 08:00:00',
            'created_at' => '2026-11-20 08:00:00',
            'updated_at' => '2026-11-20 08:00:00',
        ]);

        $this->migration()->up();

        foreach (self::DROPPED_TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} is still there.");
        }
        $this->assertFalse(Schema::hasColumn('lift_logs', 'workout_id'));
        $log = DB::table('lift_logs')->where('id', $logId)->first();
        $this->assertNotNull($log);
        $this->assertSame('From the workout', $log->comments);
        $this->assertSame($exerciseId, (int) $log->exercise_id);
        $this->assertSame('2026-11-20 08:00:00', $log->updated_at);
        $this->assertSame(1, DB::table('exercises')->where('id', $exerciseId)->count());
    }

    #[Test]
    public function running_it_again_changes_nothing(): void
    {
        $this->migration()->up();

        $this->assertFalse(Schema::hasTable('workouts'));
        $this->assertFalse(Schema::hasColumn('lift_logs', 'workout_id'));
    }

    #[Test]
    public function rolling_back_recreates_the_tables_and_the_column_empty_with_their_structure(): void
    {
        $userId = $this->user();
        $exerciseId = $this->exercise($userId);
        $logId = DB::table('lift_logs')->insertGetId([
            'user_id' => $userId,
            'exercise_id' => $exerciseId,
            'logged_at' => '2026-11-20 08:00:00',
        ]);

        $this->migration()->down();

        $this->assertSame(
            ['id', 'user_id', 'name', 'description', 'notes', 'wod_syntax', 'is_public', 'tags', 'times_used', 'created_at', 'updated_at'],
            Schema::getColumnListing('workouts'),
        );
        $this->assertSame(
            ['id', 'workout_id', 'exercise_id', 'order', 'scheme', 'created_at', 'updated_at'],
            Schema::getColumnListing('workout_exercises'),
        );
        $this->assertSame(
            ['id', 'exercise_id', 'alias', 'created_at', 'updated_at'],
            Schema::getColumnListing('exercise_matching_aliases'),
        );
        $this->assertTrue(Schema::hasColumn('lift_logs', 'workout_id'));
        foreach (self::DROPPED_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count(), "{$table} is not empty.");
        }
        $this->assertNull(DB::table('lift_logs')->where('id', $logId)->value('workout_id'));

        $foreignKeys = collect(Schema::getForeignKeys('lift_logs'))->firstWhere('columns', ['workout_id']);
        $this->assertNotNull($foreignKeys, 'lift_logs.workout_id has no foreign key.');
        $this->assertSame('workouts', $foreignKeys['foreign_table']);
        $this->assertSame('set null', strtolower($foreignKeys['on_delete']));

        $this->migration()->up();

        $this->assertFalse(Schema::hasTable('workouts'));
        $this->assertFalse(Schema::hasColumn('lift_logs', 'workout_id'));
        $this->assertSame(1, DB::table('lift_logs')->where('id', $logId)->count());
    }
}
