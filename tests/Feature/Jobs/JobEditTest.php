<?php

namespace Tests\Feature\Jobs;

use App\Models\JobListing;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class JobEditTest extends TestCase
{
    use MakesUsers;

    public function test_a_job_can_be_edited_with_everything_it_can_be_posted_with(): void
    {
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        $form = [
            'title' => 'QA Test job', 'description' => str_repeat('QA Test description. ', 4), 'job_type' => 'contract', 'work_mode' => 'remote',
            'salary_min' => 500, 'salary_max' => 800, 'salary_currency' => 'INR', 'salary_period' => 'hourly',
        ];
        $this->actingAs($company)->post('/company/jobs', $form)->assertSessionHasNoErrors();
        $job = JobListing::firstOrFail();

        // Hourly pay and no separate requirements: both are allowed when posting.
        $this->put("/company/jobs/{$job->id}", ['title' => 'QA Test edited', 'status' => 'active'] + $form)->assertSessionHasNoErrors();
        $this->assertSame(['QA Test edited', 'hourly'], [$job->fresh()->title, $job->fresh()->salary_period]);

        // And what posting refuses, editing refuses.
        $this->put("/company/jobs/{$job->id}", ['salary_max' => 100, 'status' => 'active'] + $form)->assertSessionHasErrors('salary_max');
        $this->assertSame(800, $job->fresh()->salary_max);
    }

    public function test_a_company_profile_lists_every_open_job(): void
    {
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        foreach (range(1, 7) as $n) {
            JobListing::create([
                'user_id' => $company->id, 'title' => "QA Test job $n", 'slug' => "qa-test-job-$n", 'description' => 'QA Test',
                'job_type' => 'full-time', 'work_mode' => 'remote', 'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addMonth(),
            ]);
        }
        $this->get("/company/{$company->id}")->assertInertia(fn (Assert $p) => $p->has('active_jobs', 7));
    }

    public function test_a_maximum_alone_is_allowed_and_a_currency_must_be_a_code(): void
    {
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        $form = [
            'title' => 'QA Test job', 'description' => str_repeat('QA Test description. ', 4), 'job_type' => 'contract', 'work_mode' => 'remote',
            'salary_min' => null, 'salary_max' => 1800000, 'salary_currency' => 'INR', 'salary_period' => 'yearly',
        ];
        $this->actingAs($company)->post('/company/jobs', $form)->assertSessionHasNoErrors();
        $job = JobListing::firstOrFail();
        $this->put("/company/jobs/{$job->id}", ['status' => 'active'] + $form)->assertSessionHasNoErrors();

        foreach (['US', '1$2'] as $bad) {
            $this->post('/company/jobs', ['salary_currency' => $bad] + $form)->assertSessionHasErrors('salary_currency');
            $this->put("/company/jobs/{$job->id}", ['status' => 'active', 'salary_currency' => $bad] + $form)->assertSessionHasErrors('salary_currency');
        }
    }
}
