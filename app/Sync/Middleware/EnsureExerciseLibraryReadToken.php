<?php

namespace App\Sync\Middleware;

use App\ExerciseLibrary\ExerciseLibraryPullService;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets through a full-access (`*`) token or the library read token, and refuses every other narrow
 * token (such as the publications read token).
 *
 * Implements AuthenticatesRequests so the middleware priority list runs it with `auth:sanctum`,
 * before route-model binding: a refused token gets 403, never a 404 that reveals a row.
 */
class EnsureExerciseLibraryReadToken implements AuthenticatesRequests
{
    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->tokenCan(ExerciseLibraryPullService::READ_ABILITY)) {
            abort(403, 'This route needs a full-access token or the library read token.');
        }

        return $next($request);
    }
}
