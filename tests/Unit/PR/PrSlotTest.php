<?php

namespace Tests\Unit\PR;

use App\Services\PR\PrSlot;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A PR's slot is its descriptor's keyFields as field=value, in keyFields order, joined by ';', with the
 * values of the engine's bucket key as they are. An unkeyed PR type's slot is '' (#119 S1).
 */
class PrSlotTest extends TestCase
{
    #[Test]
    public function every_keyed_descriptor_in_the_config_names_each_of_its_key_fields_in_order(): void
    {
        $keyed = 0;
        foreach (config('pr_families.families') as $family => $descriptors) {
            foreach ($descriptors as $descriptor) {
                if (empty($descriptor['keyFields'])) {
                    continue;
                }
                $keyed++;
                $values = [];
                $expected = [];
                foreach ($descriptor['keyFields'] as $position => $field) {
                    $values[] = (string) (100 + $position);
                    $expected[] = $field.'='.(100 + $position);
                }

                $this->assertSame(
                    implode(';', $expected),
                    PrSlot::for($descriptor, implode('|', $values)),
                    "{$family}.{$descriptor['type']}"
                );
            }
        }

        $this->assertGreaterThanOrEqual(6, $keyed, 'Every keyed family descriptor was checked');
    }

    #[Test]
    public function every_unkeyed_descriptor_in_the_config_has_the_empty_slot(): void
    {
        foreach (config('pr_families.families') as $family => $descriptors) {
            foreach ($descriptors as $descriptor) {
                if (! empty($descriptor['keyFields'])) {
                    continue;
                }
                $this->assertSame('', PrSlot::for($descriptor, null), "{$family}.{$descriptor['type']}");
            }
        }
    }

    #[Test]
    public function the_slots_of_the_known_families_read_as_the_issue_lists_them(): void
    {
        $descriptor = fn (string $family, string $type): array => collect(config("pr_families.families.{$family}"))
            ->firstWhere('type', $type);

        $this->assertSame('reps=5', PrSlot::for($descriptor('weightlifting', 'rep_specific'), 5));
        $this->assertSame('load=220', PrSlot::for($descriptor('weightlifting', 'hypertrophy'), '220'));
        $this->assertSame('load=220', PrSlot::for($descriptor('weightlifting', 'density'), 220));
        $this->assertSame('load=220;distance=50', PrSlot::for($descriptor('load_output', 'speed'), '220|50'));
        $this->assertSame('rounds=3', PrSlot::for($descriptor('cardio', 'rep_specific'), '3'));
        $this->assertSame('time=60', PrSlot::for($descriptor('static_hold', 'density'), '60'));
        $this->assertSame('', PrSlot::for($descriptor('weightlifting', 'one_rm'), null));
        $this->assertSame('', PrSlot::for($descriptor('static_hold', 'consistency'), null));
    }

    #[Test]
    public function a_new_pr_type_gets_its_slot_from_its_key_fields_alone(): void
    {
        $descriptor = ['type' => 'box_jump', 'compare' => 'keyedBest', 'keyFields' => ['box_height', 'band']];

        $this->assertSame('box_height=24;band=red', PrSlot::for($descriptor, '24|red'));
    }

    #[Test]
    public function a_key_that_does_not_cover_every_key_field_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PrSlot::for(['type' => 'speed', 'keyFields' => ['load', 'distance']], '220');
    }

    #[Test]
    public function a_keyed_pr_without_a_key_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PrSlot::for(['type' => 'speed', 'keyFields' => ['load', 'distance']], null);
    }
}
