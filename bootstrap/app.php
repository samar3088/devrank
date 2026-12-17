<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [
            \App\Http\Middleware\SecurityHeaders::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \App\Http\Middleware\EnsureUserIsActive::class,
            // Signs a user out everywhere once their password changes (reset on
            // another device): the session stores a hash of the password.
            \Illuminate\Session\Middleware\AuthenticateSession::class,
            // Signed-in pages must not be served from the browser cache after logout.
            \App\Http\Middleware\NoStoreForAuthenticated::class,
            \App\Http\Middleware\ResetMonthlyLimits::class,
        ]);

        // Redirect guests to /register instead of /login
        $middleware->redirectGuestsTo('/account');

        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            // One rate-limit counter per route (see ThrottlePerRoute).
            'throttle' => \App\Http\Middleware\ThrottlePerRoute::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // An expired or tampered email-verification link: send the user back to
        // the verify page with an explanation and a resend button, not a bare 403.
        $exceptions->render(function (\Illuminate\Routing\Exceptions\InvalidSignatureException $e, \Illuminate\Http\Request $request) {
            if ($request->routeIs('verification.verify')) {
                return redirect('/email/verify')->with('status', 'link-expired');
            }
        });

        // Show errors on the app's own Error page (dark theme, way back) instead
        // of Laravel's plain white page. 500s keep the debug page while
        // APP_DEBUG is on; 419 (expired form) sends the user back to retry.
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response, \Throwable $e, \Illuminate\Http\Request $request) {
            $status = $response->getStatusCode();

            if ($status === 419 && ! $request->expectsJson()) {
                // 303 so Inertia re-requests the page with GET (never repeats a PUT/DELETE).
                return back(303)->with('error', 'The page expired. Please try again.');
            }

            if (in_array($status, [403, 404, 429, 500, 503], true)
                && ! ($status >= 500 && config('app.debug'))
                && ! $request->expectsJson()) {
                return \Inertia\Inertia::render('Error', ['status' => $status])
                    ->toResponse($request)
                    ->setStatusCode($status);
            }

            return $response;
        });
    })->create();