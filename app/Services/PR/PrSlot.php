<?php

namespace App\Services\PR;

use InvalidArgumentException;

/**
 * A PR's slot: which of an athlete's PRs of one type on one log it is (#119). Built from the descriptor's
 * keyFields and the engine's bucket key alone, so a new PR type only declares its keyFields in
 * config/pr_families.php and its slot follows, with no branch on its type.
 */
final class PrSlot
{
    /**
     * Each of the descriptor's keyFields as field=value, in keyFields order, joined by ';', with the
     * values of the engine key ('|'-joined in the same order) as they are. A type with no keyFields
     * gets '': one such PR per log per type.
     *
     * @param  array<string, mixed>  $descriptor
     */
    public static function for(array $descriptor, int|string|null $key): string
    {
        $keyFields = $descriptor['keyFields'] ?? [];
        if ($keyFields === []) {
            return '';
        }

        $values = $key === null ? [] : explode('|', (string) $key);
        if (count($values) !== count($keyFields)) {
            throw new InvalidArgumentException(sprintf(
                "PR type '%s' has key fields [%s] but engine key '%s'.",
                $descriptor['type'] ?? '?',
                implode(', ', $keyFields),
                (string) $key
            ));
        }

        $pairs = [];
        foreach ($keyFields as $position => $field) {
            $pairs[] = $field.'='.$values[$position];
        }

        return implode(';', $pairs);
    }
}
