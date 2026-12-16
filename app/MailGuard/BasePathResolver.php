<?php

namespace App\MailGuard;

/**
 * Gives the folder this app really runs from, symlinks resolved, for the mail gate (#189, G1). Bound in the
 * container so tests can stand in another folder.
 */
class BasePathResolver
{
    public function resolve(): string
    {
        return self::realPathOf(base_path());
    }

    /**
     * The path with symlinks resolved and no trailing slash; a path that doesn't exist comes back as given.
     */
    public static function realPathOf(string $path): string
    {
        $resolved = realpath($path);

        return rtrim($resolved === false ? $path : $resolved, '/');
    }
}
