<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\LiftLog;
use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #91 S2: every write that changes a gym row's own record writes one `exercise_library_changes` row in
 * the same transaction, with the gym, the op, `before` and `after` as `feedRecord()` shapes, the source,
 * the user and the reason. A write that changes nothing writes none. Gym rows and their aliases get
 * activity log entries; a re-resolved gym row gets an activity entry but no change row.
 */
class GymWritesRecordHistoryTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        $standard = Exercise::factory()->create([
            'canonical_name' => 'banded_push_up',
            'name' => 'Push-Up (Banded)',
            'user_id' => null,
            'equipment' => ['band'],
        ]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $standard->id, 'alias_name' => 'Banded Pushup']);

        $this->path = tempnam(sys_get_temp_dir(), 'gym-history');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    /**
     * @param  list<array{exercise_id: string, record: array<string, mixed>}>  $upserts
     * @param  list<array{exercise_id: string}>  $removals
     */
    private function push(User $coach, array $upserts, array $removals = []): void
    {
        Sanctum::actingAs($this->asPrismProgrammer($coach, 'flagship'), ['*']);

        $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->postJson('/api/sync/prism/flagship/exercises', ['upserts' => $upserts, 'removals' => $removals])
            ->assertOk();
    }

    /**
     * @return array{exercise_id: string, record: array<string, mixed>}
     */
    private function sandbag(string $name = 'Sandbag Shoulder'): array
    {
        return ['exercise_id' => 'sandbag_shoulder', 'record' => ['id' => 'sandbag_shoulder', 'name' => $name, 'aliases' => ['SB Shoulder'], 'equipment' => ['sandbag']]];
    }

    /**
     * @return array{exercise_id: string, record: array<string, mixed>}
     */
    private function pushUp(): array
    {
        return ['exercise_id' => 'banded_push_up', 'record' => ['id' => 'banded_push_up', 'name' => 'Push-Up (Banded)', 'aliases' => ['Banded Pushup', 'Band PU'], 'equipment' => ['band']]];
    }

    private function gymRow(string $exerciseId): Exercise
    {
        return Exercise::withTrashed()->where('gym_id', 'flagship')->where('canonical_name', $exerciseId)->sole();
    }

    /**
     * @return \Illuminate\Support\Collection<int, ExerciseLibraryChange>
     */
    private function gymChanges()
    {
        return ExerciseLibraryChange::query()->whereNotNull('gym_id')->orderBy('id')->get();
    }

    private function editor(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$user->email]]);

        return $user;
    }

    #[Test]
    public function a_prism_push_that_adds_changes_and_removes_writes_one_row_each(): void
    {
        $coach = User::factory()->create();

        $this->push($coach, [$this->sandbag(), $this->pushUp()]);
        $this->push($coach, [$this->sandbag('Sandbag To Shoulder')], [['exercise_id' => 'banded_push_up']]);

        $changes = $this->gymChanges();
        $this->assertCount(4, $changes);
        foreach ($changes as $change) {
            $this->assertSame('flagship', $change->gym_id);
            $this->assertSame('prism', $change->source);
            $this->assertSame($coach->id, $change->user_id);
            $this->assertNull($change->reason);
            $this->assertNull($change->into);
        }

        [$addSandbag, $addPushUp, $updateSandbag, $removePushUp] = $changes->all();

        $this->assertSame(['add', 'sandbag_shoulder', null], [$addSandbag->op, $addSandbag->canonical_name, $addSandbag->before]);
        $this->assertSame(['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'aliases' => ['SB Shoulder'], 'equipment' => ['sandbag']], $addSandbag->after);

        $this->assertSame(['add', 'banded_push_up', null], [$addPushUp->op, $addPushUp->canonical_name, $addPushUp->before]);
        $this->assertSame(['id' => 'banded_push_up', 'aliases' => ['Band PU']], $addPushUp->after, 'The gym\'s own record, not the layered one.');

        $this->assertSame('update', $updateSandbag->op);
        $this->assertSame($addSandbag->after, $updateSandbag->before);
        $this->assertSame('Sandbag To Shoulder', $updateSandbag->after['name']);

        $this->assertSame('remove', $removePushUp->op);
        $this->assertSame('banded_push_up', $removePushUp->canonical_name);
        $this->assertSame(['id' => 'banded_push_up', 'aliases' => ['Band PU']], $removePushUp->before);
        $this->assertSame(['id' => 'banded_push_up', 'aliases' => ['Band PU']], $removePushUp->after, 'A removal\'s after is the removed shape.');
    }

    #[Test]
    public function a_push_that_changes_nothing_writes_no_row(): void
    {
        $coach = User::factory()->create();
        $this->push($coach, [$this->sandbag(), $this->pushUp()], [['exercise_id' => 'never_stored']]);
        $count = ExerciseLibraryChange::query()->count();

        $this->push($coach, [$this->sandbag(), $this->pushUp()], [['exercise_id' => 'never_stored']]);

        $this->assertSame($count, ExerciseLibraryChange::query()->count());
        $this->assertCount(2, $this->gymChanges(), 'Removing an id the gym never stored changes no record.');
    }

    #[Test]
    public function a_removal_that_retires_a_row_with_lift_logs_writes_a_remove_row(): void
    {
        $coach = User::factory()->create();
        $this->push($coach, [$this->sandbag()]);
        LiftLog::factory()->create(['exercise_id' => $this->gymRow('sandbag_shoulder')->id]);

        $this->push($coach, [], [['exercise_id' => 'sandbag_shoulder']]);

        $this->assertSame(['add', 'remove'], $this->gymChanges()->pluck('op')->all());
        $remove = $this->gymChanges()->last();
        $this->assertSame('flagship', $remove->gym_id);
        $this->assertSame('prism', $remove->source);
        $this->assertSame($coach->id, $remove->user_id);
        $this->assertNull($remove->reason);
        $this->assertSame($remove->before, $remove->after);
        $this->assertSame('Sandbag Shoulder', $remove->before['name']);
        $this->assertNotNull($this->gymRow('sandbag_shoulder')->retired_at);
    }

    #[Test]
    public function a_re_added_removed_row_is_an_add(): void
    {
        $coach = User::factory()->create();
        $this->push($coach, [$this->sandbag()]);
        $this->push($coach, [], [['exercise_id' => 'sandbag_shoulder']]);

        $this->push($coach, [$this->sandbag()]);

        $this->assertSame(['add', 'remove', 'add'], $this->gymChanges()->pluck('op')->all());
        $this->assertNull($this->gymChanges()->last()->before);
    }

    #[Test]
    public function the_gym_form_writes_one_row_with_its_reason(): void
    {
        $this->push(User::factory()->create(), [$this->sandbag()]);
        $row = $this->gymRow('sandbag_shoulder');
        $editor = $this->editor();

        $this->actingAs($editor)->put(route('exercises.update', $row), [
            'name' => 'Sandbag Shoulder',
            'aliases' => 'SB Shoulder',
            'equipment' => 'sandbag, mat',
            'reason' => 'they use a mat',
        ])->assertSessionHasNoErrors();

        $change = $this->gymChanges()->last();
        $this->assertCount(2, $this->gymChanges());
        $this->assertSame(['update', 'flagship', 'admin', $editor->id, 'they use a mat'], [$change->op, $change->gym_id, $change->source, $change->user_id, $change->reason]);
        $this->assertSame(['sandbag'], $change->before['equipment']);
        $this->assertSame(['sandbag', 'mat'], $change->after['equipment']);
    }

    #[Test]
    public function the_gym_form_writes_a_null_reason_when_none_is_given(): void
    {
        $this->push(User::factory()->create(), [$this->sandbag()]);
        $row = $this->gymRow('sandbag_shoulder');

        $this->actingAs($this->editor())->put(route('exercises.update', $row), [
            'name' => 'Sandbag Shoulder',
            'aliases' => 'SB Shoulder',
            'equipment' => 'sandbag, mat',
            'reason' => '',
        ])->assertSessionHasNoErrors();

        $this->assertCount(2, $this->gymChanges());
        $this->assertNull($this->gymChanges()->last()->reason);
    }

    #[Test]
    public function a_gym_form_save_that_changes_nothing_writes_no_row(): void
    {
        $this->push(User::factory()->create(), [$this->sandbag()]);
        $row = $this->gymRow('sandbag_shoulder');

        $this->actingAs($this->editor())->put(route('exercises.update', $row), [
            'name' => 'Sandbag Shoulder',
            'aliases' => 'SB Shoulder',
            'equipment' => 'sandbag',
            'reason' => 'nothing really',
        ])->assertSessionHasNoErrors();

        $this->assertCount(1, $this->gymChanges());
    }

    #[Test]
    public function the_gym_form_shows_an_optional_reason_field(): void
    {
        $this->push(User::factory()->create(), [$this->sandbag()]);

        $this->actingAs($this->editor())->get(route('exercises.edit', $this->gymRow('sandbag_shoulder')))
            ->assertOk()
            ->assertSee('name="reason"', false);
    }

    #[Test]
    public function the_overlay_import_writes_command_rows(): void
    {
        file_put_contents($this->path, json_encode(['gym' => 'flagship', 'exercises' => [$this->sandbag()]]));
        $this->artisan('prism:import-exercise-overlay', ['path' => $this->path, '--no-interaction' => true])->assertSuccessful();

        $sandbag = $this->sandbag();
        $sandbag['record']['aliases'][] = 'Bag Shoulder';
        file_put_contents($this->path, json_encode(['gym' => 'flagship', 'exercises' => [$sandbag]]));
        $this->artisan('prism:import-exercise-overlay', ['path' => $this->path, '--no-interaction' => true])->assertSuccessful();
        $this->artisan('prism:import-exercise-overlay', ['path' => $this->path, '--no-interaction' => true])->assertSuccessful();

        $changes = $this->gymChanges();
        $this->assertSame(['add', 'update'], $changes->pluck('op')->all());
        $this->assertSame(['command', 'command'], $changes->pluck('source')->all());
        $this->assertSame([null, null], $changes->pluck('user_id')->all());
        $this->assertSame([null, null], $changes->pluck('reason')->all());
        $this->assertSame(['SB Shoulder', 'Bag Shoulder'], $changes->last()->after['aliases']);
    }

    #[Test]
    public function a_gym_rows_save_and_its_aliases_get_activity_log_entries(): void
    {
        $coach = User::factory()->create();
        $this->push($coach, [$this->sandbag()]);
        $row = $this->gymRow('sandbag_shoulder');
        $alias = $row->aliases()->sole();

        $this->assertTrue(Activity::query()->where('subject_type', Exercise::class)->where('subject_id', $row->id)->where('event', 'created')->exists());
        $this->assertTrue(Activity::query()->where('subject_type', ExerciseAlias::class)->where('subject_id', $alias->id)->where('event', 'created')->exists());

        $this->push($coach, [], [['exercise_id' => 'sandbag_shoulder']]);

        $this->assertTrue(Activity::query()->where('subject_type', Exercise::class)->where('subject_id', $row->id)->where('event', 'deleted')->exists());
        $this->assertTrue(Activity::query()->where('subject_type', ExerciseAlias::class)->where('subject_id', $alias->id)->where('event', 'deleted')->exists());
    }

    #[Test]
    public function a_gym_row_follows_its_standard_row_with_no_activity_entry_and_no_change_row(): void
    {
        app(ExerciseLibraryOpsService::class)->apply(['ops' => [
            ['op' => 'add', 'id' => 'carry', 'set' => ['name' => 'Carry', 'equipment' => ['dumbbells'], 'motion' => 'carry'], 'reason' => 'new'],
        ]], false, ExerciseLibraryChangeSource::Command);
        $this->push(User::factory()->create(), [['exercise_id' => 'carry', 'record' => ['id' => 'carry', 'name' => 'Carry', 'aliases' => [], 'equipment' => ['dumbbells'], 'motion' => 'carry', 'video' => 'https://example.test/a']]]);
        $row = $this->gymRow('carry');
        $gymChanges = $this->gymChanges()->count();

        app(ExerciseLibraryOpsService::class)->apply(['ops' => [
            ['op' => 'update', 'id' => 'carry', 'set' => ['equipment' => ['kettlebells']], 'reason' => 'kettlebells now'],
        ]], false, ExerciseLibraryChangeSource::Command);

        $this->assertSame('weighted-carry-2-kb', $row->fresh()->log_type);
        $this->assertSame($gymChanges, $this->gymChanges()->count());
        $this->assertFalse(Activity::query()
            ->where('subject_type', Exercise::class)
            ->where('subject_id', $row->id)
            ->where('event', 'updated')
            ->exists(), 'The log type is worked out on read and not logged (#141).');
    }

    #[Test]
    public function a_push_that_only_reorders_a_maps_keys_writes_no_row(): void
    {
        $coach = User::factory()->create();
        $sandbag = $this->sandbag();
        $sandbag['record']['regionsLoaded'] = ['shoulders' => 'high', 'hips' => 'low'];
        $this->push($coach, [$sandbag]);

        $sandbag['record']['regionsLoaded'] = ['hips' => 'low', 'shoulders' => 'high'];
        $this->push($coach, [$sandbag]);

        $this->assertSame(['add'], $this->gymChanges()->pluck('op')->all());
    }

    #[Test]
    public function a_re_added_row_gets_a_restored_activity_entry(): void
    {
        $coach = User::factory()->create();
        $bare = ['exercise_id' => 'sled_drag', 'record' => ['id' => 'sled_drag', 'name' => 'Sled Drag', 'aliases' => []]];
        $this->push($coach, [$bare]);
        $this->push($coach, [], [['exercise_id' => 'sled_drag']]);

        $this->push($coach, [$bare]);

        $this->assertSame(
            ['created', 'deleted', 'restored'],
            Activity::query()->where('subject_type', Exercise::class)->where('subject_id', $this->gymRow('sled_drag')->id)->orderBy('id')->pluck('event')->all(),
        );
    }

    #[Test]
    public function removing_a_gym_spelling_by_command_writes_a_command_row(): void
    {
        $this->push(User::factory()->create(), [$this->sandbag()]);
        $alias = $this->gymRow('sandbag_shoulder')->aliases()->sole();

        $this->artisan('aliases:remove')
            ->expectsQuestion('Enter the alias IDs to remove (comma-separated, or "all" to remove all)', (string) $alias->id)
            ->expectsConfirmation('Are you sure you want to remove these aliases?', 'yes')
            ->assertSuccessful();

        $this->assertSoftDeleted($alias);
        $change = $this->gymChanges()->last();
        $this->assertSame(['update', 'flagship', 'command', null, null], [$change->op, $change->gym_id, $change->source, $change->user_id, $change->reason]);
        $this->assertSame(['SB Shoulder'], $change->before['aliases']);
        $this->assertSame([], $change->after['aliases']);
    }
}
