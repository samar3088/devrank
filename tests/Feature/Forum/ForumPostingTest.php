<?php

namespace Tests\Feature\Forum;

use App\Models\Category;
use App\Models\Reply;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\UserNotification;
use App\Services\ForumService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\Support\MakesForum;
use Tests\Support\MakesUsers;
use Tests\TestCase;

/** Asking, answering, liking and accepting: refusals, double clicks and wording. */
class ForumPostingTest extends TestCase
{
    use MakesForum, MakesUsers;

    // ── Double clicks ─────────────────────────────────────────────
    public function test_the_same_answer_or_question_sent_twice_is_saved_once(): void
    {
        $author = $this->user();
        $topic  = $this->topic($this->user());

        foreach ([1, 2] as $_) {
            $this->actingAs($author)->post("/forum/{$topic->id}/reply", ['body' => self::ANSWER])->assertSessionHasNoErrors();
            $this->actingAs($author)->post('/forum', $this->question())->assertSessionHasNoErrors();
        }

        $this->assertSame(1, Reply::count());
        $this->assertSame(1, $topic->fresh()->replies_count);
        $this->assertSame(5, $author->fresh()->total_rank_score);
        $this->assertSame(1, Topic::where('user_id', $author->id)->count());
        $this->assertSame(1, UserNotification::where('type', 'new_reply')->count());
    }

    public function test_an_answer_deleted_twice_takes_the_points_once(): void
    {
        $owner  = $this->user();
        $author = $this->user();
        $author->forceFill(['total_rank_score' => 500])->save();
        $topic  = $this->topic($owner);
        $reply  = $this->reply($author, $topic);
        $this->reply($this->user(), $topic);
        $this->actingAs($owner)->post("/forum/{$topic->id}/accept/{$reply->id}");
        $this->assertSame(555, $author->fresh()->total_rank_score);

        // Both requests loaded the answer before either deleted it.
        $first = Reply::find($reply->id);
        $second = Reply::find($reply->id);
        app(ForumService::class)->deleteReply($first);
        app(ForumService::class)->deleteReply($second);

        $this->assertSame(500, $author->fresh()->total_rank_score);
        $this->assertSame(1, $topic->fresh()->replies_count);
    }

    public function test_likes_and_accepts_wait_for_each_other(): void
    {
        $owner = $this->user();
        $topic = $this->topic($owner);
        $reply = $this->reply($this->user(), $topic);

        DB::enableQueryLog();
        $this->actingAs($owner)->post("/forum/reply/{$reply->id}/like");
        $this->assertTrue($this->locked('replies'), 'the like does not lock the answer');

        DB::flushQueryLog();
        $this->actingAs($owner)->post("/forum/{$topic->id}/accept/{$reply->id}");
        $this->assertTrue($this->locked('topics'), 'accepting does not lock the question');
    }

    private function locked(string $table): bool
    {
        return collect(DB::getQueryLog())->contains(fn ($q) => str_contains($q['query'], "from `$table`") && str_ends_with($q['query'], 'for update'));
    }

    // ── Refused politely, never a server error ────────────────────
    public function test_odd_addresses_open_the_plain_list(): void
    {
        $this->topic($this->user());

        foreach (['search[]=a', 'category[]=1', 'tag[]=1', 'filters[a][]=x', 'filters=x', 'page[]=2'] as $query) {
            $this->get("/forum?$query")->assertOk()->assertInertia(fn (Page $page) => $page->has('topics.data', 1));
        }

        $admin = $this->user('super_admin');
        foreach (['topics', 'moderation', 'tags', 'users', 'companies', 'jobs', 'profile-logs'] as $list) {
            $this->actingAs($admin)->get("/admin/$list?search[]=a&status[]=b")->assertOk();
        }
    }

    public function test_text_that_is_a_list_or_too_long_is_refused(): void
    {
        $user  = $this->user();
        $topic = $this->topic($this->user());
        $long  = '<p>'.str_repeat('long text ', 7000).'</p>';

        foreach ([['a'], $long] as $body) {
            $this->actingAs($user)->post('/forum', $this->question(['body' => $body]))->assertSessionHasErrors('body');
            $this->actingAs($user)->post("/forum/{$topic->id}/reply", ['body' => $body])->assertSessionHasErrors('body');
        }
        $this->assertSame(1, Topic::count());
        $this->assertSame(0, Reply::count());
    }

    public function test_every_title_gets_an_address_that_opens(): void
    {
        $user = $this->user();
        foreach (['Abc clash here', 'Abc clash here!!!', 'Abc clash here???', 'Create!!!!!', '日本語のタイトルの質問です。長い', str_repeat('long title ', 23).'e'] as $title) {
            $this->actingAs($user)->post('/forum', $this->question(['title' => $title]))->assertSessionHasNoErrors();
            $topic = Topic::latest('id')->first();
            $this->assertSame($title, $topic->title);
            $this->assertMatchesRegularExpression('/^[a-z0-9]/', $topic->slug);
            $this->get("/forum/{$topic->slug}")->assertOk()
                ->assertInertia(fn (Page $page) => $page->component('Forum/Topic')->where('topic.id', $topic->id));
        }
        $this->assertSame(6, Topic::distinct()->count('slug'));
    }

    public function test_category_names_and_order_are_checked(): void
    {
        $admin = $this->user('super_admin');
        $post  = fn (array $data) => $this->actingAs($admin)->post('/admin/categories', $data);

        $post(['name' => 'QA Test A', 'sort_order' => 99999999999])->assertSessionHasErrors('sort_order');
        $post(['name' => 'QA Test A'])->assertSessionHasNoErrors();
        $post(['name' => 'QA Test A'])->assertSessionHasErrors('name');
        $post(['name' => '???'])->assertSessionHasNoErrors();
        $this->assertMatchesRegularExpression('/^category/', Category::where('name', '???')->value('slug'));

        // Saving a category without renaming it is not a clash with itself.
        $category = Category::where('name', 'QA Test A')->first();
        $this->actingAs($admin)->put("/admin/categories/{$category->id}", ['name' => 'QA Test A', 'sort_order' => 3])->assertSessionHasNoErrors();
        $this->assertSame(3, $category->fresh()->sort_order);
    }

    public function test_closed_and_hidden_things_take_nothing_new(): void
    {
        $user   = $this->user();
        $closed = $this->topic($this->user(), ['status' => 'closed']);
        $hidden = $this->topic($this->user(), ['status' => 'moderated']);

        $this->actingAs($user)->post("/forum/{$closed->id}/reply", ['body' => self::ANSWER])
            ->assertSessionHas('error', 'This question is closed. It takes no new answers.');
        $this->actingAs($user)->post("/forum/{$hidden->id}/reply", ['body' => self::ANSWER])->assertNotFound();
        $this->assertSame(0, Reply::count());

        $owner = $this->user();
        $topic = $this->topic($owner);
        $reply = $this->reply($this->user(), $topic);
        $reply->update(['status' => 'moderated']);
        $this->actingAs($user)->post("/forum/reply/{$reply->id}/like")->assertNotFound();
        $this->actingAs($owner)->post("/forum/{$topic->id}/accept/{$reply->id}")->assertNotFound();
        $this->actingAs($reply->user)->put("/forum/reply/{$reply->id}", ['body' => self::ANSWER])->assertNotFound();
    }

    public function test_only_categories_and_tags_on_offer_are_accepted(): void
    {
        $user     = $this->user();
        $off      = $this->category(['slug' => 'qa-off', 'name' => 'QA off', 'is_active' => false]);
        $deleted  = $this->category(['slug' => 'qa-gone', 'name' => 'QA gone']);
        $deleted->delete();
        $rejected = Tag::create(['name' => 'qa-no', 'slug' => 'qa-no', 'status' => 'rejected']);

        foreach ([$off, $deleted] as $category) {
            $this->actingAs($user)->post('/forum', $this->question(['category_id' => $category->id]))->assertSessionHasErrors('category_id');
        }
        $this->actingAs($user)->post('/forum', $this->question(['tags' => [$rejected->id]]))->assertSessionHasErrors('tags.0');
        $this->actingAs($user)->post('/forum', $this->question(['category_id' => ['a']]))->assertSessionHasErrors('category_id');
        $this->assertSame(0, Topic::count());
    }

    public function test_empty_looking_answers_are_refused_and_a_picture_is_enough(): void
    {
        $user  = $this->user();
        $topic = $this->topic($this->user());

        foreach ([str_repeat('&nbsp;', 20), '<p>'.str_repeat("\u{200B}", 20).'</p>', '<script>alert("a long script text")</script>', '<img src="https://example.test/a.png">'] as $body) {
            $this->actingAs($user)->post("/forum/{$topic->id}/reply", ['body' => $body])->assertSessionHasErrors('body');
        }
        $this->assertSame(0, Reply::count());

        $picture = '<img src="/storage/forum-images/qa.png" alt="" />';
        $this->actingAs($user)->post("/forum/{$topic->id}/reply", ['body' => $picture])->assertSessionHasNoErrors();
        $this->assertStringContainsString('/storage/forum-images/qa.png', Reply::first()->body);
        // A question still needs words.
        $this->actingAs($user)->post('/forum', $this->question(['body' => $picture]))->assertSessionHasErrors('body');
    }

    public function test_only_our_own_pictures_stay_in_a_post(): void
    {
        config()->set('app.url', 'https://devrank.test');
        $body = '<p>A useful answer with pictures</p>'
            .'<img src="https://spy.example.test/p.png" alt="a">'
            .'<img src="https://devrank.test/storage/forum-images/own.png" alt="b">'
            .'<img src="/storage/forum-images/rel.png" alt="c">'
            .'<img src="/auth/github/redirect" alt="d">'
            .'<img src="//spy.example.test/storage/forum-images/e.png" alt="e">';
        $saved = $this->reply($this->user(), $this->topic($this->user()), $body)->body;

        $this->assertSame(2, substr_count($saved, '<img'));
        $this->assertStringContainsString('own.png', $saved);
        $this->assertStringContainsString('rel.png', $saved);
        $this->assertStringNotContainsString('spy.example', $saved);
    }

    // ── Wording ───────────────────────────────────────────────────
    public function test_only_a_changed_text_counts_as_edited(): void
    {
        $owner = $this->user();
        $topic = $this->topic($owner);
        $reply = $this->reply($this->user(), $topic);
        $edited = fn () => $this->get("/forum/{$topic->slug}")->viewData('page')['props']['replies']['data'][0]['edited_at'];

        $this->travel(5)->minutes();
        $this->actingAs($owner)->post("/forum/reply/{$reply->id}/like");
        $this->actingAs($owner)->post("/forum/{$topic->id}/accept/{$reply->id}");
        $this->assertNull($edited());

        $this->actingAs($reply->user)->put("/forum/reply/{$reply->id}", ['body' => '<p>A better QA Test answer</p>'])->assertSessionHasNoErrors();
        $this->assertNotNull($edited());
    }

    public function test_accepting_says_what_happened_and_tells_the_author_once(): void
    {
        $owner = $this->user();
        $topic = $this->topic($owner);
        $reply = $this->reply($this->user(), $topic);
        $press = fn () => $this->actingAs($owner)->post("/forum/{$topic->id}/accept/{$reply->id}");

        $press()->assertSessionHas('success', 'Answer marked as accepted.');
        $press()->assertSessionHas('success', 'This answer is no longer marked as accepted.');
        $press()->assertSessionHas('success', 'Answer marked as accepted.');
        $this->assertSame(1, UserNotification::where('type', 'answer_accepted')->count());
    }

    // ── Changing a question ───────────────────────────────────────
    public function test_the_asker_can_change_the_question_and_nobody_else(): void
    {
        $owner = $this->user();
        $topic = $this->topic($owner, ['slug' => 'qa-stays']);
        $tag   = Tag::create(['name' => 'qa-tag', 'slug' => 'qa-tag', 'status' => 'approved']);
        $new   = $this->question(['title' => 'QA Test changed title', 'tags' => [$tag->id], 'body' => '<p>The changed QA Test question text is here.</p><script>x</script>']);

        $this->actingAs($this->user())->get("/forum/{$topic->id}/edit")->assertForbidden();
        $this->actingAs($this->user())->put("/forum/{$topic->id}", $new)->assertForbidden();

        $this->actingAs($owner)->get("/forum/{$topic->id}/edit")->assertOk()
            ->assertInertia(fn (Page $page) => $page->component('Forum/Create')->where('topic.title', 'QA Test topic')->where('topic.body', '<p>QA Test body</p>'));
        $this->actingAs($owner)->put("/forum/{$topic->id}", $new)->assertRedirect('/forum/qa-stays');

        $topic->refresh();
        $this->assertSame('QA Test changed title', $topic->title);
        $this->assertSame('<p>The changed QA Test question text is here.</p>', $topic->body);
        $this->assertSame([$tag->id], $topic->tags->pluck('id')->all());
        $this->assertNotNull($topic->edited_at);
    }

    public function test_a_question_in_a_category_switched_off_can_still_be_changed(): void
    {
        $owner = $this->user();
        $topic = $this->topic($owner);
        $this->category()->update(['is_active' => false]);

        $this->actingAs($owner)->put("/forum/{$topic->id}", $this->question(['title' => 'QA Test changed title']))->assertSessionHasNoErrors();
        $this->assertSame('QA Test changed title', $topic->fresh()->title);
    }

    public function test_a_corrected_question_with_the_same_title_is_not_thrown_away(): void
    {
        $this->actingAs($this->user());
        $this->post('/forum', $this->question())->assertSessionHasNoErrors();
        $this->post('/forum', $this->question(['body' => '<p>The corrected QA Test text, also longer than thirty characters.</p>']))->assertSessionHasNoErrors();
        $this->assertSame(2, \App\Models\Topic::count());
    }
}
