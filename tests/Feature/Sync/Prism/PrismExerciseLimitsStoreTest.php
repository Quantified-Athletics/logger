<?php

namespace Tests\Feature\Sync\Prism;

use App\Models\User;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismExerciseCap;
use App\Sync\Models\PrismExerciseFamily;
use App\Sync\Models\PrismExerciseFamilyMember;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #160 S3 (decision 4): the limits endpoint carries gym families only, each with `weekly_limit`,
 * `program_limit` and `min_weeks_between`. A body that still carries `caps` or `members` groups is answered
 * 200 and those groups change nothing, so an un-updated Prism's queue never jams.
 */
class PrismExerciseLimitsStoreTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    protected function setUp(): void
    {
        parent::setUp();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function family(array $overrides = []): array
    {
        return array_merge([
            'family_id' => 'f',
            'name' => 'F',
            'weekly_limit' => null,
            'program_limit' => null,
            'min_weeks_between' => null,
        ], $overrides);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function invalidPayloads(): array
    {
        return [
            'weekly limit zero' => ['families.upserts.0.weekly_limit', self::limitsPayload(['families' => ['upserts' => [self::family(['weekly_limit' => 0])]]])],
            'weekly limit above 99' => ['families.upserts.0.weekly_limit', self::limitsPayload(['families' => ['upserts' => [self::family(['weekly_limit' => 100])]]])],
            'weekly limit as string' => ['families.upserts.0.weekly_limit', self::limitsPayload(['families' => ['upserts' => [self::family(['weekly_limit' => '2'])]]])],
            'program limit zero' => ['families.upserts.0.program_limit', self::limitsPayload(['families' => ['upserts' => [self::family(['program_limit' => 0])]]])],
            'program limit above 99' => ['families.upserts.0.program_limit', self::limitsPayload(['families' => ['upserts' => [self::family(['program_limit' => 100])]]])],
            'min weeks between negative' => ['families.upserts.0.min_weeks_between', self::limitsPayload(['families' => ['upserts' => [self::family(['min_weeks_between' => -1])]]])],
            'min weeks between above 99' => ['families.upserts.0.min_weeks_between', self::limitsPayload(['families' => ['upserts' => [self::family(['min_weeks_between' => 100])]]])],
            'min weeks between as float' => ['families.upserts.0.min_weeks_between', self::limitsPayload(['families' => ['upserts' => [self::family(['min_weeks_between' => 1.5])]]])],
            'family name null' => ['families.upserts.0.name', self::limitsPayload(['families' => ['upserts' => [self::family(['name' => null])]]])],
            'family name missing' => ['families.upserts.0.name', self::limitsPayload(['families' => ['upserts' => [array_diff_key(self::family(), ['name' => true])]]])],
            'family name too long' => ['families.upserts.0.name', self::limitsPayload(['families' => ['upserts' => [self::family(['name' => str_repeat('n', 256)])]]])],
            'family id too long' => ['families.upserts.0.family_id', self::limitsPayload(['families' => ['upserts' => [self::family(['family_id' => str_repeat('f', 256)])]]])],
            'removal without family id' => ['families.removals.0.family_id', self::limitsPayload(['families' => ['removals' => [[]]]])],
            'families group missing' => ['families', []],
            'family removals missing' => ['families.removals', ['families' => ['upserts' => []]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function limitsPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'families' => ['upserts' => [], 'removals' => []],
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private static function samplePayload(): array
    {
        return self::limitsPayload([
            'families' => ['upserts' => [self::family(['family_id' => 'jump_rope', 'name' => 'Jump Rope', 'weekly_limit' => 2, 'program_limit' => 6, 'min_weeks_between' => 1])]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postLimits(array $payload, string $gym = 'the-cove'): TestResponse
    {
        $user = User::factory()->create();
        $known = Gym::query()->whereKey($gym)->exists();
        Sanctum::actingAs($known ? $this->asPrismProgrammer($user, $gym) : $this->asPrismProgrammerOnAnyGym($user), ['*']);

        return $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->postJson("/api/sync/prism/{$gym}/exercise-limits", $payload);
    }

    private function seedFamily(string $familyId = 'jump_rope', string $deviceId = 'dev-old'): PrismExerciseFamily
    {
        return PrismExerciseFamily::create([
            'gym_id' => 'the-cove',
            'family_id' => $familyId,
            'name' => 'Jump Rope',
            'weekly_limit' => 2,
            'program_limit' => 6,
            'min_weeks_between' => 1,
            'device_id' => $deviceId,
        ]);
    }

    public function test_an_upsert_stores_the_family_with_its_three_limits(): void
    {
        $this->postLimits(self::samplePayload())
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonStructure(['updated_at']);

        $family = PrismExerciseFamily::query()->where('gym_id', 'the-cove')->where('family_id', 'jump_rope')->sole();
        $this->assertSame('Jump Rope', $family->name);
        $this->assertSame(2, $family->weekly_limit);
        $this->assertSame(6, $family->program_limit);
        $this->assertSame(1, $family->min_weeks_between);
        $this->assertSame('dev-1', $family->device_id);
        $this->assertNull($family->deleted_at);
    }

    public function test_the_limits_take_their_range_ends(): void
    {
        $this->postLimits(self::limitsPayload(['families' => ['upserts' => [
            self::family(['family_id' => 'low', 'weekly_limit' => 1, 'program_limit' => 1, 'min_weeks_between' => 0]),
            self::family(['family_id' => 'high', 'weekly_limit' => 99, 'program_limit' => 99, 'min_weeks_between' => 99]),
        ]]]))->assertOk();

        $low = PrismExerciseFamily::query()->where('family_id', 'low')->sole();
        $this->assertSame([1, 1, 0], [$low->weekly_limit, $low->program_limit, $low->min_weeks_between]);
        $high = PrismExerciseFamily::query()->where('family_id', 'high')->sole();
        $this->assertSame([99, 99, 99], [$high->weekly_limit, $high->program_limit, $high->min_weeks_between]);
    }

    public function test_a_live_family_with_no_limits_is_kept_live(): void
    {
        $this->postLimits(self::limitsPayload(['families' => ['upserts' => [self::family()]]]))->assertOk();

        $family = PrismExerciseFamily::query()->where('family_id', 'f')->sole();
        $this->assertNull($family->weekly_limit);
        $this->assertNull($family->program_limit);
        $this->assertNull($family->min_weeks_between);
        $this->assertNull($family->deleted_at);
    }

    public function test_an_upsert_overwrites_every_limit_in_place(): void
    {
        $this->seedFamily();

        $this->postLimits(self::limitsPayload(['families' => ['upserts' => [
            self::family(['family_id' => 'jump_rope', 'name' => 'Rope', 'program_limit' => 3]),
        ]]]))->assertOk();

        $family = PrismExerciseFamily::query()->where('family_id', 'jump_rope')->sole();
        $this->assertSame('Rope', $family->name);
        $this->assertNull($family->weekly_limit);
        $this->assertSame(3, $family->program_limit);
        $this->assertNull($family->min_weeks_between);
        $this->assertSame('dev-1', $family->device_id);
    }

    public function test_empty_lists_are_a_no_op(): void
    {
        $this->postLimits(self::limitsPayload())
            ->assertOk()
            ->assertJsonStructure(['updated_at']);

        $this->assertSame(0, PrismExerciseFamily::query()->count());
    }

    public function test_removal_writes_a_tombstone_and_keeps_stored_values(): void
    {
        $this->seedFamily();

        $this->postLimits(self::limitsPayload(['families' => ['removals' => [['family_id' => 'jump_rope']]]]))->assertOk();

        $family = PrismExerciseFamily::query()->where('family_id', 'jump_rope')->sole();
        $this->assertNotNull($family->deleted_at);
        $this->assertSame('dev-1', $family->device_id);
        $this->assertSame('Jump Rope', $family->name);
        $this->assertSame(2, $family->weekly_limit);
        $this->assertSame(6, $family->program_limit);
        $this->assertSame(1, $family->min_weeks_between);
    }

    public function test_removal_with_no_prior_row_writes_a_placeholder_tombstone(): void
    {
        $this->postLimits(self::limitsPayload(['families' => ['removals' => [['family_id' => 'jump_rope']]]]))->assertOk();

        $family = PrismExerciseFamily::query()->where('family_id', 'jump_rope')->sole();
        $this->assertSame('', $family->name);
        $this->assertNull($family->weekly_limit);
        $this->assertNull($family->program_limit);
        $this->assertNull($family->min_weeks_between);
        $this->assertNotNull($family->deleted_at);
    }

    public function test_upsert_clears_a_tombstone(): void
    {
        $this->postLimits(self::limitsPayload(['families' => ['removals' => [['family_id' => 'jump_rope']]]]))->assertOk();

        $this->postLimits(self::samplePayload())->assertOk();

        $family = PrismExerciseFamily::query()->where('family_id', 'jump_rope')->sole();
        $this->assertNull($family->deleted_at);
        $this->assertSame('Jump Rope', $family->name);
        $this->assertSame(2, $family->weekly_limit);
    }

    public function test_key_in_both_lists_ends_up_removed(): void
    {
        $this->postLimits(self::limitsPayload(['families' => [
            'upserts' => [self::family(['family_id' => 'jump_rope'])],
            'removals' => [['family_id' => 'jump_rope']],
        ]]))->assertOk();

        $this->assertNotNull(PrismExerciseFamily::query()->where('family_id', 'jump_rope')->sole()->deleted_at);
    }

    public function test_family_ids_are_case_and_accent_sensitive(): void
    {
        $this->postLimits(self::limitsPayload([
            'families' => ['upserts' => [
                self::family(['family_id' => 'burpees', 'name' => 'one']),
                self::family(['family_id' => 'Burpees', 'name' => 'two']),
                self::family(['family_id' => 'burpées', 'name' => 'three']),
            ]],
        ]))->assertOk();

        $this->assertSame(3, PrismExerciseFamily::query()->count());
        $this->assertSame('one', PrismExerciseFamily::query()->where('family_id', 'burpees')->sole()->name);
        $this->assertSame('two', PrismExerciseFamily::query()->where('family_id', 'Burpees')->sole()->name);
        $this->assertSame('three', PrismExerciseFamily::query()->where('family_id', 'burpées')->sole()->name);
    }

    public function test_an_old_body_with_caps_and_members_is_answered_200_and_those_groups_change_nothing(): void
    {
        PrismExerciseFamilyMember::create(['gym_id' => 'the-cove', 'family_id' => 'clean', 'exercise_id' => 'clean-and-jerk', 'is_member' => true, 'device_id' => 'dev-old']);
        PrismExerciseCap::create(['gym_id' => 'the-cove', 'exercise_id' => 'burpee-box-jump', 'cap_count' => 1, 'cap_period' => 'program', 'device_id' => 'dev-old']);
        $membersBefore = PrismExerciseFamilyMember::query()->get()->toArray();
        $capsBefore = PrismExerciseCap::query()->get()->toArray();

        $this->postLimits([
            'families' => ['upserts' => [self::family(['family_id' => 'jump_rope', 'name' => 'Jump Rope', 'weekly_limit' => 2])], 'removals' => []],
            'members' => [
                'upserts' => [['family_id' => 'squats', 'exercise_id' => 'air-squat', 'is_member' => true]],
                'removals' => [['family_id' => 'clean', 'exercise_id' => 'clean-and-jerk']],
            ],
            'caps' => [
                'upserts' => [['exercise_id' => 'wall-ball', 'cap_count' => 2, 'cap_period' => 'week']],
                'removals' => [['exercise_id' => 'burpee-box-jump']],
            ],
        ])->assertOk()->assertJsonPath('status', 'ok');

        $this->assertSame($membersBefore, PrismExerciseFamilyMember::query()->get()->toArray());
        $this->assertSame($capsBefore, PrismExerciseCap::query()->get()->toArray());
        $this->assertSame(2, PrismExerciseFamily::query()->where('family_id', 'jump_rope')->sole()->weekly_limit);
    }

    public function test_old_groups_are_ignored_even_when_they_would_have_been_invalid(): void
    {
        $this->postLimits([
            'families' => ['upserts' => [], 'removals' => []],
            'members' => 'not a group',
            'caps' => ['upserts' => [['exercise_id' => 'e', 'cap_count' => -1, 'cap_period' => 'month']]],
        ])->assertOk();

        $this->assertSame(0, PrismExerciseCap::query()->count());
        $this->assertSame(0, PrismExerciseFamilyMember::query()->count());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array{0: ?int, 1: ?int}}>
     */
    public static function oldFamilyShapes(): array
    {
        return [
            'weekly cap' => [['cap_count' => 2, 'cap_period' => 'week'], [2, null]],
            'program cap' => [['cap_count' => 5, 'cap_period' => 'program'], [null, 5]],
            'zero cap is no limit' => [['cap_count' => 0, 'cap_period' => 'week'], [null, null]],
            'cap above 99 is held at 99' => [['cap_count' => 150, 'cap_period' => 'week'], [99, null]],
            'no cap' => [['cap_count' => null, 'cap_period' => null], [null, null]],
        ];
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array{0: ?int, 1: ?int}  $expected
     */
    #[DataProvider('oldFamilyShapes')]
    public function test_an_old_family_shape_is_read_as_the_new_limits(array $old, array $expected): void
    {
        $this->postLimits(self::limitsPayload(['families' => ['upserts' => [
            array_merge(['family_id' => 'jump_rope', 'name' => 'Jump Rope'], $old),
        ]]]))->assertOk();

        $family = PrismExerciseFamily::query()->where('family_id', 'jump_rope')->sole();
        $this->assertSame($expected, [$family->weekly_limit, $family->program_limit]);
        $this->assertNull($family->min_weeks_between);
    }

    public function test_new_limit_keys_win_over_old_cap_keys(): void
    {
        $this->postLimits(self::limitsPayload(['families' => ['upserts' => [
            self::family(['family_id' => 'jump_rope', 'weekly_limit' => 3, 'cap_count' => 7, 'cap_period' => 'program']),
        ]]]))->assertOk();

        $family = PrismExerciseFamily::query()->where('family_id', 'jump_rope')->sole();
        $this->assertSame(3, $family->weekly_limit);
        $this->assertNull($family->program_limit);
    }

    public function test_failure_part_way_leaves_the_families_unchanged(): void
    {
        $this->seedFamily('seeded');

        $thrown = false;
        $families = 0;
        DB::listen(function (QueryExecuted $query) use (&$thrown, &$families): void {
            if (! $thrown && str_contains($query->sql, 'prism_exercise_families') && ++$families === 2) {
                $thrown = true;
                throw new RuntimeException('forced failure');
            }
        });

        $this->postLimits(self::limitsPayload(['families' => [
            'upserts' => [self::family(['family_id' => 'seeded', 'name' => 'Renamed', 'weekly_limit' => 9])],
            'removals' => [['family_id' => 'other']],
        ]]))->assertStatus(500);

        $this->assertTrue($thrown);
        $family = PrismExerciseFamily::query()->sole();
        $this->assertSame('Jump Rope', $family->name);
        $this->assertSame(2, $family->weekly_limit);
        $this->assertSame('dev-old', $family->device_id);
    }

    public function test_response_updated_at_matches_the_feed_row(): void
    {
        $response = $this->postLimits(self::samplePayload());
        $response->assertOk();

        $feed = $this->withHeaders(['X-Device-Id' => 'dev-1'])
            ->getJson('/api/sync/prism/the-cove/changes')
            ->assertOk();

        $this->assertSame($response->json('updated_at'), $feed->json('exercise_families.0.updated_at'));
    }

    public function test_unknown_gym_returns_404(): void
    {
        $this->postLimits(self::samplePayload(), 'no-such-gym')->assertNotFound();
    }

    public function test_unauthenticated_returns_401(): void
    {
        $this->postJson('/api/sync/prism/the-cove/exercise-limits', self::samplePayload())
            ->assertUnauthorized();
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_payload_returns_422(string $errorKey, array $payload): void
    {
        $response = $this->postLimits($payload)
            ->assertStatus(422)
            ->assertJson(['status' => 'error']);

        $this->assertStringContainsString($errorKey, $response->json('message'));
        $this->assertSame(0, PrismExerciseFamily::query()->count());
    }
}
