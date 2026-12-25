<?php

namespace App\Http\Controllers;

use App\Services\CandidateDocumentService;
use App\Services\JobService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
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
        // Filters are multi-select — normalise each to an array of values. Anything
        // the page never sends (a list inside a list, a word as skill id) is ignored.
        $list = fn (string $key) => array_values(array_filter((array) $request->input($key, []), fn ($v) => is_string($v) && $v !== ''));
        [$jobType, $workMode, $experience] = [$list('job_type'), $list('work_mode'), $list('experience')];
        $search = is_string($request->input('search')) ? $request->input('search') : '';
        $tag    = filter_var($request->input('tag'), FILTER_VALIDATE_INT) ?: null;

        $jobs = $this->jobService->getPublicJobs($search, $jobType, $workMode, $experience, $tag);

        $tags = $this->jobService->getApprovedTags();

        return Inertia::render('JobBoard/Index', [
            'jobs' => $jobs,
            'tags' => $tags,
            'savedJobIds' => $request->user()?->isCandidate()
                ? $request->user()->savedJobs()->whereIn('jobs_listing.id', $jobs->pluck('id'))->pluck('jobs_listing.id')
                : [],
            'filters' => [
                'search' => $search,
                'job_type' => $jobType,
                'work_mode' => $workMode,
                'experience' => $experience,
                'tag' => $tag ?? '',
            ],
        ]);
    }

    /**
     * Public job detail page
     */
    public function show(string $slug, CandidateDocumentService $documents)
    {
        $job = $this->jobService->getPublicJob($slug, auth()->id());
        $isOpen = $job->isOpen();
        $job->company?->makeHidden('is_active');
        $job->increment('views_count');

        $hasApplied = false;
        $canApply = false;
        $shareable = null;
        $isSaved = false;
        $saved = null;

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
            ];
            $saved = $documents->forUser($u);
        }

        return Inertia::render('JobBoard/Show', [
            'job' => $job,
            'isOpen' => $isOpen,
            'applyLimit' => (int) config('devrank.limits.monthly_applications', 5),
            'reply_days' => $this->jobService->replyDays($job->user_id),
            'hasApplied' => $hasApplied,
            'canApply' => $canApply,
            'isSaved' => $isSaved,
            'shareable' => $shareable,
            'documents' => $saved,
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

        // A file form sends each line break as two characters; the form counts one.
        if (is_string($request->input('cover_letter'))) {
            $request->merge(['cover_letter' => str_replace("\r\n", "\n", $request->input('cover_letter')) ?: null]);
        }

        $validated = $request->validate([
            'cover_letter'    => ['nullable', 'string', 'max:2000'],
            'resume'          => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:5120'], // 5 MB
            'resume_id'       => ['nullable', 'integer', Rule::exists('candidate_documents', 'id')->where('user_id', $request->user()->id)->where('type', 'resume')],
            'shared_fields'   => ['nullable', 'array'],
            'shared_fields.*' => ['string', 'in:email,phone,location,github,linkedin'],
        ]);

        $data = [
            'cover_letter'  => $validated['cover_letter'] ?? null,
            'shared_fields' => array_values($validated['shared_fields'] ?? []),
        ];

        // A file uploaded for this job wins over a saved résumé.
        $data['resume'] = $request->file('resume')
            ?? (isset($validated['resume_id']) ? $request->user()->documents()->find($validated['resume_id']) : null);

        $result = $this->jobService->applyToJob($request->user(), $jobId, $data);

        if (!$result['success']) {
            // An error, not only a message, so the form keeps what was typed.
            return back()->withErrors(['apply' => $result['message']])->with('error', $result['message']);
        }

        return back()->with('success', $result['message']);
    }
}