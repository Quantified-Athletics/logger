<?php

namespace Tests\Feature\Sync;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PersonalRecord;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CarryLogTypeMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_retypes_and_purges_history_without_creating_splits(): void
    {
        $user = User::factory()->create();

        // 1. Existing carry exercise (non-split)
        $farmersEx = Exercise::factory()->create([
            'name' => "Farmer's Carry",
            'canonical_name' => 'farmers_carry',
            'log_type' => 'weighted-carry',
        ]);

        $farmersLog = LiftLog::create([
            'user_id' => $user->id,
            'exercise_id' => $farmersEx->id,
            'log_type' => 'weighted-carry',
            'logged_at' => now(),
        ]);

        $farmersSet = LiftSet::create([
            'lift_log_id' => $farmersLog->id,
            'weight' => 50,
            'unit' => 'lbs',
            'time' => 30,
        ]);

        $farmersPr = PersonalRecord::create([
            'user_id' => $user->id,
            'exercise_id' => $farmersEx->id,
            'lift_log_id' => $farmersLog->id,
            'pr_type' => 'time',
            'value' => 30,
            'achieved_at' => now(),
        ]);

        // 2. Retired original split exercise
        $retiredEx = Exercise::factory()->create([
            'name' => 'Mixed Rack Carry',
            'canonical_name' => 'mixed_rack_carry',
            'log_type' => 'weighted-carry',
        ]);

        $retiredLog = LiftLog::create([
            'user_id' => $user->id,
            'exercise_id' => $retiredEx->id,
            'log_type' => 'weighted-carry',
            'logged_at' => now(),
        ]);

        $retiredSet = LiftSet::create([
            'lift_log_id' => $retiredLog->id,
            'weight' => 40,
            'unit' => 'lbs',
            'time' => 20,
        ]);

        // 3. Genuine static hold (must be UNTOUCHED)
        $plankEx = Exercise::factory()->create([
            'name' => 'Plank',
            'canonical_name' => 'plank',
            'log_type' => 'static-hold',
        ]);

        $plankLog = LiftLog::create([
            'user_id' => $user->id,
            'exercise_id' => $plankEx->id,
            'log_type' => 'static-hold',
            'logged_at' => now(),
        ]);

        $plankSet = LiftSet::create([
            'lift_log_id' => $plankLog->id,
            'weight' => 0,
            'time' => 60,
        ]);

        // The migration predates D1 (#71) and writes exercises.exercise_type; put the dropped column back
        Schema::table('exercises', function (Blueprint $table) {
            $table->string('exercise_type', 50)->nullable();
        });
        // It writes exercises.log_type too, which #141 S6 drops; put that back, empty
        (require base_path('database/migrations/2026_12_02_220000_drop_log_type_from_exercises_table.php'))->down();

        // Run the migration
        $migration = include database_path('migrations/2026_09_04_113405_retype_carry_exercises_create_splits_and_purge_history.php');
        $migration->up();

        // (a) farmers_carry re-typed to load_output + weighted-carry-2-kb
        $farmersEx->refresh();
        $this->assertEquals('load_output', $farmersEx->strategyTypeName());
        $this->assertEquals('weighted-carry-2-kb', $farmersEx->getAttributes()['log_type'], 'The migration writes the stored column of its era.');

        // (b) The six split defs are NO LONGER created by this migration. They were moved to
        // GlobalExercisesSeeder (see that seeder's seedCarrySplitExercises()), because they are
        // baseline reference data rather than a transformation of existing rows, and seeding
        // them from the migration polluted the RefreshDatabase test database. This migration is
        // now only responsible for re-typing existing carry rows and purging retired history, so
        // we assert the split defs were NOT created here.
        $this->assertNull(Exercise::where('canonical_name', 'mixed_rack_carry_kb')->first());

        // (c) History for carry exercises PURGED (soft-deleted)
        $this->assertSoftDeleted('lift_logs', ['id' => $farmersLog->id]);
        $this->assertSoftDeleted('lift_sets', ['id' => $farmersSet->id]);
        $this->assertSoftDeleted('personal_records', ['id' => $farmersPr->id]);

        $this->assertSoftDeleted('lift_logs', ['id' => $retiredLog->id]);
        $this->assertSoftDeleted('lift_sets', ['id' => $retiredSet->id]);

        // (d) Genuine static hold UNTOUCHED
        $plankEx->refresh();
        $this->assertEquals('static_hold', $plankEx->strategyTypeName());
        $this->assertEquals('static-hold', $plankEx->log_type);
        $this->assertNotSoftDeleted('lift_logs', ['id' => $plankLog->id]);
        $this->assertNotSoftDeleted('lift_sets', ['id' => $plankSet->id]);
    }
}
