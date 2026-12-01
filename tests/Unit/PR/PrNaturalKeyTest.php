<?php

namespace Tests\Unit\PR;

use App\Services\PR\PrNaturalKey;
use App\Services\PR\PrReconciler;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The PR natural key has one definition for every PR type (#120): `user|exercise|lift_log|pr_type|pr_slot`.
 * rep_count and weight are never part of it. A row without a slot has no key. The reconciler, the
 * previous-PR lookup, the chain links, the re-attach, the duplicate check and the fold all use it.
 */
class PrNaturalKeyTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'user_id' => 3,
            'exercise_id' => 7,
            'lift_log_id' => 41,
            'pr_type' => 'rep_specific',
            'rep_count' => 5,
            'weight' => 100,
            'pr_slot' => 'reps=5',
        ], $overrides);
    }

    #[Test]
    public function the_key_is_the_row_s_slot_with_rep_count_and_weight_kept_out(): void
    {
        $this->assertSame('3|7|41|rep_specific|reps=5', PrNaturalKey::forRow($this->row()));
        $this->assertSame('3|7|41|rep_specific|reps=5', PrNaturalKey::forRow($this->row(['weight' => '125.50', 'rep_count' => 6])));
    }

    #[Test]
    public function speed_rows_at_one_load_over_two_distances_have_two_keys(): void
    {
        $speed = $this->row(['pr_type' => 'speed', 'rep_count' => null, 'weight' => '220.00']);

        $this->assertSame('3|7|41|speed|load=220;distance=40', PrNaturalKey::forRow(array_merge($speed, ['pr_slot' => 'load=220;distance=40'])));
        $this->assertSame('3|7|41|speed|load=220;distance=80', PrNaturalKey::forRow(array_merge($speed, ['pr_slot' => 'load=220;distance=80'])));
    }

    #[Test]
    public function an_unkeyed_type_has_the_empty_slot_at_the_end_of_its_key(): void
    {
        $this->assertSame('3|7|41|one_rm|', PrNaturalKey::forRow($this->row(['pr_type' => 'one_rm', 'rep_count' => null, 'weight' => null, 'pr_slot' => ''])));
    }

    #[Test]
    public function a_row_without_a_slot_has_no_key(): void
    {
        $this->assertNull(PrNaturalKey::forRow($this->row(['pr_slot' => null])));
        $row = $this->row();
        unset($row['pr_slot']);
        $this->assertNull(PrNaturalKey::forRow($row));
    }

    #[Test]
    public function the_reconciler_matches_on_the_same_key(): void
    {
        $row = $this->row(['pr_type' => 'speed', 'rep_count' => null, 'weight' => '62.5', 'pr_slot' => 'load=62;distance=40']);

        $this->assertSame(PrNaturalKey::forRow($row), PrReconciler::naturalKey($row));
    }
}
