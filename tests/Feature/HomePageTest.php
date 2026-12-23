<?php

namespace Tests\Feature;

use App\Models\JobListing;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class HomePageTest extends TestCase
{
    use MakesUsers;

    public function test_the_home_page_shows_real_figures_and_hides_anonymous_names(): void
    {
        $this->get('/')->assertOk()->assertInertia(fn (Assert $p) => $p->where('stats', ['developers' => 0, 'hiring' => 0])->where('top', []));

        foreach (range(1, 6) as $n) {
            $this->user('candidate', ['name' => "QA Dev $n", 'total_rank_score' => $n * 10, 'location' => 'Pune']);
        }
        $hidden = $this->user('candidate', ['name' => 'QA Secret', 'total_rank_score' => 500, 'location' => 'Pune', 'anonymous' => true]);
        $this->user('candidate'); // no points yet, so not ranked
        $company = $this->user('company');
        foreach (['active', 'active', 'closed'] as $status) {
            $this->job($company->id, ['status' => $status]);
        }
        $this->job($this->user('company')->id, ['expires_at' => now()->subDay()]);

        $this->get('/')->assertInertia(fn (Assert $p) => $p->component('Home')
            ->where('stats', ['developers' => 7, 'hiring' => 1])
            ->has('top', 5)
            ->where('top.0', fn ($row) => $row['score'] === 500 && ! str_contains($row['name'], 'Secret') && $row['location'] === null)
            ->where('top.1.name', 'QA Dev 6'))
            ->assertDontSee('QA Secret')->assertDontSee($hidden->email);

        // Always the first five, whatever the address says.
        $this->get('/?page=2')->assertInertia(fn (Assert $p) => $p->has('top', 5)->where('top.0.score', 500));
    }

    private function job(int $userId, array $attrs): void
    {
        JobListing::create([
            'user_id' => $userId, 'title' => 'QA Test job', 'slug' => 'qa-test-'.uniqid(), 'description' => 'QA Test', 'job_type' => 'full-time',
            'work_mode' => 'remote', 'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addMonth(), ...$attrs,
        ]);
    }
}
