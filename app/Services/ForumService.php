<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Like;
use App\Models\Reply;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ForumService
{
    // ── Categories ───────────────────────────────────────────────
    public function getCategories()
    {
        // withCount so the sidebar can show real topic counts, ordered by the
        // busiest categories first (then sort_order as a stable tie-break).
        return Category::where('is_active', true)
            ->withCount('topics')
            ->orderByDesc('topics_count')
            ->orderBy('sort_order')
            ->get(['id', 'name', 'slug', 'icon', 'color', 'description']);
    }

    // ── Tags ─────────────────────────────────────────────────────
    public function getTrendingTags(int $limit = 10)
    {
        // Counting every tagged topic is slow and the order changes slowly: refresh every 10 minutes.
        return Cache::remember("forum.trending-tags.{$limit}", 600, fn () => Tag::where('status', 'approved')
            ->withCount('topics')
            ->orderByDesc('topics_count')
            ->limit($limit)
            ->get(['id', 'name', 'slug'])
            ->toArray());
    }

    public function getApprovedTags(int $limit = 50)
    {
        return Tag::where('status', 'approved')
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'name', 'slug']);
    }

    // ── Top contributors ─────────────────────────────────────────
    public function getTopContributors(int $limit = 5)
    {
        $people = User::whereHas('roles', fn ($q) => $q->where('name', 'candidate'))
            ->orderByDesc('total_rank_score')
            ->limit($limit)
            ->get(['id', 'name', 'total_rank_score', 'human_score', 'anonymous']);
        app(AnonymityService::class)->maskUsers($people);

        return $people;
    }

    // ── Topic listing ────────────────────────────────────────────
    public function getTopics(?string $search, ?string $category, $filters = null, ?string $tag = null)
    {
        // Multi-select filter modes (any of: latest, hot, unanswered, solved).
        $filters = array_values(array_filter((array) $filters));

        $query = Topic::with([
            'user:id,name,anonymous',
            'category:id,name,slug,icon,color',
            'tags:id,name,slug',
        ])
        ->withCount('replies')
        // Solved = has an accepted answer (there is no accepted_reply_id column).
        ->withExists(['replies as is_solved' => fn ($q) => $q->where('is_accepted', true)])
        ->whereIn('status', ['open', 'closed']);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('body', 'like', "%{$search}%");
            });
        }

        // Category can arrive as an id (sidebar click) or a slug — handle both.
        if ($category) {
            $query->whereHas('category', function ($q) use ($category) {
                is_numeric($category)
                    ? $q->where('id', (int) $category)
                    : $q->where('slug', $category);
            });
        }

        // Trending-tag click → show only topics carrying that tag (by slug or id).
        if ($tag) {
            $query->whereHas('tags', function ($q) use ($tag) {
                is_numeric($tag)
                    ? $q->where('tags.id', (int) $tag)
                    : $q->where('tags.slug', $tag);
            });
        }

        // Content filters combine with OR — e.g. "Hot" + "Unanswered" shows topics
        // that are hot OR unanswered. (Grouped so it ANDs with search/category/tag.)
        $content = array_values(array_intersect($filters, ['pinned', 'hot', 'unanswered', 'solved']));
        if (! empty($content)) {
            $query->where(function ($q) use ($content) {
                foreach ($content as $f) {
                    match ($f) {
                        'pinned'     => $q->orWhere('is_pinned', true),
                        'hot'        => $q->orWhere('is_hot', true),
                        'unanswered' => $q->orWhere('replies_count', 0),
                        'solved'     => $q->orWhereHas('replies', fn ($r) => $r->where('is_accepted', true)),
                        default      => null,
                    };
                }
            });
        }

        // Sort: "Latest" forces newest-first; otherwise pinned → newest activity.
        if (in_array('latest', $filters, true)) {
            $query->orderByDesc('created_at');
        } else {
            $query->orderByDesc('is_pinned')->orderByDesc('last_reply_at')->orderByDesc('created_at');
        }

        $topics = $query->paginate(15)->withQueryString();
        app(AnonymityService::class)->maskUsers($topics->pluck('user'));

        return $topics;
    }

    // ── Single topic ─────────────────────────────────────────────
    public function getTopic(string $slug): Topic
    {
        $topic = Topic::with([
            'user:id,name,total_rank_score,human_score,anonymous',
            'category:id,name,slug,icon',
            'tags:id,name,slug',
        ])
        ->whereIn('status', ['open', 'closed'])
        ->where('slug', $slug)
        ->firstOrFail();
        app(AnonymityService::class)->maskUsers([$topic->user]);

        return $topic;
    }

    // ── Replies for a topic ──────────────────────────────────────
    public function getReplies(int $topicId, string $sort = 'likes', ?int $authUserId = null): array
    {
        $replies = Reply::with(['user:id,name,total_rank_score,human_score,anonymous'])
            ->where('topic_id', $topicId)
            ->where('status', 'visible')
            ->orderByDesc('is_accepted')
            ->orderByDesc('likes_count')
            ->orderBy('created_at')
            ->get();
        app(AnonymityService::class)->maskUsers($replies->pluck('user'));

        // Batch fetch liked reply IDs — single query, no N+1
        $likedIds = [];
        if ($authUserId) {
            $likedIds = Like::where('user_id', $authUserId)
                ->where('likeable_type', Reply::class)
                ->whereIn('likeable_id', $replies->pluck('id'))
                ->pluck('likeable_id')
                ->toArray();
        }

        return $replies->map(fn ($reply) => array_merge($reply->toArray(), [
            'is_liked' => in_array($reply->id, $likedIds),
        ]))->toArray();
    }

    // ── Create topic ─────────────────────────────────────────────
    public function createTopic(User $user, array $data): Topic
    {
        $topic = Topic::create([
            'user_id'     => $user->id,
            'category_id' => $data['category_id'],
            'title'       => $data['title'],
            'slug'        => $this->uniqueSlug($data['title']),
            'body'        => app(HtmlSanitizer::class)->clean($data['body']),
            'status'      => 'open',
        ]);

        if (!empty($data['tags'])) {
            $topic->tags()->sync($data['tags']);
        }

        return $topic;
    }

    // ── Delete topic (soft) ──────────────────────────────────────
    public function deleteTopic(Topic $topic): void
    {
        $topic->delete();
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
    public function createReply(User $user, int $topicId, array $data): Reply
    {
        $topic = Topic::findOrFail($topicId);

        $reply = new Reply([
            'topic_id' => $topicId,
            'user_id'  => $user->id,
            'body'     => app(HtmlSanitizer::class)->clean($data['body']),
            'status'   => 'visible',
        ]);
        $reply->points_awarded = $this->replyPoints($user, $topic);
        $reply->save();

        // Update topic cached counters
        Topic::where('id', $topicId)->update([
            'replies_count' => \DB::raw('replies_count + 1'),
            'last_reply_at' => now(),
        ]);

        // Award rank points for contributing an answer
        $this->awardPoints($user->id, $reply->points_awarded);

        // Notify the topic owner that someone answered their question
        app(NotificationService::class)->notify(
            user:    $topic->user_id,
            type:    'new_reply',
            title:   app(AnonymityService::class)->nameFor($user, $topic->user) . ' answered your question',
            body:    Str::limit($topic->title, 100),
            url:     '/forum/' . $topic->slug,
            icon:    '💬',
            actorId: $user->id,
        );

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
        $reply->update(['body' => app(HtmlSanitizer::class)->clean($body)]);
    }

    // ── Delete reply (soft) ──────────────────────────────────────
    public function deleteReply(Reply $reply): void
    {
        // Reverse the rank points this reply earned (posting + accepted answer)
        $this->deductPoints($reply->user_id, $reply->points_awarded);
        if ($reply->is_accepted) {
            $this->deductPoints($reply->user_id, config('devrank.points.answer_accepted', 50));
        }

        $reply->delete();

        Topic::where('id', $reply->topic_id)->update([
            'replies_count' => \DB::raw('GREATEST(replies_count, 1) - 1'),
        ]);
    }

    // ── Accept answer ─────────────────────────────────────────────
    public function acceptReply(Topic $topic, Reply $reply): void
    {
        $points      = (int) config('devrank.points.answer_accepted', 50);
        $wasAccepted = (bool) $reply->is_accepted;   // capture before any change

        // Remove points from the currently-accepted answer's author (if any)
        $prev = Reply::where('topic_id', $topic->id)->where('is_accepted', true)->first();
        if ($prev) {
            $this->deductPoints($prev->user_id, $points);
        }

        // Un-accept any previously accepted reply on this topic
        Reply::where('topic_id', $topic->id)
            ->where('is_accepted', true)
            ->update(['is_accepted' => false]);

        // Toggle: if this reply was already accepted, leave it off; otherwise accept it
        $newValue = ! $wasAccepted;
        $reply->update(['is_accepted' => $newValue]);

        if ($newValue) {
            $this->awardPoints($reply->user_id, $points);

            app(NotificationService::class)->notify(
                user:    $reply->user_id,
                type:    'answer_accepted',
                title:   'Your answer was accepted (+' . $points . ' pts)',
                body:    \Illuminate\Support\Str::limit($topic->title, 100),
                url:     '/forum/' . $topic->slug,
                icon:    '✅',
                actorId: $topic->user_id,
            );
        }
    }

    // ── Toggle like ───────────────────────────────────────────────
    public function toggleLike(User $user, int $replyId): array
    {
        $reply = Reply::findOrFail($replyId);

        $existing = Like::where('user_id', $user->id)
            ->where('likeable_type', Reply::class)
            ->where('likeable_id', $replyId)
            ->first();

        if ($existing) {
            $existing->delete();
            $reply->decrement('likes_count');

            // Remove rank points from reply author (not self-like)
            if ($reply->user_id !== $user->id) {
                $this->deductPoints($reply->user_id, config('devrank.points.like_received', 10));
            }

            return ['liked' => false, 'count' => $reply->likes_count];
        }

        Like::create([
            'user_id'       => $user->id,
            'likeable_type' => Reply::class,
            'likeable_id'   => $replyId,
        ]);
        $reply->increment('likes_count');

        // Award rank points to reply author (not self-like)
        if ($reply->user_id !== $user->id) {
            $this->awardPoints($reply->user_id, config('devrank.points.like_received', 10));
        }

        return ['liked' => true, 'count' => $reply->likes_count];
    }

    // ── Helpers ──────────────────────────────────────────────────
    private function uniqueSlug(string $title): string
    {
        $slug = Str::slug($title);
        $count = Topic::withTrashed()->where('slug', 'like', "{$slug}%")->count();
        return $count ? "{$slug}-{$count}" : $slug;
    }
}