<?php

namespace Tests\Feature\ExerciseLibrary;

use App\Actions\Exercises\MergeGymEditIntoStandardAction;
use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use App\ExerciseLibrary\ExerciseLibraryOpsService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\Models\Exercise;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #108 (G2d): a gym-only row that stores an empty list, and whose id later gets a standard exercise,
 * keeps its stored `[]`, but nothing reads it: Prism's feed and the library pull's gym part leave the
 * field out, and merging the gym row into the standard keeps the standard's list. A gym-only row with
 * no standard still sends its `[]`.
 */
class GymEmptyListUnderLaterStandardTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        $this->coach = User::factory()->create();

        app(GymExerciseRecordService::class)->save(
            'flagship',
            'carry',
            ['id' => 'carry', 'name' => 'Carry', 'aliases' => [], 'equipment' => [], 'motion' => 'carry'],
            null,
            now(),
            ExerciseLibraryChangeSource::Prism,
        );
    }

    private function addStandardCarry(): void
    {
        app(ExerciseLibraryOpsService::class)->apply(['ops' => [[
            'op' => 'add',
            'id' => 'carry',
            'set' => ['name' => 'Carry', 'equipment' => ['dumbbells'], 'motion' => 'carry'],
            'reason' => 'new',
        ]]], false, ExerciseLibraryChangeSource::Command);
    }

    private function gymRow(): Exercise
    {
        return Exercise::query()->where('gym_id', 'flagship')->where('canonical_name', 'carry')->sole();
    }

    /**
     * @return array<string, mixed>
     */
    private function prismFeedRecord(): array
    {
        Sanctum::actingAs($this->asPrismProgrammer($this->coach, 'flagship'), ['*']);

        $exercises = $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->getJson('/api/sync/prism/flagship/changes')
            ->assertOk()
            ->json('exercises');

        $this->app['auth']->forgetGuards();

        return collect($exercises)->firstWhere('exercise_id', 'carry')['record'];
    }

    /**
     * @return array<string, mixed>
     */
    private function pulledGymRecord(): array
    {
        $records = $this->withHeaders(['X-Device-Id' => 'dev-athlete'])
            ->getJson('/api/sync/library?gym=flagship')
            ->assertOk()
            ->json('gym.records');

        return collect($records)->firstWhere('id', 'carry');
    }

    #[Test]
    public function a_gym_only_row_with_no_standard_still_sends_its_empty_list(): void
    {
        $this->assertSame([], $this->gymRow()->equipment);
        $this->assertSame([], app(GymExerciseRecordService::class)->idsOverLiveStandard([$this->gymRow()]));
        $this->assertSame([], $this->prismFeedRecord()['equipment']);
        $this->assertSame([], $this->pulledGymRecord()['equipment']);
    }

    #[Test]
    public function the_feed_and_the_pull_leave_out_the_empty_list_once_a_standard_appears_on_the_id(): void
    {
        $this->addStandardCarry();

        $this->assertSame([], $this->gymRow()->equipment, 'The stored empty list is left as it is.');
        $this->assertSame(['carry' => true], app(GymExerciseRecordService::class)->idsOverLiveStandard([$this->gymRow()]));

        $feed = $this->prismFeedRecord();
        $this->assertArrayNotHasKey('equipment', $feed);
        $this->assertSame('carry', $feed['motion']);

        $pulled = $this->pulledGymRecord();
        $this->assertArrayNotHasKey('equipment', $pulled);
        $this->assertSame('carry', $pulled['motion']);
    }

    #[Test]
    public function merging_the_gym_row_into_the_later_standard_keeps_the_standards_list(): void
    {
        $this->addStandardCarry();
        $this->gymRow()->update(['motion' => 'march']);

        $standard = app(MergeGymEditIntoStandardAction::class)->execute($this->gymRow(), 'merge it', $this->coach);

        $this->assertSame(['dumbbells'], $standard->equipment);
        $this->assertSame('march', $standard->motion);
    }
}
