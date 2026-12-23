<?php

namespace Tests\Feature;

use App\Models\InterviewReview;
use App\Models\Tag;
use App\Services\ForumService;
use App\Services\InterviewService;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesUsers;
use Tests\TestCase;

/** Shared, busy pages must not repeat work the database already did. */
class PageQueriesTest extends TestCase
{
    use MakesUsers;

    private function queries(callable $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_interview_statistics_are_right_and_use_one_query(): void
    {
        $user = $this->user();
        foreach ([['A', 'selected', 2], ['A', 'rejected', 4], ['B', 'ghosted', 5], ['B', 'rejected', 4]] as [$company, $outcome, $difficulty]) {
            InterviewReview::create(['user_id' => $user->id, 'company_name' => "QA Test {$company}", 'role_applied' => 'Developer',
                'interview_date' => today(), 'outcome' => $outcome, 'difficulty_rating' => $difficulty, 'status' => 'visible']);
        }
        InterviewReview::create(['user_id' => $user->id, 'company_name' => 'QA Test hidden', 'role_applied' => 'Developer',
            'interview_date' => today(), 'outcome' => 'selected', 'difficulty_rating' => 1, 'status' => 'moderated']);

        $stats = null;
        $count = $this->queries(function () use (&$stats) { $stats = app(InterviewService::class)->getStats(); });

        $this->assertEquals([
            'total' => 4, 'companies' => 2, 'avg_difficulty' => 3.8, 'selection_rate' => 25,
            'distribution' => ['selected' => 25, 'rejected' => 50, 'ghosted' => 25],
        ], $stats);
        $this->assertSame(1, $count);
    }

    public function test_interview_statistics_are_zero_when_there_are_no_reviews(): void
    {
        $this->assertEquals([
            'total' => 0, 'companies' => 0, 'avg_difficulty' => 0, 'selection_rate' => 0,
            'distribution' => ['selected' => 0, 'rejected' => 0, 'ghosted' => 0],
        ], app(InterviewService::class)->getStats());
    }

    public function test_trending_tags_are_counted_once_for_many_visitors(): void
    {
        Tag::create(['name' => 'QA Test tag', 'slug' => 'qa-test-tag', 'status' => 'approved']);
        $forum = app(ForumService::class);
        $first = $forum->getTrendingTags();

        $this->assertSame(0, $this->queries(fn () => $this->assertEquals($first, $forum->getTrendingTags())));
        $this->assertSame('qa-test-tag', $first[0]['slug']);
    }
}
