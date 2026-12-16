<?php

namespace App\Sync\FeedbackEmail;

/**
 * The feedback email's settings (#186, E3), read from `config/athlete_feedback.php`.
 */
final class FeedbackEmailSettings
{
    /**
     * The addresses to send to: none when the email is turned off.
     *
     * @return list<string>
     */
    public static function recipients(): array
    {
        if (! (bool) config('athlete_feedback.email.enabled', false)) {
            return [];
        }

        $to = config('athlete_feedback.email.to', '');
        $addresses = is_array($to) ? $to : explode(',', (string) $to);

        return array_values(array_filter(array_map(fn (mixed $address): string => trim((string) $address), $addresses)));
    }

    public static function delaySeconds(): int
    {
        return max(0, (int) config('athlete_feedback.email.delay_seconds', 120));
    }
}
