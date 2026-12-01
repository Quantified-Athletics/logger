<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryExportService;
use App\ExerciseLibrary\ExerciseLogTypeMaterialiser;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\ExerciseLibrary\LogTypeRules;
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
 * #100 S1: an editor's promote of a gym-only exercise makes the same row standard, through one `add` op
 * with source `admin` and the reason. The gym gets a `remove` change row and a tombstone, so the library
 * pull's gym part and Prism's changes feed send the id as removed. Every athlete's copy with the same id
 * is folded in, whatever its log type (#109), with their PRs rebuilt on the soft-delete path.
 */
class PromoteGymExerciseToStandardTest extends TestCase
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
     * Flagship's gym-only sandbag shoulder, stored as Prism's push stores it, with its change row.
     *
     * @param  array<string, mixed>  $extra
     */
    private function gymOnly(array $extra = []): Exercise
    {
        return app(GymExerciseRecordService::class)->save('flagship', 'sandbag_shoulder', [
            'id' => 'sandbag_shoulder',
            'name' => 'Sandbag Shoulder',
            'aliases' => ['SB Shoulder'],
            'equipment' => ['sandbag'],
            'primaryMuscles' => ['glutes', 'back'],
            'maxPerWeek' => 2,
            ...$extra,
        ], null, Carbon::now(), ExerciseLibraryChangeSource::Prism);
    }

    private function promote(Exercise $exercise, string $reason = 'every gym carries sandbags', ?User $user = null): TestResponse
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

    #[Test]
    public function the_same_row_becomes_standard_with_one_add_and_reaches_the_pull(): void
    {
        $row = $this->gymOnly();
        $since = ExerciseLibraryChange::currentVersion();

        $this->promote($row)
            ->assertRedirect(route('exercises.edit', $row))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $promoted = Exercise::findOrFail($row->id);
        $this->assertNull($promoted->gym_id);
        $this->assertNull($promoted->user_id);
        $this->assertSame($row->id, Exercise::query()->global()->where('canonical_name', 'sandbag_shoulder')->sole()->id);
        $this->assertSame(['SB Shoulder'], $promoted->aliases()->whereNull('user_id')->pluck('alias_name')->all());

        $standardChanges = $this->changesAfter($since, false);
        $this->assertCount(1, $standardChanges);
        $add = $standardChanges->sole();
        $this->assertSame('add', $add->op);
        $this->assertSame('admin', $add->source);
        $this->assertSame($this->editor->id, $add->user_id);
        $this->assertSame('every gym carries sandbags', $add->reason);
        $this->assertSame('Sandbag Shoulder', $add->after['name']);
        $this->assertSame(['sandbag'], $add->after['equipment']);
        $this->assertSame(2, $add->after['maxPerWeek']);
        $this->assertSame(['SB Shoulder'], $add->after['aliases']);
        $this->assertGreaterThan($since, ExerciseLibraryChange::currentVersion());

        $pulled = $this->pull("since={$since}");
        $this->assertSame([app(ExerciseLibraryExportService::class)->record($promoted)], $pulled['records']);
        $this->assertSame(['SB Shoulder'], $pulled['records'][0]['aliases']);
    }

    #[Test]
    public function the_gym_gets_one_remove_change_row_and_a_tombstone_for_its_feeds(): void
    {
        $row = $this->gymOnly();
        $gymRecordBefore = app(GymExerciseRecordService::class)->feedRecord($row->fresh());
        $since = ExerciseLibraryChange::currentVersion();
        $feedSince = now()->subSecond();
        $this->travel(1)->seconds();

        $this->promote($row)->assertSessionHasNoErrors();

        $remove = $this->changesAfter($since, true)->sole();
        $this->assertSame('remove', $remove->op);
        $this->assertSame('flagship', $remove->gym_id);
        $this->assertSame('sandbag_shoulder', $remove->canonical_name);
        $this->assertSame($gymRecordBefore, $remove->before);
        $this->assertSame('admin', $remove->source);
        $this->assertSame($this->editor->id, $remove->user_id);
        $this->assertSame('every gym carries sandbags', $remove->reason);

        $tombstone = Exercise::onlyTrashed()->where('gym_id', 'flagship')->where('canonical_name', 'sandbag_shoulder')->sole();
        $this->assertNotSame($row->id, $tombstone->id);

        $gymPart = $this->pull("since={$since}&gym=flagship")['gym'];
        $this->assertSame([], $gymPart['records']);
        $this->assertSame(['sandbag_shoulder'], $gymPart['removed']);

        $entry = collect($this->feed('flagship', $feedSince))->firstWhere('exercise_id', 'sandbag_shoulder');
        $this->assertNotNull($entry, 'Prism hears of the removal.');
        $this->assertNotNull($entry['deleted_at']);
    }

    #[Test]
    public function its_lift_logs_stay_on_the_row(): void
    {
        $row = $this->gymOnly();
        $athlete = User::factory()->create();
        $log = $this->logOn($row, $athlete, '2026-11-20 09:00:00');

        $this->promote($row)->assertSessionHasNoErrors();

        $this->assertNull(Exercise::findOrFail($row->id)->gym_id);
        $this->assertSame($row->id, $log->fresh()->exercise_id);
    }

    #[Test]
    public function an_athletes_compatible_copy_is_folded_in_and_their_prs_rebuilt_keeping_high_fives(): void
    {
        $row = $this->gymOnly();
        $athlete = User::factory()->create();
        $friend = User::factory()->create();
        $copy = Exercise::create([
            'name' => 'Sandbag Shoulder',
            'canonical_name' => 'sandbag_shoulder',
            'user_id' => $athlete->id,
            'equipment' => ['sandbag'],
            'primary_muscles' => ['glutes', 'back'],
        ]);
        $this->assertSame($row->log_type, $copy->log_type, 'Same record, same log type: compatible.');
        $first = $this->logOn($copy, $athlete, '2026-11-01 09:00:00', [[40, 10]]);
        $second = $this->logOn($copy, $athlete, '2026-11-02 09:00:00', [[50, 12]]);
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($athlete->id, $copy->id);
        $oldRecord = PersonalRecord::query()->where('exercise_id', $copy->id)->firstOrFail();
        $highFive = PRHighFive::create(['user_id' => $friend->id, 'personal_record_id' => $oldRecord->id]);
        $aliasesBefore = ExerciseAlias::query()->count();

        $this->promote($row)->assertSessionHasNoErrors();

        $this->assertSame($row->id, $first->fresh()->exercise_id);
        $this->assertSame($row->id, $second->fresh()->exercise_id);
        $this->assertNull(Exercise::find($copy->id), 'The copy is deleted.');
        $this->assertSame($aliasesBefore, ExerciseAlias::query()->count(), 'The id is the same, so no alias is made.');
        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $row->id)->where('user_id', $athlete->id)->exists());
        $this->assertTrue(PRHighFive::query()->whereKey($highFive->id)->exists());
        $this->assertNotNull(PersonalRecord::withTrashed()->find($oldRecord->id));
    }

    #[Test]
    public function a_copy_of_another_log_type_is_folded_in_too(): void
    {
        $row = $this->gymOnly(['logType' => 'barbell']);
        $athlete = User::factory()->create(['name' => 'Bea Bodyweight']);
        $copy = Exercise::create([
            'name' => 'Sandbag Shoulder',
            'canonical_name' => 'sandbag_shoulder',
            'user_id' => $athlete->id,
            'log_type' => 'bodyweight',
        ]);
        $log = $this->logOn($copy, $athlete, '2026-11-01 09:00:00');
        app(PRRecalculationService::class)->recalculateAllPRsForExercise($athlete->id, $copy->id);

        $this->promote($row)->assertSessionHasNoErrors();

        $promoted = Exercise::findOrFail($row->id);
        $this->assertNull($promoted->gym_id);
        $this->assertNotSame('bodyweight', $promoted->log_type);
        $this->assertNull(Exercise::find($copy->id), 'The copy is folded in.');
        $this->assertSame($row->id, $log->fresh()->exercise_id);
        $this->assertSame(0, PersonalRecord::query()->where('exercise_id', $copy->id)->count());
        $this->assertTrue(PersonalRecord::query()->where('exercise_id', $row->id)->where('user_id', $athlete->id)->exists());
        $this->assertSame("Exercise 'Sandbag Shoulder' added to the standard library. Athletes' own copies folded in: 1.", session('success'));
    }

    #[Test]
    public function a_retired_gym_only_exercise_is_promoted_with_no_second_gym_change_row(): void
    {
        $row = $this->gymOnly();
        $this->logOn($row, User::factory()->create(), '2026-11-20 09:00:00');
        app(GymExerciseRecordService::class)->retire('flagship', 'sandbag_shoulder', now(), ExerciseLibraryChangeSource::Prism);
        $this->assertNotNull($row->fresh()->retired_at);
        $since = ExerciseLibraryChange::currentVersion();

        $this->promote($row)->assertSessionHasNoErrors();

        $promoted = Exercise::findOrFail($row->id);
        $this->assertNull($promoted->gym_id);
        $this->assertNull($promoted->retired_at);
        $this->assertSame([], $this->changesAfter($since, true)->all());
        $this->assertSame(['add'], $this->changesAfter($since, false)->pluck('op')->all());
    }

    #[Test]
    public function the_promoted_exercise_keeps_its_override_as_its_log_type(): void
    {
        $row = $this->gymOnly(['logType' => 'static-hold']);

        $this->promote($row)->assertSessionHasNoErrors();

        $promoted = Exercise::findOrFail($row->id);
        $this->assertNull($promoted->gym_id);
        $this->assertSame('static-hold', $promoted->log_type_override);
        $this->assertSame('static-hold', $promoted->log_type);
    }

    #[Test]
    public function without_an_override_the_promoted_exercise_gets_the_rules_log_type(): void
    {
        $row = $this->gymOnly(['equipment' => ['dumbbells']]);

        $this->promote($row)->assertSessionHasNoErrors();

        $promoted = Exercise::findOrFail($row->id);
        $this->assertNull($promoted->gym_id);
        $this->assertNull($promoted->log_type_override);
        $this->assertNotNull($promoted->log_type);
        $this->assertSame(
            app(LogTypeRules::class)->resolve(app(ExerciseLogTypeMaterialiser::class)->resolvableRecord($promoted)),
            $promoted->log_type,
        );
    }

    #[Test]
    public function another_gyms_row_on_the_same_id_is_left_alone(): void
    {
        $row = $this->gymOnly();
        $cove = app(GymExerciseRecordService::class)->save('the-cove', 'sandbag_shoulder', [
            'id' => 'sandbag_shoulder',
            'name' => 'Cove Sandbag Shoulder',
            'aliases' => [],
        ], null, Carbon::now(), ExerciseLibraryChangeSource::Prism);
        $since = ExerciseLibraryChange::currentVersion();

        $this->promote($row)->assertSessionHasNoErrors();

        $coveRow = Exercise::findOrFail($cove->id);
        $this->assertSame('the-cove', $coveRow->gym_id);
        $this->assertSame('Cove Sandbag Shoulder', $coveRow->name);
        $this->assertSame(['flagship'], $this->changesAfter($since, true)->pluck('gym_id')->all());
    }

    #[Test]
    public function a_promote_without_a_reason_is_refused_and_changes_nothing(): void
    {
        $row = $this->gymOnly();
        $since = ExerciseLibraryChange::currentVersion();

        $this->promote($row, '')->assertSessionHasErrors('reason');

        $this->assertSame('flagship', $row->fresh()->gym_id);
        $this->assertSame($since, ExerciseLibraryChange::currentVersion());
        $this->assertSame(0, Exercise::onlyTrashed()->count());
    }

    #[Test]
    public function an_admin_who_is_not_a_library_editor_cannot_promote_a_gym_exercise(): void
    {
        $row = $this->gymOnly();
        $since = ExerciseLibraryChange::currentVersion();

        $this->promote($row, 'every gym carries sandbags', $this->admin(false))->assertForbidden();

        $this->assertSame('flagship', $row->fresh()->gym_id);
        $this->assertSame($since, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function a_promote_carrying_an_alias_a_standard_exercise_holds_is_refused_and_changes_nothing(): void
    {
        $holder = Exercise::factory()->create(['canonical_name' => 'sandbag_clean', 'name' => 'Sandbag Clean', 'user_id' => null]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $holder->id, 'alias_name' => 'sb shoulder']);
        $row = $this->gymOnly();
        $since = ExerciseLibraryChange::currentVersion();

        $response = $this->promote($row);

        $response->assertSessionHasErrors('library');
        $this->assertStringContainsString('sandbag_clean', session('errors')->first('library'));
        $this->assertSame('flagship', $row->fresh()->gym_id);
        $this->assertSame($since, ExerciseLibraryChange::currentVersion());
        $this->assertSame(0, Exercise::onlyTrashed()->count());
    }

    #[Test]
    public function a_promote_onto_an_id_a_removed_standard_exercise_still_holds_is_refused_and_changes_nothing(): void
    {
        Exercise::factory()->create(['canonical_name' => 'sandbag_shoulder', 'name' => 'Old Sandbag Shoulder', 'user_id' => null])->delete();
        $row = $this->gymOnly();
        $since = ExerciseLibraryChange::currentVersion();

        $this->promote($row)->assertSessionHasErrors('library');

        $this->assertStringContainsString('removed standard exercise', session('errors')->first('library'));
        $this->assertSame('flagship', $row->fresh()->gym_id);
        $this->assertSame($since, ExerciseLibraryChange::currentVersion());
        $this->assertSame(1, Exercise::onlyTrashed()->count());
    }

    #[Test]
    public function a_promote_onto_a_name_another_standard_exercise_has_is_refused_and_changes_nothing(): void
    {
        $holder = Exercise::factory()->create(['canonical_name' => 'shoulder_carry', 'name' => 'Sandbag Shoulder', 'user_id' => null]);
        $row = $this->gymOnly();
        $log = $this->logOn($row, User::factory()->create(), '2026-11-20 10:00:00');
        $since = ExerciseLibraryChange::currentVersion();
        $changes = ExerciseLibraryChange::count();
        $aliases = ExerciseAlias::withTrashed()->orderBy('id')->get()->toArray();

        $this->promote($row)->assertSessionHasErrors('library');

        $this->assertSame("A global exercise with the name 'Sandbag Shoulder' already exists.", session('errors')->first('library'));
        $this->assertSame('flagship', $row->fresh()->gym_id);
        $this->assertSame('Sandbag Shoulder', $holder->fresh()->name);
        $this->assertSame(2, Exercise::withTrashed()->count());
        $this->assertSame($aliases, ExerciseAlias::withTrashed()->orderBy('id')->get()->toArray());
        $this->assertSame($row->id, $log->fresh()->exercise_id);
        $this->assertSame($changes, ExerciseLibraryChange::count());
        $this->assertSame($since, ExerciseLibraryChange::currentVersion());
    }

    #[Test]
    public function an_unnamed_gym_edit_whose_standard_exercise_is_gone_is_refused_and_changes_nothing(): void
    {
        $standard = Exercise::factory()->create(['canonical_name' => 'sled_drag', 'name' => 'Sled Drag', 'user_id' => null]);
        $records = app(GymExerciseRecordService::class);
        $standardRecord = $records->standardRecordsFor(['sled_drag'])['sled_drag'];
        $row = $records->save('flagship', 'sled_drag', [...$standardRecord, 'video' => 'https://example.test/drag'], $standardRecord, Carbon::now(), ExerciseLibraryChangeSource::Prism);
        $standard->delete();
        $this->assertNull($row->fresh()->name);
        $since = ExerciseLibraryChange::currentVersion();

        $this->promote($row)->assertSessionHasErrors('library');

        $this->assertSame('flagship', $row->fresh()->gym_id);
        $this->assertSame($since, ExerciseLibraryChange::currentVersion());
    }
}
