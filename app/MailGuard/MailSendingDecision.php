<?php

namespace App\MailGuard;

/**
 * Decides whether mail may leave this machine (#189, G1): only from a listed production folder under the
 * `production` environment. The environment can narrow the gate, never open it.
 */
final class MailSendingDecision
{
    /**
     * @param  array<int, string>  $allowedPaths
     */
    public static function mayLeave(string $basePath, string $environment, array $allowedPaths): bool
    {
        if ($environment !== 'production') {
            return false;
        }

        $basePath = self::withoutTrailingSlash($basePath);

        if ($basePath === '') {
            return false;
        }

        foreach ($allowedPaths as $allowedPath) {
            if (is_string($allowedPath) && self::withoutTrailingSlash($allowedPath) === $basePath) {
                return true;
            }
        }

        return false;
    }

    private static function withoutTrailingSlash(string $path): string
    {
        return rtrim($path, '/');
    }
}
