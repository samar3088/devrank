<?php

namespace App\Http\Controllers;

use App\Models\JobListing;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Jobs a candidate bookmarked to come back to. */
class SavedJobController extends Controller
{
    public function index(Request $request)
    {
        $jobs = $request->user()->savedJobs()
            ->with('company:id,name,company_name')
            ->orderByPivot('id', 'desc')
            ->paginate(15)
            ->through(fn (JobListing $job) => [
                'id'        => $job->id,
                'title'     => $job->title,
                'slug'      => $job->slug,
                'company'   => $job->company?->company_name ?? $job->company?->name,
                'location'  => $job->location ?: $job->work_mode,
                'job_type'  => $job->job_type,
                'open'      => $job->status === 'active' && ! $job->isExpired(),
                'saved_at'  => $job->pivot->created_at->toIso8601String(),
            ]);

        return Inertia::render('Candidate/SavedJobs', ['jobs' => $jobs]);
    }

    public function store(Request $request, int $job)
    {
        $job = JobListing::active()->findOrFail($job);
        $request->user()->savedJobs()->syncWithoutDetaching([$job->id]);

        return back()->with('success', 'Job saved.');
    }

    public function destroy(Request $request, int $job)
    {
        $request->user()->savedJobs()->detach($job);

        return back()->with('success', 'Job removed from your saved list.');
    }
}
