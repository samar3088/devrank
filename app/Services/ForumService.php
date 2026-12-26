<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Like;
use App\Models\Reply;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ForumService
{
    public const ANSWERS_PER_PAGE = 20;

    // ── Categories ───────────────────────────────────────────────
    public function getCategories()
    {
        // Counted in one query: a count per category reads every question again and again.
        $counts = Topic::listed()->selectRaw('category_id, COUNT(*) as total')->groupBy('category_id')->pluck('total', 'category_id');

        return Category::where('is_active', true)
            ->orderBy('sort_order')
            ->get(['id', 'name', 'slug', 'icon', 'color', 'description'])
            ->each(fn ($category) => $category->setAttribute('topics_count', (int) ($counts[$category->id] ?? 0)))
            ->sortByDesc('topics_count')
            ->values();
    }

    /** The id of a category given by id (sidebar) or slug (link); 0 when there is none, null for "all". */
    public function categoryId(string $value): ?int
    {
        if ($value === '') {
            return null;
        }

        return (int) Category::where(ctype_digit($value) ? 'id' : 'slug', $value)->value('id');
    }

    // ── Tags ─────────────────────────────────────────────────────
    public function getTrendingTags(int $limit = 10)
    {
        // The order changes slowly: refresh every 10 minutes.
        return Cache::remember("forum.trending-tags.{$limit}", 600, function () use ($limit) {
            // Leaving out the few hidden and deleted questions is much faster than opening every visible one.
            $counts = DB::table('topic_tag')
                ->whereNotIn('topic_id', Topic::withTrashed()->select('id')
                    ->where(fn ($q) => $q->where('status', 'moderated')->orWhereNotNull('deleted_at')))
                ->selectRaw('tag_id, COUNT(*) as topics_count')
                ->groupBy('tag_id');

            return Tag::approved()
                ->leftJoinSub($counts, 'used', 'used.tag_id', '=', 'tags.id')
                ->orderByDesc('used.topics_count')
                ->orderBy('tags.name')
                ->limit($limit)
                ->get(['tags.id', 'tags.name', 'tags.slug'])
                ->toArray();
        });
    }

    public function getApprovedTags()
    {
        return Tag::approved()->orderBy('name')->get(['id', 'name', 'slug']);
    }

    // ── Top contributors ─────────────────────────────────────────
    public function getTopContributors(int $limit = 5)
    {
        $people = User::whereHas('roles', fn ($q) => $q->where('name', 'candidate'))
            ->where('is_active', true)
            ->orderByDesc('total_rank_score')
            ->limit($limit)
            ->get(['id', 'name', 'total_rank_score', 'human_score', 'anonymous']);
        app(AnonymityService::class)->maskUsers($people);

        return $people;
    }

    // ── Topic listing ────────────────────────────────────────────
    public function getTopics(string $search, ?int $categoryId, array $filters, string $tag)
    {
        $hot = $this->hotTopicIds();

        $query = Topic::with([
            'user:id,name,anonymous',
            'category:id,name,slug,icon,color',
            'tags:id,name,slug',
        ])
        ->select(['id', 'user_id', 'category_id', 'title', 'slug', 'status', 'is_pinned', 'views_count', 'replies_count', 'likes_count', 'created_at'])
        // Solved = has an accepted answer (there is no accepted_reply_id column).
        ->withExists(['replies as is_solved' => fn ($q) => $q->visible()->where('is_accepted', true)])
        ->listed();

        if ($search !== '') {
            $query->whereAny(['title', 'body'], 'like', "%{$search}%");
        }

        if ($categoryId !== null) {
            $query->where('category_id', $categoryId);
        }

        // Trending-tag click → show only topics carrying that tag (by slug or id).
        if ($tag !== '') {
            $query->whereHas('tags', fn ($q) => $q->where(ctype_digit($tag) ? 'tags.id' : 'tags.slug', $tag));
        }

        // Content filters combine with OR — e.g. "Hot" + "Unanswered" shows topics
        // that are hot OR unanswered. (Grouped so it ANDs with search/category/tag.)
        $content = array_intersect($filters, ['pinned', 'hot', 'unanswered', 'solved']);
        if ($content) {
            $query->where(function ($q) use ($content, $hot) {
                foreach ($content as $f) {
                    match ($f) {
                        'pinned'     => $q->orWhere('is_pinned', true),
                        'hot'        => $q->orWhereIn('id', $hot),
                        'unanswered' => $q->orWhere('replies_count', 0),
                        'solved'     => $q->orWhereHas('replies', fn ($r) => $r->visible()->where('is_accepted', true)),
                    };
                }
            });
        }

        // Sort: "Latest" forces newest-first; otherwise pinned → newest activity.
        if (! in_array('latest', $filters, true)) {
            $query->orderByDesc('is_pinned')->orderByDesc('last_reply_at');
        }
        $query->orderByDesc('created_at')->orderByDesc('id');

        $topics = $query->paginate(15)->withQueryString();
        $topics->each(fn ($topic) => $topic->setAttribute('is_hot', in_array($topic->id, $hot, true)));
        app(AnonymityService::class)->maskUsers($topics->pluck('user'));

        return $topics;
    }

    /** Hot = at least three people other than the asker answered in the last seven days. Refreshed every 10 minutes. */
    private function hotTopicIds(): array
    {
        return Cache::remember('forum.hot-topics', 600, fn () => Reply::visible()
            ->join('topics', 'topics.id', '=', 'replies.topic_id')
            ->whereColumn('replies.user_id', '!=', 'topics.user_id')
            ->where('replies.created_at', '>=', now()->subDays(7))
            ->groupBy('replies.topic_id')
            ->havingRaw('COUNT(DISTINCT replies.user_id) >= 3')
            ->pluck('replies.topic_id')
            ->all());
    }

    // ── Single topic ─────────────────────────────────────────────
    /** $withHidden: admins can read a hidden question before they decide about it. */
    public function getTopic(string $slug, bool $withHidden = false): Topic
    {
        $topic = Topic::with([
            'user:id,name,anonymous',
            'category:id,name,slug,icon',
            'tags:id,name,slug',
        ])
        ->select(['id', 'user_id', 'category_id', 'title', 'slug', 'body', 'status', 'is_pinned', 'views_count', 'replies_count', 'created_at', 'edited_at'])
        ->when(! $withHidden, fn ($q) => $q->listed())
        ->where('slug', $slug)
        ->firstOrFail();
        app(AnonymityService::class)->maskUsers([$topic->user]);
        $topic->setAttribute('is_hot', in_array($topic->id, $this->hotTopicIds(), true));

        return $topic;
    }

    // ── Replies for a topic ──────────────────────────────────────
    public function getReplies(int $topicId, ?int $authUserId = null)
    {
        $replies = Reply::with(['user:id,name,total_rank_score,anonymous'])
            ->select(['id', 'topic_id', 'user_id', 'body', 'is_accepted', 'likes_count', 'created_at', 'edited_at'])
            ->where('topic_id', $topicId)
            ->visible()
            ->orderByDesc('is_accepted')
            ->orderByDesc('likes_count')
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate(self::ANSWERS_PER_PAGE);
        app(AnonymityService::class)->maskUsers($replies->pluck('user'));

        // Batch fetch liked reply IDs — single query, no N+1
        $likedIds = $authUserId
            ? Like::where('user_id', $authUserId)
                ->where('likeable_type', Reply::class)
                ->whereIn('likeable_id', $replies->pluck('id'))
                ->pluck('likeable_id')
                ->all()
            : [];
        $replies->each(fn ($reply) => $reply->setAttribute('is_liked', in_array($reply->id, $likedIds)));

        return $replies;
    }

    // ── Create topic ─────────────────────────────────────────────
    public function createTopic(User $user, array $data): Topic
    {
        $body = app(HtmlSanitizer::class)->clean($data['body']);

        return DB::transaction(function () use ($user, $data, $body) {
            User::whereKey($user->id)->lockForUpdate()->first(['id']);

            // A double click sends the same question twice.
            $same = Topic::where('user_id', $user->id)->where('title', $data['title'])
                ->where('created_at', '>=', now()->subMinute())->get()->firstWhere('body', $body);
            if ($same) {
                return $same;
            }

            $topic = Topic::create([
                'user_id'     => $user->id,
                'category_id' => $data['category_id'],
                'title'       => $data['title'],
                'slug'        => self::freeSlug(Topic::class, $data['title'], 'question'),
                'body'        => $body,
                'status'      => 'open',
            ]);
            $topic->tags()->sync($data['tags'] ?? []);

            return $topic;
        }, 3);
    }

    // ── Change a question; its address stays, so links keep working ─
    public function updateTopic(Topic $topic, array $data): void
    {
        DB::transaction(function () use ($topic, $data) {
            $topic->update([
                'category_id' => $data['category_id'],
                'title'       => $data['title'],
                'body'        => app(HtmlSanitizer::class)->clean($data['body']),
                'edited_at'   => now(),
            ]);
            $topic->tags()->sync($data['tags'] ?? []);
        });
    }

    // ── Delete own topic (soft): only while nobody else has answered ─
    public function canDeleteTopic(Topic $topic): bool
    {
        return ! Reply::visible()->where('topic_id', $topic->id)->where('user_id', '!=', $topic->user_id)->exists();
    }

    public function deleteTopic(Topic $topic): bool
    {
        return DB::transaction(function () use ($topic) {
            Topic::whereKey($topic->id)->lockForUpdate()->first(['id']);
            if (! $this->canDeleteTopic($topic)) {
                return false;
            }
            $topic->reports()->delete();
            $topic->delete();

            return true;
        }, 3);
    }

    // ── Reports and moderation ───────────────────────────────────
    public function report(User $user, Topic|Reply $item, string $reason): void
    {
        $first = ! $item->reports()->exists();
        $item->reports()->firstOrCreate(['user_id' => $user->id], ['reason' => $reason]);

        // One notice per item, however many people report it.
        if ($first) {
            $isTopic = $item instanceof Topic;
            app(NotificationService::class)->notifyAdmins(
                type:  'moderation',
                title: $isTopic ? 'A question was reported' : 'An answer was reported',
                body:  Str::limit($isTopic ? $item->title : $item->topic->title, 100),
                url:   $isTopic ? '/admin/topics?status=reported' : '/admin/moderation',
                icon:  '🚨',
            );
        }
    }

    /** keep (the reports go), hide, restore or delete, by an admin. The points follow. */
    public function moderateReply(Reply $reply, string $action): void
    {
        $this->locked($reply, function (Reply $reply) use ($action) {
            $visible = $reply->status === 'visible';

            if ($action === 'delete') {
                $this->removeReply($reply);
            } elseif ($action === 'keep' && $visible) {   // never shows an answer another admin has hidden
                $reply->reports()->delete();
            } elseif ($action === 'hide' && $visible) {
                $this->deductPoints($reply->user_id, $this->earned($reply));
                $reply->update(['status' => 'moderated']);
            } elseif ($action === 'restore') {
                if (! $visible) {
                    // Another answer may have been accepted meanwhile.
                    if (Reply::where('topic_id', $reply->topic_id)->where('id', '!=', $reply->id)->where('is_accepted', true)->exists()) {
                        $reply->is_accepted = false;
                    }
                    $reply->status = 'visible';
                    $reply->save();
                    $this->awardPoints($reply->user_id, $this->earned($reply));
                }
                $reply->reports()->delete();
            }
        });
    }

    public function moderateTopic(Topic $topic, string $action): void
    {
        DB::transaction(function () use ($topic, $action) {
            $topic  = Topic::lockForUpdate()->findOrFail($topic->id);
            $hidden = $topic->status === 'moderated';

            match ($action) {
                'keep'   => null,
                'pin'    => $topic->is_pinned = true,
                'unpin'  => $topic->is_pinned = false,
                'delete' => $topic->delete(),
                // Only "restore" shows a hidden question again, not a button on an older page.
                'close'   => $hidden ?: $topic->status = 'closed',
                'open'    => $hidden ?: $topic->status = 'open',
                'hide'    => $hidden ?: $topic->forceFill(['was_closed' => $topic->status === 'closed', 'status' => 'moderated']),
                'restore' => $hidden ? $topic->status = $topic->was_closed ? 'closed' : 'open' : null,
            };

            if (in_array($action, ['restore', 'delete'], true) || ($action === 'keep' && ! $hidden)) {
                $topic->reports()->delete();
            }
            if ($action !== 'delete') {
                $topic->save();
            }
        }, 3);
    }

    /**
     * Runs a change on the answer as it is now, one request at a time, and counts
     * the visible answers again. Always question, then answer, then people, so two
     * requests cannot block each other. Null when the answer is already gone.
     */
    private function locked(Reply $reply, callable $change): mixed
    {
        return DB::transaction(function () use ($reply, $change) {
            Topic::withTrashed()->whereKey($reply->topic_id)->lockForUpdate()->first(['id']);
            $fresh = Reply::whereKey($reply->id)->lockForUpdate()->first();
            if (! $fresh) {
                return null;
            }
            $result = $change($fresh);
            $this->recount($reply->topic_id);

            return $result;
        }, 3);
    }

    private function recount(int $topicId): void
    {
        Topic::withTrashed()->whereKey($topicId)
            ->update(['replies_count' => Reply::visible()->where('topic_id', $topicId)->count()]);
    }

    /** What an answer has brought its author so far: posting it, likes by others, being accepted. */
    private function earned(Reply $reply): int
    {
        $likes = Like::where('likeable_type', Reply::class)->where('likeable_id', $reply->id)
            ->where('user_id', '!=', $reply->user_id)->count();

        return $reply->points_awarded
            + $likes * (int) config('devrank.points.like_received', 10)
            + ($reply->is_accepted ? (int) config('devrank.points.answer_accepted', 50) : 0);
    }

    private function removeReply(Reply $reply): void
    {
        // A hidden answer gave its points back when it was hidden.
        if ($reply->status === 'visible') {
            $this->deductPoints($reply->user_id, $this->earned($reply));
        }
        $reply->reports()->delete();
        $reply->delete();
    }

    // ── Rank point helpers ───────────────────────────────────────
    private function awardPoints(int $userId, int $points): void
    {
        if ($points !== 0) {
            User::where('id', $userId)->increment('total_rank_score', $points);
        }
    }

    private function deductPoints(int $userId, int $points): void
    {
        if ($points !== 0) {
            User::deductRankPoints($userId, $points);
        }
    }

    // ── Create reply ─────────────────────────────────────────────
    /** Null when the question takes no answers any more. */
    public function createReply(User $user, int $topicId, array $data): ?Reply
    {
        $body  = app(HtmlSanitizer::class)->clean($data['body']);
        $topic = null;

        $reply = DB::transaction(function () use ($user, $topicId, $body, &$topic) {
            $topic = Topic::lockForUpdate()->findOrFail($topicId);
            if ($topic->status !== 'open') {
                return null;
            }
            User::whereKey($user->id)->lockForUpdate()->first(['id']);

            // A double click sends the same answer twice.
            $same = Reply::where('topic_id', $topicId)->where('user_id', $user->id)
                ->where('created_at', '>=', now()->subMinute())->get()->firstWhere('body', $body);
            if ($same) {
                return $same;
            }

            $reply = new Reply(['topic_id' => $topicId, 'user_id' => $user->id, 'body' => $body, 'status' => 'visible']);
            $reply->points_awarded = $this->replyPoints($user, $topic);
            $reply->save();

            $topic->forceFill(['last_reply_at' => now()])->save();
            $this->recount($topicId);
            $this->awardPoints($user->id, $reply->points_awarded);

            return $reply;
        }, 3);

        // Notify the topic owner that someone answered their question
        if ($reply?->wasRecentlyCreated) {
            app(NotificationService::class)->notify(
                user:    $topic->user_id,
                type:    'new_reply',
                title:   app(AnonymityService::class)->nameFor($user, $topic->user) . ' answered your question',
                body:    Str::limit($topic->title, 100),
                url:     '/forum/' . $topic->slug,
                icon:    '💬',
                actorId: $user->id,
            );
        }

        return $reply;
    }

    /** Points for a new reply: none on your own topic or past the daily limit. */
    private function replyPoints(User $user, Topic $topic): int
    {
        if ($topic->user_id === $user->id) {
            return 0;
        }

        $rewardedToday = Reply::where('user_id', $user->id)
            ->where('created_at', '>=', today())
            ->where('points_awarded', '>', 0)
            ->count();

        return $rewardedToday < Setting::limit('daily_rewarded_replies')
            ? (int) config('devrank.points.reply_posted', 5)
            : 0;
    }

    // ── Update reply ─────────────────────────────────────────────
    public function updateReply(Reply $reply, string $body): void
    {
        $reply->update(['body' => app(HtmlSanitizer::class)->clean($body), 'edited_at' => now()]);
    }

    // ── Delete reply (soft) ──────────────────────────────────────
    public function deleteReply(Reply $reply): void
    {
        $this->locked($reply, $this->removeReply(...));
    }

    // ── Accept answer (press again to take it back) ──────────────
    public function acceptReply(Topic $topic, Reply $reply): bool
    {
        $points = (int) config('devrank.points.answer_accepted', 50);

        $accepted = (bool) $this->locked($reply, function (Reply $reply) use ($topic, $points) {
            // Hidden while this request waited.
            if ($reply->status !== 'visible') {
                return false;
            }
            $accept = ! $reply->is_accepted;

            // One accepted answer per question. A hidden one gave its points back when it was hidden.
            foreach (Reply::where('topic_id', $topic->id)->where('is_accepted', true)->get() as $previous) {
                if ($previous->status === 'visible') {
                    $this->deductPoints($previous->user_id, $points);
                }
                $previous->update(['is_accepted' => false]);
            }

            if ($accept) {
                $reply->update(['is_accepted' => true]);
                $this->awardPoints($reply->user_id, $points);
            }

            return $accept;
        });

        $url = '/forum/' . $topic->slug;
        if ($accepted && ! UserNotification::where('user_id', $reply->user_id)->where('type', 'answer_accepted')->where('url', $url)->exists()) {
            app(NotificationService::class)->notify(
                user:    $reply->user_id,
                type:    'answer_accepted',
                title:   'Your answer was accepted (+' . $points . ' pts)',
                body:    Str::limit($topic->title, 100),
                url:     $url,
                icon:    '✅',
                actorId: $topic->user_id,
            );
        }

        return $accepted;
    }

    // ── Toggle like ───────────────────────────────────────────────
    public function toggleLike(User $user, Reply $reply): void
    {
        $this->locked($reply, function (Reply $reply) use ($user) {
            // Hidden while this request waited.
            if ($reply->status !== 'visible') {
                return;
            }
            $removed = Like::where('user_id', $user->id)
                ->where('likeable_type', Reply::class)
                ->where('likeable_id', $reply->id)
                ->delete();

            if (! $removed) {
                Like::create(['user_id' => $user->id, 'likeable_type' => Reply::class, 'likeable_id' => $reply->id]);
            }
            $removed ? $reply->decrement('likes_count') : $reply->increment('likes_count');

            // Rank points for the author; none for liking your own answer.
            if ($reply->user_id !== $user->id) {
                $points = (int) config('devrank.points.like_received', 10);
                $removed ? $this->deductPoints($reply->user_id, $points) : $this->awardPoints($reply->user_id, $points);
            }
        });
    }

    // ── Helpers ──────────────────────────────────────────────────
    /** An unused web address for a title; $fallback when no letters are left or the address is a page of its own. */
    public static function freeSlug(string $model, string $title, string $fallback, ?int $ownId = null): string
    {
        $slug = trim(Str::limit(Str::slug($title), 240, ''), '-');
        if ($slug === '' || $slug === 'create') {
            $slug = $fallback;
        }

        return $model::withTrashed()->where('slug', $slug)->where('id', '!=', $ownId ?? 0)->exists()
            ? $slug . '-' . Str::lower(Str::random(6))
            : $slug;
    }
}
