<?php

namespace Tests\Feature\Candidate;

use App\Models\JobListing;
use App\Models\User;
use App\Services\AccountService;
use App\Services\CredentialService;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class CandidateToolsTest extends TestCase
{
    use MakesUsers;

    private function job(array $attrs = []): JobListing
    {
        return JobListing::create([
            'user_id' => $this->user('company', ['company_name' => 'QA Test Ltd'])->id,
            'title' => 'QA Test job', 'slug' => 'qa-test-'.uniqid(), 'description' => 'QA Test description',
            'job_type' => 'full-time', 'work_mode' => 'remote', 'location' => 'Pune', 'status' => 'active',
            'published_at' => now(), 'expires_at' => now()->addMonth(), ...$attrs,
        ]);
    }

    // ── Rank percentage ──────────────────────────────────────────

    public function test_top_percent_counts_from_the_top(): void
    {
        $first = $this->user('candidate', ['total_rank_score' => 100]);
        foreach ([80, 60, 40] as $score) {
            $last = $this->user('candidate', ['total_rank_score' => $score]);
        }

        $this->actingAs($first)->get('/dashboard')
            ->assertInertia(fn (Assert $p) => $p->where('stats.rank_position', 1)->where('stats.rank_percentile', 25));
        $this->actingAs($last)->get('/dashboard')
            ->assertInertia(fn (Assert $p) => $p->where('stats.rank_position', 4)->where('stats.rank_percentile', 100));

        // The public certificate must agree with the dashboard.
        $this->assertSame(25, app(CredentialService::class)->verifyData($first)['percentile']);
    }

    // ── Profile editing ──────────────────────────────────────────

    public function test_a_candidate_can_edit_their_own_details(): void
    {
        $user = $this->user('candidate', ['total_rank_score' => 50]);

        $this->actingAs($user)->get('/candidate/profile')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Candidate/Profile')->where('profile.name', $user->name)->missing('profile.password'));

        $details = [
            'name' => 'QA Test New Name', 'phone' => '+91 90000 00000', 'headline' => 'Laravel developer', 'bio' => 'QA Test bio',
            'location' => 'Pune', 'website' => 'https://example.test', 'github_url' => 'https://github.com/qa-test',
            'linkedin_url' => 'https://linkedin.com/in/qa-test', 'experience_level' => 'mid', 'years_of_experience' => 4,
            'preferred_job_type' => 'full-time', 'preferred_location' => 'Remote', 'salary_expectation' => '12 LPA',
        ];
        // Fields that are not on the form must be ignored.
        $this->put('/candidate/profile', $details + ['total_rank_score' => 9999, 'email' => 'other@example.test', 'is_active' => false])
            ->assertSessionHasNoErrors()->assertRedirect();

        $fresh = $user->fresh();
        foreach ($details as $field => $value) {
            $this->assertEquals($value, $fresh->$field, $field);
        }
        $this->assertSame([50, $user->email, true], [$fresh->total_rank_score, $fresh->email, $fresh->is_active]);
    }

    public function test_profile_rejects_bad_values_and_other_roles(): void
    {
        $user = $this->user();
        $this->actingAs($user)->put('/candidate/profile', [
            'name' => '', 'website' => 'javascript:alert(1)', 'experience_level' => 'wizard', 'years_of_experience' => 99,
        ])->assertSessionHasErrors(['name', 'website', 'experience_level', 'years_of_experience']);

        $this->actingAs($this->user('company'))->get('/candidate/profile')->assertForbidden();
        $this->actingAs($this->user('company'))->put('/candidate/profile', ['name' => 'QA Test'])->assertForbidden();
    }

    // ── Saved jobs ───────────────────────────────────────────────

    public function test_a_candidate_can_save_and_remove_a_job(): void
    {
        $user = $this->user();
        $job  = $this->job();

        $this->actingAs($user)->post("/jobs/{$job->id}/save")->assertRedirect();
        $this->post("/jobs/{$job->id}/save")->assertRedirect(); // a double click saves once

        $this->get('/saved-jobs')->assertInertia(fn (Assert $p) => $p->component('Candidate/SavedJobs')
            ->has('jobs.data', 1)->where('jobs.data.0.title', 'QA Test job')->where('jobs.data.0.open', true));
        $this->get("/jobs/{$job->slug}")->assertInertia(fn (Assert $p) => $p->where('isSaved', true));
        $this->get('/jobs')->assertInertia(fn (Assert $p) => $p->where('savedJobIds', [$job->id]));

        // A closed job stays on the list, marked as closed.
        $job->update(['status' => 'closed']);
        $this->get('/saved-jobs')->assertInertia(fn (Assert $p) => $p->where('jobs.data.0.open', false));

        $this->delete("/jobs/{$job->id}/save")->assertRedirect();
        $this->get('/saved-jobs')->assertInertia(fn (Assert $p) => $p->has('jobs.data', 0));
    }

    public function test_saved_jobs_are_private_and_for_candidates_on_open_jobs(): void
    {
        $job = $this->job();
        $this->actingAs($this->user())->post("/jobs/{$job->id}/save");

        $this->actingAs($this->user())->get('/saved-jobs')->assertInertia(fn (Assert $p) => $p->has('jobs.data', 0));
        $this->actingAs($this->user('company'))->post("/jobs/{$job->id}/save")->assertForbidden();
        $this->actingAs($this->user())->post('/jobs/'.$this->job(['status' => 'draft'])->id.'/save')->assertNotFound();
    }

    public function test_saved_jobs_page_uses_the_same_number_of_queries_for_2_and_20_jobs(): void
    {
        $count = function (int $jobs) {
            $user = $this->user();
            foreach (range(1, $jobs) as $_) {
                $user->savedJobs()->attach($this->job()->id);
            }
            $this->actingAs($user)->get('/saved-jobs'); // warm the role cache
            \DB::flushQueryLog();
            \DB::enableQueryLog();
            $this->get('/saved-jobs')->assertOk();

            return count(\DB::getQueryLog());
        };

        $this->assertSame($count(2), $count(20));
    }

    public function test_saved_jobs_reach_the_data_export_and_are_erased(): void
    {
        $user = $this->user();
        $user->savedJobs()->attach($this->job()->id);

        $this->assertSame('QA Test job', app(AccountService::class)->exportData($user)['saved_jobs'][0]['title']);

        app(AccountService::class)->eraseAccount($user);
        $this->assertSame(0, \DB::table('saved_jobs')->count());
    }
}
