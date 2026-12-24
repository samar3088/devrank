<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\AuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class AuthController extends Controller
{
    public function __construct(
        private AuthService $authService
    ) {}

    /**
     * Show account page (login/register for guests, redirect for logged in)
     */
    public function showAccount()
    {
        if (Auth::check()) {
            return redirect('/dashboard');
        }

        return Inertia::render('Auth/Register', [
            'status' => session('status'),
        ]);
    }

    /**
     * Handle registration
     */
    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()],
            'role' => ['required', 'in:candidate,company'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'company_website' => ['nullable', 'url', 'max:255'],
            'industry' => ['nullable', 'string', 'max:255'],
            'primary_skill' => ['nullable', 'string', 'max:255'],
            'years_of_experience' => ['nullable', 'string'],
            // DPDP: informed consent + 18+ self-declaration is mandatory to register
            // (children's data, §9 — the platform is for adults).
            'consent' => ['accepted'],
        ], [
            'consent.accepted' => 'You must be 18+ and agree to the Privacy Policy and Terms to create an account.',
        ]);

        $user = $this->authService->register($validated);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/dashboard');
    }

    /**
     * Handle login
     */
    public function login(Request $request)
    {
        $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $result = $this->authService->login(
            $request->only('email', 'password'),
            $request->boolean('remember')
        );

        if (!$result['success']) {
            return back()->withErrors([
                'email' => $result['message'],
            ])->onlyInput('email');
        }

        $request->session()->regenerate();

        // Back to the page they were trying to open (e.g. an email-verify link).
        // Admins go straight to their own dashboard: /dashboard would only redirect them there.
        $isAdmin = $request->user()->hasRole(['super_admin', 'sub_admin']);

        return redirect()->intended($isAdmin ? '/admin/dashboard' : '/dashboard');
    }

    /**
     * Handle logout
     */
    public function logout()
    {
        $this->authService->logout();

        return redirect('/');
    }
}