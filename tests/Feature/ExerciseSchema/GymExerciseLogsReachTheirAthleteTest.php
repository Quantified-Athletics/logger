<?php

namespace Tests\Feature\ExerciseSchema;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #80 S2: a log synced onto a gym's own exercise belongs to the athlete who logged it. That athlete sees
 * the gym exercise among their exercises and on its logs page, and can edit the log; no other athlete sees
 * the gym row. Since S4 that athlete can also add a web log to it; another athlete still cannot.
 */
class GymExerciseLogsReachTheirAthleteTest extends TestCase
{
    use RefreshDatabase;

    private Exercise $gymExercise;

    private User $athlete;

    private User $otherAthlete;

    private LiftLog $liftLog;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);

        $this->gymExercise = Exercise::factory()->create([
            'name' => 'Face Pull',
            'canonical_name' => 'face_pull',
            'gym_id' => 'the-cove',
        ]);

        $this->athlete = User::factory()->create();
        $this->otherAthlete = User::factory()->create();

        $this->liftLog = LiftLog::factory()->create([
            'user_id' => $this->athlete->id,
            'exercise_id' => $this->gymExercise->id,
            'comments' => 'Synced',
            'logged_at' => now()->subDay()->setTime(10, 0),
        ]);
        foreach (range(1, 3) as $set) {
            $this->liftLog->liftSets()->create(['weight' => 20, 'reps' => 12, 'notes' => 'Synced']);
        }
    }

    #[Test]
    public function the_athlete_who_logged_on_a_gym_exercise_has_it_among_their_exercises(): void
    {
        foreach ([true, false] as $showGlobal) {
            $ids = Exercise::availableToUser($this->athlete->id, $showGlobal)->pluck('id')->all();

            $this->assertContains($this->gymExercise->id, $ids, 'showGlobal='.var_export($showGlobal, true));
        }
    }

    #[Test]
    public function an_athlete_with_no_logs_on_a_gym_exercise_never_has_it(): void
    {
        foreach ([true, false] as $showGlobal) {
            $ids = Exercise::availableToUser($this->otherAthlete->id, $showGlobal)->pluck('id')->all();

            $this->assertNotContains($this->gymExercise->id, $ids, 'showGlobal='.var_export($showGlobal, true));
        }
    }

    #[Test]
    public function another_athletes_log_on_a_gym_exercise_does_not_show_it_to_this_athlete(): void
    {
        LiftLog::factory()->create(['user_id' => $this->athlete->id, 'exercise_id' => $this->gymExercise->id]);

        $this->assertNotContains($this->gymExercise->id, Exercise::availableToUser($this->otherAthlete->id)->pluck('id')->all());
    }

    #[Test]
    public function the_athlete_sees_the_gym_exercise_in_their_metrics_list(): void
    {
        $response = $this->actingAs($this->athlete)->get(route('lift-logs.index'))->assertOk();

        $response->assertSee(route('exercises.show-logs', ['exercise' => $this->gymExercise, 'from' => 'lift-logs-index']), false);
    }

    #[Test]
    public function the_athlete_can_open_the_gym_exercises_logs_page(): void
    {
        $this->actingAs($this->athlete)
            ->get(route('exercises.show-logs', $this->gymExercise))
            ->assertOk()
            ->assertSee('Face Pull');
    }

    #[Test]
    public function another_athlete_cannot_open_the_gym_exercises_logs_page(): void
    {
        $this->actingAs($this->otherAthlete)
            ->get(route('exercises.show-logs', $this->gymExercise))
            ->assertForbidden();
    }

    #[Test]
    public function the_athlete_can_open_the_edit_page_of_their_log(): void
    {
        $this->actingAs($this->athlete)
            ->get(route('lift-logs.edit', $this->liftLog))
            ->assertOk()
            ->assertSee('Face Pull');
    }

    #[Test]
    public function the_athlete_can_edit_their_log_on_a_gym_exercise(): void
    {
        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $this->liftLog), $this->editPayload($this->gymExercise->id))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->liftLog->refresh();
        $this->assertSame($this->gymExercise->id, $this->liftLog->exercise_id);
        $this->assertSame('Edited', $this->liftLog->comments);
        $this->assertSame(4, $this->liftLog->liftSets()->count());
        $this->assertSame(15, $this->liftLog->liftSets()->first()->reps);
    }

    #[Test]
    public function editing_a_log_cannot_move_it_onto_another_gym_exercise(): void
    {
        $otherGymExercise = Exercise::factory()->create([
            'name' => 'Sled Drag',
            'canonical_name' => 'sled_drag',
            'gym_id' => 'the-cove',
        ]);
        $own = Exercise::factory()->create(['user_id' => $this->athlete->id]);
        $ownLog = LiftLog::factory()->create(['user_id' => $this->athlete->id, 'exercise_id' => $own->id]);
        $ownLog->liftSets()->create(['weight' => 20, 'reps' => 12]);

        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $ownLog), $this->editPayload($otherGymExercise->id, $ownLog))
            ->assertSessionHasErrors('exercise_id');

        $this->actingAs($this->athlete)
            ->put(route('lift-logs.update', $this->liftLog), $this->editPayload($otherGymExercise->id))
            ->assertSessionHasErrors('exercise_id');

        $this->assertSame($own->id, $ownLog->fresh()->exercise_id);
        $this->assertSame($this->gymExercise->id, $this->liftLog->fresh()->exercise_id);
    }

    #[Test]
    public function a_new_web_log_can_go_on_a_gym_exercise_the_athlete_has_logged_but_not_another_athletes(): void
    {
        $this->actingAs($this->athlete)
            ->get(route('lift-logs.create', ['exercise_id' => $this->gymExercise->id]))
            ->assertOk();

        $this->actingAs($this->athlete)
            ->post(route('lift-logs.store'), [
                'exercise_id' => $this->gymExercise->id,
                'weight' => 20,
                'reps' => 12,
                'rounds' => 3,
                'logged_at' => '10:00',
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->otherAthlete)
            ->get(route('lift-logs.create', ['exercise_id' => $this->gymExercise->id]))
            ->assertRedirect(route('mobile-entry.lifts'));

        $this->actingAs($this->otherAthlete)
            ->post(route('lift-logs.store'), [
                'exercise_id' => $this->gymExercise->id,
                'weight' => 20,
                'reps' => 12,
                'rounds' => 3,
                'logged_at' => '10:00',
            ])
            ->assertSessionHasErrors('exercise_id');

        $this->assertSame(2, $this->gymExercise->liftLogs()->count());
    }

    #[Test]
    public function the_lifts_picker_offers_no_gym_exercise_even_to_the_athlete_who_logged_it(): void
    {
        $own = Exercise::factory()->create(['user_id' => $this->athlete->id]);

        foreach ([$this->athlete, $this->otherAthlete] as $user) {
            $response = $this->actingAs($user)->get(route('mobile-entry.lifts'))->assertOk();

            $picker = collect($response->viewData('data')['components'])->firstWhere('type', 'item-list');
            $ids = array_column($picker['data']['items'], 'id');
            $this->assertNotContains('exercise-'.$this->gymExercise->id, $ids);
            if ($user->is($this->athlete)) {
                $this->assertContains('exercise-'.$own->id, $ids);
            }
        }
    }

    #[Test]
    public function an_admins_edit_page_of_a_gym_exercise_shows_its_usage_and_no_delete(): void
    {
        Role::factory()->create(['name' => 'Admin']);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::where('name', 'Admin')->first());
        config(['exercise_library.editors' => [$admin->email]]);

        $response = $this->actingAs($admin)->get(route('exercises.edit', $this->gymExercise))->assertOk();

        $types = collect($response->viewData('data')['components'])->pluck('type')->all();
        $this->assertContains('summary', $types);
        $quickActions = collect($response->viewData('data')['components'])->firstWhere('type', 'quick_actions');
        $this->assertSame(['Add to standard library', 'Merge into another exercise'], array_column($quickActions['data']['actions'], 'text'), 'An editor takes a gym-only exercise into the standard library (#100) or merges it into another (#102): no Delete.');
        $this->assertSame(route('exercises.promote', $this->gymExercise), $quickActions['data']['actions'][0]['action']);
        $response->assertSee('Total Lift Logs');
        $response->assertSee($this->athlete->name);
    }

    /**
     * @return array<string, mixed>
     */
    private function editPayload(int $exerciseId, ?LiftLog $liftLog = null): array
    {
        $liftLog ??= $this->liftLog;

        return [
            'exercise_id' => $exerciseId,
            'weight' => 25,
            'reps' => 15,
            'rounds' => 4,
            'comments' => 'Edited',
            'date' => $liftLog->logged_at->format('Y-m-d'),
            'logged_at' => '10:00',
        ];
    }
}
