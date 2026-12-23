<?php

namespace Tests\Feature\Admin;

use App\Models\Category;
use App\Models\InterviewReview;
use App\Models\Setting;
use App\Models\Topic;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class PlatformLimitsTest extends TestCase
{
    use MakesUsers;

    private const NEW = ['daily_rewarded_replies' => 1, 'daily_reviews' => 2, 'review_cooldown_days' => 10, 'silent_job_days' => 30];

    private function review(User $user, string $company)
    {
        return $this->actingAs($user)->post('/interviews', [
            'company_name' => $company, 'role_applied' => 'QA Test role', 'interview_date' => today()->toDateString(),
            'rounds_detail' => [['type' => 'Technical', 'difficulty' => 'medium', 'description' => null]],
            'outcome' => 'selected', 'difficulty_rating' => 3, 'experience_rating' => 3, 'tips' => null,
        ]);
    }

    private function replyTwice(User $user): int
    {
        $category = Category::firstOrCreate(['slug' => 'qa-test'], ['name' => 'QA Test', 'is_active' => true]);
        $topic = Topic::create([
            'user_id' => $this->user()->id, 'category_id' => $category->id, 'title' => 'QA Test topic',
            'slug' => 'qa-test-'.uniqid(), 'body' => '<p>QA Test body</p>', 'status' => 'open',
        ]);
        foreach ([1, 2] as $_) {
            $this->actingAs($user)->post("/forum/{$topic->id}/reply", ['body' => '<p>A useful QA Test answer</p>'])->assertSessionHasNoErrors();
        }

        return $user->fresh()->total_rank_score;
    }

    public function test_defaults_are_three_answers_one_review_and_ninety_days(): void
    {
        $this->actingAs($this->user('super_admin'))->get('/admin/settings')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/Settings')
                ->where('limits.daily_rewarded_replies', 3)
                ->where('limits.daily_reviews', 1)
                ->where('limits.review_cooldown_days', 90)
                ->where('limits.silent_job_days', 21));

        $user = $this->user();
        $this->review($user, 'QA Test A')->assertSessionHasNoErrors();
        $this->review($user, 'QA Test B')->assertSessionHasErrors('company_name');

        $this->travel(89)->days();
        $this->review($user, 'QA Test A')->assertSessionHasErrors('company_name');
        $this->travel(2)->days();
        $this->review($user, 'QA Test A')->assertSessionHasNoErrors();
    }

    public function test_new_limits_apply_at_once(): void
    {
        $admin = $this->user('super_admin');
        $this->actingAs($admin)->put('/admin/settings', self::NEW)->assertSessionHasNoErrors();
        $this->assertSame($admin->id, Setting::find('daily_reviews')->updated_by);

        $this->assertSame(5, $this->replyTwice($this->user()));

        $user = $this->user();
        $this->review($user, 'QA Test A')->assertSessionHasNoErrors();
        $this->review($user, 'QA Test B')->assertSessionHasNoErrors();
        $this->review($user, 'QA Test C')->assertSessionHasErrors('company_name');
        $this->travel(11)->days();
        $this->review($user, 'QA Test A')->assertSessionHasNoErrors();
        $this->assertSame(3, InterviewReview::count());
    }

    public function test_only_the_super_admin_can_see_or_change_limits(): void
    {
        foreach (['sub_admin', 'company', 'candidate'] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->get('/admin/settings')->assertForbidden();
            $this->actingAs($user)->put('/admin/settings', self::NEW)->assertForbidden();
        }
        $this->assertSame(0, Setting::count());
    }

    public function test_bad_values_are_refused_and_nothing_is_saved(): void
    {
        $this->actingAs($this->user('super_admin'));
        foreach ([['daily_rewarded_replies' => -1], ['daily_reviews' => 0], ['review_cooldown_days' => 5000], ['daily_reviews' => 'many'], ['daily_reviews' => null], ['silent_job_days' => 14], ['silent_job_days' => 91]] as $bad) {
            $this->put('/admin/settings', [...self::NEW, ...$bad])->assertSessionHasErrors(array_key_first($bad));
        }
        $this->assertSame(0, Setting::count());
    }
}
