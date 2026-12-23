<?php

namespace Tests\Feature\Jobs;

use App\Models\JobApplication;
use App\Models\JobListing;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\MakesUsers;
use Tests\TestCase;

/** An applicant left waiting: a notice after 14 days, the job closed after 21, reopened once everyone has an answer. */
class SilentJobsTest extends TestCase
{
    use MakesUsers;

    private function job(User $company, array $attrs = []): JobListing
    {
        return JobListing::create([
            'user_id' => $company->id, 'title' => 'QA Test job', 'slug' => 'qa-test-'.uniqid(), 'description' => str_repeat('QA Test. ', 8), 'job_type' => 'full-time',
            'work_mode' => 'remote', 'salary_min' => 500000, 'salary_max' => 900000, 'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addDays(30), ...$attrs,
        ]);
    }

    private function apply(JobListing $job, ?User $candidate = null): JobApplication
    {
        return JobApplication::create(['jobs_listing_id' => $job->id, 'user_id' => ($candidate ?? $this->user())->id, 'status' => 'applied']);
    }

    private function nightlyRun(): void
    {
        $this->assertSame(0, Artisan::call('jobs:close-silent'));
    }

    private function edit(JobListing $job, string $status)
    {
        return $this->actingAs($job->company)->put("/company/jobs/{$job->id}", ['status' => $status] + $job->only([
            'title', 'description', 'job_type', 'work_mode', 'salary_min', 'salary_max',
        ]));
    }

    public function test_the_company_is_told_once_after_fourteen_days_and_the_job_closes_after_twenty_one(): void
    {
        $this->travelTo('2026-12-01 00:05:00');
        $company = $this->user('company');
        $job = $this->job($company);
        $this->apply($job);
        $this->apply($job);
        $notices = fn () => UserNotification::where('user_id', $company->id)->orderBy('id')->pluck('type')->all();

        $this->travelTo('2026-12-14 00:05:00');
        $this->nightlyRun();
        $this->assertSame([], $notices());

        $this->travelTo('2026-12-15 00:05:00');
        $this->nightlyRun();
        $this->nightlyRun();
        $this->assertSame(['applicants_waiting'], $notices());
        $notice = UserNotification::first();
        $this->assertStringContainsString('2 applicants', $notice->body);
        $this->assertStringContainsString('by 21 Dec 2026', $notice->body);
        $this->assertStringNotContainsString('QA Test candidate', $notice->title.$notice->body);
        $this->assertSame("/company/jobs/{$job->id}/applicants", $notice->url);

        $this->travelTo('2026-12-21 00:05:00');
        $this->nightlyRun();
        $this->assertSame('active', $job->fresh()->status);

        $this->travelTo('2026-12-22 00:05:00');
        $this->nightlyRun();
        $this->nightlyRun();
        $this->assertSame('closed', $job->fresh()->status);
        $this->assertSame(['applicants_waiting', 'job_closed_silent'], $notices());
        $this->get("/jobs/{$job->slug}")->assertNotFound();
    }

    public function test_answered_withdrawn_and_deleted_applicants_do_not_close_a_job(): void
    {
        $company = $this->user('company');
        $jobs = [];
        foreach (['reviewing', 'withdrawn', 'gone'] as $case) {
            $jobs[] = $job = $this->job($company);
            $application = $this->apply($job, $candidate = $this->user());
            $case === 'gone' ? $candidate->delete() : $application->update(['status' => $case, 'responded_at' => $case === 'reviewing' ? now() : null]);
        }
        foreach ([15, 15] as $days) {
            $this->travel($days)->days();
            $this->nightlyRun();
        }
        $this->assertSame(['active'], JobListing::pluck('status')->unique()->all());
        $this->assertSame(0, UserNotification::count());
    }

    public function test_a_company_always_gets_its_notice_a_week_before_the_job_closes(): void
    {
        // Applicants already waiting when this rule starts, or after nights the job did not run.
        $job = $this->job($this->user('company'), ['expires_at' => now()->addDays(90)]);
        $paused = $this->job($job->company, ['status' => 'paused']);
        $this->apply($job);
        $this->apply($paused);
        $this->travel(40)->days();
        $this->nightlyRun();
        $this->assertSame('active', $job->fresh()->status);
        $this->travel(6)->days();
        $this->nightlyRun();
        $this->assertSame('active', $job->fresh()->status);
        $this->travel(1)->days();
        $this->nightlyRun();
        $this->assertSame(['closed', 'paused'], [$job->fresh()->status, $paused->fresh()->status]);

        // The paused job's notice said nothing about closing, so it gets one that does once it is active.
        $this->edit($paused, 'active')->assertSessionHasNoErrors();
        $this->travel(1)->days();
        $this->nightlyRun();
        $this->assertSame('active', $paused->fresh()->status);
        $this->assertStringContainsString('or the job closes', UserNotification::latest('id')->first()->body);
        $this->travel(7)->days();
        $this->nightlyRun();
        $this->assertSame('closed', $paused->fresh()->status);
    }

    public function test_a_date_given_to_a_company_does_not_move_when_the_admin_changes_the_days(): void
    {
        $this->travelTo('2026-12-01 00:05:00');
        $job = $this->job($this->user('company'));
        $this->apply($job);
        $this->travelTo('2026-12-15 00:05:00');
        $this->nightlyRun();
        Setting::create(['key' => 'silent_job_days', 'value' => 15]);
        $this->travelTo('2026-12-21 00:05:00');
        $this->nightlyRun();
        $this->assertSame('active', $job->fresh()->status);
        $this->travelTo('2026-12-22 00:05:00');
        $this->nightlyRun();
        $this->assertSame('closed', $job->fresh()->status);
    }

    public function test_every_notice_gives_the_first_date_the_job_can_close(): void
    {
        $this->travelTo('2026-12-01 00:05:00');
        $job = $this->job($this->user('company'));
        $this->apply($job);
        $this->travelTo('2026-12-04 00:05:00');
        $this->apply($job);
        $this->travelTo('2026-12-08 00:05:00');
        $this->apply($job);
        foreach (['2026-12-15 00:05:00', '2026-12-18 00:05:00', '2026-12-22 00:05:00'] as $night) {
            $this->travelTo($night);
            $this->nightlyRun();
        }
        $bodies = UserNotification::orderBy('id')->pluck('body');
        $this->assertStringContainsString('by 21 Dec 2026', $bodies[0]);
        $this->assertStringContainsString('by 21 Dec 2026', $bodies[1]);
        // Closed the same night the third applicant became overdue: no date is left to give.
        $this->assertStringContainsString('closed because', $bodies[2]);
        $this->assertStringNotContainsString('Answer by', $bodies[3]);
    }

    public function test_pausing_past_the_date_or_an_admin_does_not_get_around_the_rule(): void
    {
        $paused = $this->job($this->user('company'));
        $closed = $this->job($paused->company);
        $this->apply($paused);
        $this->apply($closed);
        $this->travel(14)->days();
        $this->nightlyRun();
        $this->edit($paused, 'paused')->assertSessionHasNoErrors();
        $this->travel(8)->days();
        $this->nightlyRun();
        $this->edit($paused, 'active')->assertSessionHasErrors('status');

        $this->actingAs($this->user('super_admin'))->post("/admin/jobs/{$closed->id}/status", ['status' => 'active'])->assertSessionHas('error');
        $this->assertSame(['paused', 'closed'], [$paused->fresh()->status, $closed->fresh()->status]);
    }

    public function test_an_answer_given_while_the_nightly_run_is_working_keeps_the_job_open(): void
    {
        $company = $this->user('company');
        $first = $this->job($company);
        $second = $this->job($company);
        $this->apply($first);
        $answered = $this->apply($second);
        $this->travel(14)->days();
        $this->nightlyRun();
        $this->travel(7)->days();
        // The first job's closing notice stands in for the time the run takes.
        UserNotification::created(fn () => $answered->update(['status' => 'reviewing', 'responded_at' => now()]));
        $this->nightlyRun();
        $this->assertSame(['closed', 'active'], [$first->fresh()->status, $second->fresh()->status]);
    }

    public function test_an_applicant_can_still_open_a_closed_job(): void
    {
        $job = $this->job($this->user('company'));
        $this->apply($job, $applicant = $this->user());
        $job->update(['status' => 'closed']);
        $this->get("/jobs/{$job->slug}")->assertNotFound();
        $this->actingAs($this->user())->get("/jobs/{$job->slug}")->assertNotFound();
        $this->actingAs($applicant)->get("/jobs/{$job->slug}")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('hasApplied', true)->where('job.status', 'closed'));
    }

    public function test_the_job_reopens_after_everyone_has_an_answer_with_its_lost_days(): void
    {
        $this->travelTo('2026-12-01 00:05:00');
        $job = $this->job($this->user('company'));
        $applications = [$this->apply($job), $this->apply($job)];
        foreach (['2026-12-15 00:05:00', '2026-12-22 00:05:00'] as $night) {
            $this->travelTo($night);
            $this->nightlyRun();
        }
        $this->travelTo('2027-01-01 00:05:00');

        $this->edit($job, 'active')->assertSessionHasErrors('status');
        $this->edit($job, 'paused')->assertSessionHasNoErrors();
        $this->edit($job, 'active')->assertSessionHasErrors('status');
        $this->put("/company/applications/{$applications[0]->id}/status", ['status' => 'reviewing'])->assertSessionHasNoErrors();
        $this->edit($job, 'active')->assertSessionHasErrors('status');
        $this->put("/company/applications/{$applications[1]->id}/status", ['status' => 'rejected', 'rejection_reason' => 'QA Test reason'])->assertSessionHasNoErrors();
        $this->edit($job, 'active')->assertSessionHasNoErrors();

        // It was closed for 10 of its 30 days, so it ends 10 days later than planned.
        $this->assertSame(['active', '2027-01-10'], [$job->fresh()->status, $job->fresh()->expires_at->toDateString()]);
        $this->get("/jobs/{$job->slug}")->assertOk();
        $this->nightlyRun();
        $this->assertSame('active', $job->fresh()->status);
    }

    public function test_a_company_can_close_and_reopen_its_own_job_while_someone_waits(): void
    {
        $job = $this->job($this->user('company'));
        $this->apply($job);
        $this->edit($job, 'closed')->assertSessionHasNoErrors();
        $this->edit($job, 'active')->assertSessionHasNoErrors();
        $this->assertSame('active', $job->fresh()->status);
    }

    public function test_the_admin_sets_the_days_and_the_applicants_page_says_so(): void
    {
        Setting::create(['key' => 'silent_job_days', 'value' => 16]);
        $job = $this->job($this->user('company'));
        $this->apply($job);
        $this->travel(14)->days();
        $this->nightlyRun();
        $this->travel(2)->days();
        $this->actingAs($job->company)->get("/company/jobs/{$job->id}/applicants")
            ->assertInertia(fn (Assert $p) => $p->where('closeDays', 16)->where('job.closed_for_silence_at', null));
        $this->nightlyRun();
        $this->assertSame('closed', $job->fresh()->status);
        $this->get("/company/jobs/{$job->id}/applicants")->assertInertia(fn (Assert $p) => $p->whereNot('job.closed_for_silence_at', null));
    }

    public function test_the_nightly_run_looks_jobs_up_together(): void
    {
        $queries = function (int $jobs) {
            // Jobs of the previous count must not close during this one.
            JobListing::query()->update(['status' => 'closed']);
            $company = $this->user('company');
            foreach (range(1, $jobs) as $_) {
                $this->apply($this->job($company));
            }
            $this->travel(15)->days();
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->nightlyRun();

            return collect(DB::getQueryLog())->filter(fn ($q) => str_starts_with($q['query'], 'select'))->count();
        };
        $this->assertSame($queries(2), $queries(20));
    }
}
