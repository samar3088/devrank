<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * For signed-in users: tell the browser not to keep pages in its cache and
 * encrypt Inertia's page history, so pressing Back after logout cannot show
 * the previous user's data. Logout clears that history (AuthService::logout).
 */
class NoStoreForAuthenticated
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()) {
            Inertia::encryptHistory();
        }

        $response = $next($request);

        if ($request->user() || $request->routeIs('logout')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
