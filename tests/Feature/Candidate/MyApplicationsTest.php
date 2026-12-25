<?php

namespace Tests\Feature\Candidate;

use App\Models\JobApplication;
use App\Models\JobListing;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\AccountService;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\MakesUsers;
use Tests\TestCase;

/** A candidate sees every job they applied to, where it stands, and why it ended. */
class MyApplicationsTest extends TestCase
{
    use MakesUsers;

    private const REASON = 'We need someone with more Laravel experience.';

    private function application(User $candidate, array $attrs = [], ?User $company = null): JobApplication
    {
        $company ??= $this->user('company', ['company_name' => 'QA Test Ltd']);
        $job = JobListing::create([
            'user_id' => $company->id, 'title' => 'QA Test job', 'slug' => 'qa-test-'.uniqid(), 'description' => str_repeat('QA Test. ', 8), 'job_type' => 'full-time',
            'work_mode' => 'remote', 'salary_min' => 500000, 'salary_max' => 900000, 'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addDays(30),
        ]);

        return JobApplication::create(['jobs_listing_id' => $job->id, 'user_id' => $candidate->id, 'status' => 'applied', ...$attrs]);
    }

    public function test_a_rejected_candidate_reads_the_reason_and_is_led_to_it(): void
    {
        $candidate = $this->user();
        $application = $this->application($candidate);
        $this->application($this->user()); // someone else's

        $this->actingAs($candidate)->get('/my-applications')->assertInertia(fn (Assert $p) => $p->component('Candidate/Applications')
            ->has('applications.data', 1)
            ->where('applications.data.0.title', 'QA Test job')->where('applications.data.0.company', 'QA Test Ltd')
            ->where('applications.data.0.status', 'applied')->where('applications.data.0.reason', null)->where('applications.data.0.answered_at', null));

        $this->actingAs($application->jobListing->company)
            ->put("/company/applications/{$application->id}/status", ['status' => 'rejected', 'rejection_reason' => self::REASON])->assertSessionHasNoErrors();

        $this->assertSame('/my-applications', UserNotification::where('user_id', $candidate->id)->where('type', 'application_status')->value('url'));
        $this->actingAs($candidate)->get('/my-applications')->assertInertia(fn (Assert $p) => $p
            ->where('applications.data.0.status', 'rejected')->where('applications.data.0.reason', self::REASON)
            ->whereNot('applications.data.0.answered_at', null));

        // The company changed its mind: the old reason no longer applies.
        $this->actingAs($application->jobListing->company)->put("/company/applications/{$application->id}/status", ['status' => 'interview']);
        $this->actingAs($candidate)->get('/my-applications')->assertInertia(fn (Assert $p) => $p
            ->where('applications.data.0.status', 'interview')->where('applications.data.0.reason', null));
    }

    public function test_a_deleted_job_stays_on_the_list_without_a_link(): void
    {
        $candidate = $this->user();
        $this->application($candidate, ['status' => 'rejected', 'rejection_reason' => self::REASON, 'responded_at' => now()])->jobListing->delete();

        $this->actingAs($candidate)->get('/my-applications')->assertInertia(fn (Assert $p) => $p
            ->where('applications.data.0.title', 'QA Test job')->where('applications.data.0.slug', null)->where('applications.data.0.reason', self::REASON));
    }

    public function test_a_candidate_can_withdraw_and_the_company_loses_the_personal_details(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local')->put('resumes/qa.pdf', 'QA');
        $candidate = $this->user();
        $application = $this->application($candidate, ['resume_path' => 'resumes/qa.pdf', 'cover_letter' => 'QA letter', 'shared_fields' => ['email']]);
        $company = $application->jobListing->company;
        $this->actingAs($this->user())->post("/my-applications/{$application->id}/withdraw")->assertForbidden();

        $this->actingAs($candidate)->get('/my-applications')->assertInertia(fn (Assert $p) => $p->where('applications.data.0.can_withdraw', true));
        $this->post("/my-applications/{$application->id}/withdraw")->assertSessionHas('success');

        $application->refresh();
        $this->assertSame(['withdrawn', null, null, null], [$application->status, $application->resume_path, $application->cover_letter, $application->shared_fields]);
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing('resumes/qa.pdf');
        $notice = UserNotification::where('user_id', $company->id)->where('type', 'application_withdrawn')->sole();
        $this->assertStringNotContainsString($candidate->name, $notice->title.$notice->body);
        $this->get('/my-applications')->assertInertia(fn (Assert $p) => $p->where('applications.data.0.can_withdraw', false));
        $this->actingAs($company)->get("/company/jobs/{$application->jobs_listing_id}/applicants")->assertDontSee($candidate->email)
            ->assertInertia(fn (Assert $p) => $p->where('awaitingCount', 0));
        // Someone who left without an answer does not count as answered.
        $this->get("/company/{$company->id}")->assertInertia(fn (Assert $p) => $p->where('response_rate', null));

        // Once is enough, and a decided application stays as it is.
        $this->actingAs($candidate)->post("/my-applications/{$application->id}/withdraw")->assertSessionHas('error');
        $this->assertSame(1, UserNotification::where('type', 'application_withdrawn')->count());
        foreach (['rejected', 'hired'] as $status) {
            $decided = $this->application($candidate, ['status' => $status, 'cover_letter' => 'QA letter']);
            $this->post("/my-applications/{$decided->id}/withdraw")->assertSessionHas('error');
            $this->assertSame([$status, 'QA letter'], [$decided->fresh()->status, $decided->fresh()->cover_letter]);
        }
    }

    public function test_the_unused_notes_column_is_gone(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('job_applications', 'company_notes'));
    }

    public function test_the_page_is_for_candidates_only(): void
    {
        $this->get('/my-applications')->assertRedirect('/account');
        $this->actingAs($this->user('company'))->get('/my-applications')->assertForbidden();
        $this->actingAs($this->user('super_admin'))->get('/my-applications')->assertForbidden();
    }

    public function test_the_page_uses_the_same_number_of_queries_for_2_and_15_applications(): void
    {
        $count = function (int $applications) {
            $candidate = $this->user();
            foreach (range(1, $applications) as $_) {
                $this->application($candidate);
            }
            $this->actingAs($candidate)->get('/my-applications'); // warm the role cache
            \DB::flushQueryLog();
            \DB::enableQueryLog();
            $this->get('/my-applications')->assertInertia(fn (Assert $p) => $p->has('applications.data', $applications));

            return count(\DB::getQueryLog());
        };

        $this->assertSame($count(2), $count(15));
    }

    public function test_the_reason_is_in_the_data_download_and_goes_with_the_account(): void
    {
        $candidate = $this->user();
        $application = $this->application($candidate, ['status' => 'rejected', 'rejection_reason' => self::REASON, 'responded_at' => now()]);

        $this->assertStringContainsString(self::REASON, $this->actingAs($candidate)->get('/account/data-export')->assertOk()->streamedContent());

        app(AccountService::class)->eraseAccount($candidate);
        $this->assertNull($application->fresh()->rejection_reason);
    }
}
