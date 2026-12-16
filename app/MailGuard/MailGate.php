<?php

namespace App\MailGuard;

use Illuminate\Contracts\Foundation\Application;

/**
 * Asks G1 (#189) for this machine: the real base path, the app environment and the committed production folders.
 */
class MailGate
{
    public function __construct(
        private BasePathResolver $basePathResolver,
        private Application $app,
    ) {}

    public function mayLeave(): bool
    {
        return MailSendingDecision::mayLeave(
            $this->basePath(),
            $this->environment(),
            (array) config('mail_guard.production_base_paths', []),
        );
    }

    /**
     * The real folder this app runs from, symlinks resolved.
     */
    public function basePath(): string
    {
        return $this->basePathResolver->resolve();
    }

    public function environment(): string
    {
        return (string) $this->app->environment();
    }
}
