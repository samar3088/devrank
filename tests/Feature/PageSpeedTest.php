<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Hash;
use Tests\Support\MakesUsers;
use Tests\TestCase;

/** Things that cost a visitor an extra trip to the server. */
class PageSpeedTest extends TestCase
{
    use MakesUsers;

    public function test_the_first_page_names_its_own_script_so_the_browser_need_not_wait_for_the_app(): void
    {
        $manifest = json_decode(@file_get_contents(public_path('build/manifest.json')) ?: '[]', true);
        if (! $manifest) {
            $this->markTestSkipped('Run npm run build first.');
        }
        $this->withVite();

        $this->get('/account')->assertOk()
            // Root-relative, as the app itself asks for it: another spelling would be fetched twice.
            ->assertSee('src="/build/'.$manifest['resources/js/Pages/Auth/Register.jsx']['file'].'"', false);
        $this->get('/no-such-page')->assertNotFound();
    }

    public function test_an_admin_goes_straight_to_the_admin_dashboard_after_signing_in(): void
    {
        foreach (['super_admin' => '/admin/dashboard', 'sub_admin' => '/admin/dashboard', 'candidate' => '/dashboard', 'company' => '/dashboard'] as $role => $home) {
            $user = $this->user($role, ['password' => Hash::make('Zztest@123')]);
            $this->post('/account/login', ['email' => $user->email, 'password' => 'Zztest@123'])->assertRedirect($home);
            $this->assertAuthenticatedAs($user);
            auth()->logout();
            $this->flushSession();
        }
    }
}
