<?php

namespace App\Services\PR;

/**
 * The one definition of a PR's natural key (#111): `user|exercise|lift_log|pr_type|rep_count`, with
 * `|weight` appended only when `rep_count` is null. Load-keyed PRs (density and hypertrophy at a weight,
 * speed) hold several rows of one type on one log, told apart only by weight; a PR with a rep_count keeps
 * weight out, because there the weight is the PR's value and a correction updates it in place.
 *
 * Weight is written with two decimal places, as `personal_records.weight` (decimal 8,2) stores it, so
 * `100`, `100.0` and `100.00` give one key. forRow() is the PHP form the reconciler and the re-attach
 * match on; sqlExpression() is the same key in SQL, used by the duplicate check. On trashed rows the SQL
 * form is null. indexedSqlExpression() builds the `pr_natural_key` generated column (#117), which holds
 * the same key under a unique index, null on speed rows as well.
 *
 * Speed PRs at one load over several distances share a key (the row holds no distance), so the reconciler
 * tells them apart by their time.
 */
final class PrNaturalKey
{
    /**
     * The natural key of a stored or computed row.
     *
     * @param  array<string, mixed>  $row
     */
    public static function forRow(array $row): string
    {
        $repCount = $row['rep_count'] ?? null;
        $key = implode('|', [
            (int) $row['user_id'],
            (int) $row['exercise_id'],
            (int) $row['lift_log_id'],
            (string) $row['pr_type'],
            $repCount === null ? '' : (string) (int) $repCount,
        ]);

        if ($repCount === null) {
            $weight = $row['weight'] ?? null;
            $key .= '|'.($weight === null ? '' : number_format((float) $weight, 2, '.', ''));
        }

        return $key;
    }

    /**
     * The same key as a SQL expression over a `personal_records` row, null when the row is trashed.
     * MySQL renders a decimal(8,2) with its two places; SQLite stores it as a number, so it is printed
     * with two places.
     */
    public static function sqlExpression(string $driver): string
    {
        if ($driver === 'sqlite') {
            return "CASE WHEN deleted_at IS NULL THEN "
                ."user_id || '|' || exercise_id || '|' || lift_log_id || '|' || pr_type || '|' || COALESCE(rep_count, '')"
                ." || CASE WHEN rep_count IS NULL THEN '|' || CASE WHEN weight IS NULL THEN '' ELSE printf('%.2f', weight) END ELSE '' END"
                .' END';
        }

        return 'IF(deleted_at IS NULL, CONCAT('
            ."user_id, '|', exercise_id, '|', lift_log_id, '|', pr_type, '|', COALESCE(rep_count, ''), "
            ."IF(rep_count IS NULL, CONCAT('|', COALESCE(CAST(weight AS DECIMAL(8,2)), '')), '')"
            .'), NULL)';
    }

    /**
     * The expression of the `pr_natural_key` generated column: sqlExpression(), null on speed rows too, so
     * the unique index on it skips trashed rows and speed PRs (one load over several distances).
     */
    public static function indexedSqlExpression(string $driver): string
    {
        return "CASE WHEN pr_type = 'speed' THEN NULL ELSE ".self::sqlExpression($driver).' END';
    }
}
