<?php

namespace App\Http\Controllers\Company;

use App\Http\Controllers\Controller;
use App\Models\JobApplication;
use App\Models\JobListing;
use App\Models\Setting;
use App\Services\HireService;
use App\Services\JobService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class JobController extends Controller
{
    public function __construct(
        private JobService $jobService
    ) {}

    /**
     * List company's jobs
     */
    public function index(Request $request)
    {
        $jobs = $this->jobService->getCompanyJobs(
            $request->user(),
            $request->input('search'),
            $request->input('status')
        );

        return Inertia::render('Company/Jobs/Index', [
            'jobs' => $jobs,
            'monthlyPostsRemaining' => config('devrank.limits.monthly_job_posts') - $request->user()->monthly_job_posts,
            'filters' => [
                'search' => $request->input('search', ''),
                'status' => $request->input('status', 'all'),
            ],
        ]);
    }

    /**
     * Show create job form
     */
    public function create(Request $request)
    {
        $tags = $this->jobService->getApprovedTags();

        return Inertia::render('Company/Jobs/Create', [
            'tags' => $tags,
            'monthlyPostsRemaining' => config('devrank.limits.monthly_job_posts') - $request->user()->monthly_job_posts,
        ]);
    }

    /**
     * Store new job
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'min:50'],
            'requirements' => ['nullable', 'string'],
            'benefits' => ['nullable', 'string'],
            'job_type' => ['required', 'in:full-time,part-time,contract,freelance,internship'],
            'work_mode' => ['required', 'in:remote,onsite,hybrid'],
            'location' => ['nullable', 'string', 'max:255'],
            'experience_level' => ['nullable', 'in:junior,mid,senior,lead,principal'],
            'experience_range' => ['nullable', 'string', 'max:50'],
            ...$this->salaryRules($request, true),
            'salary_currency' => ['nullable', 'alpha:ascii', 'size:3'],
            'salary_period' => ['nullable', 'in:yearly,monthly,hourly'],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['integer', 'exists:tags,id'],
        ]);

        $result = $this->jobService->createJob($request->user(), $validated);

        if (!$result['success']) {
            return back()->withErrors(['limit' => $result['message']]);
        }

        return redirect()->route('company.jobs.index')
            ->with('success', 'Job posted successfully!');
    }

    /**
     * Show edit job form
     */
    public function edit(JobListing $job)
    {
        // Ensure company owns this job
        if ($job->user_id !== Auth::id()) {
            abort(403);
        }
    
        $tags = $this->jobService->getApprovedTags();
    
        // Load the job's existing tags so Edit.jsx can pre-select them
        $job->load('tags:id,name,slug');
    
        // Also load applications_count and views_count for the info sidebar
        $job->loadCount('applications');
    
        return Inertia::render('Company/Jobs/Edit', [
            'job'  => $job,
            'tags' => $tags,
            'expiryDays' => (int) config('devrank.jobs.expiry_days', 30),
            'needsNewPeriod' => $job->status !== 'active' && $job->needsNewPeriod(),
        ]);
    }

    /**
     * Update job (with tag sync)
     */
    public function update(Request $request, JobListing $job)
    {
        if ($job->user_id !== Auth::id()) {
            abort(403);
        }
        
        $validated = $request->validate([
            'title'            => ['required', 'string', 'max:255'],
            'description'      => ['required', 'string', 'min:30'],
            'requirements'     => ['nullable', 'string'],
            'benefits'         => ['nullable', 'string'],
            'job_type'         => ['required', 'in:full-time,part-time,contract,freelance,internship'],
            'work_mode'        => ['required', 'in:onsite,remote,hybrid'],
            'location'         => ['nullable', 'string', 'max:255'],
            'experience_level' => ['nullable', 'string', 'max:100'],
            'experience_range' => ['nullable', 'string', 'max:100'],
            ...$this->salaryRules($request, $request->input('status') === 'active'),
            'salary_currency'  => ['nullable', 'alpha:ascii', 'size:3'],
            'salary_period'    => ['nullable', 'in:yearly,monthly,hourly'],
            // An expired job can be edited without opening it again.
            'status'           => ['required', Rule::in(['active', 'paused', 'closed', ...($job->status === 'expired' ? ['expired'] : [])])],
            'tags'             => ['nullable', 'array', 'max:10'],
            'tags.*'           => ['integer', 'exists:tags,id'],
        ]);
        
        if ($validated['status'] === 'active' && $job->mustAnswerFirst()) {
            return back()->withErrors(['status' => 'Answer every waiting applicant first. Then you can set this job to Active again.']);
        }

        // A new listing period counts as a job post, or old jobs would be a way around the monthly limit.
        $newPeriod = $validated['status'] === 'active' && $job->status !== 'active' && $job->needsNewPeriod();
        if ($newPeriod && ! $request->user()->canPostJob()) {
            return back()->withErrors(['status' => 'You have used all your job posts for this month. You can open this job again next month.']);
        }

        $this->jobService->updateJob($job, $validated);
        if ($newPeriod) {
            $request->user()->increment('monthly_job_posts');
        }
        
        return redirect()->route('company.jobs.index')
            ->with('success', 'Job updated successfully.');
    }

    /** Every open job shows its pay. An older job without it can still be paused or closed. */
    private function salaryRules(Request $request, bool $required): array
    {
        $needed = $required ? 'required' : 'nullable';

        return [
            'salary_min' => [$needed, 'integer', 'between:1,1000000000'],
            'salary_max' => [$needed, 'integer', 'between:1,1000000000', Rule::when($request->filled('salary_min'), 'gte:salary_min')],
        ];
    }

    /**
     * Soft delete job
     */
    public function destroy(Request $request, JobListing $job)
    {
        if (!$job->isOwnedBy($request->user())) {
            abort(403);
        }

        if ($job->applications()->awaitingReply()->exists()) {
            return back()->with('error', 'Answer every waiting applicant first. Then you can delete this job.');
        }

        $this->jobService->deleteJob($job);

        return redirect()->route('company.jobs.index')
            ->with('success', 'Job deleted successfully.');
    }

    /**
     * View everyone who applied to a job + move them through the pipeline.
     */
    public function applicants(JobListing $job)
    {
        if ($job->user_id !== Auth::id()) {
            abort(403);
        }

        $job->load('tags:id,name,slug');

        $applicants = $this->jobService->getJobApplicants($job);
        $slaCounts  = $this->jobService->getApplicantSlaCounts($job);

        return Inertia::render('Company/Jobs/Applicants', [
            'job' => [
                'id'       => $job->id,
                'title'    => $job->title,
                'slug'     => $job->slug,
                'status'   => $job->status,
                'location' => $job->location,
                'job_type' => $job->job_type,
                'closed_for_silence_at' => $job->closed_for_silence_at,
            ],
            'applicants'   => $applicants,
            'statuses'     => ['applied', 'reviewing', 'shortlisted', 'interview', 'offered', 'rejected'],
            'slaDays'      => (int) config('devrank.sla.response_days', 14),
            'closeDays'    => Setting::limit('silent_job_days'),
            'slaOverdue'   => $slaCounts['overdue'],
            'awaitingCount'=> $slaCounts['awaiting'],
        ]);
    }

    /**
     * Update an applicant's pipeline status (owner-scoped).
     */
    public function updateApplicationStatus(Request $request, JobApplication $application)
    {
        if ($application->jobListing->user_id !== Auth::id()) {
            abort(403);
        }

        $validated = $request->validate([
            'status'           => ['required', 'in:applied,reviewing,shortlisted,interview,offered,rejected'],
            // A rejection must carry a reason — no silent closes (transparency/SLA).
            'rejection_reason' => ['required_if:status,rejected', 'nullable', 'string', 'min:10', 'max:1000'],
        ], [
            'rejection_reason.required_if' => 'A rejection reason is required before closing a candidate.',
            'rejection_reason.min'         => 'Please give a rejection reason of at least 10 characters.',
        ]);

        $this->jobService->updateApplicationStatus(
            $application,
            $validated['status'],
            $validated['rejection_reason'] ?? null
        );

        return back()->with('success', 'Applicant status updated.');
    }

    /** The résumé sent with an application, for the company that owns the job. */
    public function resume(JobApplication $application)
    {
        abort_unless($application->jobListing?->user_id === Auth::id(), 403);
        abort_unless($application->resume_path && Storage::disk('local')->exists($application->resume_path), 404);

        return Storage::disk('local')->download(
            $application->resume_path,
            "resume-application-{$application->id}.".pathinfo($application->resume_path, PATHINFO_EXTENSION),
        );
    }

    /**
     * Record a verified hire for an applicant (#11). Captures the real offer
     * figure; the candidate then confirms it on their side.
     */
    public function hire(Request $request, JobApplication $application, HireService $hireService)
    {
        if ($application->jobListing->user_id !== Auth::id()) {
            abort(403);
        }

        $validated = $request->validate([
            'offered_salary'  => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'salary_currency' => ['nullable', 'string', 'size:3'],
            'salary_period'   => ['nullable', 'in:yearly,monthly'],
            'starts_on'       => ['nullable', 'date'],
        ]);

        $hireService->recordHire($application, $validated);

        return back()->with('success', 'Hire recorded — the candidate has been asked to confirm.');
    }
}