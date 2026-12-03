<?php

namespace App\Sync;

/**
 * The gym whose staff an e-mail address belongs to, by its domain (#150): the lower-cased, trimmed
 * address's part after the last `@`, matched exactly against `prism_access.staff_domains`. Every rule
 * that grants a Prism role by e-mail domain asks this.
 */
class StaffDomainGyms
{
    public static function gymFor(?string $email): ?string
    {
        $address = strtolower(trim((string) $email));
        $at = strrpos($address, '@');
        if ($at === false || $at === 0) {
            return null;
        }

        $domain = substr($address, $at + 1);
        $gyms = array_change_key_case((array) config('prism_access.staff_domains', []), CASE_LOWER);
        $gym = $gyms[$domain] ?? null;

        return is_string($gym) && $gym !== '' ? $gym : null;
    }
}
