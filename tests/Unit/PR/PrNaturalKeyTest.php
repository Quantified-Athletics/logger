<?php

namespace Tests\Unit\PR;

use App\Services\PR\PrNaturalKey;
use App\Services\PR\PrReconciler;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The PR natural key (#111 S3) has one definition: `user|exercise|lift_log|pr_type|rep_count`, with
 * `|weight` (two decimal places, as the column stores it) appended only when `rep_count` is null.
 * The reconciler, the duplicate check and the generated column all use it.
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
        ], $overrides);
    }

    #[Test]
    public function a_row_with_a_rep_count_keeps_weight_out_of_the_key(): void
    {
        $this->assertSame('3|7|41|rep_specific|5', PrNaturalKey::forRow($this->row()));
        $this->assertSame('3|7|41|rep_specific|5', PrNaturalKey::forRow($this->row(['weight' => '125.50'])));
    }

    #[Test]
    public function a_row_without_a_rep_count_appends_its_weight_at_two_decimal_places(): void
    {
        $row = $this->row(['pr_type' => 'density', 'rep_count' => null]);

        $this->assertSame('3|7|41|density||100.00', PrNaturalKey::forRow(array_merge($row, ['weight' => 100])));
        $this->assertSame('3|7|41|density||100.00', PrNaturalKey::forRow(array_merge($row, ['weight' => '100.00'])));
        $this->assertSame('3|7|41|density||100.00', PrNaturalKey::forRow(array_merge($row, ['weight' => 100.0])));
        $this->assertSame('3|7|41|density||', PrNaturalKey::forRow(array_merge($row, ['weight' => null])));
    }

    #[Test]
    public function the_reconciler_matches_on_the_same_key(): void
    {
        $row = $this->row(['pr_type' => 'speed', 'rep_count' => null, 'weight' => '62.5']);

        $this->assertSame(PrNaturalKey::forRow($row), PrReconciler::naturalKey($row));
    }
}
