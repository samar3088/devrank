<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InterestRequest;
use App\Models\InterviewReview;
use App\Models\JobListing;
use App\Models\Quiz;
use App\Models\Reply;
use App\Models\Season;
use App\Models\SeasonScore;
use App\Models\Topic;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\AnonymityService;
use App\Services\CredentialService;
use App\Services\ForumService;
use Illuminate\Support\Facades\Route;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class PublicPagesPrivacyTest extends TestCase
{
    use MakesUsers;

    /** Values that belong to one person and to no public page. */
    private function person(string $role, array $attrs = []): User
    {
        $n = User::max('id') + 1;

        return $this->user($role, [
            'email' => "qa-private-{$n}@example.test", 'phone' => "99900{$n}11122", 'github_url' => "https://github.com/qa-private-{$n}",
            'linkedin_url' => "https://linkedin.com/in/qa-private-{$n}", 'salary_expectation' => 7654300 + $n, 'preferred_location' => "QA Private Place {$n}",
            'total_rank_score' => 100, 'open_to_work' => true, ...$attrs,
        ]);
    }

    public function test_no_public_page_sends_private_details(): void
    {
        $candidate = $this->person('candidate', ['name' => 'QA Test Person']);
        $company = $this->person('company', ['company_name' => 'QA Test Ltd']);
        $admin = $this->person('super_admin');
        $hidden = $this->person('candidate', ['name' => 'QA Hidden Person', 'avatar' => '/qa-photo.jpg', 'anonymous' => true]);

        $job = JobListing::create([
            'user_id' => $company->id, 'title' => 'QA Test job', 'slug' => 'qa-test-job', 'description' => 'QA Test description', 'job_type' => 'full-time',
            'work_mode' => 'remote', 'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addMonth(),
        ]);
        $category = Category::create(['name' => 'QA Test', 'slug' => 'qa-test', 'is_active' => true]);
        $topic = Topic::create(['user_id' => $candidate->id, 'category_id' => $category->id, 'title' => 'QA Test topic', 'slug' => 'qa-test-topic', 'body' => 'QA Test', 'status' => 'open']);
        Reply::create(['topic_id' => $topic->id, 'user_id' => $company->id, 'body' => 'QA Test reply', 'status' => 'visible']);
        $season = Season::create(['name' => 'QA Test season', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'is_active' => true]);
        Topic::create(['user_id' => $hidden->id, 'category_id' => $category->id, 'title' => 'QA Hidden topic', 'slug' => 'qa-hidden-topic', 'body' => 'QA Test', 'status' => 'open']);
        Reply::create(['topic_id' => $topic->id, 'user_id' => $hidden->id, 'body' => 'QA Test reply', 'status' => 'visible']);
        $quiz = Quiz::create(['created_by' => $admin->id, 'title' => 'QA Test quiz', 'slug' => 'qa-test-quiz', 'status' => 'published']);
        foreach ([$candidate, $hidden] as $person) {
            SeasonScore::create(['season_id' => $season->id, 'user_id' => $person->id, 'points' => 50, 'challenges_completed' => 1]);
            InterviewReview::create([
                'user_id' => $person->id, 'company_name' => 'QA Test Ltd', 'role_applied' => 'Tester', 'interview_date' => now(), 'rounds_count' => 1,
                'rounds_detail' => [], 'outcome' => 'selected', 'difficulty_rating' => 3, 'experience_rating' => 3, 'status' => 'visible',
            ]);
        }

        $samples = [
            'forum/{slug}' => ["/forum/{$topic->slug}", '/forum/qa-hidden-topic'], 'jobs/{slug}' => ["/jobs/{$job->slug}"], 'quiz/{slug}' => ["/quiz/{$quiz->slug}"],
            'verify/{token}' => ['/verify/'.($token = app(CredentialService::class)->ensureToken($candidate)->token)], 'badge/{token}.svg' => ["/badge/{$token}.svg"],
            'candidate/{id}' => array_map(fn ($u) => "/candidate/{$u->id}", [$candidate, $company, $admin, $hidden]),
            'company/{id}' => array_map(fn ($u) => "/company/{$u->id}", [$company, $candidate, $admin, $hidden]),
        ];
        // Pages behind a personal link, and files served by the framework.
        $skip = ['reset-password/{token}', 'quiz/result/{attempt}', 'storage/{path}', 'up'];

        $pages = collect(Route::getRoutes())
            ->filter(fn ($r) => in_array('GET', $r->methods()) && ! preg_grep('/^(auth|role|permission)\b/', $r->gatherMiddleware()) && ! in_array($r->uri(), $skip))
            ->flatMap(fn ($r) => $samples[$r->uri()] ?? ["/{$r->uri()}"])->unique();
        $this->assertEmpty($pages->filter(fn ($p) => str_contains($p, '{')), 'Add a sample address for each new public page.');
        $this->assertGreaterThan(20, $pages->count());

        $leaks = [];
        foreach ([null, $this->user('company')] as $viewer) {
            $viewer ? $this->actingAs($viewer) : null;
            foreach ($pages as $page) {
                $html = stripslashes(html_entity_decode($this->get($page)->getContent()));
                $this->assertLessThan(500, $this->get($page)->status(), $page);
                foreach (['QA Hidden Person', 'qa-photo.jpg'] as $secret) {
                    if (str_contains($html, $secret)) {
                        $leaks[] = "{$page}: {$secret}";
                    }
                }
                foreach ([$candidate, $company, $admin, $hidden] as $user) {
                    foreach (['email', 'phone', 'github_url', 'linkedin_url', 'salary_expectation', 'preferred_location'] as $field) {
                        if (str_contains($html, (string) $user->$field)) {
                            $leaks[] = "{$page}: {$field}";
                        }
                    }
                }
            }
        }
        $this->assertSame([], array_values(array_unique($leaks)));
    }

    public function test_the_candidate_page_opens_for_candidates_only(): void
    {
        $candidate = $this->person('candidate');
        $others = [$this->person('company'), $this->person('sub_admin'), $this->person('super_admin')];

        foreach ([null, $candidate, $others[0]] as $viewer) {
            $viewer ? $this->actingAs($viewer) : null;
            $this->get("/candidate/{$candidate->id}")->assertOk();
            foreach ($others as $other) {
                $this->get("/candidate/{$other->id}")->assertNotFound();
            }
        }
    }

    public function test_the_company_page_opens_for_companies_only(): void
    {
        $candidate = $this->person('candidate', ['name' => 'QA Hidden Person', 'anonymous' => true]);
        $company = $this->person('company', ['company_name' => 'QA Test Ltd', 'company_description' => 'QA Test about', 'trust_score' => 88]);

        $this->get("/company/{$candidate->id}")->assertNotFound()->assertDontSee('QA Hidden Person');
        $this->get("/company/{$company->id}")->assertOk()->assertSee('QA Test Ltd')->assertSee('QA Test about')
            ->assertInertia(fn ($p) => $p->where('company.trust_score', 88)->has('company.created_at'));
    }

    public function test_searching_a_real_name_does_not_find_an_anonymous_candidate(): void
    {
        $candidate = $this->person('candidate', ['name' => 'QA Hidden Person', 'anonymous' => true]);
        $this->person('candidate', ['name' => 'QA Open Person']);
        $accepted = $this->user('company');
        InterestRequest::create(['company_id' => $accepted->id, 'candidate_id' => $candidate->id, 'message' => 'QA', 'status' => 'accepted']);
        $found = fn () => collect($this->get('/leaderboard?search=Person')->assertOk()->viewData('page')['props']['candidates']['data'])->pluck('id')->contains($candidate->id);

        $this->get('/leaderboard?search=Person')->assertSee('QA Open Person');
        $this->assertFalse($found());
        $this->assertCount(2, $this->get('/leaderboard')->viewData('page')['props']['candidates']['data']);
        $this->assertFalse($this->actingAs($this->user('company')) && $found());
        foreach ([$candidate, $accepted, $this->user('super_admin')] as $viewer) {
            $this->actingAs($viewer);
            $this->assertTrue($found());
        }
    }

    public function test_an_anonymous_name_is_shown_only_to_those_who_may_see_it(): void
    {
        $hidden = $this->person('candidate', ['name' => 'QA Hidden Person', 'anonymous' => true]);
        $asker = $this->user('candidate', ['name' => 'QA Test Asker']);
        [$waiting, $accepted] = [$this->user('company'), $this->user('company')];
        $category = Category::create(['name' => 'QA Test', 'slug' => 'qa-test', 'is_active' => true]);
        $this->actingAs($hidden);
        foreach (['qa-one', 'qa-two'] as $slug) {
            Topic::create(['user_id' => $hidden->id, 'category_id' => $category->id, 'title' => $slug, 'slug' => $slug, 'body' => 'QA Test', 'status' => 'open']);
        }
        foreach ([$waiting, $accepted] as $company) {
            InterestRequest::create(['company_id' => $company->id, 'candidate_id' => $hidden->id, 'message' => 'QA', 'status' => 'pending']);
        }
        $handle = app(AnonymityService::class)->handle($hidden->id);

        // Every row is masked, not only the first one of the same person.
        auth()->logout();
        $this->assertSame([$handle, $handle], collect($this->get('/forum')->viewData('page')['props']['topics']['data'])->pluck('user.name')->all());
        $this->actingAs($waiting)->get('/company/interests')->assertOk()->assertSee($handle)->assertDontSee('QA Hidden Person');

        // Answers and refusals reach other people's notifications.
        $question = Topic::create(['user_id' => $asker->id, 'category_id' => $category->id, 'title' => 'QA Test', 'slug' => 'qa-asker', 'body' => 'QA Test', 'status' => 'open']);
        app(ForumService::class)->createReply($hidden, $question->id, ['body' => 'QA Test reply']);
        $this->assertSame("{$handle} answered your question", UserNotification::where('user_id', $asker->id)->value('title'));
        $answer = fn ($company, $action) => $this->actingAs($hidden)->post('/interests/'.InterestRequest::where('company_id', $company->id)->value('id').'/respond', ['action' => $action]);
        $answer($waiting, 'declined');
        $answer($accepted, 'accepted');
        $this->assertSame("{$handle} declined your interest", UserNotification::where('user_id', $waiting->id)->value('title'));
        $this->assertSame('QA Hidden Person accepted your interest', UserNotification::where('user_id', $accepted->id)->value('title'));
        $this->actingAs($waiting)->get('/company/interests')->assertDontSee('QA Hidden Person');

        foreach ([$accepted, $hidden, $this->user('super_admin')] as $viewer) {
            $this->actingAs($viewer)->get('/forum/qa-one')->assertOk()->assertSee('QA Hidden Person');
        }
        $this->actingAs($accepted)->get('/company/interests')->assertSee('QA Hidden Person');
    }

    public function test_a_review_by_an_anonymous_candidate_cannot_be_traced(): void
    {
        $hidden = $this->person('candidate', ['anonymous' => true]);
        $open = $this->person('candidate');
        foreach ([$hidden, $open] as $person) {
            InterviewReview::create([
                'user_id' => $person->id, 'company_name' => "QA Test {$person->id}", 'role_applied' => 'Tester', 'interview_date' => now(), 'rounds_count' => 1,
                'rounds_detail' => [], 'outcome' => 'ghosted', 'difficulty_rating' => 3, 'experience_rating' => 1, 'status' => 'visible',
            ]);
        }
        $review = fn ($person) => collect($this->get('/interviews')->assertOk()->viewData('page')['props']['reviews']['data'])->firstWhere('company_name', "QA Test {$person->id}");

        $this->actingAs($this->user('company'));
        $this->assertSame(['name' => 'Anonymous candidate'], $review($hidden)['user']);
        $this->assertArrayNotHasKey('user_id', $review($hidden));
        $this->assertFalse($review($hidden)['is_owner']);
        $this->assertSame($open->name, $review($open)['user']['name']);

        $this->actingAs($hidden);
        $this->assertTrue($review($hidden)['is_owner']);
        $this->assertFalse($review($open)['is_owner']);
    }

    public function test_older_notices_hide_the_name_once_a_candidate_is_anonymous(): void
    {
        $candidate = $this->person('candidate', ['name' => 'QA Old Name']);
        $asker = $this->user('candidate');
        [$refused, $accepted] = [$this->user('company'), $this->user('company')];
        InterestRequest::create(['company_id' => $accepted->id, 'candidate_id' => $candidate->id, 'message' => 'QA', 'status' => 'accepted']);
        foreach ([[$asker, 'answered your question'], [$refused, 'declined your interest'], [$accepted, 'accepted your interest']] as [$reader, $text]) {
            UserNotification::create(['user_id' => $reader->id, 'actor_id' => $candidate->id, 'type' => 'qa', 'title' => "QA Old Name {$text}"]);
        }
        // Renamed since: the stored notice still has the old name.
        $candidate->update(['name' => 'QA New Name']);
        $titles = function ($reader) {
            $row = $this->actingAs($reader)->getJson('/notifications/feed')->assertOk()->json('items.0');
            $this->assertArrayNotHasKey('actor', $row);

            return [$row['title'], $this->get('/notifications')->assertOk()->viewData('page')['props']['notifications']['data'][0]['title']];
        };
        $this->assertSame(array_fill(0, 2, 'QA Old Name answered your question'), $titles($asker));

        $candidate->forceFill(['anonymous' => true])->save();
        $handle = app(AnonymityService::class)->handle($candidate->id);
        $this->assertSame(array_fill(0, 2, "{$handle} answered your question"), $titles($asker));
        $this->assertSame(array_fill(0, 2, "{$handle} declined your interest"), $titles($refused));
        $this->assertSame(array_fill(0, 2, 'QA Old Name accepted your interest'), $titles($accepted));
    }
}
