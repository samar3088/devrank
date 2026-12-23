<?php

namespace Tests\Feature\Candidate;

use App\Models\InterestRequest;
use App\Models\JobListing;
use App\Models\Topic;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\AccountService;
use App\Services\ForumService;
use App\Services\HireService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class ApplicantPrivacyTest extends TestCase
{
    use MakesUsers;

    private function job(User $company): JobListing
    {
        return JobListing::create([
            'user_id' => $company->id, 'title' => 'QA Test job', 'slug' => 'qa-test-'.uniqid(), 'description' => 'QA Test description',
            'job_type' => 'full-time', 'work_mode' => 'remote', 'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addMonth(),
        ]);
    }

    public function test_an_employer_sees_the_location_only_when_it_was_ticked(): void
    {
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        $job = $this->job($company);
        $quiet = $this->user('candidate', ['location' => 'QA Secret Town']);
        $open = $this->user('candidate', ['location' => 'QA Open Town']);
        $this->actingAs($quiet)->post("/jobs/{$job->id}/apply", ['shared_fields' => []])->assertSessionHasNoErrors();
        $this->actingAs($open)->post("/jobs/{$job->id}/apply", ['shared_fields' => ['location']])->assertSessionHasNoErrors();

        $this->actingAs($company)->get("/company/jobs/{$job->id}/applicants")->assertOk()
            ->assertDontSee('QA Secret Town')->assertSee('QA Open Town')
            ->assertInertia(fn (Assert $p) => $p->has('applicants.data', 2));
    }

    public function test_a_deleted_person_leaves_no_name_in_anyones_notifications(): void
    {
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        $person = $this->user('candidate', ['name' => 'QA Gone Person']);
        $other = $this->user('candidate', ['name' => 'QA Staying Person']);
        $job = $this->job($company);

        foreach ([$person, $other] as $applicant) {
            $this->actingAs($applicant)->post("/jobs/{$job->id}/apply")->assertSessionHasNoErrors();
        }
        $hires = app(HireService::class);
        $application = $person->jobApplications()->firstOrFail();
        $hires->decline($hires->recordHire($application, []));
        $hires->confirm($hires->recordHire($application->fresh(), []), false);
        $interest = InterestRequest::create(['company_id' => $company->id, 'candidate_id' => $person->id, 'message' => 'QA', 'status' => 'pending']);
        $this->actingAs($person)->post("/interests/{$interest->id}/respond", ['action' => 'accepted']);
        $topic = Topic::create([
            'user_id' => $other->id, 'title' => 'QA Test topic', 'slug' => 'qa-test-topic', 'body' => 'QA', 'status' => 'open',
            'category_id' => DB::table('categories')->insertGetId(['name' => 'QA', 'slug' => 'qa', 'created_at' => now(), 'updated_at' => now()]),
        ]);
        app(ForumService::class)->createReply($person, $topic->id, ['body' => '<p>QA answer</p>']);

        $named = fn () => UserNotification::where('title', 'like', '%QA Gone Person%')->orWhere('body', 'like', '%QA Gone Person%');
        $this->assertEqualsCanonicalizing(
            ['new_application', 'hire_declined', 'hire_verified', 'interest_response', 'new_reply'], $named()->pluck('type')->all());

        app(AccountService::class)->eraseAccount($person->fresh());

        $this->assertSame(0, $named()->count());
        $this->assertSame(0, UserNotification::where('user_id', $person->id)->count());
        $this->assertSame(1, UserNotification::where('body', 'like', 'QA Staying Person applied%')->count());
    }

    public function test_names_in_older_notifications_are_replaced(): void
    {
        $company = $this->user('company');
        $rows = [
            'new_application'   => ['New applicant for QA', 'QA Old Name applied to QA job.', 'A candidate applied to QA job.'],
            'hire_verified'     => ['Hire verified', 'QA Old Name confirmed their hire for QA job.', 'A candidate confirmed their hire for QA job.'],
            'hire_declined'     => ['Hire not confirmed', 'QA Old Name indicated the hire for QA job did not happen.', 'A candidate indicated the hire for QA job did not happen.'],
            'interest_response' => ['QA Old Name accepted your interest', 'You can now view their full profile.', 'You can now view their full profile.'],
            'new_reply'         => ['QA Old Name answered your question', 'QA topic', 'QA topic'],
            'job_alert'         => ['New job matches your saved search', 'Who applied to this?', 'Who applied to this?'],
        ];
        foreach ($rows as $type => [$title, $body]) {
            UserNotification::create(['user_id' => $company->id, 'type' => $type, 'title' => $title, 'body' => $body]);
        }

        (require database_path('migrations/2026_12_23_000009_remove_names_from_older_notifications.php'))->up();

        foreach ($rows as $type => [, , $expected]) {
            $this->assertSame($expected, UserNotification::where('type', $type)->value('body'));
        }
        $this->assertSame('A candidate accepted your interest', UserNotification::where('type', 'interest_response')->value('title'));
        $this->assertSame('A candidate answered your question', UserNotification::where('type', 'new_reply')->value('title'));
        $this->assertSame(0, UserNotification::where('title', 'like', '%QA Old%')->orWhere('body', 'like', '%QA Old%')->count());
    }

    public function test_an_employer_sees_the_same_rank_as_the_leaderboard(): void
    {
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        $job = $this->job($company);
        $this->user('candidate', ['total_rank_score' => 9000, 'is_active' => false]);
        $people = array_map(fn ($score) => $this->user('candidate', ['total_rank_score' => $score]), [4800, 4700, 0]);
        $apply = fn ($person) => $this->actingAs($person)->post("/jobs/{$job->id}/apply")->assertSessionHasNoErrors();
        array_map($apply, $people);

        $ranks = [$people[0]->id => 1, $people[1]->id => 2, $people[2]->id => null];
        $list = fn () => $this->actingAs($company)->get("/company/jobs/{$job->id}/applicants")->assertOk()->viewData('page')['props']['applicants']['data'];
        $this->assertEquals($ranks, collect($list())->pluck('candidate.rank_position', 'candidate.id')->all());
        $recent = $this->get('/dashboard')->assertOk()->viewData('page')['props']['stats']['recent_applicants'];
        $this->assertEqualsCanonicalizing([1, 2, null], collect($recent)->pluck('candidate_rank')->all());
        $this->get("/candidate/{$people[1]->id}")->assertInertia(fn (Assert $p) => $p->where('rank_position', 2));

        $count = function () use ($list) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $list();

            return count(DB::getQueryLog());
        };
        $few = $count();
        foreach (range(1, 17) as $n) {
            $apply($this->user('candidate', ['total_rank_score' => $n * 10]));
        }
        $this->assertSame($few, $count());
    }

    public function test_a_rank_is_the_same_wherever_it_is_shown(): void
    {
        $this->user('candidate', ['name' => 'QA Test Gone', 'total_rank_score' => 9000, 'is_active' => false]);
        [$first, $tied, $last] = array_map(fn ($s) => $this->user('candidate', ['name' => "QA Test {$s}", 'total_rank_score' => $s, 'last_rank_position' => 9]), [500, 500, 100]);

        $ranks = fn ($url) => collect($this->get($url)->assertOk()->viewData('page')['props']['candidates']['data'])->pluck('rank', 'id')->all();
        $this->assertEquals([$first->id => 1, $tied->id => 1, $last->id => 3], $ranks('/leaderboard'));
        $this->assertSame([$last->id => 3], $ranks('/leaderboard?search=100'));

        app(\App\Services\ScoreService::class)->notifyRankChanges();
        $this->assertSame([1, 1, 3], array_map(fn ($u) => $u->fresh()->last_rank_position, [$first, $tied, $last]));

        $credentials = app(\App\Services\CredentialService::class);
        $this->get('/verify/'.$credentials->ensureToken($last)->token)->assertInertia(fn (Assert $p) => $p->where('credential.rank', 3)->where('credential.total', 3));
        $this->actingAs($last)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('stats.rank_position', 3)->where('stats.total_candidates', 3)->where('stats.rank_percentile', 100));
    }

    public function test_the_new_rank_rule_does_not_send_false_climb_notices(): void
    {
        // Stored by the old rule: one position per row, equal scores included.
        $people = array_map(fn ($n) => $this->user('candidate', ['total_rank_score' => 0, 'last_rank_position' => $n]), [1, 2, 3]);

        (require glob(database_path('migrations/*_reset_rank_positions.php'))[0])->up();
        app(\App\Services\ScoreService::class)->notifyRankChanges();
        $this->assertSame(0, \App\Models\UserNotification::where('type', 'rank_up')->count());
        $this->assertSame([1, 1, 1], array_map(fn ($u) => $u->fresh()->last_rank_position, $people));

        // A real climb afterwards still tells the person.
        $people[2]->forceFill(['total_rank_score' => 50])->save();
        $people[1]->forceFill(['total_rank_score' => 90])->save();
        app(\App\Services\ScoreService::class)->notifyRankChanges();
        $people[2]->forceFill(['total_rank_score' => 99])->save();
        app(\App\Services\ScoreService::class)->notifyRankChanges();
        $this->assertSame([$people[2]->id], \App\Models\UserNotification::where('type', 'rank_up')->pluck('user_id')->all());
    }
}
