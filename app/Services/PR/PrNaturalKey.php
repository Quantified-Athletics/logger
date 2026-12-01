<?php

namespace App\Services\PR;

/**
 * The one definition of a PR's natural key (#120): `user|exercise|lift_log|pr_type|pr_slot`, for every PR
 * type. The slot (PrSlot) says which of an athlete's PRs of one type on one log a row is, built from the
 * type's keyFields alone, so a new type only declares its keyFields. rep_count and weight are never part of
 * the key. A row without a slot has no key, so nothing matches it.
 *
 * forRow() is the PHP form every matcher uses; sqlExpression() is the same key in SQL, used by the
 * duplicate check. On trashed rows the SQL form is null.
 */
final class PrNaturalKey
{
    /**
     * The natural key of a stored or computed row, or null when it has no slot.
     *
     * @param  array<string, mixed>  $row
     */
    public static function forRow(array $row): ?string
    {
        $slot = $row['pr_slot'] ?? null;
        if ($slot === null) {
            return null;
        }

        return implode('|', [
            (int) $row['user_id'],
            (int) $row['exercise_id'],
            (int) $row['lift_log_id'],
            (string) $row['pr_type'],
            (string) $slot,
        ]);
    }

    /**
     * The same key as a SQL expression over a `personal_records` row, null when the row is trashed or has
     * no slot.
     */
    public static function sqlExpression(string $driver): string
    {
        if ($driver === 'sqlite') {
            return 'CASE WHEN deleted_at IS NULL THEN '
                ."user_id || '|' || exercise_id || '|' || lift_log_id || '|' || pr_type || '|' || pr_slot"
                .' END';
        }

        return "IF(deleted_at IS NULL, CONCAT(user_id, '|', exercise_id, '|', lift_log_id, '|', pr_type, '|', pr_slot), NULL)";
    }
}
