<?php

namespace App\Http\Controllers;

use App\Models\JobListing;
use App\Services\LeaderboardService;
use Inertia\Inertia;

class HomeController extends Controller
{
    public function __invoke(LeaderboardService $leaderboard)
    {
        // The same list as the leaderboard page, so anonymous people stay masked.
        $ranked = $leaderboard->getCandidates(perPage: 5, page: 1);

        return Inertia::render('Home', [
            'stats' => [
                'developers' => $ranked->total(),
                'hiring'     => JobListing::active()->distinct()->count('user_id'),
            ],
            'top' => $ranked->map(fn ($c) => [
                'id'          => $c->id,
                'rank'        => $c->rank,
                'name'        => $c->name,
                'location'    => $c->location,
                'score'       => $c->total_rank_score,
                'human_score' => (float) $c->human_score,
            ]),
        ]);
    }
}
