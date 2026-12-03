<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\LiftLog;
use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #97: the other readers of a gym's record (`feedRecord`, null for a retired row): the library pull's gym
 * part lists a retired id as removed, and neither the edit page, the overlay import nor `aliases:remove`
 * treats a retired row as an empty record, rewrites it or brings it back.
 */
class RetiredGymExerciseReadersTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private User $coach;

    private Exercise $retired;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        $this->coach = User::factory()->create();

        $this->push([[
            'exercise_id' => 'sandbag_shoulder',
            'record' => ['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'equipment' => ['sandbag'], 'aliases' => ['Bag Shoulder']],
        ]]);
        $this->retired = Exercise::where('gym_id', 'flagship')->sole();
        LiftLog::factory()->create(['exercise_id' => $this->retired->id, 'user_id' => User::factory()->create()->id]);
    }

    #[Test]
    public function the_library_pull_lists_a_retired_exercise_as_removed(): void
    {
        $since = ExerciseLibraryChange::currentVersion();

        $this->retire();

        $delta = $this->pull("since={$since}&gym=flagship");
        $this->assertFalse($delta['gym']['full']);
        $this->assertSame([], $delta['gym']['records']);
        $this->assertSame(['sandbag_shoulder'], $delta['gym']['removed']);

        $full = $this->pull('gym=flagship');
        $this->assertTrue($full['gym']['full']);
        $this->assertSame([], $full['gym']['records']);
        $this->assertSame([], $full['gym']['removed']);
    }

    #[Test]
    public function the_edit_page_shows_a_retired_exercises_record_and_a_save_is_refused(): void
    {
        $this->retire();
        $editor = $this->editor();
        $before = $this->retired->fresh()->getAttributes();

        $this->actingAs($editor)
            ->get(route('exercises.edit', $this->retired))
            ->assertOk()
            ->assertSee('Sandbag Shoulder')
            ->assertSee('Bag Shoulder')
            ->assertSee('has removed this exercise')
            ->assertDontSee('Update Exercise');

        $this->actingAs($editor)
            ->from(route('exercises.edit', $this->retired))
            ->put(route('exercises.update', $this->retired), ['name' => 'Renamed'])
            ->assertRedirect(route('exercises.edit', $this->retired))
            ->assertSessionHasErrors('retired');

        $this->assertEquals($before, $this->retired->fresh()->getAttributes());
        $this->assertSame(['Bag Shoulder'], $this->retired->aliases()->pluck('alias_name')->all());
    }

    #[Test]
    public function the_overlay_import_leaves_a_retired_exercise_as_it_is(): void
    {
        $this->retire();
        $before = $this->retired->fresh()->getAttributes();

        $path = tempnam(sys_get_temp_dir(), 'overlay');
        file_put_contents($path, json_encode(['gym' => 'flagship', 'exercises' => [[
            'exercise_id' => 'sandbag_shoulder',
            'record' => ['id' => 'sandbag_shoulder', 'name' => 'Sandbag Shoulder', 'aliases' => ['Shouldering']],
        ]]]));

        $this->artisan('prism:import-exercise-overlay', ['path' => $path])->assertSuccessful();
        unlink($path);

        $this->assertEquals($before, $this->retired->fresh()->getAttributes());
        $this->assertSame(['Bag Shoulder'], $this->retired->aliases()->pluck('alias_name')->all());
    }

    #[Test]
    public function removing_a_retired_exercises_spelling_deletes_it_and_writes_no_change_row(): void
    {
        $this->retire();
        $changes = ExerciseLibraryChange::query()->count();
        $alias = ExerciseAlias::where('exercise_id', $this->retired->id)->sole();

        $this->artisan('aliases:remove')
            ->expectsQuestion('Enter the alias IDs to remove (comma-separated, or "all" to remove all)', (string) $alias->id)
            ->expectsConfirmation('Are you sure you want to remove these aliases?', 'yes')
            ->assertSuccessful();

        $this->assertSame(0, $this->retired->aliases()->count());
        $this->assertSame($changes, ExerciseLibraryChange::query()->count());
        $this->assertNotNull($this->retired->fresh()->retired_at);
    }

    private function retire(): void
    {
        $this->push([], [['exercise_id' => 'sandbag_shoulder']]);
        $this->assertNotNull($this->retired->fresh()->retired_at);
    }

    private function editor(): User
    {
        $editor = User::factory()->create();
        $editor->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$editor->email]]);

        return $editor;
    }

    /**
     * @param  list<array{exercise_id: string, record: array<string, mixed>}>  $upserts
     * @param  list<array{exercise_id: string}>  $removals
     */
    private function push(array $upserts, array $removals = []): void
    {
        Sanctum::actingAs($this->asPrismProgrammer($this->coach, 'flagship'), ['*']);

        $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->postJson('/api/sync/prism/flagship/exercises', ['upserts' => $upserts, 'removals' => $removals])
            ->assertOk();

        $this->app['auth']->forgetGuards();
    }

    /**
     * @return array<string, mixed>
     */
    private function pull(string $query): array
    {
        return $this->withHeaders(['X-Device-Id' => 'dev-athlete'])->getJson("/api/sync/library?{$query}")->assertOk()->json();
    }
}
