<?php

namespace Tests\Feature\ExerciseLibrary;

use App\ExerciseLibrary\ExerciseLogTypes;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\ExerciseLibrary\LogTypeRules;
use App\Models\Exercise;
use App\Models\Role;
use App\Models\User;
use App\Sync\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #160 S2: a gym record may carry `clears` (`docs/cue.md` §15.7 Y2a). The gym push stores it on the gym
 * row's `cleared_fields`, the changes feed sends it back beside the record fields, a clear of a field
 * that can't be cleared refuses the batch, and the admin edit keeps it.
 */
class GymClearsFieldTest extends TestCase
{
    use GrantsPrismAccess, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Gym::create(['id' => 'flagship', 'name' => 'Flagship']);
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'flagship'), ['*']);

        Exercise::factory()->create([
            'canonical_name' => 'jump_rope',
            'name' => 'Jump Rope',
            'user_id' => null,
            'equipment' => ['jump_rope'],
            'families' => ['jump_rope'],
            'weekly_limit' => 2,
            'min_weeks_between' => 1,
        ]);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function push(array $record): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/sync/prism/flagship/exercises', [
            'upserts' => [['exercise_id' => 'jump_rope', 'record' => ['id' => 'jump_rope', 'aliases' => [], ...$record]]],
            'removals' => [],
        ]);
    }

    private function gymRow(): Exercise
    {
        return Exercise::withTrashed()->where('gym_id', 'flagship')->where('canonical_name', 'jump_rope')->sole();
    }

    /**
     * @return array<string, mixed>
     */
    private function feedRecord(): array
    {
        $exercises = $this->getJson('/api/sync/prism/flagship/changes')->assertOk()->json('exercises');

        return collect($exercises)->firstWhere('exercise_id', 'jump_rope')['record'];
    }

    #[Test]
    public function a_pushed_clear_is_stored_sorted_and_once_each(): void
    {
        $this->push(['clears' => ['weeklyLimit', 'families', 'weeklyLimit']])->assertOk();

        $this->assertSame(['families', 'weeklyLimit'], $this->gymRow()->cleared_fields);
    }

    #[Test]
    public function clears_round_trips_through_the_push_and_the_changes_feed(): void
    {
        $this->push(['weeklyLimit' => 3, 'clears' => ['minWeeksBetween', 'weeklyLimit']])->assertOk();

        $record = $this->feedRecord();

        $this->assertSame(3, $record['weeklyLimit']);
        $this->assertSame(['minWeeksBetween'], $record['clears']);
        $this->assertSame(['minWeeksBetween'], $this->gymRow()->cleared_fields);
    }

    #[Test]
    public function a_field_the_gym_clears_and_sets_stores_and_feeds_no_clears(): void
    {
        $this->push(['weeklyLimit' => 3, 'clears' => ['weeklyLimit']])->assertOk();

        $this->assertNull($this->gymRow()->cleared_fields);
        $record = $this->feedRecord();
        $this->assertSame(3, $record['weeklyLimit']);
        $this->assertArrayNotHasKey('clears', $record);
    }

    #[Test]
    public function a_record_without_clears_sends_none(): void
    {
        $this->push(['name' => 'Skipping'])->assertOk();

        $this->assertNull($this->gymRow()->cleared_fields);
        $this->assertArrayNotHasKey('clears', $this->feedRecord());
    }

    #[Test]
    public function a_later_push_without_clears_removes_them(): void
    {
        $this->push(['clears' => ['weeklyLimit']])->assertOk();
        $this->push(['name' => 'Skipping'])->assertOk();

        $this->assertNull($this->gymRow()->cleared_fields);
    }

    #[Test]
    public function clearing_the_name_is_refused(): void
    {
        $this->push(['clears' => ['name']])
            ->assertStatus(422)
            ->assertJson(['status' => 'error'])
            ->assertSee('cannot clear: name', false);

        $this->assertSame(0, Exercise::withTrashed()->where('gym_id', 'flagship')->count());
    }

    #[Test]
    public function clearing_the_id_aliases_or_former_ids_is_refused(): void
    {
        foreach (['id', 'aliases', 'formerIds'] as $field) {
            $this->push(['clears' => [$field]])->assertStatus(422);
        }
    }

    #[Test]
    public function clearing_a_key_that_is_no_record_field_is_refused(): void
    {
        $this->push(['clears' => ['notAField']])->assertStatus(422);
    }

    #[Test]
    public function clears_that_is_not_a_list_of_names_is_refused(): void
    {
        $this->push(['clears' => 'weeklyLimit'])->assertStatus(422);
        $this->push(['clears' => [['weeklyLimit']]])->assertStatus(422);
    }

    #[Test]
    public function a_clear_of_a_retired_limit_field_is_dropped(): void
    {
        $this->push(['clears' => ['maxPerWeek', 'weeklyLimit']])->assertOk();

        $this->assertSame(['weeklyLimit'], $this->gymRow()->cleared_fields);
    }

    #[Test]
    public function a_cleared_equipment_list_reads_as_absent_in_the_log_type_layering(): void
    {
        $this->push(['clears' => ['equipment']])->assertOk();

        $rules = new class extends LogTypeRules
        {
            /** @var list<array<string, mixed>> */
            public array $read = [];

            public function __construct() {}

            public function resolve(array $record): string
            {
                $this->read[] = $record;

                return 'regular';
            }
        };

        (new ExerciseLogTypes($rules))->for($this->gymRow());

        $this->assertCount(1, $rules->read);
        $this->assertNull($rules->read[0]['equipment'] ?? null);
            }

    #[Test]
    public function the_admin_edit_keeps_the_gyms_clears(): void
    {
        $service = app(GymExerciseRecordService::class);
        $row = $service->save('flagship', 'jump_rope', ['id' => 'jump_rope', 'clears' => ['weeklyLimit']], $service->standardRecordsFor(['jump_rope'])['jump_rope'], Carbon::now());

        $this->actingAs($this->admin())->put(route('exercises.update', $row), [
            'name' => 'Skipping',
        ])->assertSessionHasNoErrors();

        $row->refresh();
        $this->assertSame('Skipping', $row->name);
        $this->assertSame(['weeklyLimit'], $row->cleared_fields);
        $this->assertNull($row->weekly_limit);
    }

    #[Test]
    public function the_admin_edit_shows_a_cleared_field_as_set_by_the_gym_and_can_restore_the_standard(): void
    {
        $service = app(GymExerciseRecordService::class);
        $row = $service->save('flagship', 'jump_rope', ['id' => 'jump_rope', 'clears' => ['weeklyLimit']], $service->standardRecordsFor(['jump_rope'])['jump_rope'], Carbon::now());
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('exercises.edit', $row))->assertOk()->assertSee('use_standard_weekly_limit');

        $this->actingAs($admin)->put(route('exercises.update', $row), [
            'use_standard_weekly_limit' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertNull($row->refresh()->cleared_fields);
    }

    #[Test]
    public function merging_a_gym_edit_into_the_standard_removes_the_fields_it_clears(): void
    {
        $service = app(GymExerciseRecordService::class);
        $row = $service->save('flagship', 'jump_rope', ['id' => 'jump_rope', 'minWeeksBetween' => 3, 'clears' => ['minWeeksBetween', 'weeklyLimit']], $service->standardRecordsFor(['jump_rope'])['jump_rope'], Carbon::now());

        $this->actingAs($this->admin())->post(route('exercises.promote', $row), ['reason' => 'the gym had it right'])
            ->assertSessionHasNoErrors();

        $standard = Exercise::query()->standard()->where('canonical_name', 'jump_rope')->sole();
        $this->assertNull($standard->weekly_limit);
        $this->assertSame(3, $standard->min_weeks_between);
        $this->assertNull($standard->cleared_fields);
        $this->assertSame(['jump_rope'], $standard->families);
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));
        config(['exercise_library.editors' => [$user->email]]);

        return $user;
    }
}
