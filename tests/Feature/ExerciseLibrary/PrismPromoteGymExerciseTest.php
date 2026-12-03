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
use App\Models\Role;
use App\Models\User;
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
 * #104 S1: `POST /api/sync/prism/{gym}/exercises/{exerciseId}/promote` runs, for a library editor, the
 * three actions the web UI has: promote a gym-only exercise, merge a gym's edit into its standard
 * exercise, or merge a gym-only exercise `into` another standard exercise. The change rows carry source
 * `prism`; a refusal is a 422 `{refused: [{index, reason}]}` and changes nothing.
 */
class PrismPromoteGymExerciseTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);

        $this->editor = User::factory()->create();
        $this->editor->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$this->editor->email]]);
    }

    /**
     * @param  array<string, mixed>  $set
     */
    private function standard(string $id, string $name, array $set = []): Exercise
    {
        app(ExerciseLibraryOpsService::class)->apply(['ops' => [[
            'op' => 'add',
            'id' => $id,
            'set' => ['name' => $name, ...$set],
            'reason' => 'new',
        ]]], false, ExerciseLibraryChangeSource::Command);

        return Exercise::query()->standard()->where('canonical_name', $id)->sole();
    }

    /**
     * A gym's gym-only exercise, stored as Prism's push stores it.
     *
     * @param  array<string, mixed>  $extra
     */
    private function gymOnly(string $gymId = 'flagship', string $id = 'sandbag_shoulder', array $extra = []): Exercise
    {
        return app(GymExerciseRecordService::class)->save($gymId, $id, [
            'id' => $id,
            'name' => 'Sandbag Shoulder',
            'aliases' => ['SB Shoulder'],
            'equipment' => ['sandbag'],
            ...$extra,
        ], null, Carbon::now(), ExerciseLibraryChangeSource::Prism)->refresh();
    }

    /**
     * A gym's edit of the standard carry, stored as its diff on the standard.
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
            ...$record,
        ], $standardRecord, Carbon::now(), ExerciseLibraryChangeSource::Prism)->refresh();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function promote(string $gym, string $exerciseId, array $body, ?User $user = null): TestResponse
    {
        Sanctum::actingAs($this->asPrismProgrammer($user ?? $this->editor, 'flagship'), ['*']);

        return $this->withHeaders(['X-Device-Id' => 'prism-1'])
            ->postJson("/api/sync/prism/{$gym}/exercises/{$exerciseId}/promote", $body);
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
     * Everything a promote or merge could change, to prove a refusal changed nothing.
     *
     * @return array<string, mixed>
     */
    private function state(): array
    {
        return json_decode(json_encode([
            'version' => ExerciseLibraryChange::currentVersion(),
            'exercises' => Exercise::withTrashed()->orderBy('id')->get()
                ->map(fn (Exercise $row): array => $row->only(['id', 'canonical_name', 'name', 'user_id', 'gym_id', 'deleted_at', 'retired_at', 'former_ids']))
                ->all(),
            'aliases' => ExerciseAlias::query()->orderBy('id')->get(['exercise_id', 'alias_name', 'user_id'])->toArray(),
            'logs' => LiftLog::withTrashed()->orderBy('id')->pluck('exercise_id', 'id')->all(),
        ]), true);
    }

    /**
     * @return array<string, mixed>
     */
    private function standardRecord(string $id): array
    {
        return app(ExerciseLibraryExportService::class)->record(Exercise::query()->standard()->where('canonical_name', $id)->sole());
    }

    #[Test]
    public function a_gym_only_exercise_without_into_becomes_standard_with_source_prism(): void
    {
        $row = $this->gymOnly();
        $since = ExerciseLibraryChange::currentVersion();

        $this->promote('flagship', 'sandbag_shoulder', ['reason' => 'every gym carries sandbags'])
            ->assertOk()
            ->assertExactJson(['version' => ExerciseLibraryChange::currentVersion(), 'id' => 'sandbag_shoulder']);

        $promoted = Exercise::findOrFail($row->id);
        $this->assertNull($promoted->gym_id);
        $this->assertTrue($promoted->isStandard());

        $add = $this->changesAfter($since, false)->sole();
        $this->assertSame('add', $add->op);
        $this->assertSame('prism', $add->source);
        $this->assertSame($this->editor->id, $add->user_id);
        $this->assertSame('every gym carries sandbags', $add->reason);

        $remove = $this->changesAfter($since, true)->sole();
        $this->assertSame('remove', $remove->op);
        $this->assertSame('flagship', $remove->gym_id);
        $this->assertSame('prism', $remove->source);

        $this->assertTrue(Exercise::onlyTrashed()->where('gym_id', 'flagship')->where('canonical_name', 'sandbag_shoulder')->exists(), 'A tombstone for the feed.');
    }

    #[Test]
    public function a_gym_edit_without_into_merges_into_its_standard_exercise(): void
    {
        $standard = $this->standard('carry', 'Carry', ['aliases' => ['DB Carry'], 'equipment' => ['dumbbells']]);
        $row = $this->gymEdit('flagship', ['equipment' => ['kettlebells'], 'aliases' => ['DB Carry', 'Farmer Walk']]);
        $athlete = User::factory()->create();
        $log = LiftLog::create(['user_id' => $athlete->id, 'exercise_id' => $row->id, 'log_type' => $row->log_type, 'logged_at' => now()]);
        $since = ExerciseLibraryChange::currentVersion();

        $this->promote('flagship', 'carry', ['reason' => 'kettlebells everywhere'])
            ->assertOk()
            ->assertExactJson(['version' => ExerciseLibraryChange::currentVersion(), 'id' => 'carry']);

        $record = $this->standardRecord('carry');
        $this->assertSame(['kettlebells'], $record['equipment']);
        $this->assertEqualsCanonicalizing(['DB Carry', 'Farmer Walk'], $record['aliases']);
        $this->assertSame($standard->id, $log->fresh()->exercise_id);
        $this->assertNull(Exercise::query()->where('gym_id', 'flagship')->where('canonical_name', 'carry')->first());

        $update = $this->changesAfter($since, false)->sole();
        $this->assertSame('update', $update->op);
        $this->assertSame('prism', $update->source);
        $this->assertSame($this->editor->id, $update->user_id);
        $this->assertSame('kettlebells everywhere', $update->reason);

        $remove = $this->changesAfter($since, true)->sole();
        $this->assertSame('remove', $remove->op);
        $this->assertSame('prism', $remove->source);
    }

    #[Test]
    public function a_gym_only_exercise_with_into_merges_into_it_and_its_id_becomes_a_former_id(): void
    {
        $target = $this->standard('db_pullover', 'DB Pullover', ['equipment' => ['dumbbells']]);
        $row = $this->gymOnly('the-cove', 'db_pullover_1', ['name' => 'Cove Pullover', 'aliases' => ['DB Pull-over']]);
        $athlete = User::factory()->create();
        $log = LiftLog::create(['user_id' => $athlete->id, 'exercise_id' => $row->id, 'log_type' => $row->log_type, 'logged_at' => now()]);
        $since = ExerciseLibraryChange::currentVersion();

        $this->promote('the-cove', 'db_pullover_1', ['reason' => 'the same movement', 'into' => 'db_pullover'])
            ->assertOk()
            ->assertExactJson(['version' => ExerciseLibraryChange::currentVersion(), 'id' => 'db_pullover']);

        $record = $this->standardRecord('db_pullover');
        $this->assertSame('DB Pullover', $record['name']);
        $this->assertSame(['db_pullover_1'], $record['formerIds']);
        $this->assertEqualsCanonicalizing(['Cove Pullover', 'DB Pull-over'], $record['aliases']);
        $this->assertSame($target->id, $log->fresh()->exercise_id);
        $this->assertNull(Exercise::query()->where('gym_id', 'the-cove')->where('canonical_name', 'db_pullover_1')->first());

        $update = $this->changesAfter($since, false)->sole();
        $this->assertSame('update', $update->op);
        $this->assertSame('db_pullover', $update->canonical_name);
        $this->assertSame('prism', $update->source);
        $this->assertSame('the same movement', $update->reason);

        $remove = $this->changesAfter($since, true)->sole();
        $this->assertSame('remove', $remove->op);
        $this->assertSame('db_pullover_1', $remove->canonical_name);
        $this->assertSame('prism', $remove->source);
    }

    #[Test]
    public function a_retired_gym_only_exercise_can_be_promoted(): void
    {
        $row = $this->gymOnly();
        app(GymExerciseRecordService::class)->retire('flagship', 'sandbag_shoulder', now(), ExerciseLibraryChangeSource::Prism);
        $this->assertNotNull($row->fresh()->retired_at);
        $since = ExerciseLibraryChange::currentVersion();

        $this->promote('flagship', 'sandbag_shoulder', ['reason' => 'back in use'])
            ->assertOk()
            ->assertJsonPath('id', 'sandbag_shoulder');

        $promoted = Exercise::findOrFail($row->id);
        $this->assertTrue($promoted->isStandard());
        $this->assertNull($promoted->retired_at);
        $this->assertSame(['add'], $this->changesAfter($since, false)->pluck('op')->all());
        $this->assertSame('prism', $this->changesAfter($since, false)->sole()->source);
    }

    #[Test]
    public function a_signed_in_user_who_is_not_a_library_editor_is_refused_and_nothing_changes(): void
    {
        $this->gymOnly();
        $before = $this->state();

        $this->promote('flagship', 'sandbag_shoulder', ['reason' => 'why not'], User::factory()->create())
            ->assertForbidden();

        $this->assertSame($before, $this->state());
    }

    /**
     * #138 S1: the editor list alone is not enough; a library editor is an Admin on the list.
     */
    #[Test]
    public function an_allowlisted_non_admin_is_refused_on_promote_merge_and_merge_into_another(): void
    {
        $this->standard('carry', 'Carry', ['aliases' => ['DB Carry'], 'equipment' => ['dumbbells']]);
        $this->standard('db_pullover', 'DB Pullover', ['equipment' => ['dumbbells']]);
        $this->gymOnly();
        $this->gymEdit('flagship', ['equipment' => ['kettlebells']]);
        $this->gymOnly('the-cove', 'db_pullover_1', ['name' => 'Cove Pullover']);
        $listedNonAdmin = User::factory()->create();
        config(['exercise_library.editors' => [$listedNonAdmin->email]]);
        $before = $this->state();

        $this->promote('flagship', 'sandbag_shoulder', ['reason' => 'promote'], $listedNonAdmin)->assertForbidden();
        $this->promote('flagship', 'carry', ['reason' => 'merge'], $listedNonAdmin)->assertForbidden();
        $this->promote('the-cove', 'db_pullover_1', ['reason' => 'merge into', 'into' => 'db_pullover'], $listedNonAdmin)->assertForbidden();

        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function an_admin_not_on_the_editor_list_is_refused(): void
    {
        $this->gymOnly();
        config(['exercise_library.editors' => ['someone-else@example.test']]);
        $before = $this->state();

        $this->promote('flagship', 'sandbag_shoulder', ['reason' => 'why not'])->assertForbidden();

        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function a_signed_out_request_is_unauthorised(): void
    {
        $this->gymOnly();
        $before = $this->state();

        $this->withHeaders(['X-Device-Id' => 'prism-1'])
            ->postJson('/api/sync/prism/flagship/exercises/sandbag_shoulder/promote', ['reason' => 'why not'])
            ->assertUnauthorized();

        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function an_unknown_gym_is_not_found(): void
    {
        $this->gymOnly();

        $this->promote('nowhere', 'sandbag_shoulder', ['reason' => 'why not'])->assertNotFound();
    }

    #[Test]
    public function an_unknown_exercise_id_is_not_found(): void
    {
        $this->gymOnly();
        $this->standard('back_squat', 'Back Squat');

        $this->promote('flagship', 'no_such_exercise', ['reason' => 'why not'])->assertNotFound();
        $this->promote('the-cove', 'sandbag_shoulder', ['reason' => 'another gym holds it'])->assertNotFound();
        $this->promote('flagship', 'back_squat', ['reason' => 'a standard exercise, not the gym\'s'])->assertNotFound();
    }

    #[Test]
    public function a_soft_deleted_gym_exercise_is_not_found(): void
    {
        $this->gymOnly();
        app(GymExerciseRecordService::class)->remove('flagship', 'sandbag_shoulder', now());
        $before = $this->state();

        $this->promote('flagship', 'sandbag_shoulder', ['reason' => 'why not'])->assertNotFound();

        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function a_request_without_a_reason_is_refused_and_nothing_changes(): void
    {
        $this->gymOnly();
        $before = $this->state();

        foreach ([[], ['reason' => '   ']] as $body) {
            $this->promote('flagship', 'sandbag_shoulder', $body)
                ->assertUnprocessable()
                ->assertExactJson(['status' => 'error', 'message' => 'Give a reason for the change history.']);
        }

        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function a_duplicate_standard_name_is_refused_with_the_library_ops_shape_and_nothing_changes(): void
    {
        $this->standard('sandbag_carry', 'Sandbag Shoulder');
        $this->gymOnly();
        $before = $this->state();

        $response = $this->promote('flagship', 'sandbag_shoulder', ['reason' => 'every gym carries sandbags'])
            ->assertUnprocessable()
            ->assertJsonStructure(['refused' => [['index', 'reason']]]);

        $refused = $response->json('refused');
        $this->assertSame(0, $refused[0]['index']);
        $this->assertStringContainsString('Sandbag Shoulder', $refused[0]['reason']);
        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function into_on_a_gym_edit_is_refused_and_nothing_changes(): void
    {
        $this->standard('carry', 'Carry', ['aliases' => ['DB Carry'], 'equipment' => ['dumbbells']]);
        $this->standard('db_pullover', 'DB Pullover');
        $this->gymEdit('flagship', ['equipment' => ['kettlebells']]);
        $before = $this->state();

        $this->promote('flagship', 'carry', ['reason' => 'merge it', 'into' => 'db_pullover'])
            ->assertUnprocessable()
            ->assertExactJson(['refused' => [['index' => 0, 'reason' => "a gym's edit merges into its own standard exercise"]]]);

        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function an_unknown_or_non_standard_into_is_refused_and_nothing_changes(): void
    {
        $this->gymOnly('the-cove', 'db_pullover_1', ['name' => 'Cove Pullover', 'aliases' => []]);
        $this->gymOnly('flagship', 'sandbag_shoulder');
        $before = $this->state();

        foreach (['no_such_exercise', 'sandbag_shoulder'] as $into) {
            $response = $this->promote('the-cove', 'db_pullover_1', ['reason' => 'merge it', 'into' => $into])
                ->assertUnprocessable()
                ->assertJsonStructure(['refused' => [['index', 'reason']]]);
            $this->assertSame(0, $response->json('refused.0.index'));
        }

        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function a_blank_into_is_refused_rather_than_read_as_no_into(): void
    {
        $this->gymOnly();
        $before = $this->state();

        foreach (['', '   '] as $into) {
            $response = $this->promote('flagship', 'sandbag_shoulder', ['reason' => 'merge it', 'into' => $into])
                ->assertUnprocessable()
                ->assertJsonStructure(['refused' => [['index', 'reason']]]);
            $this->assertSame(0, $response->json('refused.0.index'));
        }

        $this->assertSame($before, $this->state());
    }

    #[Test]
    public function a_null_into_is_no_into(): void
    {
        $this->gymOnly();

        $this->promote('flagship', 'sandbag_shoulder', ['reason' => 'every gym carries sandbags', 'into' => null])
            ->assertOk()
            ->assertJsonPath('id', 'sandbag_shoulder');
    }

    #[Test]
    public function the_web_uis_actions_still_write_source_admin(): void
    {
        $this->standard('carry', 'Carry', ['aliases' => ['DB Carry'], 'equipment' => ['dumbbells']]);
        $target = $this->standard('db_pullover', 'DB Pullover');
        $gymOnly = $this->gymOnly();
        $gymEdit = $this->gymEdit('flagship', ['equipment' => ['kettlebells']]);
        $toMerge = $this->gymOnly('the-cove', 'db_pullover_1', ['name' => 'Cove Pullover', 'aliases' => []]);
        $since = ExerciseLibraryChange::currentVersion();

        $this->actingAs($this->editor)->post(route('exercises.promote', $gymOnly), ['reason' => 'promote'])->assertSessionHasNoErrors();
        $this->actingAs($this->editor)->post(route('exercises.promote', $gymEdit), ['reason' => 'merge the edit'])->assertSessionHasNoErrors();
        $this->actingAs($this->editor)->post(route('exercises.merge', $toMerge), ['target_exercise_id' => $target->id, 'reason' => 'merge into'])->assertSessionHasNoErrors();

        $changes = ExerciseLibraryChange::query()->where('id', '>', $since)->get();
        $this->assertSame(['promote', 'merge the edit', 'merge into'], $changes->pluck('reason')->unique()->values()->all());
        $this->assertSame(['admin'], $changes->pluck('source')->unique()->values()->all());
        $this->assertGreaterThanOrEqual(5, $changes->count(), 'A standard and a gym change row for each.');
    }
}
