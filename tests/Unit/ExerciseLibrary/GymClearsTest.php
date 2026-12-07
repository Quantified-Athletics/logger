<?php

namespace Tests\Unit\ExerciseLibrary;

use App\ExerciseLibrary\GymLayeredRecord;
use App\ExerciseLibrary\GymRecordDiff;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * #160 S2: a gym record may carry `clears`, the record fields whose standard value the gym removes
 * (`docs/cue.md` §15.7 Y2a). The diff keeps them sorted and once each, only for fields the standard
 * record holds, and none on a gym-only record or for a field the gym also sets (#166). The layered record
 * reads a cleared field as absent, unless the gym also sets it.
 */
class GymClearsTest extends TestCase
{
    private const STANDARD = [
        'id' => 'jump_rope',
        'name' => 'Jump Rope',
        'aliases' => [],
        'equipment' => ['jump_rope'],
        'families' => ['jump_rope'],
        'weeklyLimit' => 2,
        'minWeeksBetween' => 1,
        'programLimit' => null,
    ];

    #[Test]
    public function a_gym_clearing_the_standard_weekly_limit_reads_with_no_limit(): void
    {
        $layered = GymLayeredRecord::of(['clears' => ['weeklyLimit']], self::STANDARD);

        $this->assertNull($layered['weeklyLimit'] ?? null);
        $this->assertSame(1, $layered['minWeeksBetween']);
        $this->assertSame(['jump_rope'], $layered['families']);
        $this->assertArrayNotHasKey('clears', $layered);
    }

    #[Test]
    public function a_cleared_field_with_a_null_or_empty_gym_value_still_reads_as_absent(): void
    {
        $layered = GymLayeredRecord::of(
            ['weeklyLimit' => null, 'families' => [], 'clears' => ['families', 'weeklyLimit']],
            self::STANDARD,
        );

        $this->assertNull($layered['weeklyLimit'] ?? null);
        $this->assertNull($layered['families'] ?? null);
    }

    #[Test]
    public function a_field_both_cleared_and_set_reads_the_set_value(): void
    {
        $layered = GymLayeredRecord::of(['weeklyLimit' => 4, 'clears' => ['weeklyLimit']], self::STANDARD);

        $this->assertSame(4, $layered['weeklyLimit']);
    }

    #[Test]
    public function the_name_can_never_be_cleared_in_the_layered_record(): void
    {
        $layered = GymLayeredRecord::of(['clears' => ['name', 'id', 'aliases']], self::STANDARD);

        $this->assertSame('Jump Rope', $layered['name']);
        $this->assertSame('jump_rope', $layered['id']);
    }

    #[Test]
    public function a_gym_only_record_reads_without_its_clears(): void
    {
        $this->assertSame(['name' => 'Sled'], GymLayeredRecord::of(['name' => 'Sled', 'clears' => ['weeklyLimit']], null));
    }

    #[Test]
    public function the_diff_keeps_clears_sorted_and_once_each(): void
    {
        $diff = GymRecordDiff::of(
            ['id' => 'jump_rope', 'clears' => ['weeklyLimit', 'families', 'weeklyLimit', 'minWeeksBetween']],
            self::STANDARD,
        );

        $this->assertSame(['families', 'minWeeksBetween', 'weeklyLimit'], $diff['clears']);
    }

    #[Test]
    public function the_diff_drops_a_clear_of_a_field_the_standard_does_not_hold(): void
    {
        $diff = GymRecordDiff::of(['id' => 'jump_rope', 'clears' => ['programLimit', 'suggestable', 'weeklyLimit']], self::STANDARD);

        $this->assertSame(['weeklyLimit'], $diff['clears']);
    }

    #[Test]
    public function the_diff_drops_a_clear_of_a_field_that_cannot_be_cleared(): void
    {
        $diff = GymRecordDiff::of(['id' => 'jump_rope', 'clears' => ['name', 'aliases', 'id', 'formerIds']], self::STANDARD + ['formerIds' => ['skipping']]);

        $this->assertArrayNotHasKey('clears', $diff);
    }

    #[Test]
    public function a_gym_only_diff_keeps_no_clears(): void
    {
        $diff = GymRecordDiff::of(['id' => 'sled', 'name' => 'Sled', 'clears' => ['weeklyLimit']], null);

        $this->assertArrayNotHasKey('clears', $diff);
        $this->assertSame('Sled', $diff['name']);
    }

    #[Test]
    public function a_cleared_field_set_to_the_standard_value_follows_the_standard(): void
    {
        $diff = GymRecordDiff::of(['id' => 'jump_rope', 'weeklyLimit' => 2, 'clears' => ['weeklyLimit']], self::STANDARD);

        $this->assertArrayNotHasKey('weeklyLimit', $diff);
        $this->assertArrayNotHasKey('clears', $diff);
        $this->assertSame(2, GymLayeredRecord::of($diff, self::STANDARD)['weeklyLimit']);
    }

    #[Test]
    public function a_field_the_gym_both_clears_and_sets_leaves_clears_and_keeps_the_set_value(): void
    {
        $diff = GymRecordDiff::of(['id' => 'jump_rope', 'weeklyLimit' => 3, 'clears' => ['weeklyLimit']], self::STANDARD);

        $this->assertSame(['aliases' => [], 'weeklyLimit' => 3], $diff);
        $this->assertSame(3, GymLayeredRecord::of($diff, self::STANDARD)['weeklyLimit']);
    }

    #[Test]
    public function a_set_field_leaves_clears_while_the_other_cleared_fields_stay(): void
    {
        $diff = GymRecordDiff::of(
            ['id' => 'jump_rope', 'weeklyLimit' => 3, 'clears' => ['weeklyLimit', 'minWeeksBetween']],
            self::STANDARD,
        );

        $this->assertSame(3, $diff['weeklyLimit']);
        $this->assertSame(['minWeeksBetween'], $diff['clears']);
    }

    #[Test]
    public function a_cleared_field_the_gym_leaves_null_or_empty_stays_cleared(): void
    {
        $diff = GymRecordDiff::of(
            ['id' => 'jump_rope', 'weeklyLimit' => null, 'families' => [], 'clears' => ['weeklyLimit', 'families']],
            self::STANDARD,
        );

        $this->assertSame(['families', 'weeklyLimit'], $diff['clears']);
        $this->assertArrayNotHasKey('weeklyLimit', $diff);
        $this->assertArrayNotHasKey('families', $diff);
    }

    #[Test]
    public function a_cleared_map_set_to_an_empty_map_leaves_clears(): void
    {
        $standard = self::STANDARD + ['regionsLoaded' => ['knee' => 'high']];

        $diff = GymRecordDiff::of(['id' => 'jump_rope', 'regionsLoaded' => [], 'clears' => ['regionsLoaded']], $standard);

        $this->assertSame(['aliases' => [], 'regionsLoaded' => []], $diff);
    }

    #[Test]
    public function a_clear_alone_keeps_clears(): void
    {
        $diff = GymRecordDiff::of(['id' => 'jump_rope', 'clears' => ['weeklyLimit']], self::STANDARD);

        $this->assertSame(['aliases' => [], 'clears' => ['weeklyLimit']], $diff);
    }

    #[Test]
    public function clears_is_no_unknown_key(): void
    {
        $this->assertSame([], GymRecordDiff::unknownKeys(['id' => 'jump_rope', 'clears' => ['weeklyLimit']]));
    }
}
