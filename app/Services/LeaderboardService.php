<?php

namespace App\Services;

use App\Models\Reply;
use App\Models\Tag;
use App\Models\User;

class LeaderboardService
{
    /**
     * Get ranked candidates with filters and pagination
     */
    public function getCandidates(?string $search = null, $tags = null, int $perPage = 20, ?int $page = null)
    {
        // Multi-select skills: one or many tag slugs → candidates with activity
        // in ANY of them (OR match).
        $tagSlugs = array_values(array_filter((array) $tags, fn ($t) => $t !== '' && $t !== null));

        $anon = app(AnonymityService::class);
        $revealSet = $anon->revealSet();

        // select() comes first: withCount() on its own adds users.*, which would
        // send every private column (email, phone, salary) to the page.
        $query = User::role('candidate')
            ->select('id', 'name', 'location', 'years_of_experience', 'total_rank_score', 'human_score', 'avatar', 'anonymous', 'show_location')
            ->where('is_active', true)
            ->where('total_rank_score', '>', 0)
            ->withCount(['topics' => fn ($q) => $q->listed(), 'replies' => fn ($q) => $q->visible()])
            ->addSelect([
                'likes_received' => Reply::selectRaw('COALESCE(SUM(likes_count), 0)')
                    ->whereColumn('user_id', 'users.id')
                    ->where('status', 'visible'),
            ]);

        if ($search) {
            $query->where('name', 'like', "%{$search}%");

            // Finding an anonymous candidate by real name would unmask them.
            if ($revealSet !== 'all') {
                $query->where(fn ($q) => $q->where('anonymous', false)->orWhereIn('id', [...$revealSet, auth()->id()]));
            }
        }

        if (! empty($tagSlugs)) {
            $query->whereHas('replies.topic.tags', function ($q) use ($tagSlugs) {
                $q->whereIn('slug', $tagSlugs);
            });
        }

        $result = $query->orderByDesc('total_rank_score')
            ->paginate($perPage, page: $page)
            ->withQueryString();

        // Bias-reduced hiring (#3): mask anonymous candidates' identity for
        // viewers without mutual interest — merit (rank/score) stays visible.
        $ranks = app(CredentialService::class)->ranksForScores($result->pluck('total_rank_score'));
        $result->getCollection()->transform(function ($u) use ($anon, $revealSet, $ranks) {
            $u->rank = $ranks[$u->total_rank_score];
            if ($anon->shouldMask($u->id, (bool) $u->anonymous, $revealSet)) {
                $u->name     = $anon->handle($u->id);
                $u->location = null;
                $u->avatar   = null;
                $u->masked   = true;
            } else {
                $u->masked = false;
            }
            if ($anon->shouldMask($u->id, ! $u->show_location, $revealSet)) {
                $u->location = null;
            }
            unset($u->anonymous, $u->show_location);
            return $u;
        });

        return $result;
    }

    /**
     * Get approved tags for filter
     */
    public function getTags()
    {
        return Tag::approved()
            ->orderBy('name')
            ->select('id', 'name', 'slug')
            ->get();
    }
}