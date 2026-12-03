<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryExportService;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\LiftLog;
use App\Models\LiftSet;
use App\Models\PersonalRecord;
use App\Models\PRHighFive;
use App\Models\Role;
use App\Models\User;
use App\Services\PRRecalculationService;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #102 S1: an editor merges a gym-only exercise into a different standard exercise they pick, with a
 * reason, through the existing merge form post. The target gets one `update` op with source `admin`
 * that adds the gym's name and aliases to its aliases and the gym id to its `formerIds`. The gym row's
 * lift logs move to the target with those athletes' PRs rebuilt, athletes' own exercises on the gym id
 * are merged in, and the gym row is removed with its gym `remove` change row and tombstone.
 */
class MergeGymExerciseIntoStandardTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private User $editor;

    private Exercise $target;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);

        $this->editor = $this->admin(true);
        $this->target = $this->standard();
    }

    private function admin(bool $editor): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$editor ? $user->email : 'someone-else@example.test']]);

        return $user;
    }

    /**
     * The standard DB pullover, added through the library ops.
     */
    private function standard(): Exercise
    {
        app(ExerciseLibraryOpsService::class)->apply(['ops' => [[
            'op' => 'add',
            'id' => 'db_pullover',
            'set' => ['name' => 'DB Pullover', 'aliases' => ['Dumbbell Pullover', 'pullover'], 'equipment' => ['dumbbells'], 'formerIds' => ['dumbbell_pullover']],
            'reason' => 'new',
        ]]], false, ExerciseLibraryChangeSource::Command);

        return Exercise::query()->standard()->where('canonical_name', 'db_pullover')->sole();
    }

    /**
     * A gym's gym-only exercise, stored as Prism's push stores it, with its change row.
     *
     * @param  array<string, mixed>  $extra
     */
    private function gymOnly(string $gymId = 'the-cove', string $id = 'db_pullover_1', array $extra = []): Exercise
    {
        return app(GymExerciseRecordService::class)->save($gymId, $id, [
            'id' => $id,
            'name' => 'Cove Pullover',
            'aliases' => ['DB Pull-over', 'PULLOVER'],
            'equipment' => ['dumbbells'],
            ...$extra,
        ], null, Carbon::now(), ExerciseLibraryChangeSource::Prism)->refresh();
    }

    private function merge(Exercise $exercise, ?Exercise $target = null, string $reason = 'the same movement as the standard pullover', ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->editor)->post(route('exercises.merge', $exercise), [
            'target_exercise_id' => ($target ?? $this->target)->id,
            'reason' => $reason,
        ]);
    }

    /**
     * @param  list<array{0: float, 1: int}>  $sets
     */
    private function logOn(Exercise $exercise, User $athlete, string $loggedAt, array $sets = [[50, 10]]): LiftLog
    {
        $log = LiftLog::create([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'log_type' => $exercise->log_type,
            'logged_at' => Carbon::parse($loggedAt),
        ]);

        foreach ($sets as [$weight, $reps]) {
            LiftSet::create(['lift_log_id' => $log->id, 'weight' => $weight, 'reps' => $reps, 'unit' => 'lbs']);
        }

        return $log;
    }

    /**
     * @return Collection<int, ExerciseLibraryChange>
     */
    private function changesAfter(int $version, bool $gym): Collection
    {
        return ExerciseLibraryChange::query()
            ->where('id', '>', $version)
            ->when($gym, fn ($query) => $query->whereNotNull('gym_id'), fn ($query) => $query->whereNull('gym_id'))
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function pull(string $query): array
    {
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'the-cove'), ['*']);

        return $this->getJson("/api/sync/library?{$query}")->assertOk()->json();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function feed(string $gym, Carbon $since): array
    {
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'the-cove'), ['*']);

        return $this->withHeaders(['X-Device-Id' => 'prism-1'])
            ->getJson("/api/sync/prism/{$gym}/changes?since=".urlencode($since->toIso8601String()))
            ->assertOk()
            ->json('exercises');
    }

    /**
     * @return array<string, mixed>
     */
    private function targetRecord(): array
    {
        return app(ExerciseLibraryExportService::class)->record(Exercise::query()->standard()->where('canonical_name', 'db_pullover')->sole());
    }

    /**
     * What a refused merge must leave as it was.
     *
     * @return array<string, mixed>
     */
    private function state(): array
    {
        return [
            'version' => ExerciseLibraryChange::currentVersion(),
            'changes' => ExerciseLibraryChange::count(),
            'target' => $this->targetRecord(),
            'exercises' => Exercise::withTrashed()->orderBy('id')->get()->map(fn (Exercise $row): array => $row->only(['id', 'canonical_name', 'name', 'user_id', 'gym_id', 'deleted_at', 'retired_at', 'former_ids']))->all(),
            'aliases' => ExerciseAlias::withTrashed()->orderBy('id')->get()->map(fn (ExerciseAlias $alias): array => $alias->only(['id', 'exercise_id', 'alias_name', 'deleted_at']))->all(),
            'logs' => LiftLog::withTrashed()->orderBy('id')->pluck('exercise_id', 'id')->all(),
        ];
    }

    #[Test]
    public function the_target_gets_one_update_with_the_gym_name_and_aliases_and_the_gym_id_as_a_former_id(): void
    {
        $row = $this->gymOnly();
        $since = ExerciseLibraryChange::currentVersion();

        $this->merge($row)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('exercises.edit', $this->target))
            ->assertSessionHas('success');

        $record = $this->targetRecord();
        $this->assertSame('db_pullover', $record['id']);
        $this->assertSame('DB Pullover', $record['name'], 'The target keeps its name.');
        $this->assertSame(['dumbbells'], $record['equipment']);
        $this->assertEqualsCanonicalizing(['Dumbbell Pullover', 'pullover', 'Cove Pullover', 'DB Pull-over'], $record['aliases'], 'Added once each, compared without case.');
        $this->assertSame(['dumbbell_pullover', 'db_pullover_1'], $record['formerIds']);
        $this->assertSame($this->target->id, Exercise::query()->standard()->where('canonical_name', 'db_pullover')->sole()->id);

        $update = $this->changesAfter($since, false)->sole();
        $this->assertSame('update', $update->op);
        $this->assertSame('db_pullover', $update->canonical_name);
        $this->assertSame('admin', $update->source);
        $this->assertSame($this->editor->id, $update->user_id);
        $this->assertSame('the same movement as the standard pullover', $update->reason);

        $this->assertSame([$record], $this->pull("since={$since}")['records']);
    }

    #[Test]
    public function the_gym_name_equal_to_the_targets_name_is_not_made_an_alias(): void
    {
        $row = $this->gymOnly(extra: ['name' => 'db pullover', 'aliases' => []]);

        $this->merge($row)->assertSessionHasNoErrors()->assertRedirect(route('exercises.edit', $this->target));

        $this->assertEqualsCanonicalizing(['Dumbbell Pullover', 'pullover'], $this->targetRecord()['aliases']);
    }

    #[Test]
    public function the_lift_logs_move_to_the_target_and_their_prs_are_rebuilt_keeping_high_fives(): void
    {
        $row = $this->gymOnly();
        $athlete = User::factory()->create();
        $friend = User::factory()->create();
        $first = $this->logOn($row, $athlete, '2026-11-01 09:00:00', [[40, 10]]);
        $second = $this->logOn($row, $athlete, '2026-11-02 09:00:00', [[50, 12]]);
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($athlete->id, $row->id);
        $oldRecord = PersonalRecord::query()->where('exercise_id', $row->id)->firstOrFail();
        $highFive = PRHighFive::create(['user_id' => $friend->id, 'personal_record_id' => $oldRecord->id]);

        $this->merge($row)->assertSessionHasNoErrors();

        $this->assertSame($this->target->id, $first->fresh()->exercise_id);
        $this->assertSame($this->target->id, $second->fresh()->exercise_id);
        $this->assertSame(0, LiftLog::withTrashed()->where('exercise_id', $row->id)->count(), 'No lift log is left on the gym row.');
        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $this->target->id)->where('user_id', $athlete->id)->exists());
        $this->assertSame(0, PersonalRecord::query()->where('exercise_id', $row->id)->count());
        $this->assertTrue(PRHighFive::query()->whereKey($highFive->id)->exists());
        $this->assertNotNull(PersonalRecord::withTrashed()->find($oldRecord->id), 'The old PR is soft-deleted, not hard-deleted.');
    }

    #[Test]
    public function every_athletes_own_exercise_on_the_gym_id_is_merged_in_whatever_its_log_type(): void
    {
        $row = $this->gymOnly();
        $athlete = User::factory()->create(['name' => 'Al Athlete']);
        $copy = Exercise::factory()->create([
            'name' => 'Pullover',
            'canonical_name' => 'db_pullover_1',
            'user_id' => $athlete->id,
            'log_type' => $this->target->log_type,
        ]);
        $copyLog = $this->logOn($copy, $athlete, '2026-11-03 09:00:00');
        $other = User::factory()->create(['name' => 'Bea Bodyweight']);
        $otherType = Exercise::factory()->create([
            'name' => 'Pullover',
            'canonical_name' => 'db_pullover_1',
            'user_id' => $other->id,
            'log_type' => 'bodyweight',
        ]);
        $this->assertNotSame('bodyweight', $this->target->log_type);
        $otherTypeLog = $this->logOn($otherType, $other, '2026-11-03 09:00:00');

        $this->merge($row)->assertSessionHasNoErrors();

        $this->assertSame($this->target->id, $copyLog->fresh()->exercise_id);
        $this->assertNull(Exercise::find($copy->id), 'The athlete\'s own exercise is merged away.');
        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $this->target->id)->where('user_id', $athlete->id)->exists());
        $this->assertSame(0, ExerciseAlias::query()->where('exercise_id', $this->target->id)->where('alias_name', 'db_pullover_1')->count(), 'The gym id is a former id, not an alias.');

        $this->assertSame($this->target->id, $otherTypeLog->fresh()->exercise_id);
        $this->assertNull(Exercise::find($otherType->id), 'An own exercise of another log type is merged away too.');
        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $this->target->id)->where('user_id', $other->id)->exists());
        $message = session('success');
        $this->assertStringNotContainsString('Bea Bodyweight', $message);
        $this->assertStringNotContainsString('Al Athlete', $message);
    }

    #[Test]
    public function the_gym_row_is_removed_with_its_change_row_so_its_feeds_send_the_removal(): void
    {
        $row = $this->gymOnly();
        $gymRecordBefore = app(GymExerciseRecordService::class)->feedRecord($row);
        $since = ExerciseLibraryChange::currentVersion();
        $feedSince = now()->subSecond();
        $this->travel(1)->seconds();

        $this->merge($row)->assertSessionHasNoErrors();

        $this->assertNull(Exercise::find($row->id), 'The gym row is no longer live.');
        $this->assertTrue(Exercise::onlyTrashed()->whereKey($row->id)->exists());
        $this->assertSame(0, ExerciseAlias::query()->where('exercise_id', $row->id)->count());

        $remove = $this->changesAfter($since, true)->sole();
        $this->assertSame('remove', $remove->op);
        $this->assertSame('the-cove', $remove->gym_id);
        $this->assertSame('db_pullover_1', $remove->canonical_name);
        $this->assertSame($gymRecordBefore, $remove->before);
        $this->assertSame('admin', $remove->source);
        $this->assertSame($this->editor->id, $remove->user_id);
        $this->assertSame('the same movement as the standard pullover', $remove->reason);

        $gymPart = $this->pull("since={$since}&gym=the-cove")['gym'];
        $this->assertSame([], $gymPart['records']);
        $this->assertSame(['db_pullover_1'], $gymPart['removed']);

        $entry = collect($this->feed('the-cove', $feedSince))->firstWhere('exercise_id', 'db_pullover_1');
        $this->assertNotNull($entry, 'Prism hears of the removal.');
        $this->assertNotNull($entry['deleted_at']);
    }

    #[Test]
    public function a_log_synced_afterwards_with_the_old_gym_id_lands_on_the_target(): void
    {
        $row = $this->gymOnly();
        $this->merge($row)->assertSessionHasNoErrors();
        $athlete = User::factory()->create();

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$athlete->createToken('test-device')->plainTextToken,
            'X-Device-Id' => 'device-after-merge',
        ])->postJson('/api/sync/logs', [
            'exercise_name' => 'A name no exercise has',
            'canonical_name' => 'db_pullover_1',
            'date' => '2026-12-01',
            'log_type' => $this->target->log_type,
            'weight_unit' => 'lbs',
            'sets' => [['weight' => 40, 'reps' => 10]],
        ]);

        $response->assertOk();
        $this->assertSame($this->target->id, LiftLog::findOrFail($response->json('log_id'))->exercise_id);
        $this->assertSame(0, Exercise::query()->where('user_id', $athlete->id)->count(), 'No exercise was made for the athlete.');
    }

    #[Test]
    public function a_retired_gym_only_exercise_is_merged_with_no_second_gym_change_row(): void
    {
        $row = $this->gymOnly();
        $log = $this->logOn($row, User::factory()->create(), '2026-11-20 09:00:00');
        app(GymExerciseRecordService::class)->retire('the-cove', 'db_pullover_1', now(), ExerciseLibraryChangeSource::Prism);
        $this->assertNotNull($row->fresh()->retired_at);
        $since = ExerciseLibraryChange::currentVersion();

        $this->merge($row->fresh())->assertSessionHasNoErrors();

        $this->assertSame($this->target->id, $log->fresh()->exercise_id);
        $this->assertContains('db_pullover_1', $this->targetRecord()['formerIds']);
        $this->assertContains('Cove Pullover', $this->targetRecord()['aliases']);
        $this->assertTrue(Exercise::onlyTrashed()->whereKey($row->id)->exists());
        $this->assertSame([], $this->changesAfter($since, true)->all());
        $this->assertSame(['update'], $this->changesAfter($since, false)->pluck('op')->all());
    }

    #[Test]
    public function a_merge_without_a_reason_is_refused_and_changes_nothing(): void
    {
        $row = $this->gymOnly();
        $this->logOn($row, User::factory()->create(), '2026-11-20 09:00:00');
        $before = $this->state();

        $this->merge($row, reason: '')->assertSessionHasErrors('reason');

        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function an_admin_who_is_not_a_library_editor_cannot_merge_a_gym_exercise(): void
    {
        $row = $this->gymOnly();
        $before = $this->state();

        $this->merge($row, user: $this->admin(false))->assertForbidden();

        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function a_gym_edit_of_a_standard_exercise_is_never_a_merge_source(): void
    {
        $edit = app(GymExerciseRecordService::class)->save('the-cove', 'db_pullover', [
            'id' => 'db_pullover',
            'name' => 'DB Pullover',
            'video' => 'https://example.test/pullover',
        ], app(GymExerciseRecordService::class)->standardRecordsFor(['db_pullover'])['db_pullover'], Carbon::now(), ExerciseLibraryChangeSource::Prism)->refresh();
        $other = Exercise::factory()->create(['canonical_name' => 'cable_pullover', 'name' => 'Cable Pullover', 'user_id' => null]);
        $before = $this->state();

        $this->merge($edit, $other)->assertForbidden();

        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function a_merge_is_refused_while_another_gym_holds_the_same_id_and_changes_nothing(): void
    {
        $row = $this->gymOnly();
        $this->gymOnly('flagship');
        $before = $this->state();

        $this->merge($row)->assertSessionHasErrors('library');

        $this->assertStringContainsString('Flagship', session('errors')->first('library'));
        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function a_merge_is_refused_when_the_gym_name_is_another_standard_exercises_alias_and_changes_nothing(): void
    {
        $holder = Exercise::factory()->create(['canonical_name' => 'cable_pullover', 'name' => 'Cable Pullover', 'user_id' => null]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $holder->id, 'alias_name' => 'cove pullover']);
        $row = $this->gymOnly();
        $this->logOn($row, User::factory()->create(), '2026-11-20 09:00:00');
        $before = $this->state();

        $this->merge($row)->assertSessionHasErrors('library');

        $this->assertStringContainsString('cable_pullover', session('errors')->first('library'));
        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function a_merge_is_refused_when_the_gym_name_is_another_standard_exercises_name_and_changes_nothing(): void
    {
        Exercise::factory()->create(['canonical_name' => 'cove_pullover', 'name' => 'Cove Pullover', 'user_id' => null]);
        $row = $this->gymOnly();
        $before = $this->state();

        $this->merge($row)->assertSessionHasErrors('library');

        $this->assertStringContainsString('cove_pullover', session('errors')->first('library'));
        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function a_gym_id_the_target_already_holds_as_a_former_id_still_merges_into_it(): void
    {
        $this->merge($this->gymOnly())->assertSessionHasNoErrors();
        $pushedAgain = $this->gymOnly();
        $log = $this->logOn($pushedAgain, User::factory()->create(), '2026-12-01 09:00:00');

        $this->merge($pushedAgain)->assertSessionHasNoErrors()->assertRedirect(route('exercises.edit', $this->target));

        $this->assertSame($this->target->id, $log->fresh()->exercise_id);
        $this->assertNull(Exercise::find($pushedAgain->id));
        $this->assertSame(['dumbbell_pullover', 'db_pullover_1'], $this->targetRecord()['formerIds'], 'Held once.');
    }

    #[Test]
    public function a_merge_is_refused_when_another_standard_exercise_holds_the_gym_id_as_a_former_id_and_changes_nothing(): void
    {
        Exercise::factory()->create(['canonical_name' => 'cable_pullover', 'name' => 'Cable Pullover', 'user_id' => null, 'former_ids' => ['db_pullover_1']]);
        $row = $this->gymOnly();
        $before = $this->state();

        $this->merge($row)->assertSessionHasErrors('library');

        $this->assertStringContainsString('cable_pullover', session('errors')->first('library'));
        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function a_merge_into_a_gym_row_is_refused_and_changes_nothing(): void
    {
        $row = $this->gymOnly();
        $otherGymRow = $this->gymOnly('flagship', 'cable_pullover', ['name' => 'Cable Pullover', 'aliases' => []]);
        $before = $this->state();

        $this->merge($row, $otherGymRow)->assertSessionHasErrors();

        $this->assertSame($before, $this->state());
    }
}
