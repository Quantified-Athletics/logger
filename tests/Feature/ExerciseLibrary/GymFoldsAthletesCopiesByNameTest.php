<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PersonalRecord;
use App\Models\Role;
use App\Models\User;
use App\Services\PRRecalculationService;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #110 S2: promoting a gym-only exercise, or merging it into another standard exercise, also folds each
 * athlete's own live exercise whose name equals, without case and trimmed, the gym exercise's name or one of
 * its gym aliases. Their logs move, their PRs are rebuilt, they get their own alias, and the success
 * message counts the folded copies. A copy with another name is not touched.
 */
class GymFoldsAthletesCopiesByNameTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);

        $this->editor = User::factory()->create();
        $this->editor->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$this->editor->email]]);
    }

    private function gymFacePull(): Exercise
    {
        return app(GymExerciseRecordService::class)->save('flagship', 'face_pull', [
            'id' => 'face_pull',
            'name' => 'Face Pull',
            'aliases' => ['Rope Face Pull'],
            'equipment' => ['cable'],
        ], null, Carbon::now(), ExerciseLibraryChangeSource::Prism)->refresh();
    }

    private function standardRearDeltPull(): Exercise
    {
        app(ExerciseLibraryOpsService::class)->apply(['ops' => [[
            'op' => 'add',
            'id' => 'rear_delt_pull',
            'set' => ['name' => 'Rear Delt Pull', 'equipment' => ['cable']],
            'reason' => 'new',
        ]]], false, ExerciseLibraryChangeSource::Command);

        return Exercise::query()->standard()->where('canonical_name', 'rear_delt_pull')->sole();
    }

    private function copy(User $athlete, string $name, string $id, string $logType): Exercise
    {
        return Exercise::factory()->create([
            'name' => $name,
            'canonical_name' => $id,
            'user_id' => $athlete->id,
            'log_type' => $logType,
        ]);
    }

    private function logWithPr(Exercise $exercise, User $athlete): LiftLog
    {
        $log = LiftLog::create([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'log_type' => $exercise->log_type,
            'logged_at' => Carbon::parse('2026-11-01 09:00:00'),
        ]);
        LiftSet::create(['lift_log_id' => $log->id, 'weight' => 40, 'reps' => 10, 'unit' => 'lbs']);
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($athlete->id, $exercise->id);

        return $log;
    }

    private function promote(Exercise $row): void
    {
        $this->actingAs($this->editor)
            ->post(route('exercises.promote', $row), ['reason' => 'every gym does face pulls'])
            ->assertSessionHasNoErrors();
    }

    private function merge(Exercise $row, Exercise $target): void
    {
        $this->actingAs($this->editor)
            ->post(route('exercises.merge', $row), ['target_exercise_id' => $target->id, 'reason' => 'the same movement'])
            ->assertSessionHasNoErrors();
    }

    private function assertFolded(Exercise $copy, LiftLog $log, Exercise $target): void
    {
        $this->assertNull(Exercise::find($copy->id), "{$copy->canonical_name} is folded away.");
        $this->assertSame($target->id, $log->fresh()->exercise_id, "{$copy->canonical_name}'s log moved.");
        $this->assertTrue(
            PersonalRecord::query()->where('exercise_id', $target->id)->where('user_id', $copy->user_id)->exists(),
            "{$copy->canonical_name}'s PRs are rebuilt on the target.",
        );
        $this->assertSame(0, PersonalRecord::query()->where('exercise_id', $copy->id)->count());
        $this->assertTrue(
            ExerciseAlias::query()->where('exercise_id', $target->id)->where('user_id', $copy->user_id)->where('alias_name', $copy->name)->exists(),
            "{$copy->canonical_name}'s owner gets their own alias.",
        );
    }

    #[Test]
    public function a_promote_folds_athletes_copies_that_match_by_name_and_counts_them(): void
    {
        $row = $this->gymFacePull();
        $athleteA = User::factory()->create();
        $athleteB = User::factory()->create();
        $copyA = $this->copy($athleteA, 'face pull', 'face_pull_1', $row->log_type);
        $copyB = $this->copy($athleteB, ' Face Pull ', 'face_pulls', $row->log_type);
        $logA = $this->logWithPr($copyA, $athleteA);
        $logB = $this->logWithPr($copyB, $athleteB);
        $oldPrA = PersonalRecord::query()->where('exercise_id', $copyA->id)->firstOrFail();

        $this->promote($row);

        $standard = $row->fresh();
        $this->assertFolded($copyA, $logA, $standard);
        $this->assertFolded($copyB, $logB, $standard);
        $this->assertNotNull(PersonalRecord::withTrashed()->find($oldPrA->id), 'The old PR is soft-deleted, not hard-deleted.');
        $this->assertStringContainsString("Athletes' own copies folded in: 2.", session('success'), 'The message counts the folded copies.');
    }

    #[Test]
    public function a_promote_folds_a_copy_named_as_a_gym_alias_and_every_match_of_one_athlete(): void
    {
        $row = $this->gymFacePull();
        $athlete = User::factory()->create();
        $byAlias = $this->copy($athlete, 'rope face pull', 'rfp', $row->log_type);
        $byName = $this->copy($athlete, 'FACE PULL', 'my_face_pull', $row->log_type);
        $aliasLog = $this->logWithPr($byAlias, $athlete);
        $nameLog = $this->logWithPr($byName, $athlete);

        $this->promote($row);

        $standard = $row->fresh();
        $this->assertNull(Exercise::find($byAlias->id));
        $this->assertNull(Exercise::find($byName->id));
        $this->assertSame($standard->id, $aliasLog->fresh()->exercise_id);
        $this->assertSame($standard->id, $nameLog->fresh()->exercise_id);
        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $standard->id)->where('user_id', $athlete->id)->exists());
    }

    #[Test]
    public function a_promote_leaves_a_copy_with_another_name_untouched(): void
    {
        $row = $this->gymFacePull();
        $athlete = User::factory()->create();
        $other = $this->copy($athlete, 'Face Pulls Heavy', 'face_pull_heavy', $row->log_type);
        $log = $this->logWithPr($other, $athlete);
        $before = $other->fresh()->getAttributes();

        $this->promote($row);

        $this->assertEquals($before, Exercise::findOrFail($other->id)->getAttributes());
        $this->assertSame($other->id, $log->fresh()->exercise_id);
        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $other->id)->exists());
    }

    #[Test]
    public function a_merge_folds_athletes_copies_that_match_by_name_or_gym_alias_and_counts_them(): void
    {
        $target = $this->standardRearDeltPull();
        $row = $this->gymFacePull();
        $athleteA = User::factory()->create();
        $athleteB = User::factory()->create();
        $copyA = $this->copy($athleteA, 'face pull', 'face_pull_1', $target->log_type);
        $copyB = $this->copy($athleteB, 'Face Pull', 'face_pulls', $target->log_type);
        $byAlias = $this->copy($athleteB, 'Rope Face Pull ', 'rfp', $target->log_type);
        $logA = $this->logWithPr($copyA, $athleteA);
        $logB = $this->logWithPr($copyB, $athleteB);
        $aliasLog = $this->logWithPr($byAlias, $athleteB);
        $oldPrA = PersonalRecord::query()->where('exercise_id', $copyA->id)->firstOrFail();

        $this->merge($row, $target);

        $this->assertFolded($copyA, $logA, $target);
        $this->assertNull(Exercise::find($copyB->id));
        $this->assertNull(Exercise::find($byAlias->id));
        $this->assertSame($target->id, $logB->fresh()->exercise_id);
        $this->assertSame($target->id, $aliasLog->fresh()->exercise_id);
        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $target->id)->where('user_id', $athleteB->id)->exists());
        $this->assertNotNull(PersonalRecord::withTrashed()->find($oldPrA->id), 'The old PR is soft-deleted, not hard-deleted.');
        $this->assertStringContainsString("Athletes' own copies folded in: 3.", session('success'), 'The message counts the folded copies.');
    }

    #[Test]
    public function a_merge_leaves_a_copy_with_another_name_untouched(): void
    {
        $target = $this->standardRearDeltPull();
        $row = $this->gymFacePull();
        $athlete = User::factory()->create();
        $other = $this->copy($athlete, 'Band Pull Apart', 'band_pull_apart', $target->log_type);
        $log = $this->logWithPr($other, $athlete);
        $before = $other->fresh()->getAttributes();

        $this->merge($row, $target);

        $this->assertEquals($before, Exercise::findOrFail($other->id)->getAttributes());
        $this->assertSame($other->id, $log->fresh()->exercise_id);
    }
}
