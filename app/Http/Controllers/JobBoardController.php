<?php

namespace App\Http\Controllers;

use App\Services\JobService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class JobBoardController extends Controller
{
    public function __construct(
        private JobService $jobService
    ) {}

    /**
     * Public jobs listing page
     */
    public function index(Request $request)
    {
        // Filters are multi-select — normalise each to an array of values.
        $jobType    = array_values(array_filter((array) $request->input('job_type', [])));
        $workMode   = array_values(array_filter((array) $request->input('work_mode', [])));
        $experience = array_values(array_filter((array) $request->input('experience', [])));

        $jobs = $this->jobService->getPublicJobs(
            $request->input('search'),
            $jobType,
            $workMode,
            $experience,
            $request->input('tag')
        );

        $tags = $this->jobService->getApprovedTags();

        return Inertia::render('JobBoard/Index', [
            'jobs' => $jobs,
            'tags' => $tags,
            'savedJobIds' => $request->user()?->isCandidate()
                ? $request->user()->savedJobs()->whereIn('jobs_listing.id', $jobs->pluck('id'))->pluck('jobs_listing.id')
                : [],
            'filters' => [
                'search' => $request->input('search', ''),
                'job_type' => $jobType,
                'work_mode' => $workMode,
                'experience' => $experience,
                'tag' => $request->input('tag', ''),
            ],
        ]);
    }

    /**
     * Public job detail page
     */
    public function show(string $slug)
    {
        $job = $this->jobService->getPublicJob($slug);
        $job->increment('views_count');

        $hasApplied = false;
        $canApply = false;
        $shareable = null;
        $isSaved = false;

        if (auth()->check() && auth()->user()->isCandidate()) {
            $hasApplied = $this->jobService->hasApplied(auth()->id(), $job->id);
            $canApply = auth()->user()->canApplyToJob();
            $isSaved = auth()->user()->savedJobs()->whereKey($job->id)->exists();

            // Which contact fields the candidate actually has, so the apply form
            // only offers the ones worth sharing.
            $u = auth()->user();
            $shareable = [
                'email'      => (bool) $u->email,
                'phone'      => (bool) $u->phone,
                'location'   => (bool) $u->location,
                'github'     => (bool) $u->github_url,
                'linkedin'   => (bool) $u->linkedin_url,
                'has_resume' => (bool) $u->resume_path,
            ];
        }

        return Inertia::render('JobBoard/Show', [
            'job' => $job,
            'hasApplied' => $hasApplied,
            'canApply' => $canApply,
            'isSaved' => $isSaved,
            'shareable' => $shareable,
        ]);
    }

    /**
     * Apply to a job
     */
    public function apply(Request $request, int $jobId)
    {
        if ($request->user()->isCompany()) {
            return back()->with('error', 'Companies cannot apply to jobs.');
        }

        $validated = $request->validate([
            'cover_letter'    => ['nullable', 'string', 'max:2000'],
            'resume'          => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:5120'], // 5 MB
            'shared_fields'   => ['nullable', 'array'],
            'shared_fields.*' => ['string', 'in:email,phone,location,github,linkedin'],
        ]);

        $data = [
            'cover_letter'  => $validated['cover_letter'] ?? null,
            'shared_fields' => array_values($validated['shared_fields'] ?? []),
        ];

        // Optional résumé upload (overrides the profile résumé for this application).
        if ($request->hasFile('resume')) {
            $data['resume_path'] = $request->file('resume')->store('resumes', 'public');
        }

        $result = $this->jobService->applyToJob($request->user(), $jobId, $data);

        if (!$result['success']) {
            return back()->with('error', $result['message']);
        }

        return back()->with('success', $result['message']);
    }
}