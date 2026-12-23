<?php

namespace Tests\Feature\Jobs;

use App\Models\JobApplication;
use App\Models\JobListing;
use App\Services\ScoreService;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class ReplyConductTest extends TestCase
{
    use MakesUsers;

    public function test_deleting_a_job_hides_no_applicants_and_waits_for_their_answers(): void
    {
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        $jobs = [];
        foreach (['answered' => 'reviewing', 'silent' => 'applied'] as $name => $status) {
            $jobs[$name] = JobListing::create([
                'user_id' => $company->id, 'title' => "QA Test {$name}", 'slug' => "qa-test-{$name}", 'description' => 'QA Test', 'job_type' => 'full-time',
                'work_mode' => 'remote', 'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addMonth(),
            ]);
            $application = new JobApplication(['jobs_listing_id' => $jobs[$name]->id, 'user_id' => $this->user('candidate')->id, 'status' => $status]);
            $application->forceFill(['created_at' => now()->subDays(20), 'responded_at' => $status === 'applied' ? null : now()])->save();
        }
        $conduct = fn () => [app(ScoreService::class)->updateTrustScoreForUser($company), $this->get("/company/{$company->id}")->viewData('page')['props']['response_rate']];
        $this->assertSame([50, 50], $conduct());

        // Someone still waits here, and nobody could answer them on a deleted job.
        $this->actingAs($company)->delete("/company/jobs/{$jobs['silent']->id}")->assertSessionHas('error');
        $this->assertNotSoftDeleted($jobs['silent']);

        $this->delete("/company/jobs/{$jobs['answered']->id}")->assertRedirect('/company/jobs')->assertSessionMissing('error');
        $this->assertSoftDeleted($jobs['answered']);
        $this->assertSame([50, 50], $conduct());
        $old = $jobs['answered']->applications()->first();
        $this->put("/company/applications/{$old->id}/status", ['status' => 'shortlisted'])->assertSessionHasNoErrors()->assertRedirect();

        // Once answered it can go, and a company without jobs keeps its record.
        $waiting = $jobs['silent']->applications()->first();
        $this->put("/company/applications/{$waiting->id}/status", ['status' => 'reviewing'])->assertSessionHasNoErrors();
        $this->delete("/company/jobs/{$jobs['silent']->id}")->assertSessionMissing('error');
        $this->assertSame([100, 100], $conduct());
        $this->get("/company/{$company->id}")->assertInertia(fn (Assert $p) => $p->where('jobs_count', 0)->has('active_jobs', 0));

        // Nobody can answer someone who closed their account, or who waited on a job deleted before deleting was refused.
        foreach (['gone', 'deleted'] as $case) {
            $job = JobListing::create([
                'user_id' => $company->id, 'title' => "QA Test {$case}", 'slug' => "qa-test-{$case}", 'description' => 'QA Test', 'job_type' => 'full-time',
                'work_mode' => 'remote', 'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addMonth(),
            ]);
            $application = new JobApplication(['jobs_listing_id' => $job->id, 'user_id' => ($candidate = $this->user())->id, 'status' => 'applied']);
            $application->forceFill(['created_at' => now()->subDays(20)])->save();
            $case === 'gone' ? $candidate->delete() : $job->delete();
            $this->assertSame([100, 100], $conduct(), $case);
        }
    }

    public function test_reply_time_is_the_middle_value_once_three_applicants_were_answered(): void
    {
        $this->freezeSecond();
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        $jobs = collect(['open', 'deleted'])->map(fn ($name) => JobListing::create([
            'user_id' => $company->id, 'title' => "QA Test {$name}", 'slug' => "qa-test-{$name}", 'description' => 'QA Test', 'job_type' => 'full-time',
            'work_mode' => 'remote', 'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addMonth(),
        ]));
        $answer = fn (JobListing $job, ?float $days) => (new JobApplication(['jobs_listing_id' => $job->id, 'user_id' => $this->user()->id, 'status' => $days === null ? 'applied' : 'reviewing']))
            ->forceFill(['created_at' => now()->subDays(30), 'responded_at' => $days === null ? null : now()->subDays(30)->addMinutes((int) ($days * 1440))])->save();
        $shown = function () use ($company) {
            $days = [];
            foreach (["/company/{$company->id}", '/jobs/qa-test-open'] as $page) {
                $days[] = $this->get($page)->assertOk()->viewData('page')['props']['reply_days'];
            }
            $this->assertSame($days[0], $days[1]);

            return $days[0];
        };

        $answer($jobs[0], 1);
        $answer($jobs[0], 20);
        $this->assertNull($shown());

        // Middle of 1, 2.5 and 20 days, rounded up. A deleted job still counts.
        $answer($jobs[1], 2.5);
        $jobs[1]->delete();
        $this->assertSame(3, $shown());

        $answer($jobs[0], 0.1);
        $answer($jobs[0], 0.2);
        $this->assertSame(1, $shown());

        // People left waiting past the reply limit count as the slow answers they are.
        foreach (range(1, 6) as $_) {
            $answer($jobs[0], null);
        }
        $this->assertSame(30, $shown());
    }
}
