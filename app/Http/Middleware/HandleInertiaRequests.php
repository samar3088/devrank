<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),

            'auth' => [
                'user' => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                    'verified' => $request->user()->hasVerifiedEmail(),
                    'avatar' => $request->user()->avatar,
                    'company_name' => $request->user()->company_name,
                    'roles' => $request->user()->getRoleNames(),
                    'permissions' => $request->user()->getAllPermissions()->pluck('name'),
                    'monthly_job_posts' => $request->user()->monthly_job_posts,
                    'monthly_outreach_sent' => $request->user()->monthly_outreach_sent,
                    'monthly_job_applications' => $request->user()->monthly_job_applications,
                ] : null,
            ],

            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],

            // Feature flags exposed to the frontend
            'aiEnabled' => (bool) config('devrank.ai.enabled', false),
            'githubEnabled' => (bool) config('devrank.github.enabled', false),
            'judge0Enabled' => (bool) config('devrank.judge0.enabled', false),
        ];
    }
}