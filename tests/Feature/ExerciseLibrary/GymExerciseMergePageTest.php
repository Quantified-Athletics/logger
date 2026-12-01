<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\LiftLog;
use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #102 S2: the existing merge page offers a gym-only exercise's merge to a library editor. Its edit page
 * links to it, the targets are every live standard exercise with the likely match first (the id without
 * its `_<digits>` suffix, then a name or alias equal to the gym exercise's name, then the rest by name),
 * and a reason field shows for a gym source only. An athlete's exercise keeps today's page and merge, and a
 * gym row with no name offers no "Add to standard library".
 */
class GymExerciseMergePageTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);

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
     * @param  list<string>  $aliases
     */
    private function standard(string $id, string $name, string $logType = 'dumbbell', array $aliases = []): Exercise
    {
        $exercise = Exercise::factory()->create([
            'canonical_name' => $id,
            'name' => $name,
            'user_id' => null,
            'log_type' => $logType,
        ]);

        foreach ($aliases as $alias) {
            ExerciseAlias::create(['user_id' => null, 'exercise_id' => $exercise->id, 'alias_name' => $alias]);
        }

        return $exercise;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function gymRecord(string $gymId, string $exerciseId, array $record): Exercise
    {
        $service = app(GymExerciseRecordService::class);

        return $service->save($gymId, $exerciseId, $record, $service->standardRecordsFor([$exerciseId])[$exerciseId] ?? null, Carbon::now(), ExerciseLibraryChangeSource::Prism)->refresh();
    }

    private function coveOnly(): Exercise
    {
        return $this->gymRecord('the-cove', 'db_pullover_1', [
            'id' => 'db_pullover_1',
            'name' => 'Cove Pullover',
            'aliases' => ['DB Pull-over'],
            'equipment' => ['dumbbells'],
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function quickActions(TestResponse $response): array
    {
        $component = collect($response->viewData('data')['components'])->firstWhere('type', 'quick_actions');
        $this->assertNotNull($component, 'The page has no quick actions.');

        return $component['data']['actions'];
    }

    /**
     * @return list<string>
     */
    private function targetIds(TestResponse $response): array
    {
        return $response->viewData('targetsWithInfo')->map(fn (array $info): string => $info['exercise']->canonical_name)->all();
    }

    #[Test]
    public function a_gym_only_exercises_edit_page_links_an_editor_to_the_merge_page(): void
    {
        $row = $this->coveOnly();

        $actions = $this->quickActions($this->actingAs($this->editor)->get(route('exercises.edit', $row))->assertOk());

        $this->assertSame(['Add to standard library', 'Merge into another exercise'], array_column($actions, 'text'));
        $this->assertSame('link', $actions[1]['type']);
        $this->assertSame(route('exercises.show-merge', $row), $actions[1]['url']);
    }

    #[Test]
    public function a_retired_gym_only_exercise_still_links_to_the_merge_page_and_opens_it(): void
    {
        $this->standard('db_pullover', 'DB Pullover');
        $row = $this->coveOnly();
        app(GymExerciseRecordService::class)->retire('the-cove', 'db_pullover_1', now(), ExerciseLibraryChangeSource::Prism);

        $actions = $this->quickActions($this->actingAs($this->editor)->get(route('exercises.edit', $row->fresh()))->assertOk());
        $this->assertContains(route('exercises.show-merge', $row), array_column($actions, 'url'));

        $response = $this->actingAs($this->editor)->get(route('exercises.show-merge', $row->fresh()))->assertOk();
        $this->assertSame(['db_pullover'], $this->targetIds($response));
    }

    #[Test]
    public function a_gym_edit_has_no_merge_link_and_no_merge_page(): void
    {
        $this->standard('db_pullover', 'DB Pullover');
        $edit = $this->gymRecord('the-cove', 'db_pullover', ['id' => 'db_pullover', 'name' => 'DB Pullover', 'equipment' => ['dumbbells', 'bench']]);

        $actions = $this->quickActions($this->actingAs($this->editor)->get(route('exercises.edit', $edit))->assertOk());

        $this->assertSame(['Merge into standard'], array_column($actions, 'text'));
        $this->actingAs($this->editor)->get(route('exercises.show-merge', $edit))->assertForbidden();
    }

    #[Test]
    public function the_merge_page_lists_the_id_match_first_then_name_matches_then_the_rest_by_name(): void
    {
        $this->standard('zercher_squat', 'Zercher Squat', 'barbell');
        $this->standard('ab_wheel', 'Ab Wheel', 'bodyweight');
        $this->standard('straight_arm_pulldown', 'Straight-Arm Pulldown', 'cable', ['Cove Pullover']);
        $this->standard('db_pullover', 'DB Pullover');
        $this->standard('cove_pullover', 'cove pullover', 'cable');
        $this->standard('bench_press', 'Bench Press', 'barbell')->delete();
        $row = $this->coveOnly();
        Exercise::factory()->create(['canonical_name' => 'my_pullover', 'name' => 'My Pullover', 'user_id' => User::factory()->create()->id]);

        $response = $this->actingAs($this->editor)->get(route('exercises.show-merge', $row))->assertOk();

        $response->assertViewIs('exercises.merge');
        $this->assertSame(
            ['db_pullover', 'cove_pullover', 'straight_arm_pulldown', 'ab_wheel', 'zercher_squat'],
            $this->targetIds($response),
            'Every live standard exercise is a target, whatever its log type: the id match, the name and alias matches, then the rest by name.',
        );
        $response->assertSeeInOrder(['DB Pullover', 'cove pullover', 'Straight-Arm Pulldown', 'Ab Wheel', 'Zercher Squat']);
        $response->assertSee('The Cove');
        $response->assertSee('action="'.route('exercises.merge', $row).'"', false);
    }

    #[Test]
    public function the_targets_carry_their_log_counts(): void
    {
        $target = $this->standard('db_pullover', 'DB Pullover');
        $row = $this->coveOnly();
        foreach ([User::factory()->create(), User::factory()->create()] as $athlete) {
            LiftLog::factory()->create(['exercise_id' => $target->id, 'user_id' => $athlete->id]);
        }
        LiftLog::factory()->create(['exercise_id' => $target->id, 'user_id' => $athlete->id]);

        $response = $this->actingAs($this->editor)->get(route('exercises.show-merge', $row))->assertOk();

        $info = $response->viewData('targetsWithInfo')->first();
        $this->assertSame(['lift_logs_count' => 3, 'users_count' => 2], $info['stats']);
        $this->assertTrue($info['compatibility']['can_merge']);
    }

    #[Test]
    public function the_reason_field_shows_for_a_gym_source_and_not_for_an_athletes_exercise(): void
    {
        $this->standard('db_pullover', 'DB Pullover');
        $row = $this->coveOnly();
        $athletes = Exercise::factory()->create(['name' => 'My Pullover', 'user_id' => User::factory()->create()->id, 'log_type' => 'dumbbell']);

        $gymPage = $this->actingAs($this->editor)->get(route('exercises.show-merge', $row))->assertOk();
        $gymPage->assertSee('name="reason"', false);
        $gymPage->assertDontSee('name="create_alias"', false);

        $athletePage = $this->actingAs($this->editor)->get(route('exercises.show-merge', $athletes))->assertOk();
        $athletePage->assertDontSee('name="reason"', false);
        $athletePage->assertSee('name="create_alias"', false);
    }

    #[Test]
    public function the_merge_page_is_refused_to_a_non_editor_admin_for_a_gym_exercise(): void
    {
        $this->standard('db_pullover', 'DB Pullover');
        $row = $this->coveOnly();
        $nonEditor = $this->admin(false);

        $this->actingAs($nonEditor)->get(route('exercises.show-merge', $row))->assertForbidden();
        $response = $this->actingAs($nonEditor)->get(route('exercises.edit', $row))->assertOk();
        $response->assertDontSee('Merge into another exercise');
        $this->actingAs(User::factory()->create())->get(route('exercises.show-merge', $row))->assertForbidden();
    }

    #[Test]
    public function an_athletes_exercise_keeps_its_merge_page_and_merge(): void
    {
        $this->standard('db_pullover', 'DB Pullover');
        $this->standard('ab_wheel', 'Ab Wheel', 'bodyweight');
        $this->standard('db_row', 'DB Row');
        $this->coveOnly();
        $owner = User::factory()->create(['name' => 'Ann Athlete']);
        $athletes = Exercise::factory()->create(['name' => 'My Pullover', 'user_id' => $owner->id, 'log_type' => 'dumbbell']);
        $log = LiftLog::factory()->create(['exercise_id' => $athletes->id, 'user_id' => $owner->id]);

        $response = $this->actingAs($this->editor)->get(route('exercises.show-merge', $athletes))->assertOk();

        $this->assertSame(['ab_wheel', 'db_pullover', 'db_row'], $this->targetIds($response), 'Every standard exercise, by name, whatever its log type (#109).');
        $response->assertSee('Owner: Ann Athlete');

        $target = Exercise::query()->standard()->where('canonical_name', 'db_row')->sole();
        $this->actingAs($this->editor)->post(route('exercises.merge', $athletes), ['target_exercise_id' => $target->id, 'create_alias' => '1'])
            ->assertRedirect(route('exercises.index'))
            ->assertSessionHas('success');
        $this->assertSame($target->id, $log->fresh()->exercise_id);
    }

    #[Test]
    public function a_gym_row_with_no_name_offers_no_add_to_standard_library(): void
    {
        $standard = $this->standard('sled_drag', 'Sled Drag');
        $records = app(GymExerciseRecordService::class);
        $standardRecord = $records->standardRecordsFor(['sled_drag'])['sled_drag'];
        $row = $records->save('flagship', 'sled_drag', [...$standardRecord, 'video' => 'https://example.test/drag'], $standardRecord, Carbon::now(), ExerciseLibraryChangeSource::Prism);
        $standard->delete();
        $this->assertNull($row->fresh()->name);

        $response = $this->actingAs($this->editor)->get(route('exercises.edit', $row->fresh()))->assertOk();

        $response->assertDontSee('Add to standard library');
        $this->assertSame(['Merge into another exercise'], array_column($this->quickActions($response), 'text'));
    }
}
