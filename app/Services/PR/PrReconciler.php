<?php

namespace App\Services\PR;

use DateTimeInterface;

/**
 * Matches an athlete's stored PR rows for one exercise against the PRs a rebuild computed, so a PR
 * that still holds keeps its row and id, and the high-fives, comments, read marks and notifications
 * that point at it (#111). Pure: no Eloquent and no database; the caller loads and writes.
 *
 * Rows match on their natural key (PrNaturalKey). Several rows can share a key (speed PRs at one load
 * over several distances), so within a key the computed rows whose value equals a live row's are paired
 * first, across the whole group. Where the live rows left are too few for the rest, that many of them are
 * paired with trashed rows of equal value. The others then take the remaining rows, live before trashed,
 * newest id first.
 */
class PrReconciler
{
    /**
     * Fields a kept row takes from its computed PR, compared at the stored precision.
     */
    private const VALUE_FIELDS = ['weight', 'unit', 'value'];

    /**
     * @param  array<int, array<string, mixed>>  $stored  Every stored row in the scope, trashed ones
     *                                                     included, as plain arrays with id and deleted_at.
     * @param  array<int, array<string, mixed>>  $computed  The rebuilt rows, in chronological build order.
     * @param  array<int, string>  $chainKeys  Parallel to $computed: the supersession chain of each row.
     */
    public function reconcile(array $stored, array $computed, array $chainKeys): PrReconciliation
    {
        $candidates = $this->candidatesByKey($stored);
        $storedById = [];
        foreach ($stored as $row) {
            $storedById[(int) $row['id']] = $row;
        }

        $computedByKey = [];
        foreach (array_values($computed) as $index => $row) {
            $computedByKey[self::naturalKey($row)][$index] = $row;
        }

        $matches = [];
        foreach ($computedByKey as $key => $rows) {
            $candidates[$key] ??= [];
            $matches += $this->matchSameTime($rows, $candidates[$key], false, count($rows));
            $liveLeft = count(array_filter($candidates[$key], fn (array $row): bool => $row['deleted_at'] === null));
            $unmatched = array_diff_key($rows, $matches);
            $matches += $this->matchSameTime($unmatched, $candidates[$key], true, count($unmatched) - $liveLeft);
            foreach (array_diff_key($rows, $matches) as $index => $row) {
                $match = array_shift($candidates[$key]);
                if ($match !== null) {
                    $matches[$index] = $match;
                }
            }
        }

        $keep = [];
        $inserts = [];
        $restores = [];
        foreach (array_values($computed) as $index => $row) {
            $match = $matches[$index] ?? null;
            if ($match === null) {
                $inserts[$index] = $row;

                continue;
            }
            $keep[$index] = (int) $match['id'];
            if ($match['deleted_at'] !== null) {
                $restores[] = (int) $match['id'];
            }
        }

        $softDeletes = [];
        foreach ($candidates as $leftOver) {
            foreach ($leftOver as $row) {
                if ($row['deleted_at'] === null) {
                    $softDeletes[] = (int) $row['id'];
                }
            }
        }
        sort($softDeletes);

        $predecessors = $this->predecessors(array_values($chainKeys), count($computed));
        $computed = array_values($computed);

        foreach ($inserts as $index => $row) {
            $inserts[$index]['previous_pr_id'] = null;
            $inserts[$index]['previous_value'] = $this->previousValue($computed, $predecessors, $index);
        }

        $updates = [];
        foreach ($keep as $index => $id) {
            $changes = $this->changes($storedById[$id], $computed[$index], $computed, $predecessors, $keep, $index);
            if ($changes !== []) {
                $updates[$id] = $changes;
            }
        }

        $storedPreviousIds = [];
        foreach ($keep as $id) {
            $storedPreviousIds[$id] = $storedById[$id]['previous_pr_id'] === null ? null : (int) $storedById[$id]['previous_pr_id'];
        }

        return new PrReconciliation($keep, $updates, $inserts, $softDeletes, $restores, $predecessors, $storedPreviousIds);
    }

    /**
     * The natural key of a stored or computed row (PrNaturalKey::forRow()).
     *
     * @param  array<string, mixed>  $row
     */
    public static function naturalKey(array $row): string
    {
        return PrNaturalKey::forRow($row);
    }

    /**
     * Pairs computed rows of one key with stored rows of the same key whose value they equal, before any
     * other row of the key is matched, so rows sharing a key (speed PRs at one load over several
     * distances) keep their own rows. Paired candidates are taken out of $candidates.
     *
     * @param  array<int, array<string, mixed>>  $rows  Computed index => row, all on one key.
     * @param  array<int, array<string, mixed>>  $candidates  The key's stored rows, best match first.
     * @param  bool  $trashed  Whether to pair with trashed rows rather than live ones.
     * @param  int  $limit  The most pairs to make; none when zero or less.
     * @return array<int, array<string, mixed>> Computed index => the stored row it keeps.
     */
    private function matchSameTime(array $rows, array &$candidates, bool $trashed, int $limit): array
    {
        $matches = [];
        foreach ($rows as $index => $row) {
            if (count($matches) >= $limit) {
                break;
            }
            foreach ($candidates as $position => $candidate) {
                if (($candidate['deleted_at'] !== null) === $trashed && self::decimal($candidate['value']) === self::decimal($row['value'])) {
                    $matches[$index] = $candidate;
                    unset($candidates[$position]);

                    break;
                }
            }
        }
        $candidates = array_values($candidates);

        return $matches;
    }

    /**
     * Stored rows grouped by natural key, best match first: live rows before trashed ones, newest id
     * first within each.
     *
     * @param  array<int, array<string, mixed>>  $stored
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function candidatesByKey(array $stored): array
    {
        $byKey = [];
        foreach ($stored as $row) {
            $byKey[self::naturalKey($row)][] = $row;
        }

        foreach ($byKey as $key => $rows) {
            usort($rows, function (array $a, array $b): int {
                $trashedOrder = ($a['deleted_at'] !== null) <=> ($b['deleted_at'] !== null);

                return $trashedOrder !== 0 ? $trashedOrder : ((int) $b['id'] <=> (int) $a['id']);
            });
            $byKey[$key] = $rows;
        }

        return $byKey;
    }

    /**
     * For each computed index, the index of the previous row on its chain, or null for a chain head.
     *
     * @param  array<int, string>  $chainKeys
     * @return array<int, ?int>
     */
    private function predecessors(array $chainKeys, int $count): array
    {
        $lastInChain = [];
        $predecessors = [];
        for ($index = 0; $index < $count; $index++) {
            $chainKey = $chainKeys[$index];
            $predecessors[$index] = $lastInChain[$chainKey] ?? null;
            $lastInChain[$chainKey] = $index;
        }

        return $predecessors;
    }

    /**
     * A row's previous_value: its predecessor's value on the chain, or for a chain head the value
     * detection reported.
     *
     * @param  array<int, array<string, mixed>>  $computed
     * @param  array<int, ?int>  $predecessors
     */
    private function previousValue(array $computed, array $predecessors, int $index): mixed
    {
        $predecessor = $predecessors[$index];

        return $predecessor === null
            ? ($computed[$index]['previous_value'] ?? null)
            : $computed[$predecessor]['value'];
    }

    /**
     * The fields of a kept row that differ from what the rebuild computed. A previous_pr_id whose
     * predecessor is still to be inserted is left to PrReconciliation::previousIdWrites().
     *
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, mixed>>  $computed
     * @param  array<int, ?int>  $predecessors
     * @param  array<int, int>  $keep
     * @return array<string, mixed>
     */
    private function changes(array $stored, array $row, array $computed, array $predecessors, array $keep, int $index): array
    {
        $changes = [];

        foreach (self::VALUE_FIELDS as $field) {
            $new = $row[$field] ?? null;
            $differs = $field === 'unit'
                ? (string) ($stored[$field] ?? '') !== (string) ($new ?? '')
                : self::decimal($stored[$field] ?? null) !== self::decimal($new);
            if ($differs) {
                $changes[$field] = $new;
            }
        }

        if (array_key_exists('pr_slot', $row) && ($stored['pr_slot'] ?? null) !== $row['pr_slot']) {
            $changes['pr_slot'] = $row['pr_slot'];
        }

        $predecessor = $predecessors[$index];
        $storedPreviousId = $stored['previous_pr_id'] === null ? null : (int) $stored['previous_pr_id'];
        if ($predecessor === null && $storedPreviousId !== null) {
            $changes['previous_pr_id'] = null;
        } elseif ($predecessor !== null && isset($keep[$predecessor]) && $keep[$predecessor] !== $storedPreviousId) {
            $changes['previous_pr_id'] = $keep[$predecessor];
        }

        $previousValue = $this->previousValue($computed, $predecessors, $index);
        if (self::decimal($stored['previous_value'] ?? null) !== self::decimal($previousValue)) {
            $changes['previous_value'] = $previousValue;
        }

        if (self::timestamp($stored['achieved_at']) !== self::timestamp($row['achieved_at'])) {
            $changes['achieved_at'] = $row['achieved_at'];
        }

        return $changes;
    }

    /**
     * A decimal as the database stores it (two places), or '' for null.
     */
    private static function decimal(mixed $value): string
    {
        return $value === null ? '' : number_format((float) $value, 2, '.', '');
    }

    private static function timestamp(mixed $value): string
    {
        return $value instanceof DateTimeInterface
            ? $value->format('Y-m-d H:i:s')
            : substr((string) $value, 0, 19);
    }
}
