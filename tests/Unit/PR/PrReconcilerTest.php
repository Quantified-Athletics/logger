<?php

namespace Tests\Unit\PR;

use App\Services\PR\PrReconciler;
use PHPUnit\Framework\TestCase;

/**
 * Pure, DB-free spec for the PR reconciler (#111).
 *
 * A rebuild computes PRs from the logs; the reconciler matches them against the stored rows
 * (soft-deleted ones included) on the natural key and says what to keep, update, insert,
 * soft-delete and restore, so a PR that still holds keeps its row, its id, and everything
 * attached to it.
 */
class PrReconcilerTest extends TestCase
{
    private const NOW = '2026-12-01 12:00:00';

    /**
     * A computed row as the rebuild builds it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function computed(int $liftLogId, string $type, ?int $repCount, float $value, string $achievedAt, array $overrides = []): array
    {
        return array_merge([
            'user_id' => 1,
            'exercise_id' => 7,
            'lift_log_id' => $liftLogId,
            'pr_type' => $type,
            'rep_count' => $repCount,
            'weight' => $repCount !== null ? $value : null,
            'unit' => 'lbs',
            'value' => $value,
            'previous_pr_id' => null,
            'previous_value' => null,
            'achieved_at' => $achievedAt,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ], $overrides);
    }

    /**
     * A stored row as the database returns it: decimals as strings, timestamps as strings.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function stored(int $id, int $liftLogId, string $type, ?int $repCount, float $value, string $achievedAt, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'user_id' => 1,
            'exercise_id' => 7,
            'lift_log_id' => $liftLogId,
            'pr_type' => $type,
            'rep_count' => $repCount,
            'weight' => $repCount !== null ? number_format($value, 2, '.', '') : null,
            'unit' => 'lbs',
            'value' => number_format($value, 2, '.', ''),
            'previous_pr_id' => null,
            'previous_value' => null,
            'achieved_at' => $achievedAt,
            'deleted_at' => null,
        ], $overrides);
    }

    /**
     * Two logs, each a one-rep-max PR, chained: the second supersedes the first.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>, 2: array<int, array<string, mixed>>}
     */
    private function twoLogChain(): array
    {
        $computed = [
            $this->computed(10, 'one_rm', null, 200.0, '2026-01-01 10:00:00'),
            $this->computed(11, 'one_rm', null, 210.0, '2026-01-08 10:00:00', ['previous_value' => 200.0]),
        ];
        $chainKeys = ['one_rm', 'one_rm'];
        $stored = [
            $this->stored(100, 10, 'one_rm', null, 200.0, '2026-01-01 10:00:00'),
            $this->stored(101, 11, 'one_rm', null, 210.0, '2026-01-08 10:00:00', ['previous_pr_id' => 100, 'previous_value' => '200.00']),
        ];

        return [$computed, $chainKeys, $stored];
    }

    public function test_an_identical_rebuild_changes_nothing(): void
    {
        [$computed, $chainKeys, $stored] = $this->twoLogChain();

        $plan = (new PrReconciler())->reconcile($stored, $computed, $chainKeys);

        $this->assertSame([0 => 100, 1 => 101], $plan->keep);
        $this->assertSame([], $plan->updates);
        $this->assertSame([], $plan->inserts);
        $this->assertSame([], $plan->softDeletes);
        $this->assertSame([], $plan->restores);
        $this->assertSame([], $plan->previousIdWrites([]));
        $this->assertFalse($plan->changesAnything());
    }

    public function test_an_unchanged_pr_is_never_soft_deleted_and_reinserted(): void
    {
        [$computed, $chainKeys, $stored] = $this->twoLogChain();
        $computed[] = $this->computed(12, 'one_rm', null, 220.0, '2026-01-15 10:00:00');
        $chainKeys[] = 'one_rm';

        $plan = (new PrReconciler())->reconcile($stored, $computed, $chainKeys);

        $this->assertNotContains(100, $plan->softDeletes);
        $this->assertNotContains(101, $plan->softDeletes);
        $this->assertSame([2], array_keys($plan->inserts));
        $this->assertSame(100, $plan->keep[0]);
        $this->assertSame(101, $plan->keep[1]);
    }

    public function test_a_corrected_value_updates_in_place_with_the_same_id(): void
    {
        $computed = [
            $this->computed(10, 'rep_specific', 5, 185.0, '2026-01-01 10:00:00', ['unit' => 'kg']),
        ];
        $stored = [
            $this->stored(100, 10, 'rep_specific', 5, 180.0, '2026-01-01 10:00:00'),
        ];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['rep_specific|reps=5']);

        $this->assertSame([0 => 100], $plan->keep);
        $this->assertSame([], $plan->inserts);
        $this->assertSame([], $plan->softDeletes);
        $this->assertSame([100 => ['weight' => 185.0, 'unit' => 'kg', 'value' => 185.0]], $plan->updates);
    }

    public function test_a_backdated_log_updates_achieved_at_in_place(): void
    {
        $computed = [$this->computed(10, 'volume', null, 5000.0, '2025-12-30 09:00:00')];
        $stored = [$this->stored(100, 10, 'volume', null, 5000.0, '2026-01-01 10:00:00')];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['volume']);

        $this->assertSame([100 => ['achieved_at' => '2025-12-30 09:00:00']], $plan->updates);
    }

    public function test_a_new_pr_is_inserted(): void
    {
        $computed = [$this->computed(10, 'volume', null, 5000.0, '2026-01-01 10:00:00')];

        $plan = (new PrReconciler())->reconcile([], $computed, ['volume']);

        $this->assertSame([], $plan->keep);
        $this->assertSame([0 => $computed[0]], $plan->inserts);
        $this->assertTrue($plan->changesAnything());
    }

    public function test_a_pr_no_longer_computed_is_soft_deleted(): void
    {
        [$computed, $chainKeys, $stored] = $this->twoLogChain();

        $plan = (new PrReconciler())->reconcile($stored, [$computed[0]], [$chainKeys[0]]);

        $this->assertSame([0 => 100], $plan->keep);
        $this->assertSame([101], $plan->softDeletes);
        $this->assertSame([], $plan->inserts);
    }

    public function test_a_trashed_pr_that_is_no_longer_computed_is_left_alone(): void
    {
        $stored = [$this->stored(100, 10, 'volume', null, 5000.0, '2026-01-01 10:00:00', ['deleted_at' => '2026-02-01 00:00:00'])];

        $plan = (new PrReconciler())->reconcile($stored, [], []);

        $this->assertSame([], $plan->softDeletes);
        $this->assertSame([], $plan->restores);
        $this->assertFalse($plan->changesAnything());
    }

    public function test_a_trashed_pr_computed_again_is_restored(): void
    {
        $computed = [$this->computed(10, 'volume', null, 5000.0, '2026-01-01 10:00:00')];
        $stored = [$this->stored(100, 10, 'volume', null, 5000.0, '2026-01-01 10:00:00', ['deleted_at' => '2026-02-01 00:00:00'])];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['volume']);

        $this->assertSame([0 => 100], $plan->keep);
        $this->assertSame([100], $plan->restores);
        $this->assertSame([], $plan->inserts);
        $this->assertSame([], $plan->updates);
    }

    public function test_a_live_row_wins_over_its_trashed_twin(): void
    {
        $computed = [$this->computed(10, 'volume', null, 5000.0, '2026-01-01 10:00:00')];
        $stored = [
            $this->stored(90, 10, 'volume', null, 5000.0, '2026-01-01 10:00:00', ['deleted_at' => '2026-02-01 00:00:00']),
            $this->stored(100, 10, 'volume', null, 5000.0, '2026-01-01 10:00:00'),
        ];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['volume']);

        $this->assertSame([0 => 100], $plan->keep);
        $this->assertSame([], $plan->restores);
        $this->assertSame([], $plan->softDeletes);
    }

    public function test_the_newest_trashed_twin_is_restored_and_the_older_ones_stay_trashed(): void
    {
        $computed = [$this->computed(10, 'volume', null, 5000.0, '2026-01-01 10:00:00')];
        $stored = [
            $this->stored(90, 10, 'volume', null, 5000.0, '2026-01-01 10:00:00', ['deleted_at' => '2026-02-01 00:00:00']),
            $this->stored(95, 10, 'volume', null, 5000.0, '2026-01-01 10:00:00', ['deleted_at' => '2026-03-01 00:00:00']),
        ];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['volume']);

        $this->assertSame([0 => 95], $plan->keep);
        $this->assertSame([95], $plan->restores);
        $this->assertSame([], $plan->softDeletes);
    }

    public function test_a_second_live_row_on_the_same_key_is_soft_deleted(): void
    {
        $computed = [$this->computed(10, 'volume', null, 5000.0, '2026-01-01 10:00:00')];
        $stored = [
            $this->stored(100, 10, 'volume', null, 5000.0, '2026-01-01 10:00:00'),
            $this->stored(105, 10, 'volume', null, 5000.0, '2026-01-01 10:00:00'),
        ];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['volume']);

        $this->assertSame([0 => 105], $plan->keep);
        $this->assertSame([100], $plan->softDeletes);
    }

    public function test_load_keyed_prs_on_one_log_are_told_apart_by_weight(): void
    {
        $computed = [
            $this->computed(10, 'density', null, 3.0, '2026-01-01 10:00:00', ['weight' => 100.0]),
            $this->computed(10, 'density', null, 4.0, '2026-01-01 10:00:00', ['weight' => 120.0]),
        ];
        $stored = [
            $this->stored(100, 10, 'density', null, 3.0, '2026-01-01 10:00:00', ['weight' => '100.00']),
            $this->stored(101, 10, 'density', null, 4.0, '2026-01-01 10:00:00', ['weight' => '120.00']),
        ];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['density|weight=100', 'density|weight=120']);

        $this->assertSame([0 => 100, 1 => 101], $plan->keep);
        $this->assertFalse($plan->changesAnything());
    }

    public function test_rows_sharing_a_key_are_matched_by_their_time_first(): void
    {
        $speed = fn (float $time): array => ['weight' => 220.0, 'value' => $time];
        $computed = [
            $this->computed(10, 'speed', null, 18.0, '2026-01-08 10:00:00', $speed(18.0)),
            $this->computed(10, 'speed', null, 45.0, '2026-01-08 10:00:00', $speed(45.0)),
        ];
        $stored = [
            $this->stored(100, 10, 'speed', null, 18.0, '2026-01-08 10:00:00', ['weight' => '220.00']),
            $this->stored(101, 10, 'speed', null, 45.0, '2026-01-08 10:00:00', ['weight' => '220.00']),
        ];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['speed|load=220|distance=40', 'speed|load=220|distance=80']);

        $this->assertSame([0 => 100, 1 => 101], $plan->keep);
        $this->assertFalse($plan->changesAnything());
    }

    public function test_exact_times_are_paired_across_the_group_before_a_changed_time_takes_a_row(): void
    {
        $speed = fn (float $time): array => ['weight' => 220.0, 'value' => $time];
        $computed = [
            $this->computed(10, 'speed', null, 17.0, '2026-01-08 10:00:00', $speed(17.0)),
            $this->computed(10, 'speed', null, 45.0, '2026-01-08 10:00:00', $speed(45.0)),
        ];
        $stored = [
            $this->stored(100, 10, 'speed', null, 18.0, '2026-01-08 10:00:00', ['weight' => '220.00']),
            $this->stored(101, 10, 'speed', null, 45.0, '2026-01-08 10:00:00', ['weight' => '220.00']),
        ];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['speed|load=220|distance=40', 'speed|load=220|distance=80']);

        $this->assertSame([0 => 100, 1 => 101], $plan->keep);
        $this->assertSame([100 => ['value' => 17.0]], $plan->updates);
        $this->assertSame([], $plan->inserts);
        $this->assertSame([], $plan->softDeletes);
    }

    public function test_an_exact_time_on_a_trashed_row_does_not_beat_a_live_row_on_the_same_key(): void
    {
        $speed = fn (float $time): array => ['weight' => 220.0, 'value' => $time];
        $computed = [$this->computed(10, 'speed', null, 18.0, '2026-01-08 10:00:00', $speed(18.0))];
        $stored = [
            $this->stored(100, 10, 'speed', null, 18.0, '2026-01-08 10:00:00', ['weight' => '220.00', 'deleted_at' => '2026-01-09 10:00:00']),
            $this->stored(101, 10, 'speed', null, 18.0, '2026-01-08 10:00:00', ['weight' => '220.00']),
        ];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['speed|load=220|distance=40']);

        $this->assertSame([0 => 101], $plan->keep);
        $this->assertFalse($plan->changesAnything());
    }

    public function test_a_trashed_row_with_the_exact_time_does_not_take_over_from_a_live_row_on_the_key(): void
    {
        $computed = [$this->computed(10, 'rep_specific', 5, 100.0, '2026-01-08 10:00:00')];
        $stored = [
            $this->stored(100, 10, 'rep_specific', 5, 100.0, '2026-01-08 10:00:00', ['deleted_at' => '2026-01-09 10:00:00']),
            $this->stored(101, 10, 'rep_specific', 5, 105.0, '2026-01-08 10:00:00'),
        ];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['rep_specific|reps=5']);

        $this->assertSame([0 => 101], $plan->keep);
        $this->assertSame([], $plan->restores);
        $this->assertSame([], $plan->softDeletes);
    }

    public function test_trashed_rows_sharing_a_key_are_restored_by_their_time(): void
    {
        $speed = fn (float $time): array => ['weight' => 220.0, 'value' => $time];
        $trashed = ['weight' => '220.00', 'deleted_at' => '2026-01-09 10:00:00'];
        $computed = [
            $this->computed(10, 'speed', null, 18.0, '2026-01-08 10:00:00', $speed(18.0)),
            $this->computed(10, 'speed', null, 45.0, '2026-01-08 10:00:00', $speed(45.0)),
        ];
        $stored = [
            $this->stored(100, 10, 'speed', null, 18.0, '2026-01-08 10:00:00', $trashed),
            $this->stored(101, 10, 'speed', null, 45.0, '2026-01-08 10:00:00', $trashed),
        ];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['speed|load=220|distance=40', 'speed|load=220|distance=80']);

        $this->assertSame([0 => 100, 1 => 101], $plan->keep);
        $this->assertSame([], $plan->updates);
    }

    public function test_a_trashed_row_needed_beside_a_live_one_is_chosen_by_its_time(): void
    {
        $speed = fn (float $time): array => ['weight' => 220.0, 'value' => $time];
        $computed = [
            $this->computed(10, 'speed', null, 18.0, '2026-01-08 10:00:00', $speed(18.0)),
            $this->computed(10, 'speed', null, 44.0, '2026-01-08 10:00:00', $speed(44.0)),
        ];
        $stored = [
            $this->stored(100, 10, 'speed', null, 18.0, '2026-01-08 10:00:00', ['weight' => '220.00', 'deleted_at' => '2026-01-09 10:00:00']),
            $this->stored(101, 10, 'speed', null, 45.0, '2026-01-08 10:00:00', ['weight' => '220.00']),
        ];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['speed|load=220|distance=40', 'speed|load=220|distance=80']);

        $this->assertSame([0 => 100, 1 => 101], $plan->keep);
        $this->assertSame([100], $plan->restores);
        $this->assertSame([101 => ['value' => 44.0]], array_map(fn (array $changes): array => array_intersect_key($changes, ['value' => true]), array_intersect_key($plan->updates, [101 => true])));
        $this->assertSame([], $plan->inserts);
    }

    public function test_values_are_compared_at_the_stored_precision(): void
    {
        $computed = [$this->computed(10, 'one_rm', null, 233.3333333, '2026-01-01 10:00:00')];
        $stored = [$this->stored(100, 10, 'one_rm', null, 233.33, '2026-01-01 10:00:00')];

        $plan = (new PrReconciler())->reconcile($stored, $computed, ['one_rm']);

        $this->assertSame([], $plan->updates);
    }

    public function test_previous_pr_id_links_are_recomputed_on_kept_rows(): void
    {
        [$computed, $chainKeys, $stored] = $this->twoLogChain();
        $stored[1]['previous_pr_id'] = null;
        $stored[1]['previous_value'] = null;

        $plan = (new PrReconciler())->reconcile($stored, $computed, $chainKeys);

        $this->assertSame([101 => ['previous_pr_id' => 100, 'previous_value' => 200.0]], $plan->updates);
    }

    public function test_a_chain_head_loses_a_stale_previous_pr_id(): void
    {
        [$computed, $chainKeys, $stored] = $this->twoLogChain();
        $stored[0]['previous_pr_id'] = 55;

        $plan = (new PrReconciler())->reconcile($stored, $computed, $chainKeys);

        $this->assertSame([100 => ['previous_pr_id' => null]], $plan->updates);
    }

    public function test_a_pr_inserted_mid_chain_is_linked_both_ways_once_its_id_is_known(): void
    {
        [$computed, $chainKeys, $stored] = $this->twoLogChain();
        $middle = $this->computed(12, 'one_rm', null, 205.0, '2026-01-04 10:00:00', ['previous_value' => 200.0]);
        $computed = [$computed[0], $middle, $computed[1]];
        $chainKeys = ['one_rm', 'one_rm', 'one_rm'];

        $plan = (new PrReconciler())->reconcile($stored, $computed, $chainKeys);

        $this->assertSame([0 => 100, 2 => 101], $plan->keep);
        $this->assertSame([1], array_keys($plan->inserts));
        $this->assertNull($plan->inserts[1]['previous_pr_id']);
        $this->assertSame(200.0, $plan->inserts[1]['previous_value']);
        $this->assertSame([101 => ['previous_value' => 205.0]], $plan->updates);
        $this->assertSame([300 => 100, 101 => 300], $plan->previousIdWrites([1 => 300]));
    }

    public function test_separate_chains_link_only_within_themselves(): void
    {
        $computed = [
            $this->computed(10, 'rep_specific', 5, 180.0, '2026-01-01 10:00:00'),
            $this->computed(10, 'rep_specific', 3, 200.0, '2026-01-01 10:00:00'),
            $this->computed(11, 'rep_specific', 5, 185.0, '2026-01-08 10:00:00', ['previous_value' => 180.0]),
        ];
        $chainKeys = ['rep_specific|reps=5', 'rep_specific|reps=3', 'rep_specific|reps=5'];

        $plan = (new PrReconciler())->reconcile([], $computed, $chainKeys);

        $this->assertSame([502 => 500], $plan->previousIdWrites([0 => 500, 1 => 501, 2 => 502]));
    }
}
