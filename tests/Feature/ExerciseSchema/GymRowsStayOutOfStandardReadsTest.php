<?php

namespace Tests\Feature\ExerciseSchema;

use App\ExerciseLibrary\ExerciseLibraryExportService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\Role;
use App\Models\User;
use App\Services\ExerciseMergeService;
use App\Sync\Models\Gym;
use App\Sync\Services\ExerciseResolverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * M1 S1 (#74): a gym's rows and a user's rows never reach a read of the standard library (the export
 * and the pull), a non-admin's exercise list, the log resolver or a merge. Since #80 the log resolver
 * takes a gym-only row one gym holds (by id, name or gym alias), never a gym's edit of a standard row. An admin's list holds
 * standard rows, every user's rows and every gym's rows.
 */
class GymRowsStayOutOfStandardReadsTest extends TestCase
{
    use RefreshDatabase;

    private Exercise $standard;

    private Exercise $gymEdit;

    private Exercise $gymOnly;

    private Exercise $otherUsersRow;

    protected function setUp(): void
    {
        parent::setUp();

        Role::factory()->create(['name' => 'Admin']);
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);

        $this->standard = Exercise::factory()->create([
            'canonical_name' => 'banded_push_up',
            'name' => 'Push-Up (Banded)',
            'log_type' => 'bodyweight',
        ]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $this->standard->id, 'alias_name' => 'Band Push-Up']);

        $this->gymEdit = Exercise::factory()->create([
            'canonical_name' => 'banded_push_up',
            'name' => 'Banded Push-Up',
            'gym_id' => 'flagship',
        ]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $this->gymEdit->id, 'alias_name' => 'Flagship Band Push']);

        $this->gymOnly = Exercise::factory()->create([
            'canonical_name' => 'flagship_sled_drag',
            'name' => 'Flagship Sled Drag',
            'gym_id' => 'flagship',
            'former_ids' => ['old_sled_drag'],
        ]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $this->gymOnly->id, 'alias_name' => 'Sled Pull']);

        $this->otherUsersRow = Exercise::factory()->create([
            'canonical_name' => 'my_squat',
            'name' => 'My Squat',
            'user_id' => User::factory()->create()->id,
        ]);
    }

    /**
     * @return list<int>
     */
    private function gymAndOtherUserIds(): array
    {
        return [$this->gymEdit->id, $this->gymOnly->id, $this->otherUsersRow->id];
    }

    #[Test]
    public function the_export_holds_only_standard_rows(): void
    {
        $export = app(ExerciseLibraryExportService::class);

        $this->assertSame(['banded_push_up'], array_column($export->standardExercises(), 'canonical_name'));
        $records = $export->standardRecords();
        $this->assertSame(['banded_push_up'], array_column($records, 'id'));
        $this->assertSame('Push-Up (Banded)', $records[0]['name']);
        $this->assertSame(['Band Push-Up'], $records[0]['aliases']);
        $this->assertSame([], $export->standardRecords(['flagship_sled_drag', 'my_squat']));
    }

    #[Test]
    public function the_pull_holds_only_standard_rows(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $response = $this->getJson('/api/sync/library')->assertOk();

        $this->assertSame(['banded_push_up'], array_column($response->json('records'), 'id'));
        $this->assertSame('Push-Up (Banded)', $response->json('records.0.name'));
    }

    #[Test]
    public function a_non_admin_who_sees_standard_exercises_never_sees_a_gym_row(): void
    {
        $athlete = User::factory()->create(['show_global_exercises' => true]);
        $own = Exercise::factory()->create(['canonical_name' => 'own_lunge', 'name' => 'Own Lunge', 'user_id' => $athlete->id]);

        $ids = Exercise::availableToUser($athlete->id)->pluck('id')->sort()->values()->all();

        $this->assertSame([$this->standard->id, $own->id], $ids);
    }

    #[Test]
    public function a_non_admin_who_hides_standard_exercises_never_sees_a_gym_row(): void
    {
        $athlete = User::factory()->create(['show_global_exercises' => false]);
        $own = Exercise::factory()->create(['canonical_name' => 'own_lunge', 'name' => 'Own Lunge', 'user_id' => $athlete->id]);

        $ids = Exercise::availableToUser($athlete->id)->pluck('id')->sort()->values()->all();

        $this->assertSame([$own->id], $ids);
    }

    #[Test]
    public function an_admin_sees_standard_rows_every_users_rows_and_every_gyms_rows(): void
    {
        $admin = User::factory()->create(['show_global_exercises' => false]);
        $admin->roles()->attach(Role::where('name', 'Admin')->first());

        $ids = Exercise::availableToUser($admin->id)->pluck('id')->sort()->values()->all();

        $this->assertSame(
            [$this->standard->id, $this->gymEdit->id, $this->gymOnly->id, $this->otherUsersRow->id],
            $ids,
        );
    }

    #[Test]
    public function the_log_resolver_takes_the_standard_row_and_never_a_gym_edit(): void
    {
        $athlete = User::factory()->create();
        $resolver = app(ExerciseResolverService::class);

        $this->assertTrue($resolver->resolve('Banded Push-Up', $athlete, null, 'banded_push_up')->is($this->standard));
        $this->assertTrue($resolver->resolve('Band Push-Up', $athlete, null, 'band_push_up')->is($this->standard));

        // #80: a gym-only exercise one gym holds is matched by id, name or gym alias.
        $this->assertTrue($resolver->resolve('Flagship Sled Drag', $athlete, null, 'flagship_sled_drag')->is($this->gymOnly));
        $this->assertTrue($resolver->resolve('Sled Pull', $athlete, null, 'sled_pull')->is($this->gymOnly));

        foreach ([
            ['Flagship Band Push', 'flagship_band_push'],
            ['Old Sled Drag', 'old_sled_drag'],
        ] as [$name, $canonical]) {
            $resolved = $resolver->resolve($name, $athlete, null, $canonical);

            $this->assertNotContains($resolved->id, $this->gymAndOtherUserIds(), "{$name} reached a gym or another user's row.");
            $this->assertSame($athlete->id, $resolved->user_id, "{$name} should become the athlete's own exercise.");
            $this->assertNull($resolved->gym_id);
        }
    }

    #[Test]
    public function a_gym_alias_never_hides_the_standard_alias_of_the_same_spelling(): void
    {
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $this->gymOnly->id, 'alias_name' => 'Plate Push']);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $this->standard->id, 'alias_name' => 'Plate Push']);

        $resolved = app(ExerciseResolverService::class)->resolve('Plate Push', User::factory()->create(), null, 'plate_push');

        $this->assertTrue($resolved->is($this->standard));
    }

    #[Test]
    public function the_sync_exercise_endpoint_never_answers_a_gym_rows_former_id(): void
    {
        $athlete = User::factory()->create();
        Sanctum::actingAs($athlete, ['*']);

        $response = $this->postJson('/api/sync/exercises', [
            'title' => 'Old Sled Drag',
            'canonical_name' => 'old_sled_drag',
            'log_type' => 'barbell',
        ])->assertCreated();

        $this->assertNotContains($response->json('exercise_id'), $this->gymAndOtherUserIds());
        $this->assertSame($athlete->id, Exercise::find($response->json('exercise_id'))->user_id);
    }

    #[Test]
    public function a_gym_row_is_neither_merged_nor_a_merge_target(): void
    {
        $merges = app(ExerciseMergeService::class);
        $athletesRow = Exercise::factory()->create([
            'canonical_name' => 'my_push_up',
            'name' => 'My Push-Up',
            'log_type' => 'bodyweight',
            'user_id' => User::factory()->create()->id,
        ]);

        $this->assertFalse($merges->canBeMerged($this->gymEdit));
        $this->assertFalse($this->gymEdit->canBeMergedByAdmin());
        $this->assertSame([$this->standard->id], $merges->getPotentialTargets($athletesRow)->pluck('id')->all());
        $this->assertFalse($athletesRow->isCompatibleForMerge($this->gymEdit));
    }
}
