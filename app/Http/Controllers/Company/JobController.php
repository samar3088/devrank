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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class JobController extends Controller
{
    private const JOB_MESSAGES = ['tags.*.exists' => 'One of the chosen skills is no longer available. Please choose again.'];

    public function __construct(
        private JobService $jobService
    ) {}

    /**
     * List company's jobs
     */
    public function index(Request $request)
    {
        $search = is_string($request->input('search')) ? $request->input('search') : '';
        $status = is_string($request->input('status')) ? $request->input('status') : 'all';
        $jobs   = $this->jobService->getCompanyJobs($request->user(), $search, $status);

        return Inertia::render('Company/Jobs/Index', [
            'jobs' => $jobs,
            'monthlyPostsRemaining' => config('devrank.limits.monthly_job_posts') - $request->user()->monthly_job_posts,
            'filters' => [
                'search' => $search,
                'status' => $status,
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
        $validated = $request->validate($this->jobRules($request, true), self::JOB_MESSAGES);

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
        
        $rules = $this->jobRules($request, $request->input('status') === 'active');
        if ($request->input('status') !== 'active') {
            // What an older job already holds never stands in the way of taking it off the board.
            foreach (['description', 'requirements', 'benefits', 'experience_level', 'salary_currency'] as $field) {
                if ($request->input($field) === $job->$field) {
                    $rules[$field] = ['nullable'];
                }
            }
        }

        $validated = $request->validate([
            ...$rules,
            // An expired job can be edited without opening it again.
            'status'           => ['required', Rule::in(['active', 'paused', 'closed', ...($job->status === 'expired' ? ['expired'] : [])])],
        ], self::JOB_MESSAGES);
        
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

    /** The same for posting and editing. An older job that lacks pay or has a short text can still be paused or closed. */
    private function jobRules(Request $request, bool $open): array
    {
        $needed = $open ? 'required' : 'nullable';

        return [
            'title' => ['required', 'string', 'max:255'],
            // The columns hold 65,535 bytes, and one character can take four.
            'description' => ['required', 'string', Rule::when($open, 'min:50'), 'max:15000'],
            'requirements' => ['nullable', 'string', 'max:10000'],
            'benefits' => ['nullable', 'string', 'max:10000'],
            'job_type' => ['required', 'in:full-time,part-time,contract,freelance,internship'],
            'work_mode' => ['required', 'in:remote,onsite,hybrid'],
            'location' => ['nullable', 'string', 'max:255'],
            'experience_level' => ['nullable', Rule::in(JobListing::EXPERIENCE_LEVELS)],
            'experience_range' => ['nullable', 'string', 'max:100'],
            'salary_currency' => ['nullable', Rule::in(JobListing::CURRENCIES)],
            'salary_period' => ['nullable', 'in:yearly,monthly,hourly'],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['integer', Rule::exists('tags', 'id')->where('status', 'approved')],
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
                'salary_currency' => $job->salary_currency,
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

        $refusal = $this->changeIfOpen($application, fn (JobApplication $current) => $this->jobService->updateApplicationStatus(
            $current,
            $validated['status'],
            $validated['rejection_reason'] ?? null
        ));

        return $refusal ? back()->withErrors(['status' => $refusal]) : back()->with('success', 'Applicant status updated.');
    }

    /**
     * Makes the change, or says why this application can no longer be changed. The row
     * is locked and read again, because the candidate may withdraw in the same moment.
     */
    private function changeIfOpen(JobApplication $application, callable $change, bool $hiring = false): ?string
    {
        return DB::transaction(function () use ($application, $change, $hiring) {
            $current = JobApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            $refusal = match (true) {
                $current->candidate === null               => 'This person has closed their account.',
                $current->status === 'withdrawn'           => 'This person withdrew their application.',
                $current->isHired()                        => 'This person is marked as hired. Only they can say that it did not happen.',
                $hiring && $current->status === 'rejected' => 'This person was rejected. Move them to another step first.',
                default                                    => null,
            };
            if (! $refusal) {
                $change($current);
            }

            return $refusal;
        });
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
            'offered_salary'  => ['nullable', 'integer', 'between:1,1000000000'],
            'salary_currency' => ['nullable', Rule::in(JobListing::CURRENCIES)],
            'salary_period'   => ['nullable', 'in:yearly,monthly'],
            'starts_on'       => ['nullable', 'date', 'after:-2 years', 'before:+2 years'],
        ], array_fill_keys(['starts_on.after', 'starts_on.before'], 'The start date must be within two years of today.'));

        $refusal = $this->changeIfOpen($application, fn (JobApplication $current) => $hireService->recordHire($current, $validated), hiring: true);

        return $refusal ? back()->withErrors(['hire' => $refusal]) : back()->with('success', 'Hire recorded — the candidate has been asked to confirm.');
    }
}