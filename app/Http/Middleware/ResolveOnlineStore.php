<?php

namespace App\Http\Middleware;

use App\Models\OnlineStore;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Identifies which company's shop a public request is for.
 *
 * The website sends the shop's slug or custom domain in the X-Store header.
 */
class ResolveOnlineStore
{
    public const ATTRIBUTE = 'online_store';

    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->header('X-Store', '');
        $store = $key === '' ? null : OnlineStore::findLive($key);

        abort_if($store === null, 404, 'Shop not found.');

        $request->attributes->set(self::ATTRIBUTE, $store);

        return $next($request);
    }
}
