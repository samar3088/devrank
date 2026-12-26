<?php

namespace Tests\Feature\Forum;

use App\Models\Reply;
use App\Models\Tag;
use App\Models\Topic;
use App\Services\ForumService;
use App\Services\TagRankingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\Support\MakesForum;
use Tests\Support\MakesUsers;
use Tests\TestCase;

/** What the forum pages send: the right numbers, only the needed fields, in pages. */
class ForumPagesTest extends TestCase
{
    use MakesForum, MakesUsers;

    private function answer(Topic $topic, array $attrs = []): Reply
    {
        $reply = new Reply(['topic_id' => $topic->id, 'body' => self::ANSWER, 'status' => 'visible']);
        $reply->forceFill($attrs + ['user_id' => $this->user()->id])->save();

        return $reply;
    }

    public function test_a_new_question_without_answers_comes_before_older_talk(): void
    {
        $owner = $this->user();
        $order = fn () => collect($this->get('/forum')->viewData('page')['props']['topics']['data'])->pluck('id')->all();

        $this->travelTo(now()->subDays(5));
        $pinned = $this->topic($owner, ['is_pinned' => true]);
        $old    = $this->topic($owner);
        $this->travel(2)->days();
        $this->reply($this->user(), $old);
        $this->travel(1)->days();
        $this->actingAs($owner)->post('/forum', $this->question())->assertSessionHasNoErrors();
        $new = Topic::latest('id')->first();
        $this->assertSame([$pinned->id, $new->id, $old->id], $order());

        // An answer brings the older question up again.
        $this->travel(1)->days();
        $this->reply($this->user(), $old);
        $this->assertSame([$pinned->id, $old->id, $new->id], $order());
    }

    public function test_questions_from_before_get_their_place_from_the_day_they_were_asked(): void
    {
        $topic = $this->topic($this->user());
        DB::table('topics')->where('id', $topic->id)->update(['created_at' => '2026-10-02 08:00:00', 'last_reply_at' => null]);
        (require database_path('migrations/2026_12_26_000001_fill_topics_last_reply_at.php'))->up();
        $this->assertSame('2026-10-02 08:00:00', DB::table('topics')->where('id', $topic->id)->value('last_reply_at'));
    }

    public function test_blocked_people_are_not_top_contributors(): void
    {
        $this->user('candidate', ['total_rank_score' => 900, 'is_active' => false]);
        $active = $this->user('candidate', ['total_rank_score' => 100]);

        $this->get('/forum')->assertInertia(fn (Page $page) => $page->has('topContributors', 1)->where('topContributors.0.id', $active->id));
    }

    public function test_every_count_leaves_out_what_visitors_cannot_see(): void
    {
        $topic = $this->topic($this->user());
        $this->topic($this->user(), ['status' => 'moderated']);
        $this->reply($this->user(), $topic);
        $hidden = $this->reply($this->user(), $topic);
        $this->actingAs($this->user('super_admin'))->post("/admin/moderation/{$hidden->id}", ['action' => 'hide']);

        $this->get('/forum')->assertInertia(fn (Page $page) => $page
            ->where('topics.data.0.replies_count', 1)->where('categories.0.topics_count', 1));
        $this->get("/forum/{$topic->slug}")->assertInertia(fn (Page $page) => $page
            ->where('topic.replies_count', 1)->where('replies.total', 1)->has('replies.data', 1));
    }

    public function test_the_tags_page_counts_the_waiting_ones(): void
    {
        foreach (['a', 'b'] as $n) {
            Tag::create(['name' => "qa-$n", 'slug' => "qa-$n", 'status' => 'pending']);
        }
        $this->actingAs($this->user('super_admin'))->get('/admin/tags')
            ->assertInertia(fn (Page $page) => $page->where('stats.pending_tags', 2));
    }

    public function test_visitors_get_no_internal_fields(): void
    {
        $topic = $this->topic($this->user());
        $this->reply($this->user(), $topic);

        $row = $this->get('/forum')->viewData('page')['props']['topics']['data'][0];
        $this->assertArrayNotHasKey('body', $row);
        $answer = $this->get("/forum/{$topic->slug}")->viewData('page')['props']['replies']['data'][0];
        foreach (['points_awarded', 'moderation_reason', 'ai_score', 'status'] as $field) {
            $this->assertArrayNotHasKey($field, $answer);
        }
    }

    public function test_answers_come_in_pages_and_a_new_one_is_shown_after_posting(): void
    {
        $topic = $this->topic($this->user());
        $first = $this->answer($topic, ['is_accepted' => true]);
        foreach (range(1, 20) as $_) {
            $this->answer($topic);
        }
        $this->get("/forum/{$topic->slug}")->assertInertia(fn (Page $page) => $page
            ->has('replies.data', 20)->where('replies.total', 21)->where('replies.data.0.id', $first->id));

        $author = $this->user();
        $response = $this->actingAs($author)->post("/forum/{$topic->id}/reply", ['body' => self::ANSWER]);
        $new = Reply::latest('id')->first();
        $response->assertRedirect("/forum/{$topic->slug}?page=2#answer-{$new->id}");
        $this->get("/forum/{$topic->slug}?page=2")->assertInertia(fn (Page $page) => $page
            ->has('replies.data', 2)->where('replies.data.1.id', $new->id));
        // A page that no longer exists goes back to the first one.
        $this->get("/forum/{$topic->slug}?page=9")->assertRedirect("/forum/{$topic->slug}");
    }

    public function test_hot_means_three_other_people_answered_this_week(): void
    {
        $owner = $this->user();
        $hot   = $this->topic($owner, ['title' => 'QA hot']);
        $quiet = $this->topic($owner, ['title' => 'QA quiet']);
        $old   = $this->topic($owner, ['title' => 'QA old']);
        $same  = $this->user();
        foreach (range(1, 3) as $_) {
            $this->answer($hot);
            $this->answer($quiet, ['user_id' => $same->id]);
            $this->answer($old, ['created_at' => now()->subDays(8)]);
        }

        $this->get('/forum?filters[]=hot')->assertInertia(fn (Page $page) => $page
            ->has('topics.data', 1)->where('topics.data.0.id', $hot->id)->where('topics.data.0.is_hot', true));
        $this->get("/forum/{$hot->slug}")->assertInertia(fn (Page $page) => $page->where('topic.is_hot', true));
        $this->get("/forum/{$quiet->slug}")->assertInertia(fn (Page $page) => $page->where('topic.is_hot', false));
    }

    public function test_a_category_opened_by_name_is_the_same_as_by_number(): void
    {
        $this->topic($this->user());
        foreach (['qa-test', (string) $this->category()->id] as $value) {
            $this->get("/forum?category=$value")->assertInertia(fn (Page $page) => $page
                ->has('topics.data', 1)->where('filters.category', $this->category()->id));
        }
        $this->get('/forum?category=no-such')->assertInertia(fn (Page $page) => $page->has('topics.data', 0));
    }

    public function test_every_approved_tag_is_offered(): void
    {
        Tag::insert(array_map(fn ($i) => ['name' => "qa $i", 'slug' => "qa-$i", 'status' => 'approved'], range(1, 60)));

        $this->actingAs($this->user())->get('/forum/create')->assertInertia(fn (Page $page) => $page->has('tags', 60));
    }

    public function test_the_pages_need_the_same_number_of_queries_for_many_rows(): void
    {
        $count = function (string $url): int {
            Cache::flush();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();

            return count(DB::getQueryLog());
        };
        $topic = $this->topic($this->user());
        $this->answer($topic);
        $this->answer($topic);
        $few = [$count('/forum'), $count("/forum/{$topic->slug}")];
        foreach (range(1, 12) as $_) {
            $this->answer($this->topic($this->user()));
            $this->answer($topic);
        }
        $this->assertSame($few, [$count('/forum'), $count("/forum/{$topic->slug}")]);
    }

    public function test_skill_places_count_people_with_more_likes(): void
    {
        $tag   = Tag::create(['name' => 'qa-skill', 'slug' => 'qa-skill', 'status' => 'approved']);
        $topic = $this->topic($this->user());
        $topic->tags()->attach($tag->id);
        $people = collect([5, 9, 0, 5])->map(fn ($likes) => $this->answer($topic, ['likes_count' => $likes])->user_id);
        $this->answer($topic, ['likes_count' => 50, 'status' => 'moderated']);

        $places = $people->map(fn ($id) => app(TagRankingService::class)->forCandidate($id)[0]['rank'])->all();
        $this->assertSame([2, 1, 4, 2], $places);
    }

    public function test_the_list_is_read_in_order_from_an_index(): void
    {
        foreach (range(1, 60) as $i) {
            Topic::insert(['user_id' => $this->topic($owner ??= $this->user())->user_id, 'category_id' => $this->category()->id, 'title' => "QA $i", 'slug' => "qa-bulk-$i", 'body' => 'x', 'status' => 'open', 'last_reply_at' => now(), 'created_at' => now()]);
        }
        DB::statement('ANALYZE TABLE topics');
        DB::enableQueryLog();
        app(ForumService::class)->getTopics('', null, [], '');
        $list = collect(DB::getQueryLog())->first(fn ($q) => str_contains($q['query'], 'order by') && str_contains($q['query'], '`topics`'));
        $plan = DB::select('explain '.$list['query'], $list['bindings'])[0];
        $this->assertStringNotContainsString('filesort', (string) $plan->Extra);
    }
}
