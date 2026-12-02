<?php

namespace App\Sync\Middleware;

use App\Models\User;
use App\Sync\SignedInUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Repeats the signed-in user's capabilities on every authenticated sync answer, refusals included,
 * as `X-Capabilities: <JSON>`, so a client's copy stays fresh on the calls it already makes (#138).
 */
class AddCapabilitiesHeader
{
    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $user = $request->user();
        if ($user instanceof User) {
            $response->headers->set('X-Capabilities', (new SignedInUser($user))->capabilitiesJson());
        }

        return $response;
    }
}
