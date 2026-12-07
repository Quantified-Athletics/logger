<?php

namespace Tests\Unit\ExerciseLibrary;

use App\ExerciseLibrary\GymRecordDiff;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * M1 S2 (#74): what of a gym's whole record is the gym's own. It matches Prism's `gymRecordDiff`: a
 * field equal to the standard field is not the gym's, an empty list and a missing value are the same,
 * lists compare in order, and an alias is the gym's only when it isn't one of the standard record's
 * spellings (trimmed, case-insensitive).
 */
class GymRecordDiffTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function standard(): array
    {
        return [
            'id' => 'banded_push_up',
            'name' => 'Push-Up (Banded)',
            'aliases' => ['Banded Pushup'],
            'formerIds' => null,
            'equipment' => ['band'],
            'primaryMuscles' => ['chest'],
            'coreMuscles' => null,
            'regionsLoaded' => ['upper' => 'high', 'lower' => null],
            'primaryMovements' => ['push'],
            'coreMovements' => null,
            'motion' => null,
            'modalities' => ['strength'],
            'kinds' => null,
            'video' => 'https://example.test/push-up',
            'weeklyLimit' => 3,
        ];
    }

    #[Test]
    public function a_record_identical_to_the_standard_holds_nothing_of_the_gyms(): void
    {
        $this->assertSame(['aliases' => []], GymRecordDiff::of($this->standard(), $this->standard()));
    }

    #[Test]
    public function a_renamed_record_holds_only_its_name(): void
    {
        $gym = ['name' => 'Banded Push-Up'] + $this->standard();

        $this->assertSame(['name' => 'Banded Push-Up', 'aliases' => []], GymRecordDiff::of($gym, $this->standard()));
    }

    #[Test]
    public function a_list_field_differs_by_its_order_and_its_items(): void
    {
        $standard = ['equipment' => ['band', 'mat']] + $this->standard();

        $this->assertSame(
            ['aliases' => [], 'equipment' => ['mat', 'band']],
            GymRecordDiff::of(['equipment' => ['mat', 'band']] + $standard, $standard),
        );
        $this->assertSame(
            ['aliases' => [], 'equipment' => ['band']],
            GymRecordDiff::of(['equipment' => ['band']] + $standard, $standard),
        );
    }

    #[Test]
    public function an_empty_list_and_a_missing_value_are_the_same_value(): void
    {
        $gym = ['coreMuscles' => [], 'kinds' => []] + $this->standard();

        $this->assertSame(['aliases' => []], GymRecordDiff::of($gym, $this->standard()));
    }

    #[Test]
    public function an_empty_list_over_a_standard_list_means_the_standard_value(): void
    {
        $gym = ['equipment' => [], 'primaryMuscles' => [], 'modalities' => []] + $this->standard();

        $this->assertSame(['aliases' => []], GymRecordDiff::of($gym, $this->standard()));
    }

    #[Test]
    public function a_non_empty_list_still_replaces_the_standards(): void
    {
        $gym = ['primaryMovements' => ['hinge'], 'kinds' => []] + $this->standard();

        $this->assertSame(['aliases' => [], 'primaryMovements' => ['hinge']], GymRecordDiff::of($gym, $this->standard()));
    }

    #[Test]
    public function a_gym_only_record_keeps_its_empty_lists(): void
    {
        $this->assertSame(
            ['name' => 'Sandbag Shoulder', 'aliases' => [], 'equipment' => []],
            GymRecordDiff::of(['name' => 'Sandbag Shoulder', 'equipment' => []], null),
        );
    }

    #[Test]
    public function a_field_missing_from_the_gyms_record_is_not_the_gyms(): void
    {
        $gym = $this->standard();
        unset($gym['video'], $gym['equipment'], $gym['weeklyLimit']);

        $this->assertSame(['aliases' => []], GymRecordDiff::of($gym, $this->standard()));
    }

    #[Test]
    public function a_map_compares_its_entries_in_any_order(): void
    {
        $gym = ['regionsLoaded' => ['lower' => null, 'upper' => 'high']] + $this->standard();

        $this->assertSame(['aliases' => []], GymRecordDiff::of($gym, $this->standard()));
    }

    #[Test]
    public function a_scalar_field_that_differs_is_the_gyms(): void
    {
        $gym = ['weeklyLimit' => 2, 'motion' => 'horizontal', 'video' => 'https://example.test/other'] + $this->standard();

        $this->assertSame(
            ['aliases' => [], 'motion' => 'horizontal', 'weeklyLimit' => 2, 'video' => 'https://example.test/other'],
            GymRecordDiff::of($gym, $this->standard()),
        );
    }

    #[Test]
    public function only_aliases_that_are_not_a_standard_spelling_are_the_gyms(): void
    {
        $gym = ['aliases' => ['  banded pushup ', 'push-up (banded)', 'Band Push Up', 'band push up', 'Pushup w/ band']] + $this->standard();

        $this->assertSame(
            ['aliases' => ['Band Push Up', 'Pushup w/ band']],
            GymRecordDiff::of($gym, $this->standard()),
        );
    }

    #[Test]
    public function a_standard_alias_missing_from_the_gyms_record_is_not_a_removal(): void
    {
        $gym = ['aliases' => []] + $this->standard();

        $this->assertSame(['aliases' => []], GymRecordDiff::of($gym, $this->standard()));
    }

    #[Test]
    public function a_gym_only_record_is_kept_whole_in_the_records_field_order(): void
    {
        $gym = [
            'id' => 'sandbag_shoulder',
            'modalities' => ['strength'],
            'aliases' => ['Sandbag To Shoulder'],
            'name' => 'Sandbag Shoulder',
            'coreMuscles' => [],
            'equipment' => ['sandbag'],
        ];

        $this->assertSame(
            [
                'name' => 'Sandbag Shoulder',
                'aliases' => ['Sandbag To Shoulder'],
                'equipment' => ['sandbag'],
                'coreMuscles' => [],
                'modalities' => ['strength'],
            ],
            GymRecordDiff::of($gym, null),
        );
    }

    #[Test]
    public function the_keys_that_are_not_record_fields_are_named(): void
    {
        $this->assertSame([], GymRecordDiff::unknownKeys($this->standard()));
        $this->assertSame(['custom_notes', 'notes'], GymRecordDiff::unknownKeys(['id' => 'x', 'custom_notes' => 'a', 'name' => 'X', 'notes' => 'b']));
        $this->assertSame(['logType'], GymRecordDiff::unknownKeys(['id' => 'x', 'logType' => 'barbell']), 'The record carries no log type (#132).');
    }
}
