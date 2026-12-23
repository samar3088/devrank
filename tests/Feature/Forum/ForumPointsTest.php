<?php

namespace Tests\Feature\Forum;

use App\Models\Category;
use App\Models\Reply;
use App\Models\Topic;
use App\Models\User;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class ForumPointsTest extends TestCase
{
    use MakesUsers;

    private function topic(User $owner): Topic
    {
        $category = Category::firstOrCreate(['slug' => 'qa-test'], ['name' => 'QA Test', 'is_active' => true]);

        return Topic::create([
            'user_id' => $owner->id, 'category_id' => $category->id, 'title' => 'QA Test topic',
            'slug' => 'qa-test-'.uniqid(), 'body' => '<p>QA Test body</p>', 'status' => 'open',
        ]);
    }

    private function reply(User $author, Topic $topic): Reply
    {
        $this->actingAs($author)->post("/forum/{$topic->id}/reply", ['body' => '<p>A useful QA Test answer</p>'])
            ->assertSessionHasNoErrors();

        return Reply::latest('id')->first();
    }

    public function test_reply_points_stop_at_the_daily_limit_and_start_again_next_day(): void
    {
        config()->set('devrank.limits.daily_rewarded_replies', 3);
        $author = $this->user();
        $topic  = $this->topic($this->user());

        foreach (range(1, 5) as $_) {
            $this->reply($author, $topic);
        }
        $this->assertSame(15, $author->fresh()->total_rank_score);
        $this->assertSame(5, $topic->replies()->count());

        $this->travel(1)->days();
        $this->reply($author, $topic);
        $this->assertSame(20, $author->fresh()->total_rank_score);
    }

    public function test_deleting_a_reply_takes_back_only_what_it_earned(): void
    {
        config()->set('devrank.limits.daily_rewarded_replies', 1);
        $author   = $this->user();
        $topic    = $this->topic($this->user());
        $rewarded = $this->reply($author, $topic);
        $unpaid   = $this->reply($author, $topic);

        $this->actingAs($author)->delete("/forum/reply/{$unpaid->id}");
        $this->assertSame(5, $author->fresh()->total_rank_score);

        $this->actingAs($author)->delete("/forum/reply/{$rewarded->id}");
        $this->assertSame(0, $author->fresh()->total_rank_score);
    }

    public function test_replies_on_your_own_topic_earn_nothing(): void
    {
        $owner = $this->user();
        $this->reply($owner, $this->topic($owner));

        $this->assertSame(0, $owner->fresh()->total_rank_score);
    }

    public function test_you_cannot_accept_your_own_answer(): void
    {
        $owner = $this->user();
        $topic = $this->topic($owner);
        $reply = $this->reply($owner, $topic);

        $this->actingAs($owner)->post("/forum/{$topic->id}/accept/{$reply->id}")
            ->assertRedirect()->assertSessionHas('error', 'You cannot accept your own answer.');

        $this->assertFalse($reply->fresh()->is_accepted);
        $this->assertSame(0, $owner->fresh()->total_rank_score);
    }

    public function test_accepting_someone_elses_answer_still_pays(): void
    {
        $owner  = $this->user();
        $author = $this->user();
        $topic  = $this->topic($owner);
        $reply  = $this->reply($author, $topic);

        $this->actingAs($owner)->post("/forum/{$topic->id}/accept/{$reply->id}");

        $this->assertSame(55, $author->fresh()->total_rank_score);
    }

    public function test_removing_a_like_works_when_the_author_has_few_points(): void
    {
        $author = $this->user();
        $fan    = $this->user();
        $reply  = $this->reply($author, $this->topic($this->user()));

        $this->actingAs($fan)->post("/forum/reply/{$reply->id}/like");
        User::whereKey($author->id)->update(['total_rank_score' => 3]);

        $this->actingAs($fan)->post("/forum/reply/{$reply->id}/like")->assertRedirect();
        $this->assertSame(0, $author->fresh()->total_rank_score);
        $this->assertSame(0, $reply->fresh()->likes_count);
    }
}
