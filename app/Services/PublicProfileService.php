<?php

namespace App\Services;

use App\Models\Reply;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PublicProfileService
{
    // ── Candidate public profile ─────────────────────────────────
    public function getCandidateProfile(int $userId): array
    {
        $user = User::role('candidate')
            ->where('id', $userId)
            ->where('is_active', true)
            ->select([
                'id', 'name', 'headline', 'location', 'show_location', 'bio',
                'years_of_experience', 'open_to_work', 'anonymous', 'total_rank_score',
                'human_score', 'github_url', 'linkedin_url',
                'email', 'avatar',
            ])
            ->firstOrFail();

        // "Mutual interest" gate — single rule for both contact + identity: reveal
        // to the candidate, an admin, or a company whose interest they ACCEPTED.
        $contactUnlocked = app(AnonymityService::class)->canReveal($userId);

        // Contact details (email / social links) are PRIVATE — nulled
        // here so the data never reaches an unauthorised client.
        if (! $contactUnlocked) {
            $user->email        = null;
            $user->github_url   = null;
            $user->linkedin_url = null;
            if (! $user->show_location) {
                $user->location = null;
            }
        }

        // Bias-reduced hiring (#3): an anonymous candidate's identity (name /
        // avatar / location) is masked until mutual interest — merit stays visible.
        $identityLocked = $user->anonymous && ! $contactUnlocked;
        if ($identityLocked) {
            $anon = app(AnonymityService::class);
            $user->name     = $anon->handle($userId);
            $user->avatar   = null;
            $user->location = null;
        }

        $repliesCount  = $user->replies()->where('status', 'visible')->count();
        $topicsCount   = $user->topics()->listed()->count();
        $likesReceived = (int) $user->replies()->where('status', 'visible')->sum('likes_count');

        // Top 5 recent answers (for Answers tab)
        $recentAnswers = Reply::with(['topic:id,title,slug', 'topic.tags:id,name,slug'])
            ->where('user_id', $userId)
            ->where('status', 'visible')
            ->whereHas('topic', fn ($q) => $q->listed())
            ->orderByDesc('likes_count')
            ->limit(5)
            ->get()
            ->map(fn ($reply) => [
                'id'           => $reply->id,
                'body'         => $reply->body,
                'likes_count'  => $reply->likes_count,
                'is_accepted'  => $reply->is_accepted,
                'topic'        => [
                    'title' => $reply->topic?->title ?? '',
                    'slug'  => $reply->topic?->slug  ?? '',
                ],
                'tags'         => $reply->topic?->tags ?? [],
                'created_at'   => $reply->created_at,
            ]);

        // Real tag rankings from DB
        $tagRankings = $this->getCandidateTagRankings($userId);

        // Global rank position
        $rankPosition = app(CredentialService::class)->globalRank($user);

        return [
            'user'             => $user,
            'topics_count'     => $topicsCount,
            'replies_count'    => $repliesCount,
            'likes_received'   => $likesReceived,
            'rank_position'    => $rankPosition,
            'recent_answers'   => $recentAnswers,
            'tag_rankings'     => $tagRankings,
            'contact_unlocked' => $contactUnlocked,
            'identity_locked'  => $identityLocked,
        ];
    }


    // ── Company public profile ────────────────────────────────────
    public function getCompanyProfile(int $userId): array
    {
        $user = User::role('company')
            ->where('id', $userId)
            ->where('is_active', true)
            ->select('id', 'company_name', 'company_description', 'company_size', 'company_website', 'industry', 'location', 'trust_score', 'created_at')
            ->firstOrFail();

        $activeJobs = $user->jobListings()
            ->active()
            ->with('tags:id,name,slug')
            ->latest()
            ->get();

        // Deleted jobs still count for the response rate, not for jobs_count.
        $jobs = $user->jobListings()->withTrashed()->get(['id', 'deleted_at']);
        $jobIds = $jobs->pluck('id');

        // Real response rate — share of received applications the company has
        // actually responded to, out of those answered or still waiting. Null when none.
        $responseRate = null;
        if ($jobIds->isNotEmpty()) {
            $applications = \App\Models\JobApplication::whereIn('jobs_listing_id', $jobIds);
            $answered = (clone $applications)->where(fn ($q) => $q->whereNotIn('status', ['applied', 'withdrawn'])->orWhereNotNull('responded_at'))->count();
            $received = $answered + $applications->awaitingReply()->count();
            if ($received > 0) {
                $responseRate = (int) round(100 * $answered / $received);
            }
        }

        return [
            'company'     => $user,
            'active_jobs' => $activeJobs,
            'jobs_count'  => $jobs->whereNull('deleted_at')->count(),
            // Verified hires (#11) — a provable, two-sided hiring track record.
            'verified_hires' => app(HireService::class)->verifiedHireCount($user->id),
            // Real hiring-conduct signal (replaces the old hardcoded mock stats).
            'response_rate'  => $responseRate,
            'reply_days'     => app(JobService::class)->replyDays($user->id),
        ];
    }

    // ── Tag rankings ─────────────────────────────────────────────
    /**
     * For each tag the candidate has answered in, calculate:
     * 1. Their total likes on replies in topics tagged with that tag
     * 2. Their rank vs all other candidates in the same tag
     *
     * Returns top 6 tags by total_likes, ordered descending.
     */
    public function getCandidateTagRankings(int $userId, int $limit = 6): array
    {
        return app(TagRankingService::class)->forCandidate($userId, $limit);
    }
}