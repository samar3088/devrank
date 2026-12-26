<?php

namespace Tests\Feature\Forum;

use App\Models\Like;
use App\Models\Reply;
use App\Models\Topic;
use App\Models\UserNotification;
use App\Services\AccountService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\Support\MakesForum;
use Tests\Support\MakesUsers;
use Tests\TestCase;

/** Reporting, hiding, restoring and deleting, and what that does to points. */
class ForumModerationTest extends TestCase
{
    use MakesForum, MakesUsers;

    public function test_any_signed_in_person_can_report_and_admins_are_told_once(): void
    {
        $admin = $this->user('super_admin');
        $topic = $this->topic($this->user());
        $reply = $this->reply($this->user(), $topic);

        foreach (['company', 'candidate', 'candidate'] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->post("/forum/reply/{$reply->id}/report", ['reason' => 'QA Test spam'])->assertSessionHas('success');
            $this->actingAs($user)->post("/forum/reply/{$reply->id}/report", ['reason' => 'QA Test again'])->assertSessionHas('success');
            $this->actingAs($user)->post("/forum/{$topic->id}/report", ['reason' => 'QA Test rude'])->assertSessionHas('success');
        }

        $this->assertSame(6, DB::table('forum_reports')->count());
        $this->assertSame(2, UserNotification::where('user_id', $admin->id)->where('type', 'moderation')->count());
        // A report alone hides nothing.
        $this->assertSame('visible', $reply->fresh()->status);
    }

    public function test_reports_that_make_no_sense_are_refused(): void
    {
        $author = $this->user();
        $topic  = $this->topic($this->user());
        $reply  = $this->reply($author, $topic);

        $this->actingAs($author)->post("/forum/reply/{$reply->id}/report", ['reason' => 'my own'])->assertForbidden();
        $this->actingAs($topic->user)->post("/forum/{$topic->id}/report", ['reason' => 'my own'])->assertForbidden();
        $user = $this->user();
        $this->actingAs($user)->post("/forum/reply/{$reply->id}/report", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($user)->post("/forum/reply/{$reply->id}/report", ['reason' => str_repeat('a', 501)])->assertSessionHasErrors('reason');
        $reply->update(['status' => 'moderated']);
        $this->actingAs($user)->post("/forum/reply/{$reply->id}/report", ['reason' => 'hidden'])->assertNotFound();
        $this->post('/logout');
        $this->post("/forum/{$topic->id}/report", ['reason' => 'guest'])->assertRedirect();
        $this->assertSame(0, DB::table('forum_reports')->count());
    }

    public function test_an_admin_hides_restores_and_deletes_an_answer_and_the_points_follow(): void
    {
        [$author, $topic, $reply] = $this->likedAndAccepted();
        $act = fn (string $action) => $this->actingAs($this->user($action === 'delete' ? 'super_admin' : 'sub_admin'))->post("/admin/moderation/{$reply->id}", ['action' => $action])->assertSessionHas('success');
        $sees = fn () => $this->get("/forum/{$topic->slug}")->viewData('page')['props']['replies']['total'];
        $this->assertSame(165, $author->fresh()->total_rank_score);

        foreach ([1, 2] as $_) {   // pressing twice changes nothing more
            $act('hide');
            $this->assertSame(100, $author->fresh()->total_rank_score);
            $this->assertSame(0, $topic->fresh()->replies_count);
            $this->assertSame(0, $sees());
        }
        foreach ([1, 2] as $_) {
            $act('restore');
            $this->assertSame(165, $author->fresh()->total_rank_score);
            $this->assertSame(1, $topic->fresh()->replies_count);
        }
        $act('hide');
        $act('delete');
        $this->assertSame(100, $author->fresh()->total_rank_score);
        $this->assertSoftDeleted($reply);
        $this->assertSame(0, $topic->fresh()->replies_count);
    }

    public function test_deleting_your_answer_takes_back_all_it_earned(): void
    {
        [$author, , $reply] = $this->likedAndAccepted();

        $this->actingAs($author)->delete("/forum/reply/{$reply->id}")->assertSessionHas('success');
        $this->assertSame(100, $author->fresh()->total_rank_score);
    }

    public function test_a_hidden_accepted_answer_gives_way_to_a_new_one(): void
    {
        [$author, $topic, $reply] = $this->likedAndAccepted();
        $admin = $this->user('super_admin');
        $this->actingAs($admin)->post("/admin/moderation/{$reply->id}", ['action' => 'hide']);
        $this->get('/forum')->assertInertia(fn (Page $page) => $page->where('topics.data.0.is_solved', false));
        $this->get('/forum?filters[]=solved')->assertInertia(fn (Page $page) => $page->has('topics.data', 0));

        $other = $this->reply($this->user(), $topic);
        $this->actingAs($topic->user)->post("/forum/{$topic->id}/accept/{$other->id}");
        $this->assertSame(100, $author->fresh()->total_rank_score);
        $this->assertSame(55, $other->user->fresh()->total_rank_score);

        $this->actingAs($admin)->post("/admin/moderation/{$reply->id}", ['action' => 'restore']);
        $this->assertFalse($reply->fresh()->is_accepted);
        $this->assertSame(115, $author->fresh()->total_rank_score);
    }

    /** An author with 100 points of their own whose answer earned 65 more: posted, liked, accepted. */
    private function likedAndAccepted(): array
    {
        $author = $this->user();
        $author->forceFill(['total_rank_score' => 100])->save();
        $topic = $this->topic($this->user());
        $reply = $this->reply($author, $topic);
        $this->actingAs($author)->post("/forum/reply/{$reply->id}/like");   // own like: worth nothing
        $this->actingAs($topic->user)->post("/forum/reply/{$reply->id}/like");
        $this->actingAs($topic->user)->post("/forum/{$topic->id}/accept/{$reply->id}");
        $this->assertSame(2, Like::count());

        return [$author, $topic, $reply];
    }

    public function test_the_queue_shows_reported_and_hidden_answers_until_they_are_handled(): void
    {
        $admin = $this->user('super_admin');
        $topic = $this->topic($this->user());
        [$reported, $hidden, $fine] = [$this->reply($this->user(), $topic), $this->reply($this->user(), $topic), $this->reply($this->user(), $topic)];
        $reporter = $this->user();
        $this->actingAs($reporter)->post("/forum/reply/{$reported->id}/report", ['reason' => 'QA Test spam']);
        $this->actingAs($reporter)->post("/forum/{$topic->id}/report", ['reason' => 'QA Test topic report']);
        $this->actingAs($admin)->post("/admin/moderation/{$hidden->id}", ['action' => 'hide']);

        $page = $this->actingAs($admin)->get('/admin/moderation')->assertOk()->viewData('page')['props'];
        $rows = collect($page['replies']['data'])->keyBy('id');
        $this->assertEqualsCanonicalizing([$reported->id, $hidden->id], $rows->keys()->all());
        $this->assertSame(['QA Test spam'], $rows[$reported->id]['reasons']);
        $this->assertStringNotContainsString('<p>', $rows[$reported->id]['preview']);
        $this->assertSame(1, $page['reportedTopics']);
        // Who reported it stays private.
        $this->assertStringNotContainsString($reporter->email, json_encode($page['replies']));
        $this->assertArrayNotHasKey('reports', $rows[$reported->id]);
        $this->get('/admin/dashboard')->assertInertia(fn (Page $p) => $p->where('stats.flagged_replies', 3));

        $this->post("/admin/moderation/{$reported->id}", ['action' => 'restore']);   // "Keep"
        $this->post("/admin/moderation/{$hidden->id}", ['action' => 'delete']);
        $this->get('/admin/moderation')->assertInertia(fn (Page $p) => $p->has('replies.data', 0));
        $this->assertSame(1, DB::table('forum_reports')->count());
    }

    public function test_an_admin_manages_questions(): void
    {
        $admin = $this->user('sub_admin');
        $topic = $this->topic($this->user());
        $this->reply($this->user(), $topic);
        $this->actingAs($this->user())->post("/forum/{$topic->id}/report", ['reason' => 'QA Test topic report']);
        $act = fn (string $action) => $this->actingAs($admin)->post("/admin/topics/{$topic->id}", ['action' => $action]);
        $this->actingAs($admin)->get('/admin/topics?status=reported')
            ->assertInertia(fn (Page $page) => $page->has('topics.data', 1)->where('topics.data.0.reasons', ['QA Test topic report'])->missing('topics.data.0.body'));

        $act('pin')->assertSessionHas('success');
        $this->assertTrue($topic->fresh()->is_pinned);
        $act('unpin');
        $this->assertFalse($topic->fresh()->is_pinned);
        $act('close');
        $this->assertSame('closed', $topic->fresh()->status);
        $act('hide');
        $this->actingAs($this->user())->get("/forum/{$topic->slug}")->assertNotFound();
        $act('restore');
        $this->assertSame('closed', $topic->fresh()->status);
        $this->assertSame(0, DB::table('forum_reports')->count());
        $act('nonsense')->assertSessionHasErrors('action');
        $admin = $this->user('super_admin');
        $this->actingAs($admin)->post("/admin/topics/{$topic->id}", ['action' => 'delete']);
        $this->assertSoftDeleted($topic);
        $this->get('/admin/topics')->assertInertia(fn (Page $page) => $page->has('topics.data', 0));
    }

    public function test_only_admins_moderate(): void
    {
        $topic = $this->topic($this->user());
        $reply = $this->reply($this->user(), $topic);
        foreach (['candidate', 'company'] as $role) {
            $this->actingAs($this->user($role))->post("/admin/topics/{$topic->id}", ['action' => 'hide'])->assertForbidden();
            $this->post("/admin/moderation/{$reply->id}", ['action' => 'hide'])->assertForbidden();
        }
        $this->assertSame('open', $topic->fresh()->status);
    }

    public function test_a_question_others_answered_cannot_be_deleted_by_the_asker(): void
    {
        $owner = $this->user();
        $topic = $this->topic($owner);
        $this->reply($owner, $topic);
        $answer = $this->reply($this->user(), $topic);

        $this->actingAs($owner)->get("/forum/{$topic->slug}")->assertInertia(fn (Page $page) => $page->where('canDelete', false));
        $this->actingAs($owner)->delete("/forum/{$topic->id}")
            ->assertSessionHas('error', 'Other people have answered this question, so it can no longer be deleted.');
        $this->assertNotSoftDeleted($topic);

        $this->actingAs($answer->user)->delete("/forum/reply/{$answer->id}");
        $this->actingAs($owner)->get("/forum/{$topic->slug}")->assertInertia(fn (Page $page) => $page->where('canDelete', true));
        $this->actingAs($owner)->delete("/forum/{$topic->id}")->assertRedirect('/forum');
        $this->assertSoftDeleted($topic);
    }

    public function test_reports_and_question_text_are_in_the_download_and_reports_leave_with_the_account(): void
    {
        $user  = $this->user();
        $this->topic($user, ['body' => '<p>My QA Test question text</p>']);
        $other = $this->topic($this->user());
        $this->actingAs($user)->post("/forum/{$other->id}/report", ['reason' => 'QA Test my words']);

        $data = app(AccountService::class)->exportData($user);
        $this->assertSame('<p>My QA Test question text</p>', $data['forum_topics'][0]['body']);
        $this->assertSame('QA Test my words', $data['forum_reports'][0]['reason']);

        app(AccountService::class)->eraseAccount($user);
        $this->assertSame(0, DB::table('forum_reports')->count());
    }

    public function test_a_hidden_question_stays_hidden_until_restored_and_a_closed_one_stays_closed(): void
    {
        $topic = $this->topic($this->user(), ['status' => 'closed']);
        $admin = $this->user('super_admin');
        $act   = fn (string $action) => $this->actingAs($admin)->post("/admin/topics/{$topic->id}", ['action' => $action]);

        $act('hide');
        foreach (['close', 'open', 'hide'] as $action) {   // another admin's older page
            $act($action);
            $this->assertSame('moderated', $topic->fresh()->status, $action);
        }
        $act('restore');
        $this->assertSame('closed', $topic->fresh()->status);

        $act('open');
        $act('hide');
        $act('restore');
        $this->assertSame('open', $topic->fresh()->status);
    }

    public function test_hiding_a_question_settles_its_reports_and_admins_can_still_read_it(): void
    {
        $topic = $this->topic($this->user());
        $admin = $this->user('super_admin');
        $this->actingAs($this->user())->post("/forum/{$topic->id}/report", ['reason' => 'QA Test rude']);
        $this->actingAs($admin)->get('/admin/moderation')->assertInertia(fn (Page $page) => $page->where('reportedTopics', 1));

        $this->post("/admin/topics/{$topic->id}", ['action' => 'hide']);
        $this->get('/admin/moderation')->assertInertia(fn (Page $page) => $page->where('reportedTopics', 0));
        $this->get('/admin/topics?status=reported')->assertInertia(fn (Page $page) => $page->has('topics.data', 0));
        $this->get('/admin/topics?status=moderated')->assertInertia(fn (Page $page) => $page->where('topics.data.0.reasons', ['QA Test rude']));

        $this->get("/forum/{$topic->slug}")->assertOk();
        $this->actingAs($topic->user)->get("/forum/{$topic->slug}")->assertNotFound();
        $this->actingAs($this->user('company'))->get("/forum/{$topic->slug}")->assertNotFound();
    }

    public function test_only_an_admin_allowed_to_delete_can_delete_a_question(): void
    {
        $topic = $this->topic($this->user());
        $this->actingAs($this->user('sub_admin'))->post("/admin/topics/{$topic->id}", ['action' => 'delete'])->assertForbidden();
        $this->assertNotSoftDeleted($topic);
        $this->post("/admin/topics/{$topic->id}", ['action' => 'hide'])->assertSessionHas('success');
    }

    public function test_keep_on_an_older_page_does_not_show_a_hidden_post_again(): void
    {
        $topic = $this->topic($this->user());
        $reply = $this->reply($this->user(), $topic);
        foreach ([[$reply, "/admin/moderation/{$reply->id}"], [$topic, "/admin/topics/{$topic->id}"]] as [$post, $address]) {
            $post->reports()->create(['user_id' => $this->user()->id, 'reason' => 'QA Test report']);
            $this->actingAs($this->user('sub_admin'))->post($address, ['action' => 'hide']);
            $this->post($address, ['action' => 'keep'])->assertSessionHas('success');
            $this->assertSame('moderated', $post->fresh()->status);
            $this->assertSame(1, $post->reports()->count());

            $this->post($address, ['action' => 'restore']);
            $post->reports()->create(['user_id' => $this->user()->id, 'reason' => 'QA Test report']);
            $this->post($address, ['action' => 'keep'])->assertSessionHas('success');
            $this->assertSame(0, $post->reports()->count());
        }
    }

    public function test_only_an_admin_allowed_to_delete_can_delete_an_answer(): void
    {
        $reply = $this->reply($this->user(), $this->topic($this->user()));
        $this->actingAs($this->user('sub_admin'))->post("/admin/moderation/{$reply->id}", ['action' => 'delete'])->assertForbidden();
        $this->assertNotSoftDeleted($reply);
        $this->post("/admin/moderation/{$reply->id}", ['action' => 'hide'])->assertSessionHas('success');
    }

    public function test_hidden_posts_leave_the_profile_the_ranking_and_the_badge_page(): void
    {
        [$author, $topic, $reply] = $this->likedAndAccepted();
        $own = $this->topic($author);
        $figures = function () use ($author) {
            $leader = app(\App\Services\LeaderboardService::class)->getCandidates('', [])->firstWhere('id', $author->id);
            $stats  = app(\App\Services\DashboardService::class)->getCandidateStats($author->fresh());
            $verify = app(\App\Services\CredentialService::class)->verifyData($author->fresh());

            return [$leader->replies_count, $leader->topics_count, $stats['accepted_answers'], $stats['total_topics'], $verify['audit']['accepted_answers'], $verify['audit']['topics']];
        };
        $answers = fn () => $this->get("/candidate/{$author->id}")->viewData('page')['props'];
        $this->assertSame([1, 1, 1, 1, 1, 1], $figures());

        $topic->update(['status' => 'moderated']);
        $this->assertStringNotContainsString($topic->slug, json_encode($answers()));
        $topic->update(['status' => 'open']);
        $this->assertStringContainsString($topic->slug, json_encode($answers()));

        $reply->fresh()->update(['status' => 'moderated']);
        $own->update(['status' => 'moderated']);
        $this->assertSame([0, 0, 0, 0, 0, 0], $figures());
    }

    public function test_a_like_or_accept_that_arrives_while_an_answer_is_hidden_earns_nothing(): void
    {
        $topic   = $this->topic($this->user());
        $author  = $this->user();
        $late    = $this->reply($author, $topic);   // as the late request read it: visible
        $before  = $author->fresh()->total_rank_score;
        Reply::whereKey($late->id)->update(['status' => 'moderated']);

        $forum = app(\App\Services\ForumService::class);
        $forum->toggleLike($this->user(), $late);
        $this->assertFalse($forum->acceptReply($topic, $late));
        $this->assertSame($before, $author->fresh()->total_rank_score);
        $this->assertSame(0, Like::count());
        $this->assertFalse($late->fresh()->is_accepted);
    }

    public function test_the_queue_shows_the_picture_of_an_answer(): void
    {
        $reply = $this->reply($this->user(), $this->topic($this->user()), '<p><img src="/storage/forum-images/qa.png"></p>');
        $this->actingAs($this->user('company'))->post("/forum/reply/{$reply->id}/report", ['reason' => 'QA Test picture']);
        $this->actingAs($this->user('super_admin'))->get('/admin/moderation')
            ->assertInertia(fn (Page $page) => $page->where('replies.data.0.pictures', ['/storage/forum-images/qa.png']));
    }

    public function test_a_small_change_to_a_category_name_keeps_its_address(): void
    {
        $category = $this->category(['slug' => 'web-development', 'name' => 'Web development']);
        $this->actingAs($this->user('super_admin'))->put("/admin/categories/{$category->id}", ['name' => 'Web Development'])->assertSessionHasNoErrors();
        $this->assertSame(['Web Development', 'web-development'], [$category->fresh()->name, $category->fresh()->slug]);
    }
}
