<?php

namespace App\Http\Middleware;

use App\Models\PlatformAdmin;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sanctum accepts a token from any account type, so each API checks it got the one it serves:
 * "staff" for the inventory app, "platform" for the admin panel.
 */
class EnsureAccountType
{
    public function handle(Request $request, Closure $next, string $type): Response
    {
        $expected = match ($type) {
            'staff' => User::class,
            'platform' => PlatformAdmin::class,
        };

        abort_unless($request->user() instanceof $expected, 401, 'Unauthenticated.');

        return $next($request);
    }
}
