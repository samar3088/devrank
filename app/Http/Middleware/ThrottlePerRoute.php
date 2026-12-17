<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * `throttle:N,M` with one counter PER ROUTE.
 *
 * Laravel's default signature is only "user id" (signed in) or "domain|ip"
 * (guest), so every throttled route shared ONE bucket: a few login attempts
 * blocked register/forgot-password, and a signed-in user's forum posts used up
 * their job-apply allowance. Adding the route's method + URI keeps each limit
 * independent while still keying by user / IP.
 */
class ThrottlePerRoute extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        $route = $request->route();
        $scope = $route ? implode('|', $route->methods()).'|'.$route->uri() : '';

        return sha1(parent::resolveRequestSignature($request).'|'.$scope);
    }
}
