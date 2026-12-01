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
use Tests\TestCase;

/**
 * #100 S2: an editor's promote of a gym edit merges every value the gym row holds into the standard
 * exercise with the same id, through one `update` op with source `admin` and the reason. The aliases
 * are the union of both; a renamed edit gives the standard its name and keeps the old one as an alias.
 * The gym row's lift logs move to the standard exercise with those athletes' PRs rebuilt, and the gym
 * row is removed with its gym `remove` change row, so the gym's feeds send the id as removed.
 */
class MergeGymEditIntoStandardTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);

        $this->editor = $this->admin(true);
    }

    private function admin(bool $editor): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$editor ? $user->email : 'someone-else@example.test']]);

        return $user;
    }

    /**
     * The standard farmer carry, added through the library ops.
     *
     * @param  array<string, mixed>  $set
     */
    private function standard(array $set = []): Exercise
    {
        app(ExerciseLibraryOpsService::class)->apply(['ops' => [[
            'op' => 'add',
            'id' => 'carry',
            'set' => ['name' => 'Carry', 'aliases' => ['DB Carry'], 'equipment' => ['dumbbells'], 'motion' => 'carry', ...$set],
            'reason' => 'new',
        ]]], false, ExerciseLibraryChangeSource::Command);

        return Exercise::query()->standard()->where('canonical_name', 'carry')->sole();
    }

    /**
     * A gym's whole record for the carry, stored as Prism's push stores it: as its diff on the standard.
     *
     * @param  array<string, mixed>  $record
     */
    private function gymEdit(string $gymId, array $record): Exercise
    {
        $records = app(GymExerciseRecordService::class);
        $standardRecord = $records->standardRecordsFor(['carry'])['carry'];

        return $records->save($gymId, 'carry', [
            'id' => 'carry',
            'name' => 'Carry',
            'aliases' => ['DB Carry'],
            'equipment' => ['dumbbells'],
            'motion' => 'carry',
            ...$record,
        ], $standardRecord, Carbon::now(), ExerciseLibraryChangeSource::Prism)->refresh();
    }

    private function merge(Exercise $exercise, string $reason = 'every gym carries kettlebells', ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->editor)->post(route('exercises.promote', $exercise), ['reason' => $reason]);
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
        Sanctum::actingAs(User::factory()->create(), ['*']);

        return $this->getJson("/api/sync/library?{$query}")->assertOk()->json();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function feed(string $gym, Carbon $since): array
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        return $this->withHeaders(['X-Device-Id' => 'prism-1'])
            ->getJson("/api/sync/prism/{$gym}/changes?since=".urlencode($since->toIso8601String()))
            ->assertOk()
            ->json('exercises');
    }

    /**
     * @return array<string, mixed>
     */
    private function standardRecord(): array
    {
        return app(ExerciseLibraryExportService::class)->record(Exercise::query()->standard()->where('canonical_name', 'carry')->sole());
    }

    #[Test]
    public function every_value_the_gym_row_holds_lands_on_the_standard_with_one_update(): void
    {
        $standard = $this->standard();
        $row = $this->gymEdit('flagship', [
            'aliases' => ['DB Carry', 'Farmer Walk', 'kb carry'],
            'equipment' => ['kettlebells'],
            'video' => 'https://example.test/carry',
            'maxPerWeek' => 3,
            'primaryMuscles' => ['grip', 'traps'],
        ]);
        $held = app(GymExerciseRecordService::class)->storedRecord($row);
        $this->assertSame(['id', 'aliases', 'equipment', 'primaryMuscles', 'maxPerWeek', 'video'], array_keys($held), 'The gym row holds only its diff.');
        $since = ExerciseLibraryChange::currentVersion();

        $this->merge($row)
            ->assertRedirect(route('exercises.edit', $standard))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $record = $this->standardRecord();
        foreach ($held as $field => $value) {
            if ($field === 'id' || $field === 'aliases') {
                continue;
            }
            $this->assertSame($value, $record[$field], "The standard now has the gym's {$field}.");
        }
        $this->assertSame('carry', $record['id']);
        $this->assertSame('Carry', $record['name']);
        $this->assertSame('carry', $record['motion'], 'A field the gym left to the standard keeps its value.');
        $this->assertEqualsCanonicalizing(['DB Carry', 'Farmer Walk', 'kb carry'], $record['aliases']);
        $this->assertSame($standard->id, Exercise::query()->standard()->where('canonical_name', 'carry')->sole()->id);

        $update = $this->changesAfter($since, false)->sole();
        $this->assertSame('update', $update->op);
        $this->assertSame('carry', $update->canonical_name);
        $this->assertSame('admin', $update->source);
        $this->assertSame($this->editor->id, $update->user_id);
        $this->assertSame('every gym carries kettlebells', $update->reason);
        $this->assertSame(['kettlebells'], $update->after['equipment']);

        $pulled = $this->pull("since={$since}");
        $this->assertSame([$record], $pulled['records']);
    }

    #[Test]
    public function the_gyms_log_type_override_lands_on_the_standard(): void
    {
        $this->standard();
        $row = $this->gymEdit('flagship', ['logType' => 'sled']);
        $this->assertSame('sled', $row->log_type_override);

        $this->merge($row)->assertSessionHasNoErrors();

        $standard = Exercise::query()->standard()->where('canonical_name', 'carry')->sole();
        $this->assertSame('sled', $standard->log_type_override);
        $this->assertSame('sled', $standard->log_type);
        $this->assertSame('sled', $this->standardRecord()['logType']);
    }

    #[Test]
    public function a_renamed_gym_edit_gives_the_standard_its_name_and_keeps_the_old_name_as_an_alias(): void
    {
        $this->standard();
        $row = $this->gymEdit('flagship', ['name' => 'Farmer Carry', 'aliases' => ['Suitcase Walk']]);
        $this->assertSame('Farmer Carry', $row->name);

        $this->merge($row)->assertSessionHasNoErrors();

        $record = $this->standardRecord();
        $this->assertSame('carry', $record['id']);
        $this->assertSame('Farmer Carry', $record['name']);
        $this->assertEqualsCanonicalizing(['Carry', 'DB Carry', 'Suitcase Walk'], $record['aliases']);
    }

    #[Test]
    public function the_gym_rows_lift_logs_move_and_their_prs_are_rebuilt_keeping_high_fives(): void
    {
        $standard = $this->standard();
        $row = $this->gymEdit('flagship', ['video' => 'https://example.test/carry']);
        $athlete = User::factory()->create();
        $friend = User::factory()->create();
        $first = $this->logOn($row, $athlete, '2026-11-01 09:00:00', [[40, 10]]);
        $second = $this->logOn($row, $athlete, '2026-11-02 09:00:00', [[50, 12]]);
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($athlete->id, $row->id);
        $oldRecord = PersonalRecord::query()->where('exercise_id', $row->id)->firstOrFail();
        $highFive = PRHighFive::create(['user_id' => $friend->id, 'personal_record_id' => $oldRecord->id]);

        $this->merge($row)->assertSessionHasNoErrors();

        $this->assertSame($standard->id, $first->fresh()->exercise_id);
        $this->assertSame($standard->id, $second->fresh()->exercise_id);
        $this->assertSame(0, LiftLog::query()->where('exercise_id', $row->id)->count());
        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $standard->id)->where('user_id', $athlete->id)->exists());
        $this->assertSame(0, PersonalRecord::query()->where('exercise_id', $row->id)->count(), 'No live PR is left on the removed gym row.');
        $this->assertTrue(PRHighFive::query()->whereKey($highFive->id)->exists());
        $this->assertNotNull(PersonalRecord::withTrashed()->find($oldRecord->id));
    }

    #[Test]
    public function the_gym_row_is_removed_with_its_change_row_so_its_feeds_send_the_removal(): void
    {
        $this->standard();
        $row = $this->gymEdit('flagship', ['aliases' => ['Farmer Walk'], 'video' => 'https://example.test/carry']);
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
        $this->assertSame('flagship', $remove->gym_id);
        $this->assertSame('carry', $remove->canonical_name);
        $this->assertSame($gymRecordBefore, $remove->before);
        $this->assertSame('admin', $remove->source);
        $this->assertSame($this->editor->id, $remove->user_id);
        $this->assertSame('every gym carries kettlebells', $remove->reason);

        $gymPart = $this->pull("since={$since}&gym=flagship")['gym'];
        $this->assertSame([], $gymPart['records']);
        $this->assertSame(['carry'], $gymPart['removed']);

        $entry = collect($this->feed('flagship', $feedSince))->firstWhere('exercise_id', 'carry');
        $this->assertNotNull($entry, 'Prism hears of the removal.');
        $this->assertNotNull($entry['deleted_at']);
    }

    #[Test]
    public function a_retired_gym_edit_is_merged_with_no_second_gym_change_row(): void
    {
        $this->standard();
        $row = $this->gymEdit('flagship', ['video' => 'https://example.test/carry']);
        $this->logOn($row, User::factory()->create(), '2026-11-20 09:00:00');
        app(GymExerciseRecordService::class)->retire('flagship', 'carry', now(), ExerciseLibraryChangeSource::Prism);
        $this->assertNotNull($row->fresh()->retired_at);
        $since = ExerciseLibraryChange::currentVersion();

        $this->merge($row->fresh())->assertSessionHasNoErrors();

        $this->assertSame('https://example.test/carry', $this->standardRecord()['video']);
        $this->assertTrue(Exercise::onlyTrashed()->whereKey($row->id)->exists());
        $this->assertSame([], $this->changesAfter($since, true)->all());
        $this->assertSame(['update'], $this->changesAfter($since, false)->pluck('op')->all());
    }

    #[Test]
    public function another_gyms_edit_of_the_same_standard_is_left_alone(): void
    {
        $this->standard();
        $row = $this->gymEdit('flagship', ['video' => 'https://example.test/carry']);
        $cove = $this->gymEdit('the-cove', ['name' => 'Cove Carry', 'maxPerWeek' => 1]);
        $coveBefore = app(GymExerciseRecordService::class)->storedRecord($cove);
        $since = ExerciseLibraryChange::currentVersion();

        $this->merge($row)->assertSessionHasNoErrors();

        $coveRow = Exercise::findOrFail($cove->id);
        $this->assertSame('the-cove', $coveRow->gym_id);
        $this->assertSame($coveBefore, app(GymExerciseRecordService::class)->storedRecord($coveRow));
        $this->assertSame(['flagship'], $this->changesAfter($since, true)->pluck('gym_id')->all());
    }

    #[Test]
    public function a_merge_without_a_reason_is_refused_and_changes_nothing(): void
    {
        $this->standard();
        $row = $this->gymEdit('flagship', ['video' => 'https://example.test/carry']);
        $standardBefore = $this->standardRecord();
        $since = ExerciseLibraryChange::currentVersion();

        $this->merge($row, '')->assertSessionHasErrors('reason');

        $this->assertNotNull(Exercise::find($row->id));
        $this->assertSame($standardBefore, $this->standardRecord());
        $this->assertSame($since, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function an_admin_who_is_not_a_library_editor_cannot_merge_a_gym_edit(): void
    {
        $this->standard();
        $row = $this->gymEdit('flagship', ['video' => 'https://example.test/carry']);
        $standardBefore = $this->standardRecord();
        $since = ExerciseLibraryChange::currentVersion();

        $this->merge($row, 'every gym carries kettlebells', $this->admin(false))->assertForbidden();

        $this->assertNotNull(Exercise::find($row->id));
        $this->assertSame($standardBefore, $this->standardRecord());
        $this->assertSame($since, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function a_merge_carrying_an_alias_another_standard_exercise_holds_is_refused_and_changes_nothing(): void
    {
        $this->standard();
        $holder = Exercise::factory()->create(['canonical_name' => 'farmer_walk', 'name' => 'Farmer Walk', 'user_id' => null]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $holder->id, 'alias_name' => 'FW']);
        $row = $this->gymEdit('flagship', ['aliases' => ['fw']]);
        $standardBefore = $this->standardRecord();
        $since = ExerciseLibraryChange::currentVersion();

        $this->merge($row)->assertSessionHasErrors('library');

        $this->assertStringContainsString('farmer_walk', session('errors')->first('library'));
        $this->assertNotNull(Exercise::find($row->id));
        $this->assertSame($standardBefore, $this->standardRecord());
        $this->assertSame($since, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function a_merge_renaming_the_standard_to_another_standard_exercises_name_is_refused_and_changes_nothing(): void
    {
        $this->standard();
        $holder = Exercise::factory()->create(['canonical_name' => 'farmer_carry', 'name' => 'Farmer Carry', 'user_id' => null]);
        $row = $this->gymEdit('flagship', ['name' => 'Farmer Carry']);
        $log = $this->logOn($row, User::factory()->create(), '2026-11-20 10:00:00');
        $standardBefore = $this->standardRecord();
        $since = ExerciseLibraryChange::currentVersion();
        $changes = ExerciseLibraryChange::count();
        $aliases = ExerciseAlias::withTrashed()->orderBy('id')->get()->toArray();

        $this->merge($row)->assertSessionHasErrors('library');

        $this->assertSame("A global exercise with the name 'Farmer Carry' already exists.", session('errors')->first('library'));
        $this->assertNotNull(Exercise::find($row->id));
        $this->assertSame('Farmer Carry', $holder->fresh()->name);
        $this->assertSame(3, Exercise::withTrashed()->count());
        $this->assertSame($standardBefore, $this->standardRecord());
        $this->assertSame($aliases, ExerciseAlias::withTrashed()->orderBy('id')->get()->toArray());
        $this->assertSame($row->id, $log->fresh()->exercise_id);
        $this->assertSame($changes, ExerciseLibraryChange::count());
        $this->assertSame($since, ExerciseLibraryChange::currentVersion());
    }
}
