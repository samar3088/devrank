<?php

namespace Tests\Feature\Jobs;

use App\Models\JobListing;
use App\Models\SavedSearch;
use Tests\Support\MakesUsers;
use Tests\TestCase;

class SavedSearchTest extends TestCase
{
    use MakesUsers;

    /** What the job board sends: lists for ticked filters, null for the rest. */
    private function save(array $filters)
    {
        return $this->post('/candidate/saved-searches', [
            'name' => 'QA Test search', 'alerts' => true,
            'filters' => ['search' => null, 'job_type' => null, 'work_mode' => null, 'experience' => null, 'tag_id' => null, ...$filters],
        ]);
    }

    public function test_a_search_with_ticked_filters_is_saved_and_matches_the_right_jobs(): void
    {
        $this->actingAs($this->user());
        $this->save(['job_type' => ['full-time', 'contract'], 'work_mode' => ['remote'], 'experience' => ['senior']])
            ->assertSessionHasNoErrors();

        $search = SavedSearch::firstOrFail();
        $this->assertSame(['full-time', 'contract'], $search->filters['job_type']);

        $job = fn (array $attrs) => (new JobListing)->forceFill(['title' => 'QA', 'job_type' => 'contract', 'work_mode' => 'remote', 'experience_level' => 'senior', ...$attrs]);
        $this->assertTrue($search->matchesJob($job([])));
        $this->assertFalse($search->matchesJob($job(['job_type' => 'internship'])));
        $this->assertFalse($search->matchesJob($job(['work_mode' => 'onsite'])));
    }

    public function test_a_search_without_filters_is_saved_and_nonsense_is_refused(): void
    {
        $this->actingAs($this->user());
        $this->save(['search' => 'laravel'])->assertSessionHasNoErrors();

        $this->save(['job_type' => [['nested' => 'x']]])->assertSessionHasErrors('filters.job_type.0');
        $this->save(['job_type' => array_fill(0, 11, 'full-time')])->assertSessionHasErrors('filters.job_type');
        $this->assertSame(1, SavedSearch::count());
    }
}
