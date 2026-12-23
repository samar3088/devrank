<?php

namespace App\Services;
use App\Models\InterviewReview;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
 
class InterviewService
{
    public function getReviews(Request $request)
    {
        $reviews = InterviewReview::with('user:id,name,total_rank_score,anonymous')
            ->visible()
            ->when($request->search, fn ($q) =>
                $q->where(fn ($w) =>
                    $w->where('company_name', 'like', "%{$request->search}%")
                      ->orWhere('role_applied', 'like', "%{$request->search}%")
                )
            )
            ->when($request->outcome, fn ($q) => $q->where('outcome', $request->outcome))
            ->when($request->company, fn ($q) => $q->where('company_name', $request->company))
            ->when($request->difficulty, function ($q) use ($request) {
                $map = ['easy' => [1, 2], 'medium' => [3, 3], 'hard' => [4, 5]];
                if (isset($map[$request->difficulty])) {
                    $q->whereBetween('difficulty_rating', $map[$request->difficulty]);
                }
            })
            ->when($request->period, function ($q) use ($request) {
                $since = match ($request->period) {
                    'month'   => now()->startOfMonth(),
                    'quarter' => now()->subMonths(3),
                    'year'    => now()->startOfYear(),
                    default   => null,
                };
                if ($since) {
                    $q->where('created_at', '>=', $since);
                }
            })
            ->orderByDesc('created_at')
            ->paginate(12)
            ->withQueryString();

        // An employer knows its applicants' ids, so a masked review carries neither
        // the id nor the "Candidate #XXXX" name that leads to the profile.
        $anon = app(AnonymityService::class);
        $revealSet = $anon->revealSet();

        return $reviews->through(function ($review) use ($anon, $revealSet) {
            $user = $review->user;
            $masked = $user && $anon->shouldMask($user->id, $user->anonymous, $revealSet);

            return [
                ...$review->makeHidden($masked ? ['user_id'] : [])->toArray(),
                'user'     => $masked ? ['name' => 'Anonymous candidate'] : $user?->only('id', 'name', 'total_rank_score'),
                'is_owner' => $review->user_id === auth()->id(),
            ];
        });
    }
 
    /** Why this person cannot review this company now, or null when they can. */
    public function reviewRefusal(User $user, string $companyName): ?string
    {
        $reviews = InterviewReview::where('user_id', $user->id);

        $days = Setting::limit('review_cooldown_days');
        if ((clone $reviews)->where('company_name', $companyName)->where('created_at', '>', now()->subDays($days))->exists()) {
            return "You have already reviewed this company. You can review it again {$days} days after your last review.";
        }

        $daily = Setting::limit('daily_reviews');
        if ($reviews->where('created_at', '>=', today())->count() >= $daily) {
            return "You can post up to {$daily} ".Str::plural('review', $daily)." a day. Please come back tomorrow.";
        }

        return null;
    }

    public function createReview(User $user, array $data): InterviewReview
    {
        $review = InterviewReview::create([
            'user_id'           => $user->id,
            'company_name'      => $data['company_name'],
            'role_applied'      => $data['role_applied'],
            'interview_date'    => $data['interview_date'],
            'rounds_count'      => count($data['rounds_detail'] ?? []) ?: 1,
            'rounds_detail'     => $data['rounds_detail'] ?? [],
            'outcome'           => $data['outcome'],
            'difficulty_rating' => $data['difficulty_rating'],
            'experience_rating' => $data['experience_rating'],
            'tips'              => $data['tips'] ?? null,
            'status'            => 'visible',
        ]);

        // A new review (esp. a ghosting report) changes the company's trust score
        app(ScoreService::class)->updateTrustScoreForCompany($review->company_name);

        // Reward the contributor for sharing a real interview experience.
        $points = (int) config('devrank.points.interview_review', 15);
        if ($points > 0) {
            User::where('id', $user->id)->increment('total_rank_score', $points);
        }

        return $review;
    }

    public function deleteReview(InterviewReview $review): void
    {
        // Reverse the contribution reward (floored at 0).
        $points = (int) config('devrank.points.interview_review', 15);
        if ($points > 0) {
            User::deductRankPoints($review->user_id, $points);
        }

        $review->delete();

        // The review no longer counts towards the company's trust score.
        app(ScoreService::class)->updateTrustScoreForCompany($review->company_name);
    }

    /**
     * Flag a review. Reports are deduped per reporter (one per user per review)
     * so a single user can't push a review past the auto-hide threshold; a user
     * cannot report their own review. Auto-hides once ≥5 DISTINCT users report.
     */
    public function reportReview(InterviewReview $review, ?int $reporterId = null): void
    {
        // Can't report your own review.
        if ($reporterId !== null && $reporterId === $review->user_id) {
            return;
        }

        // Record this reporter once (idempotent via the unique index).
        if ($reporterId !== null) {
            \Illuminate\Support\Facades\DB::table('review_reports')->updateOrInsert(
                ['interview_review_id' => $review->id, 'user_id' => $reporterId],
                ['updated_at' => now(), 'created_at' => now()],
            );
            // reports_count now tracks DISTINCT reporters.
            $distinct = \Illuminate\Support\Facades\DB::table('review_reports')
                ->where('interview_review_id', $review->id)->count();
            $review->update(['reports_count' => $distinct]);
        } else {
            // Fallback (no reporter context) — legacy behaviour.
            $review->increment('reports_count');
        }

        if ($review->fresh()->reports_count >= 5 && $review->status === 'visible') {
            $review->update(['status' => 'moderated']);
            // Hiding a review changes the visible set → recompute the company's trust
            app(ScoreService::class)->updateTrustScoreForCompany($review->company_name);

            // Surface it to admins — auto-hidden content may need a human decision.
            app(NotificationService::class)->notifyAdmins(
                type:  'moderation',
                title: 'A review was auto-hidden after 5 reports',
                body:  "\"{$review->role_applied}\" at {$review->company_name} — review in the moderation queue.",
                url:   '/admin/moderation',
                icon:  '🚨',
            );
        }
    }
 
    public function getStats(): array
    {
        $row = InterviewReview::visible()->toBase()->selectRaw("
            COUNT(*) as total,
            COUNT(DISTINCT company_name) as companies,
            AVG(difficulty_rating) as difficulty,
            SUM(outcome = 'selected') as selected,
            SUM(outcome = 'rejected') as rejected,
            SUM(outcome = 'ghosted') as ghosted
        ")->first();

        $total = (int) $row->total;
        $pct   = fn ($n) => $total > 0 ? round($n / $total * 100) : 0;

        return [
            'total'           => $total,
            'companies'       => (int) $row->companies,
            'avg_difficulty'  => round((float) $row->difficulty, 1),
            'selection_rate'  => $pct($row->selected),
            'distribution'    => [
                'selected' => $pct($row->selected),
                'rejected' => $pct($row->rejected),
                'ghosted'  => $pct($row->ghosted),
            ],
        ];
    }

    public function getTopCompanies(int $limit = 10): array
    {
        return InterviewReview::visible()
            ->selectRaw('company_name, COUNT(*) as review_count, ROUND(AVG(experience_rating), 1) as avg_experience')
            ->groupBy('company_name')
            ->orderByDesc('review_count')
            ->limit($limit)
            ->get()
            ->toArray();
    }
}