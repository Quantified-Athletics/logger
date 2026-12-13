<?php

namespace App\Sync;

/**
 * A Prism day's fingerprint (#174): FNV-1a 64-bit over the UTF-8 bytes of its text with trailing spaces,
 * tabs, `\r` and `\n` removed, as 16 lowercase hex digits. Prism computes the same value, so a commit's
 * `base` and `expected` compare with it directly.
 */
final class PrismCellFingerprint
{
    public static function of(string $text): string
    {
        return hash('fnv1a64', rtrim($text, " \t\r\n"));
    }
}
