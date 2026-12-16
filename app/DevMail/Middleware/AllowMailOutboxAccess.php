<?php

namespace App\DevMail\Middleware;

use App\MailGuard\MailGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may read the mail outbox (#189, G5): nobody on a machine that may send (the production site), anyone under
 * `local`, and elsewhere only a signed-in admin, by the same role check as the `admin` middleware. Everyone else
 * gets 404, so a public development server doesn't show that the page exists.
 */
class AllowMailOutboxAccess
{
    public function __construct(private MailGate $mailGate) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($this->mailGate->mayLeave(), 404);

        if ($this->mailGate->environment() !== 'local') {
            $user = $request->user();
            abort_if($user === null || ! $user->hasRole('Admin'), 404);
        }

        return $next($request);
    }
}
