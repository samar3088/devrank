<?php

namespace Tests\Feature\Jobs;

use App\Models\HireOutcome;
use App\Models\JobApplication;
use App\Models\JobListing;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\HireService;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\MakesUsers;
use Tests\TestCase;

/** Recording a hire, confirming it, and what the salary page may show of it. */
class HireOutcomeTest extends TestCase
{
    use MakesUsers;

    private ?User $company = null;

    private function application(?User $candidate = null, string $status = 'applied'): JobApplication
    {
        $this->company ??= $this->user('company', ['company_name' => 'QA Test Ltd']);
        $job = JobListing::create([
            'user_id' => $this->company->id, 'title' => 'QA Test job', 'slug' => 'qa-test-'.uniqid(), 'description' => 'QA Test', 'job_type' => 'full-time',
            'work_mode' => 'remote', 'experience_level' => 'mid', 'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addMonth(),
        ]);

        return JobApplication::create(['jobs_listing_id' => $job->id, 'user_id' => ($candidate ?? $this->user())->id, 'status' => $status]);
    }

    private function sharedOffer(int $salary, ?User $candidate = null): void
    {
        $hires = app(HireService::class);
        $hires->confirm($hires->recordHire($this->application($candidate), ['offered_salary' => $salary]), true);
    }

    public function test_salaries_show_from_five_people_rounded_and_the_range_from_ten(): void
    {
        $page = fn () => $this->get('/salaries')->assertOk()->viewData('page')['props']['data'];
        foreach ([1234567, 1850000, 3111111, 2000000] as $salary) {
            $this->sharedOffer($salary);
        }
        // A second offer of the same person does not make a fifth person.
        $this->sharedOffer(2100000, HireOutcome::first()->candidate);
        $this->assertFalse($page()['available']);

        $this->sharedOffer(1912345);
        $data = $page();
        $this->assertTrue($data['available']);
        $this->assertSame(5, $data['shared_count']);
        foreach ([$data['overall'], $data['by_level'][0], $data['by_role'][0]] as $group) {
            $this->assertSame([5, 2000000, null, null], [$group['count'], $group['median'], $group['p25'], $group['p75']]);
        }

        foreach ([1512345, 2212345, 2412345, 2612345] as $salary) {
            $this->sharedOffer($salary);
        }
        $this->assertNull($page()['overall']['p25']);
        $this->sharedOffer(2812345);
        $overall = $page()['overall'];
        $this->assertSame(10, $overall['count']);
        foreach (['median', 'p25', 'p75'] as $figure) {
            $this->assertSame(0, $overall[$figure] % 50000, $figure);
        }
        $this->assertGreaterThan($overall['p25'], $overall['p75']);
    }

    public function test_the_smallest_group_cannot_be_set_below_five(): void
    {
        putenv('DEVRANK_SALARY_MIN_SAMPLE=3');
        try {
            $this->assertSame(5, (require config_path('devrank.php'))['hires']['min_sample']);
        } finally {
            putenv('DEVRANK_SALARY_MIN_SAMPLE');
        }
    }

    public function test_a_candidate_can_stop_and_start_sharing_a_salary_at_any_time(): void
    {
        $this->sharedOffer(1500000);
        $hire = HireOutcome::first();
        $this->actingAs($this->user())->put("/hires/{$hire->id}/sharing", ['share_salary' => false])->assertForbidden();

        $this->actingAs($hire->candidate)->put("/hires/{$hire->id}/sharing", ['share_salary' => false])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse($hire->fresh()->salary_shared);
        $this->put("/hires/{$hire->id}/sharing", ['share_salary' => true]);
        $this->assertTrue($hire->fresh()->salary_shared);

        $this->put("/hires/{$hire->id}/sharing", [])->assertSessionHasErrors('share_salary');
        $hire->update(['status' => 'declined', 'salary_shared' => false]);
        $this->put("/hires/{$hire->id}/sharing", ['share_salary' => true])->assertSessionHasErrors('hire');
        $this->assertFalse($hire->fresh()->salary_shared);
    }

    public function test_a_hired_applicant_cannot_be_moved_and_an_answer_is_given_once(): void
    {
        $application = $this->application();
        $this->actingAs($this->company)->post("/company/applications/{$application->id}/hire")->assertSessionHasNoErrors();
        $move = fn (string $status) => $this->actingAs($this->company)
            ->put("/company/applications/{$application->id}/status", ['status' => $status, 'rejection_reason' => 'QA Test reason text']);

        $move('rejected')->assertSessionHasErrors('status');
        $this->assertSame('hired', $application->fresh()->status);

        $hire = HireOutcome::first();
        $this->actingAs($hire->candidate)->post("/hires/{$hire->id}/confirm")->assertSessionHasNoErrors();
        $this->post("/hires/{$hire->id}/decline")->assertSessionHasErrors('hire');
        $this->assertSame(['verified', 'hired'], [$hire->fresh()->status, $application->fresh()->status]);
        $move('applied')->assertSessionHasErrors('status');

        // Declined first: it cannot be confirmed afterwards, and the company can go on.
        $second = $this->application($hire->candidate);
        $this->actingAs($this->company)->post("/company/applications/{$second->id}/hire");
        $hire = HireOutcome::where('job_application_id', $second->id)->first();
        $this->actingAs($hire->candidate)->post("/hires/{$hire->id}/decline")->assertSessionHasNoErrors();
        $this->post("/hires/{$hire->id}/confirm")->assertSessionHasErrors('hire');
        $this->assertSame(['declined', 'offered'], [$hire->fresh()->status, $second->fresh()->status]);
        $this->actingAs($this->company)->put("/company/applications/{$second->id}/status", ['status' => 'interview'])->assertSessionHasNoErrors();
    }

    public function test_someone_rejected_withdrawn_or_gone_cannot_be_marked_hired(): void
    {
        foreach (['rejected', 'withdrawn', 'gone'] as $case) {
            $application = $this->application(null, $case === 'gone' ? 'applied' : $case);
            if ($case === 'gone') {
                $application->candidate->delete();
            }
            $this->actingAs($this->company)->post("/company/applications/{$application->id}/hire")->assertSessionHasErrors('hire');
            if ($case !== 'rejected') { // a company may change its mind about a rejection
                $this->put("/company/applications/{$application->id}/status", ['status' => 'reviewing'])->assertSessionHasErrors('status');
            }
        }
        $this->assertSame([0, 0], [HireOutcome::count(), UserNotification::count()]);
    }

    public function test_an_applicant_who_withdraws_in_the_same_moment_stays_withdrawn(): void
    {
        foreach (['status' => 'put', 'hire' => 'post'] as $action => $method) {
            $application = $this->application();
            $this->actingAs($this->company);
            // The withdrawal is saved right after this request has read the application.
            $first = true;
            JobApplication::retrieved(function ($read) use (&$first) {
                if ($first) {
                    $first = false;
                    JobApplication::whereKey($read->id)->toBase()->update(['status' => 'withdrawn']);
                }
            });
            try {
                $this->{$method}("/company/applications/{$application->id}/{$action}", ['status' => 'shortlisted'])->assertSessionHasErrors($action);
            } finally {
                JobApplication::flushEventListeners();
            }
            $this->assertSame('withdrawn', $application->fresh()->status);
        }
        $this->assertSame([0, 0], [HireOutcome::count(), UserNotification::count()]);
    }

    public function test_choosing_the_same_status_again_sends_no_second_notice(): void
    {
        $application = $this->application();
        foreach (['shortlisted', 'shortlisted'] as $status) {
            $this->actingAs($this->company)->put("/company/applications/{$application->id}/status", ['status' => $status])->assertSessionHasNoErrors();
        }
        foreach (['QA first reason text', 'QA better reason text'] as $reason) {
            $this->put("/company/applications/{$application->id}/status", ['status' => 'rejected', 'rejection_reason' => $reason])->assertSessionHasNoErrors();
        }
        $this->assertSame(2, UserNotification::where('user_id', $application->user_id)->count());
        $this->assertSame('QA better reason text', $application->fresh()->rejection_reason);
    }

    public function test_the_hire_form_refuses_impossible_values(): void
    {
        $application = $this->application();
        $this->actingAs($this->company);
        $refused = [['offered_salary', 0], ['salary_currency', 'IN'], ['salary_currency', '<b>'], ['starts_on', '9999-01-01'], ['starts_on', '1999-01-01']];
        foreach ($refused as [$field, $value]) {
            $this->post("/company/applications/{$application->id}/hire", [$field => $value])
                ->assertSessionHasErrors($field === 'starts_on' ? [$field => 'The start date must be within two years of today.'] : $field);
        }
        $this->post("/company/applications/{$application->id}/hire", ['offered_salary' => 1500000, 'salary_currency' => 'USD', 'starts_on' => now()->addMonth()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame('USD', HireOutcome::first()->salary_currency);
    }
}
