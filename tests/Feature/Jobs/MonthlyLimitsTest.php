<?php

namespace Tests\Feature\Jobs;

use App\Models\User;
use Tests\Support\MakesUsers;
use Tests\TestCase;

/** Applications and job posts used are counted per calendar month. */
class MonthlyLimitsTest extends TestCase
{
    use MakesUsers;

    private function used(User $user, int $count, $since): User
    {
        $user->forceFill(['monthly_job_applications' => $count, 'monthly_job_posts' => $count, 'limits_reset_at' => $since])->save();

        return $user;
    }

    private function postJob(User $company)
    {
        return $this->actingAs($company)->post('/company/jobs', [
            'title' => 'QA Test job', 'description' => str_repeat('QA Test. ', 8), 'job_type' => 'full-time',
            'work_mode' => 'remote', 'salary_min' => 500000, 'salary_max' => 900000,
        ]);
    }

    public function test_the_limits_start_again_each_month(): void
    {
        $this->travelTo('2026-12-31 23:50:00');
        $company = $this->used($this->user('company'), 4, '2026-12-01');
        $candidate = $this->used($this->user(), 5, '2026-12-01');

        $this->postJob($company)->assertSessionHasNoErrors();
        $this->postJob($company)->assertSessionHasErrors('limit');
        $job = $company->jobListings()->firstOrFail();
        $this->actingAs($candidate)->post("/jobs/{$job->id}/apply")->assertSessionHasErrors('apply');

        $this->travelTo('2027-01-01 00:05:00');
        $this->actingAs($candidate->fresh())->post("/jobs/{$job->id}/apply")->assertSessionHasNoErrors();
        $this->postJob($company->fresh())->assertSessionHasNoErrors();
        $this->assertSame(1, $candidate->fresh()->monthly_job_applications);

        // Only once a month: a later visit keeps the count.
        $this->travelTo('2027-01-20 10:00:00');
        $this->actingAs($candidate->fresh())->get('/account/settings')->assertOk();
        $this->assertSame(1, $candidate->fresh()->monthly_job_applications);
        $this->assertSame(1, $company->fresh()->monthly_job_posts);
    }

    public function test_an_account_that_was_never_reset_starts_from_zero(): void
    {
        $candidate = $this->used($this->user(), 5, null);

        $this->actingAs($candidate)->get('/account/settings')->assertOk();

        $this->assertSame(0, $candidate->fresh()->monthly_job_applications);
        $this->assertNotNull($candidate->fresh()->limits_reset_at);
    }
}
