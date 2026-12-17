<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Module 1 (Auth and roles) — one test per finding A0–A11.
 * Each was proved to FAIL with its fix undone.
 */
class AuthFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('inertia.pages.paths', [resource_path('js/Pages')]);
        $this->seed(RolePermissionSeeder::class);
        RateLimiter::clear('');
    }

    private function user(string $role = 'candidate', array $attrs = []): User
    {
        $u = User::create(array_merge([
            'name' => 'zz-test-user',
            'email' => 'zz-test-'.uniqid().'@example.test',
            'password' => Hash::make('Zztest@123'),
            'is_active' => true,
        ], $attrs));
        $u->forceFill(['email_verified_at' => $attrs['email_verified_at'] ?? now()])->save();
        $u->assignRole($role);

        return $u->refresh(); // load DB defaults (scores etc.) like a real request would
    }

    // A2 — forgot-password must not reveal whether an email is registered.
    public function test_forgot_password_message_is_the_same_for_known_and_unknown_email(): void
    {
        Notification::fake();
        $known = $this->user();

        $unknownRes = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'nobody-zz@example.test']);
        $unknownRes->assertSessionHasNoErrors();
        $unknownMsg = session('status');

        $this->flushSession();
        $knownRes = $this->from('/forgot-password')->post('/forgot-password', ['email' => $known->email]);
        $knownRes->assertSessionHasNoErrors();

        $this->assertNotNull($unknownMsg);
        $this->assertSame($unknownMsg, session('status'));
    }

    // A3 — a password reset signs out sessions that are already open elsewhere.
    public function test_password_change_signs_out_other_open_sessions(): void
    {
        $u = $this->user();
        $this->post('/account/login', ['email' => $u->email, 'password' => 'Zztest@123'])->assertRedirect('/dashboard');
        $this->get('/account/settings')->assertOk();

        // The password is reset from another device.
        $u->forceFill(['password' => Hash::make('Newpass@123')])->save();
        \Illuminate\Support\Facades\Auth::forgetGuards(); // next request loads the user fresh, like a real request

        $this->get('/account/settings')->assertRedirect();
        $this->assertGuest();
    }

    // A4 — each throttled route has its own counter, so login attempts don't block register/reset.
    public function test_rate_limits_are_counted_per_route(): void
    {
        Notification::fake();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/account/login', ['email' => 'nobody-zz@example.test', 'password' => 'Wrong@123']);
        }
        $this->post('/account/login', ['email' => 'nobody-zz@example.test', 'password' => 'Wrong@123'])->assertStatus(429);

        $this->post('/forgot-password', ['email' => 'nobody-zz@example.test'])->assertStatus(302);
    }

    // A5 — reset links work for emails containing "+".
    public function test_reset_link_url_encodes_the_email(): void
    {
        $u = $this->user('candidate', ['email' => 'zz+tag@example.test']);
        $url = (new ResetPasswordNotification('tok123'))->toMail($u)->actionUrl;

        $this->assertStringContainsString('email=zz%2Btag%40example.test', $url);
    }

    // A6 — after a reset the user lands on the login page and sees the success message.
    public function test_reset_success_message_reaches_the_login_page(): void
    {
        $u = $this->user();
        $token = Password::createToken($u);

        $this->post('/reset-password', [
            'token' => $token, 'email' => $u->email,
            'password' => 'Newpass@123', 'password_confirmation' => 'Newpass@123',
        ])->assertRedirect('/account');

        $this->get('/account')->assertInertia(fn (Assert $p) => $p
            ->component('Auth/Register')
            ->where('status', 'Your password has been reset successfully.'));
    }

    // A6b — an expired verification link explains itself instead of a bare 403.
    public function test_expired_verification_link_returns_to_verify_page_with_message(): void
    {
        $u = $this->user('candidate', ['email_verified_at' => null]);
        $u->forceFill(['email_verified_at' => null])->save();
        $url = URL::temporarySignedRoute('verification.verify', now()->subMinute(), ['id' => $u->id, 'hash' => sha1($u->email)]);

        $this->actingAs($u)->get($url)->assertRedirect('/email/verify');
        $this->get('/email/verify')->assertInertia(fn (Assert $p) => $p->where('status', 'link-expired'));
    }

    // A6b — a successful verification shows its success message.
    public function test_successful_verification_flashes_success(): void
    {
        $u = $this->user('candidate', ['email_verified_at' => null]);
        $u->forceFill(['email_verified_at' => null])->save();
        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $u->id, 'hash' => sha1($u->email)]);

        $this->actingAs($u)->get($url)->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('flash.success', 'Email verified successfully!'));
    }

    // A7 — errors render the app's own Error page with the right status, not Laravel's white box.
    public function test_errors_render_the_themed_error_page(): void
    {
        $this->get('/no-such-page-zz')->assertStatus(404)
            ->assertInertia(fn (Assert $p) => $p->component('Error')->where('status', 404));

        $cand = $this->user();
        $this->actingAs($cand)->get('/admin/dashboard')->assertStatus(403)
            ->assertInertia(fn (Assert $p) => $p->component('Error')->where('status', 403));
    }

    // A8 — the shared user prop says whether the email is verified (the bell only polls when it is).
    public function test_shared_user_prop_exposes_verified_flag(): void
    {
        $u = $this->user('candidate', ['email_verified_at' => null]);
        $u->forceFill(['email_verified_at' => null])->save();

        $this->actingAs($u)->get('/email/verify')
            ->assertInertia(fn (Assert $p) => $p->where('auth.user.verified', false));
    }

    // A9 — after login the user returns to the page they were trying to open.
    public function test_login_redirects_to_the_intended_page(): void
    {
        $u = $this->user();
        $this->get('/notifications')->assertRedirect('/account');

        $this->post('/account/login', ['email' => $u->email, 'password' => 'Zztest@123'])
            ->assertRedirect('/notifications');
    }

    // A1 — logout clears the browser's page history; signed-in pages are encrypted and not cached.
    public function test_logout_clears_history_and_signed_in_pages_are_not_cached(): void
    {
        $u = $this->user();
        $this->actingAs($u);

        $res = $this->get('/account/settings');
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $this->assertTrue($res->viewData('page')['encryptHistory']);

        $this->post('/logout')->assertRedirect('/');
        $this->assertTrue($this->get('/')->viewData('page')['clearHistory']);
    }

    // Review fix — the reset form gives the same answer for an unknown email as for a bad token.
    public function test_reset_form_does_not_reveal_registered_emails(): void
    {
        $known = $this->user();
        $this->from('/reset-password/x')->post('/reset-password', ['token' => 'bad', 'email' => 'nobody-zz@example.test', 'password' => 'Newpass@123', 'password_confirmation' => 'Newpass@123']);
        $unknown = session('errors')->first('email');
        $this->flushSession();
        $this->from('/reset-password/x')->post('/reset-password', ['token' => 'bad', 'email' => $known->email, 'password' => 'Newpass@123', 'password_confirmation' => 'Newpass@123']);

        $this->assertSame($unknown, session('errors')->first('email'));
    }

    // Review fix — an expired form (419) goes back with a message via 303; JSON callers still get 419.
    public function test_expired_form_goes_back_with_a_message_but_json_gets_419(): void
    {
        $this->app['router']->post('/_zz-test-419', fn () => abort(419));

        $this->from('/account')->post('/_zz-test-419')->assertStatus(303)->assertRedirect('/account')
            ->assertSessionHas('error', 'The page expired. Please try again.');
        $this->postJson('/_zz-test-419')->assertStatus(419);
    }

    // A11 — a fresh install has the cache tables that .env.example's CACHE_STORE=database needs.
    public function test_cache_tables_exist_after_migrating(): void
    {
        $this->assertTrue(Schema::hasTable('cache'));
        $this->assertTrue(Schema::hasTable('cache_locks'));
    }
}
