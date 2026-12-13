<?php

namespace App\Sync;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;

/**
 * The optional `commit` a Prism cells push may carry on each day (#174): which edit produced the pushed text.
 * It is kept only when whole and well formed; anything else (missing, partial, malformed, not an object) reads
 * as no commit, and is never a reason to refuse the push, since Prism drops a push that gets a 4xx.
 *
 * @phpstan-type Commit array{id: string, at: string, source: string, base: string, expected: string|null}
 */
final class PrismCellCommit
{
    private const SOURCE_MAX_LENGTH = 32;

    private const AT_FORMAT = 'Y-m-d\TH:i:s.v\Z';

    /**
     * @return Commit|null
     */
    public static function fromPayload(mixed $commit): ?array
    {
        if (! is_array($commit) || array_is_list($commit)) {
            return null;
        }

        $id = $commit['id'] ?? null;
        $at = $commit['at'] ?? null;
        $source = $commit['source'] ?? null;
        $base = $commit['base'] ?? null;
        $expected = $commit['expected'] ?? null;

        if (! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        if (! self::isUtcMillisecondTimestamp($at)) {
            return null;
        }

        if (! is_string($source) || mb_strlen($source) > self::SOURCE_MAX_LENGTH) {
            return null;
        }

        if (! self::isFingerprint($base) || ($expected !== null && ! self::isFingerprint($expected))) {
            return null;
        }

        return [
            'id' => $id,
            'at' => $at,
            'source' => $source,
            'base' => strtolower($base),
            'expected' => $expected === null ? null : strtolower($expected),
        ];
    }

    private static function isUtcMillisecondTimestamp(mixed $at): bool
    {
        if (! is_string($at)) {
            return false;
        }

        $parsed = DateTimeImmutable::createFromFormat('!'.self::AT_FORMAT, $at, new DateTimeZone('UTC'));

        return $parsed !== false && $parsed->format(self::AT_FORMAT) === $at;
    }

    private static function isFingerprint(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{16}$/i', $value) === 1;
    }
}
