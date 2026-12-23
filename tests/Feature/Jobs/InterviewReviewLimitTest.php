<?php

namespace Tests\Feature\Jobs;

use App\Models\InterviewReview;
use App\Models\User;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class InterviewReviewLimitTest extends TestCase
{
    use MakesUsers;

    private function review(User $user, string $company, string $outcome = 'ghosted')
    {
        return $this->actingAs($user)->post('/interviews', [
            'company_name' => $company, 'role_applied' => 'QA Test role', 'interview_date' => today()->toDateString(),
            'rounds_detail' => [['type' => 'Technical', 'difficulty' => 'medium', 'description' => null]],
            'outcome' => $outcome, 'difficulty_rating' => 3, 'experience_rating' => 3, 'tips' => null,
        ]);
    }

    public function test_one_review_per_person_and_company_until_the_waiting_time_is_over(): void
    {
        $user = $this->user();
        $this->review($user, 'QA Test Ltd')->assertSessionHasNoErrors();

        // Same company with different spacing and capitals is still the same company.
        $this->review($user, ' qa test ltd ')->assertSessionHasErrors('company_name');
        $this->assertSame(1, InterviewReview::count());
        $this->assertSame(15, $user->fresh()->total_rank_score);

        $this->review($this->user(), 'QA Test Ltd')->assertSessionHasNoErrors();

        $this->travel(91)->days();
        $this->review($user, 'QA Test Ltd')->assertSessionHasNoErrors();
        $this->assertSame(3, InterviewReview::count());
    }

    public function test_only_a_few_reviews_a_day(): void
    {
        config()->set('devrank.limits.daily_reviews', 3);
        $user = $this->user();
        foreach (['A', 'B', 'C'] as $name) {
            $this->review($user, "QA Test $name")->assertSessionHasNoErrors();
        }

        $this->review($user, 'QA Test D')->assertSessionHasErrors('company_name');
        $this->assertSame(45, $user->fresh()->total_rank_score);
    }

    public function test_deleting_a_review_restores_the_company_trust_score(): void
    {
        $company = $this->user('company', ['company_name' => 'QA Test Ltd']);
        $user    = $this->user();

        $this->review($user, 'QA Test Ltd');
        $this->assertSame(0, $company->fresh()->trust_score);

        $this->actingAs($user)->delete('/interviews/'.InterviewReview::first()->id);
        $this->assertSame(100, $company->fresh()->trust_score);
    }
}
