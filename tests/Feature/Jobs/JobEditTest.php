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

    public function test_a_job_needs_both_salary_amounts_and_a_real_currency(): void
    {
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        $form = [
            'title' => 'QA Test job', 'description' => str_repeat('QA Test description. ', 4), 'job_type' => 'internship', 'work_mode' => 'remote',
            'salary_min' => 1200000, 'salary_max' => 1800000, 'salary_currency' => 'INR', 'salary_period' => 'yearly',
        ];
        $this->actingAs($company)->post('/company/jobs', $form)->assertSessionHasNoErrors();
        // An older job, posted when the salary could be left out.
        $job = JobListing::firstOrFail();
        $job->update(['salary_min' => null, 'salary_max' => null]);

        $refused = [
            ['salary_min', null], ['salary_max', null], ['salary_min', 0], ['salary_max', 0], ['salary_min', 'negotiable'],
            ['salary_max', 99999999999], ['salary_max', 5], ['salary_currency', 'US'], ['salary_currency', '1$2'],
        ];
        foreach ($refused as [$field, $value]) {
            $this->post('/company/jobs', [$field => $value] + $form)->assertSessionHasErrors($field);
            $this->put("/company/jobs/{$job->id}", ['status' => 'active', $field => $value] + $form)->assertSessionHasErrors($field);
        }
        $this->post('/company/jobs', ['status' => 'paused', 'salary_min' => null, 'salary_max' => null] + $form)->assertSessionHasErrors(['salary_min', 'salary_max']);
        $this->assertSame(1, JobListing::count());

        // Taking the older job off the board never needs a salary.
        foreach (['paused', 'closed'] as $status) {
            $this->put("/company/jobs/{$job->id}", ['status' => $status, 'salary_min' => null, 'salary_max' => null] + $form)->assertSessionHasNoErrors();
            $this->assertSame($status, $job->fresh()->status);
        }
        $this->actingAs($this->user('super_admin'))->post("/admin/jobs/{$job->id}/status", ['status' => 'active'])->assertSessionHas('error');
        $this->assertSame('closed', $job->fresh()->status);
        $this->actingAs($company);

        $this->put("/company/jobs/{$job->id}", ['status' => 'active'] + $form)->assertSessionHasNoErrors();
        $this->assertSame([1200000, 1800000], [$job->fresh()->salary_min, $job->fresh()->salary_max]);
    }
}
