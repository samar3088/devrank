<?php

namespace Tests\Support;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

/** Shared setup for feature tests: roles seeded, pages rendered without a build. */
trait MakesUsers
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('inertia.pages.paths', [resource_path('js/Pages')]);
        $this->seed(RolePermissionSeeder::class);
    }

    /** Switching user means a new browser: the old session must not carry over. */
    public function actingAs($user, $guard = null)
    {
        if (auth()->id() !== $user->getAuthIdentifier()) {
            $this->flushSession();
        }

        return parent::actingAs($user, $guard);
    }

    protected function user(string $role = 'candidate', array $attrs = []): User
    {
        $user = User::create([
            'name'     => 'QA Test '.$role,
            'email'    => 'qa-test-'.uniqid().'@example.test',
            'password' => 'not-used-in-tests',
        ]);
        $user->forceFill(['email_verified_at' => now(), 'is_active' => true, ...$attrs])->save();
        $user->assignRole($role);

        return $user->refresh();
    }
}
