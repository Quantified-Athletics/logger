<?php

namespace Tests\Feature\Sync;

use App\ExerciseLibrary\ExerciseLibraryChange;
use App\Models\Exercise;
use App\Models\ExerciseAlias;
use App\Models\LiftLog;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #97 S2: a retired gym exercise is skipped for anything new. A synced log from an athlete with no logs on
 * it never lands on it, by id, name or gym alias; an athlete who has logs on it keeps landing on it by id.
 * A retired id still counts as held, so another gym holding it keeps the id ambiguous. When the gym saves
 * the id again the row comes back with its logs, and removing it again while retired writes nothing.
 */
class RetiredGymExerciseTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private Exercise $retired;

    private User $loggedAthlete;

    private LiftLog $liftLog;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);

        $this->travelTo(now()->subDays(3));
        $this->retired = Exercise::create([
            'name' => 'Copenhagen Plank',
            'canonical_name' => 'copenhagen_plank',
            'gym_id' => 'the-cove',
        ]);
        ExerciseAlias::create(['user_id' => null, 'exercise_id' => $this->retired->id, 'alias_name' => 'Copenhagen']);

        $this->loggedAthlete = User::factory()->create();
        $this->liftLog = LiftLog::factory()->create([
            'user_id' => $this->loggedAthlete->id,
            'exercise_id' => $this->retired->id,
            'log_type' => 'static-hold',
            'logged_at' => now()->setTime(9, 0),
        ]);
        $this->travelBack();

        $this->pushToGym('the-cove', [], ['copenhagen_plank'])->assertOk();
        $this->assertNotNull($this->retired->fresh()->retired_at);
    }

    #[Test]
    public function a_log_by_id_from_an_athlete_without_logs_on_it_does_not_land_on_the_retired_row(): void
    {
        $athlete = User::factory()->create();

        $exercise = $this->exerciseOf($this->pushLog($athlete, 'Copenhagen Plank', 'copenhagen_plank'));

        $this->assertNotSame($this->retired->id, $exercise->id);
        $this->assertSame($athlete->id, $exercise->user_id);
    }

    #[Test]
    public function a_log_by_name_from_an_athlete_without_logs_on_it_does_not_land_on_the_retired_row(): void
    {
        $athlete = User::factory()->create();

        $exercise = $this->exerciseOf($this->pushLog($athlete, 'copenhagen plank', 'some_other_slug'));

        $this->assertNotSame($this->retired->id, $exercise->id);
        $this->assertSame($athlete->id, $exercise->user_id);
    }

    #[Test]
    public function a_log_by_gym_alias_from_an_athlete_without_logs_on_it_does_not_land_on_the_retired_row(): void
    {
        $athlete = User::factory()->create();

        $exercise = $this->exerciseOf($this->pushLog($athlete, 'COPENHAGEN', 'copenhagen_x'));

        $this->assertNotSame($this->retired->id, $exercise->id);
        $this->assertSame($athlete->id, $exercise->user_id);
    }

    #[Test]
    public function a_log_by_id_from_an_athlete_with_logs_on_it_lands_on_the_retired_row(): void
    {
        $exercise = $this->exerciseOf($this->pushLog($this->loggedAthlete, 'Copenhagen Plank', 'copenhagen_plank'));

        $this->assertSame($this->retired->id, $exercise->id);
        $this->assertSame(0, Exercise::where('user_id', $this->loggedAthlete->id)->count(), 'Their history does not split into a copy.');
        $this->assertNotNull($this->retired->fresh()->retired_at, 'The log does not bring the row back.');
    }

    #[Test]
    public function a_retired_id_another_gym_also_holds_stays_ambiguous(): void
    {
        $flagshipRow = Exercise::create(['name' => 'Copenhagen Plank', 'canonical_name' => 'copenhagen_plank', 'gym_id' => 'flagship']);
        $athlete = User::factory()->create();

        $exercise = $this->exerciseOf($this->pushLog($athlete, 'Copenhagen Side Plank', 'copenhagen_plank'));

        $this->assertNotSame($flagshipRow->id, $exercise->id);
        $this->assertNotSame($this->retired->id, $exercise->id);
        $this->assertSame($athlete->id, $exercise->user_id);
    }

    #[Test]
    public function saving_the_retired_id_again_brings_the_row_back_with_its_logs(): void
    {
        $since = now()->subSecond();
        $this->travel(1)->seconds();

        $this->pushToGym('the-cove', [[
            'exercise_id' => 'copenhagen_plank',
            'record' => ['id' => 'copenhagen_plank', 'name' => 'Copenhagen Side Plank', 'aliases' => ['Copenhagen']],
        ]])->assertOk();

        $row = Exercise::withTrashed()->findOrFail($this->retired->id);
        $this->assertNull($row->retired_at);
        $this->assertFalse($row->trashed());
        $this->assertSame('Copenhagen Side Plank', $row->name);
        $this->assertSame($row->id, $this->liftLog->fresh()->exercise_id);
        $this->assertSame(1, Exercise::withTrashed()->where('gym_id', 'the-cove')->count());

        $this->assertSame(['remove', 'add'], $this->gymChanges()->pluck('op')->all());
        $add = $this->gymChanges()->last();
        $this->assertNull($add->before);
        $this->assertSame(['id' => 'copenhagen_plank', 'name' => 'Copenhagen Side Plank', 'aliases' => ['Copenhagen']], $add->after);

        $entry = collect($this->feed('the-cove', $since))->firstWhere('exercise_id', 'copenhagen_plank');
        $this->assertNotNull($entry);
        $this->assertSame('Copenhagen Side Plank', $entry['record']['name']);
        $this->assertNull($entry['deleted_at']);
    }

    #[Test]
    public function removing_a_retired_row_again_writes_nothing(): void
    {
        $before = Exercise::findOrFail($this->retired->id)->getAttributes();
        $this->travel(1)->minutes();

        $this->pushToGym('the-cove', [], ['copenhagen_plank'])->assertOk();

        $this->assertEquals($before, Exercise::withTrashed()->findOrFail($this->retired->id)->getAttributes());
        $this->assertSame(['remove'], $this->gymChanges()->pluck('op')->all());
    }

    private function exerciseOf(TestResponse $response): Exercise
    {
        return Exercise::findOrFail(LiftLog::findOrFail($response->json('log_id'))->exercise_id);
    }

    /**
     * @return \Illuminate\Support\Collection<int, ExerciseLibraryChange>
     */
    private function gymChanges()
    {
        return ExerciseLibraryChange::query()->whereNotNull('gym_id')->orderBy('id')->get();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function feed(string $gym, \Illuminate\Support\Carbon $since): array
    {
        return $this->withHeaders(['X-Device-Id' => 'prism-1'])
            ->getJson("/api/sync/prism/{$gym}/changes?since=".urlencode($since->toIso8601String()))
            ->assertOk()
            ->json('exercises');
    }

    /**
     * @param  list<array{exercise_id: string, record: array<string, mixed>}>  $upserts
     * @param  list<string>  $removals
     */
    private function pushToGym(string $gym, array $upserts, array $removals = []): TestResponse
    {
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'the-cove'), ['*']);

        return $this->withHeaders(['X-Device-Id' => 'prism-1'])
            ->postJson("/api/sync/prism/{$gym}/exercises", [
                'upserts' => $upserts,
                'removals' => array_map(fn (string $id): array => ['exercise_id' => $id], $removals),
            ]);
    }

    private function pushLog(User $athlete, string $name, string $canonicalName): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders([
            'Authorization' => 'Bearer '.$athlete->createToken('test-device')->plainTextToken,
            'X-Device-Id' => 'device-97',
        ])->postJson('/api/sync/logs', [
            'exercise_name' => $name,
            'canonical_name' => $canonicalName,
            'date' => '2026-11-29',
            'log_type' => 'static-hold',
            'weight_unit' => 'lbs',
            'sets' => [['duration' => 30]],
        ])->assertOk();
    }
}
