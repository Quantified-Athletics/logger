<?php

namespace App\Sync\Middleware;

use App\Models\User;
use App\Sync\SignedInUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The only place that decides who may read or write a gym's Prism programs (#150). Given the level a
 * route needs (`viewer` or `editor`), it lets through a user whose Prism level reaches it (an editor
 * passes a viewer route) on their own gym; an Admin may open any gym. Anyone else gets
 * `403 {"status":"forbidden"}` before the controller runs, so a refusal writes nothing.
 *
 * The level and gym come from `SignedInUser::capabilities()`, so a client is never told something the
 * server then refuses.
 */
class EnsurePrismAccess
{
    private const LEVELS = ['viewer' => 1, 'editor' => 2];

    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, string $level): Response
    {
        if (! array_key_exists($level, self::LEVELS)) {
            throw new \InvalidArgumentException("Unknown Prism access level: {$level}");
        }

        $user = $request->user();
        if (! $user instanceof User || ! $this->allows(new SignedInUser($user), $level, (string) $request->route('gym'))) {
            return response()->json(['status' => 'forbidden'], 403);
        }

        return $next($request);
    }

    private function allows(SignedInUser $signedIn, string $level, string $gymId): bool
    {
        $capabilities = $signedIn->capabilities();
        $held = $capabilities['prism'];

        if ($held === null || self::LEVELS[$held] < self::LEVELS[$level]) {
            return false;
        }

        return $capabilities['admin'] || ($capabilities['gym'] !== null && $capabilities['gym'] === $gymId);
    }
}
