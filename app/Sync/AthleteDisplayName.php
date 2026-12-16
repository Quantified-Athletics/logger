<?php

namespace App\Sync;

/**
 * The one name rule for an athlete (#186, N3), used by the feedback email and by Prism's athlete comment author
 * name: the signed-in user's name; else the first name the athlete reported, marked "(not signed in)"; else
 * "Anonymous athlete". A reported name is never merged into a user's account name. Blank names count as none.
 */
final class AthleteDisplayName
{
    public const ANONYMOUS = 'Anonymous athlete';

    /**
     * The athlete's name by all three rules.
     */
    public static function of(?string $userName, ?string $reportedName): string
    {
        return self::known($userName, $reportedName) ?? self::ANONYMOUS;
    }

    /**
     * The first two rules without the "(not signed in)" mark, null for an athlete with neither name. Prism's feed
     * sends it with `signedIn` beside it, so Prism shows the mark as its own icon and keeps its own "Anonymous
     * athlete" label.
     */
    public static function plain(?string $userName, ?string $reportedName): ?string
    {
        $userName = trim((string) $userName);
        if ($userName !== '') {
            return $userName;
        }

        $reportedName = trim((string) $reportedName);

        return $reportedName !== '' ? $reportedName : null;
    }

    /**
     * Whether the first rule names the athlete: they sent it signed in. Otherwise the name is the reported one, or none.
     */
    public static function signedIn(?string $userName): bool
    {
        return trim((string) $userName) !== '';
    }

    /**
     * The first two rules, with the mark: the name the email shows.
     */
    private static function known(?string $userName, ?string $reportedName): ?string
    {
        $name = self::plain($userName, $reportedName);

        return $name === null || self::signedIn($userName) ? $name : "{$name} (not signed in)";
    }
}
