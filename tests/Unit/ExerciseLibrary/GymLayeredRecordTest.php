<?php

namespace Tests\Unit\ExerciseLibrary;

use App\ExerciseLibrary\GymLayeredRecord;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * #83 S1: a gym row's layered record (Cue Y2), read over its standard record. Each record field is the
 * gym's value, else the standard's; `logType` is the gym's override, else the standard's override. A
 * gym-only row (no live standard record) holds its whole record.
 */
class GymLayeredRecordTest extends TestCase
{
    #[Test]
    public function a_gym_only_record_is_its_own_record(): void
    {
        $gym = ['equipment' => ['kettlebells'], 'motion' => 'carry', 'logType' => null];

        $this->assertSame($gym, GymLayeredRecord::of($gym, null));
    }

    #[Test]
    public function a_field_the_gym_holds_wins_over_the_standards(): void
    {
        $layered = GymLayeredRecord::of(
            ['equipment' => ['dumbbell'], 'motion' => null, 'logType' => null],
            ['equipment' => ['dumbbells'], 'motion' => 'carry', 'logType' => null],
        );

        $this->assertSame(['dumbbell'], $layered['equipment']);
        $this->assertSame('carry', $layered['motion']);
        $this->assertNull($layered['logType']);
    }

    #[Test]
    public function an_empty_list_the_gym_holds_keeps_the_standards_value(): void
    {
        $layered = GymLayeredRecord::of(
            ['equipment' => [], 'primaryMuscles' => [], 'kinds' => []],
            ['equipment' => ['dumbbells', 'bench'], 'primaryMuscles' => ['back'], 'kinds' => null],
        );

        $this->assertSame(['dumbbells', 'bench'], $layered['equipment']);
        $this->assertSame(['back'], $layered['primaryMuscles']);
        $this->assertNull($layered['kinds']);
    }

    #[Test]
    public function a_non_empty_list_the_gym_holds_wins_over_the_standards(): void
    {
        $layered = GymLayeredRecord::of(['primaryMovements' => ['hinge']], ['primaryMovements' => ['bridge']]);

        $this->assertSame(['hinge'], $layered['primaryMovements']);
    }

    #[Test]
    public function a_gym_only_record_keeps_its_empty_lists(): void
    {
        $this->assertSame(['equipment' => []], GymLayeredRecord::of(['equipment' => []], null));
    }

    #[Test]
    public function the_log_type_is_the_gyms_override_else_the_standards_override(): void
    {
        $this->assertSame('sled', GymLayeredRecord::of(['logType' => 'sled'], ['logType' => 'static-hold'])['logType']);
        $this->assertSame('static-hold', GymLayeredRecord::of(['logType' => null], ['logType' => 'static-hold'])['logType']);
        $this->assertNull(GymLayeredRecord::of(['logType' => null], ['logType' => null])['logType']);
    }

    #[Test]
    public function a_field_only_the_standard_holds_is_layered_in(): void
    {
        $layered = GymLayeredRecord::of(['equipment' => null], ['equipment' => ['barbell'], 'kinds' => ['strength']]);

        $this->assertSame(['barbell'], $layered['equipment']);
        $this->assertSame(['strength'], $layered['kinds']);
    }
}
