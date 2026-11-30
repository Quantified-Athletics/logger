<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * M1 S1 (#74): every exercise row has an explicit owner. A row belongs to a user (`user_id`), to a
 * gym (`gym_id`) or to nobody (a standard exercise), never to both. `owner_key` names the owner, and
 * `(owner_key, canonical_name)` is unique.
 */
class ExerciseOwnerTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
    }

    private function exercise(string $canonicalName, ?int $userId = null, ?string $gymId = null): Exercise
    {
        return Exercise::factory()->create([
            'canonical_name' => $canonicalName,
            'name' => ucfirst(str_replace('_', ' ', $canonicalName)).' '.uniqid(),
            'user_id' => $userId,
            'gym_id' => $gymId,
        ]);
    }

    #[Test]
    public function the_owner_key_names_the_rows_owner(): void
    {
        $user = User::factory()->create();

        $standard = $this->exercise('back_squat');
        $gymRow = $this->exercise('back_squat', gymId: 'flagship');
        $userRow = $this->exercise('back_squat', userId: $user->id);

        $this->assertSame('standard', $standard->fresh()->owner_key);
        $this->assertSame('gym:flagship', $gymRow->fresh()->owner_key);
        $this->assertSame("user:{$user->id}", $userRow->fresh()->owner_key);
    }

    #[Test]
    public function the_same_canonical_name_under_different_owners_is_accepted(): void
    {
        $user = User::factory()->create();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);

        $this->exercise('banded_push_up');
        $this->exercise('banded_push_up', gymId: 'flagship');
        $this->exercise('banded_push_up', gymId: 'the-cove');
        $this->exercise('banded_push_up', userId: $user->id);

        $this->assertSame(4, Exercise::query()->where('canonical_name', 'banded_push_up')->count());
    }

    #[Test]
    public function two_standard_rows_with_the_same_canonical_name_are_refused(): void
    {
        $this->exercise('back_squat');

        $this->expectException(QueryException::class);
        $this->exercise('back_squat');
    }

    #[Test]
    public function two_rows_of_one_gym_with_the_same_canonical_name_are_refused(): void
    {
        $this->exercise('back_squat', gymId: 'flagship');

        $this->expectException(QueryException::class);
        $this->exercise('back_squat', gymId: 'flagship');
    }

    #[Test]
    public function two_rows_of_one_user_with_the_same_canonical_name_are_refused(): void
    {
        $user = User::factory()->create();
        $this->exercise('my_squat', userId: $user->id);

        $this->expectException(QueryException::class);
        $this->exercise('my_squat', userId: $user->id);
    }

    #[Test]
    public function a_soft_deleted_row_still_holds_its_owner_and_canonical_name(): void
    {
        $this->exercise('back_squat', gymId: 'flagship')->delete();

        $this->expectException(QueryException::class);
        $this->exercise('back_squat', gymId: 'flagship');
    }

    #[Test]
    public function the_old_name_and_user_index_is_gone(): void
    {
        $this->assertFalse(Schema::hasIndex('exercises', 'unique_exercise_name_per_scope'));
        $this->assertTrue(Schema::hasIndex('exercises', ['owner_key', 'canonical_name'], 'unique'));
    }

    #[Test]
    public function the_model_refuses_a_row_owned_by_both_a_user_and_a_gym(): void
    {
        $user = User::factory()->create();

        $this->expectException(\InvalidArgumentException::class);
        $this->exercise('back_squat', userId: $user->id, gymId: 'flagship');
    }

    #[Test]
    public function the_model_refuses_giving_a_users_row_a_gym(): void
    {
        $user = User::factory()->create();
        $row = $this->exercise('my_squat', userId: $user->id);

        try {
            $row->update(['gym_id' => 'flagship']);
            $this->fail('A row owned by both a user and a gym was saved.');
        } catch (\InvalidArgumentException) {
            $this->assertNull($row->fresh()->gym_id);
        }
    }

    #[Test]
    public function the_database_refuses_a_row_owned_by_both_a_user_and_a_gym(): void
    {
        $user = User::factory()->create();
        $this->assertTrue(Schema::hasColumn('exercises', 'gym_id'));

        $this->expectException(QueryException::class);
        DB::table('exercises')->insert([
            'name' => 'Both',
            'canonical_name' => 'both',
            'log_type' => 'barbell',
            'user_id' => $user->id,
            'gym_id' => 'flagship',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function deleting_a_gym_deletes_its_rows(): void
    {
        $this->exercise('back_squat', gymId: 'flagship');

        $this->gym->delete();

        $this->assertSame(0, Exercise::withTrashed()->where('canonical_name', 'back_squat')->count());
    }

    #[Test]
    public function the_standard_scope_holds_only_rows_without_an_owner(): void
    {
        $user = User::factory()->create();
        $standard = $this->exercise('back_squat');
        $gymRow = $this->exercise('back_squat', gymId: 'flagship');
        $userRow = $this->exercise('my_squat', userId: $user->id);

        $this->assertSame([$standard->id], Exercise::query()->standard()->pluck('id')->all());
        $this->assertSame([$standard->id], Exercise::query()->global()->pluck('id')->all());
        $this->assertSame([$standard->id], Exercise::query()->onlyGlobal()->pluck('id')->all());

        $this->assertTrue($standard->isStandard());
        $this->assertTrue($standard->isGlobal());
        $this->assertFalse($gymRow->isStandard());
        $this->assertFalse($gymRow->isGlobal());
        $this->assertFalse($userRow->isStandard());
        $this->assertTrue($gymRow->isGymOwned());
        $this->assertFalse($userRow->isGymOwned());
    }

    #[Test]
    public function the_standard_scope_keeps_its_rows_apart_from_an_or_that_follows_it(): void
    {
        $user = User::factory()->create();
        $standard = $this->exercise('back_squat');
        $this->exercise('back_squat', gymId: 'flagship');
        $userRow = $this->exercise('my_squat', userId: $user->id);

        $ids = Exercise::query()->standardOrOwnedBy($user->id)->orderBy('id')->pluck('id')->all();

        $this->assertSame([$standard->id, $userRow->id], $ids);
    }

    #[Test]
    public function the_migration_rolls_back_to_the_name_and_user_index_and_comes_back(): void
    {
        $user = User::factory()->create();
        $standard = $this->exercise('back_squat');
        $userRow = $this->exercise('back_squat', userId: $user->id);

        $migration = require base_path('database/migrations/2026_11_30_120000_add_gym_owner_to_exercises_table.php');
        $migration->down();

        $this->assertFalse(Schema::hasColumn('exercises', 'gym_id'));
        $this->assertFalse(Schema::hasColumn('exercises', 'owner_key'));
        $this->assertTrue(Schema::hasIndex('exercises', 'unique_exercise_name_per_scope'));
        $this->assertSame(2, Exercise::query()->where('canonical_name', 'back_squat')->count());

        $migration->up();

        $this->assertSame('standard', $standard->fresh()->owner_key);
        $this->assertSame("user:{$user->id}", $userRow->fresh()->owner_key);
        $this->assertFalse(Schema::hasIndex('exercises', 'unique_exercise_name_per_scope'));
    }
}
