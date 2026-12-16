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
            $this->basePathResolver->resolve(),
            (string) $this->app->environment(),
            (array) config('mail_guard.production_base_paths', []),
        );
    }
}
