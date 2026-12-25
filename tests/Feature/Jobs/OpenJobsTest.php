<?php

namespace Tests\Feature\Jobs;

use App\Models\JobApplication;
use App\Models\JobListing;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\AccountService;
use App\Services\AuthService;
use App\Services\MatchService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\MakesUsers;
use Tests\TestCase;

/** Which jobs are open, how they are found, and what the job forms accept. */
class OpenJobsTest extends TestCase
{
    use MakesUsers;

    private const FORM = [
        'title' => 'QA Test job', 'description' => 'QA Test description that is long enough to pass the rule.', 'job_type' => 'full-time',
        'work_mode' => 'remote', 'salary_min' => 500000, 'salary_max' => 900000,
    ];

    private function job(?User $company = null, array $attrs = []): JobListing
    {
        $company ??= $this->user('company', ['company_name' => 'QA Test Ltd']);

        return JobListing::create($attrs + self::FORM + [
            'user_id' => $company->id, 'slug' => 'qa-test-'.uniqid(), 'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addDays(30),
        ]);
    }

    private function found(string $query = ''): int
    {
        return $this->get('/jobs'.$query)->assertOk()->viewData('page')['props']['jobs']['total'];
    }

    public function test_jobs_of_a_blocked_company_are_hidden_until_it_is_unblocked(): void
    {
        $job = $this->job();
        [$applicant, $visitor] = [$this->user(), $this->user()];
        $this->actingAs($applicant)->post("/jobs/{$job->id}/apply")->assertSessionHas('success');
        $this->post("/jobs/{$job->id}/save");
        $matches = fn () => count(app(MatchService::class)->jobsForCandidate($visitor));
        $this->assertSame([1, 1], [$this->found(), $matches()]);

        $job->company->forceFill(['is_active' => false])->save();
        $this->assertSame([0, 0], [$this->found(), $matches()]);
        // Someone who applied can still read it, but it says that it is not open.
        $this->get("/jobs/{$job->slug}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('isOpen', false)->missing('job.company.is_active'));
        $this->get('/saved-jobs')->assertInertia(fn (Assert $p) => $p->where('jobs.data.0.open', false));
        $this->actingAs($visitor)->get("/jobs/{$job->slug}")->assertNotFound();
        $this->post("/jobs/{$job->id}/apply")->assertNotFound();
        $this->get('/')->assertInertia(fn (Assert $p) => $p->where('stats.hiring', 0));

        $job->company->forceFill(['is_active' => true])->save();
        $this->assertSame([1, 1], [$this->found(), $matches()]);
        $this->get("/jobs/{$job->slug}")->assertInertia(fn (Assert $p) => $p->where('isOpen', true));
    }

    public function test_closing_a_company_account_closes_its_jobs(): void
    {
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        [$open, $paused, $expired] = array_map(fn ($s) => $this->job($company, ['status' => $s]), ['active', 'paused', 'expired']);

        app(AccountService::class)->eraseAccount($company);

        $this->assertSame(['closed', 'closed', 'expired'], [$open->fresh()->status, $paused->fresh()->status, $expired->fresh()->status]);
        $this->assertSame(0, $this->found());
    }

    public function test_a_job_past_its_end_date_is_closed_at_once_not_after_the_nightly_run(): void
    {
        $job = $this->job();
        $this->actingAs($this->user())->post("/jobs/{$job->id}/apply")->assertSessionHas('success');
        $job->update(['expires_at' => now()->subMinute()]);

        $this->get("/jobs/{$job->slug}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('isOpen', false));
        $this->actingAs($this->user())->get("/jobs/{$job->slug}")->assertNotFound();
        // Nor does the company's public page lead there.
        $this->get("/company/{$job->user_id}")->assertOk()->assertInertia(fn (Assert $p) => $p->has('active_jobs', 0));
    }

    public function test_an_older_job_outside_todays_limits_can_still_be_taken_off_the_board(): void
    {
        $old = ['description' => str_repeat('x', 20000), 'requirements' => str_repeat('x', 12000), 'experience_level' => '5+ years', 'salary_currency' => 'AED'];
        $job = $this->job(null, $old);
        $save = fn (array $changes) => $this->actingAs($job->company)->put("/company/jobs/{$job->id}", $changes + $old + self::FORM);

        $save(['status' => 'active'])->assertSessionHasErrors(array_keys($old));
        $save(['status' => 'paused', 'description' => str_repeat('y', 20000)])->assertSessionHasErrors('description');
        $save(['status' => 'paused'])->assertSessionHasNoErrors();
        $this->assertSame(['paused', $old['description'], 'AED'], [$job->fresh()->status, $job->fresh()->description, $job->fresh()->salary_currency]);
    }

    public function test_odd_addresses_and_values_never_cause_a_server_error(): void
    {
        $job = $this->job();
        foreach (['?search[]=x', '?tag=abc', '?tag[]=1', '?job_type[0][]=x', '?work_mode[a][b]=x', '?experience[][]=x'] as $query) {
            $this->assertSame(1, $this->found($query), $query);
        }
        $this->actingAs($job->company);
        foreach (['?search[]=x', '?status[]=active'] as $query) {
            $this->get('/company/jobs'.$query)->assertOk();
        }
        $this->actingAs($this->user())->post("/jobs/{$job->id}/apply", ['cover_letter' => ['x']])->assertSessionHasErrors('cover_letter');
    }

    public function test_text_longer_than_the_database_holds_is_refused_with_a_message(): void
    {
        $job = $this->job();
        $this->actingAs($job->company);
        foreach (['description', 'requirements', 'benefits'] as $field) {
            $this->post('/company/jobs', [$field => str_repeat('x', 70000)] + self::FORM)->assertSessionHasErrors($field);
            $this->put("/company/jobs/{$job->id}", [$field => str_repeat('x', 70000), 'status' => 'active'] + self::FORM)->assertSessionHasErrors($field);
        }
        // The longest text allowed fits, also when every character takes four bytes.
        $this->post('/company/jobs', ['description' => str_repeat('😀', 15000), 'requirements' => str_repeat('😀', 10000)] + self::FORM)->assertSessionHasNoErrors();
    }

    public function test_applying_twice_in_the_same_moment_gives_a_message_and_leaves_no_file(): void
    {
        Storage::fake('local');
        $job = $this->job();
        $candidate = $this->user();
        // The other request saved its application after this one had checked.
        JobApplication::creating(function ($application) {
            DB::table('job_applications')->insert(['jobs_listing_id' => $application->jobs_listing_id, 'user_id' => $application->user_id, 'created_at' => now()]);
        });
        try {
            $this->actingAs($candidate)->post("/jobs/{$job->id}/apply", ['resume' => UploadedFile::fake()->create('qa.pdf', 10, 'application/pdf')])
                ->assertRedirect()->assertSessionHasErrors('apply');
        } finally {
            JobApplication::flushEventListeners();
        }
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([0, 0], [$candidate->fresh()->monthly_job_applications, $job->fresh()->applications_count]);
    }

    public function test_search_and_alerts_look_at_skills_and_company_names(): void
    {
        $tag = Tag::create(['name' => 'QA Kubernetes', 'slug' => 'qa-kubernetes', 'status' => 'approved']);
        $company = $this->user('company', ['company_name' => 'QA Rocket Ltd']);
        $people = [];
        foreach (['kubernetes', 'rocket', 'nothing like it'] as $word) {
            ($people[$word] = $this->user())->savedSearches()->create(['name' => 'QA', 'filters' => ['search' => $word], 'alerts' => true]);
        }

        $this->actingAs($company)->post('/company/jobs', ['tags' => [$tag->id]] + self::FORM)->assertSessionHasNoErrors();

        $this->assertSame([1, 1, 0], array_map(fn ($w) => $this->found('?search='.urlencode($w)), array_keys($people)));
        $this->assertEqualsCanonicalizing([$people['kubernetes']->id, $people['rocket']->id], UserNotification::where('type', 'job_alert')->pluck('user_id')->all());
    }

    public function test_posting_a_job_takes_the_same_number_of_queries_for_2_and_20_alerts(): void
    {
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        $people = 0;
        $count = function (int $alerts) use ($company, &$people) {
            for (; $people < $alerts; $people++) {
                $this->user()->savedSearches()->create(['name' => 'QA', 'filters' => [], 'alerts' => true]);
            }
            $this->actingAs($company)->get('/company/jobs'); // warm the role cache
            UserNotification::query()->delete();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->post('/company/jobs', self::FORM)->assertSessionHasNoErrors();
            $queries = count(DB::getQueryLog());
            $this->assertSame($alerts, UserNotification::where('type', 'job_alert')->whereNotNull('created_at')->count());

            return $queries;
        };

        $this->assertSame($count(2), $count(20));
        $notice = UserNotification::where('type', 'job_alert')->first();
        $this->assertSame(['New job matches your saved search', 'QA Test job', null], [$notice->title, $notice->body, $notice->read_at]);
        $this->assertStringStartsWith('/jobs/qa-test-job-', $notice->url);
    }

    public function test_a_new_company_starts_with_the_score_the_nightly_run_would_give(): void
    {
        $this->user('super_admin');
        $company = app(AuthService::class)->register(['name' => 'QA Test', 'email' => 'qa-test-new@example.test', 'password' => 'not-used-in-tests', 'role' => 'company', 'company_name' => 'QA New Ltd']);

        $this->assertSame(100, $company->fresh()->trust_score);
    }

    public function test_posting_and_editing_accept_the_same_values(): void
    {
        $job = $this->job();
        $pending = Tag::create(['name' => 'QA Pending', 'slug' => 'qa-pending', 'status' => 'pending']);
        $this->actingAs($job->company);
        foreach (['junior', 'mid', 'senior', 'lead', 'principal', 'manager'] as $level) {
            $this->put("/company/jobs/{$job->id}", ['experience_level' => $level, 'status' => 'active'] + self::FORM)->assertSessionHasNoErrors();
        }
        $refused = ['experience_level' => 'wizard', 'description' => 'Too short to tell anything.', 'experience_range' => str_repeat('x', 101), 'salary_currency' => 'XYZ'];
        foreach ($refused as $field => $value) {
            $this->post('/company/jobs', [$field => $value] + self::FORM)->assertSessionHasErrors($field);
            $this->put("/company/jobs/{$job->id}", [$field => $value, 'status' => 'active'] + self::FORM)->assertSessionHasErrors($field);
        }
        $this->post('/company/jobs', ['tags' => [$pending->id]] + self::FORM)->assertSessionHasErrors('tags.0');
        // An older job with a short description can still be taken off the board.
        $this->put("/company/jobs/{$job->id}", ['description' => 'Too short to tell anything.', 'status' => 'paused'] + self::FORM)->assertSessionHasNoErrors();
        $this->get('/company/jobs?status=paused')->assertInertia(fn (Assert $p) => $p->where('jobs.total', 1));
    }

    public function test_the_job_page_names_the_real_application_limit(): void
    {
        config()->set('devrank.limits.monthly_applications', 3);
        $job = $this->job();
        $this->actingAs($this->user('candidate', ['monthly_job_applications' => 3, 'limits_reset_at' => now()]))->get("/jobs/{$job->slug}")
            ->assertInertia(fn (Assert $p) => $p->where('canApply', false)->where('applyLimit', 3));
        $this->post("/jobs/{$job->id}/apply")->assertSessionHasErrors(['apply' => 'You have used all 3 applications for this month.']);
    }
}
