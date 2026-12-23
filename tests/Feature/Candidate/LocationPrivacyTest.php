<?php

namespace Tests\Feature\Candidate;

use App\Models\InterestRequest;
use App\Models\JobListing;
use App\Models\User;
use App\Services\AccountService;
use App\Services\CredentialService;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class LocationPrivacyTest extends TestCase
{
    use MakesUsers;

    /** Every page that lists or shows a candidate, with the badge page. */
    private function pages(User $candidate): array
    {
        return ['/', '/leaderboard', "/candidate/{$candidate->id}", '/verify/'.app(CredentialService::class)->ensureToken($candidate)->token];
    }

    private function company(): User
    {
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        JobListing::create([
            'user_id' => $company->id, 'title' => 'QA Test job', 'slug' => 'qa-test-'.uniqid(), 'description' => 'QA Test description',
            'job_type' => 'full-time', 'work_mode' => 'remote', 'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addMonth(),
        ]);

        return $company;
    }

    public function test_a_location_is_hidden_until_the_candidate_shows_it(): void
    {
        $candidate = $this->user('candidate', ['name' => 'QA Test Person', 'location' => 'QA Secret Town', 'total_rank_score' => 100, 'open_to_work' => true]);
        $stranger = $this->company();
        $accepted = $this->company();
        InterestRequest::create(['company_id' => $accepted->id, 'candidate_id' => $candidate->id, 'message' => 'QA', 'status' => 'accepted']);
        $pages = $this->pages($candidate);

        foreach ($pages as $page) {
            $this->get($page)->assertOk()->assertSee('QA Test Person')->assertDontSee('QA Secret Town');
        }
        foreach ([...$pages, '/company/talent'] as $page) {
            $this->actingAs($stranger)->get($page)->assertOk()->assertSee('QA Test Person')->assertDontSee('QA Secret Town');
            $this->actingAs($accepted)->get($page)->assertOk()->assertSee('QA Secret Town');
        }
        foreach ($pages as $page) {
            $this->actingAs($candidate)->get($page)->assertSee('QA Secret Town');
            $this->actingAs($this->user('super_admin'))->get($page)->assertSee('QA Secret Town');
        }

        $this->actingAs($candidate)->put('/candidate/profile', ['name' => 'QA Test Person', 'location' => 'QA Secret Town', 'show_location' => true])->assertSessionHasNoErrors();
        foreach ([...$pages, '/company/talent'] as $page) {
            $this->actingAs($stranger)->get($page)->assertSee('QA Secret Town');
        }
        auth()->logout();
        foreach ($pages as $page) {
            $this->get($page)->assertSee('QA Secret Town');
        }
    }

    public function test_anonymous_mode_hides_the_location_whatever_the_switch_says(): void
    {
        $candidate = $this->user('candidate', ['location' => 'QA Secret Town', 'total_rank_score' => 100, 'anonymous' => true, 'show_location' => true]);

        foreach ($this->pages($candidate) as $page) {
            $this->get($page)->assertOk()->assertDontSee('QA Secret Town');
        }
    }

    public function test_the_badge_page_masks_an_anonymous_candidate(): void
    {
        $candidate = $this->user('candidate', ['name' => 'QA Hidden Person', 'avatar' => '/qa-photo.jpg', 'location' => 'QA Secret Town', 'total_rank_score' => 100, 'anonymous' => true]);
        $page = $this->pages($candidate)[3];

        $this->get($page)->assertOk()->assertDontSee('QA Hidden Person')->assertDontSee('qa-photo.jpg')->assertDontSee('QA Secret Town')
            ->assertInertia(fn (Assert $p) => $p->where('credential.score', 100)->where('credential.token_owner.name', fn ($name) => str_starts_with($name, 'Candidate #')));
        $this->actingAs($candidate)->get($page)->assertSee('QA Hidden Person');
    }

    public function test_the_switch_is_in_the_form_the_export_and_erasure(): void
    {
        $candidate = $this->user('candidate', ['show_location' => true]);

        $this->actingAs($candidate)->get('/candidate/profile')->assertInertia(fn (Assert $p) => $p->where('profile.show_location', true));
        $this->assertStringContainsString('"show_location":true', $this->get('/account/data-export')->assertOk()->streamedContent());

        app(AccountService::class)->eraseAccount($candidate);
        $this->assertFalse(User::withTrashed()->find($candidate->id)->show_location);
    }
}
