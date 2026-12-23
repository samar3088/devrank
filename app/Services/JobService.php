<?php

namespace App\Services;

use App\Models\CandidateDocument;
use App\Models\JobListing;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Support\Str;

class JobService
{
    /**
     * Get jobs for a company with filters
     */
    public function getCompanyJobs(User $user, ?string $search = null, ?string $status = null, int $perPage = 10)
    {
        $query = JobListing::where('user_id', $user->id)
            ->with('tags:id,name,slug')
            ->withCount('applications');

        if ($search) {
            $query->where('title', 'like', "%{$search}%");
        }

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        return $query->orderByDesc('created_at')->paginate($perPage)->withQueryString();
    }

    /**
     * Create a new job listing
     */
    public function createJob(User $user, array $data): array
    {
        // Check monthly limit
        if (!$user->canPostJob()) {
            return [
                'success' => false,
                'message' => 'You have reached your monthly job posting limit (' . config('devrank.limits.monthly_job_posts') . ' jobs/month).',
            ];
        }

        $job = JobListing::create([
            'user_id' => $user->id,
            'title' => $data['title'],
            'slug' => Str::slug($data['title']) . '-' . Str::random(6),
            'description' => $data['description'],
            'requirements' => $data['requirements'] ?? null,
            'benefits' => $data['benefits'] ?? null,
            'job_type' => $data['job_type'],
            'work_mode' => $data['work_mode'],
            'location' => $data['location'] ?? null,
            'experience_level' => $data['experience_level'] ?? null,
            'experience_range' => $data['experience_range'] ?? null,
            'salary_min' => $data['salary_min'] ?? null,
            'salary_max' => $data['salary_max'] ?? null,
            'salary_currency' => $data['salary_currency'] ?? 'INR',
            'salary_period' => $data['salary_period'] ?? 'yearly',
            'status' => 'active',
            'published_at' => now(),
            'expires_at' => now()->addDays(config('devrank.jobs.expiry_days', 30)),
        ]);

        // Attach tags
        if (!empty($data['tags'])) {
            $tagIds = array_slice($data['tags'], 0, 10);
            $job->tags()->sync($tagIds);
        }

        // Increment monthly counter
        $user->increment('monthly_job_posts');

        // Job alerts — notify candidates whose saved search matches this new job.
        $this->fireJobAlerts($job);

        return [
            'success' => true,
            'job' => $job,
        ];
    }

    /**
     * Notify candidates with an alerting saved search that matches a new job.
     */
    private function fireJobAlerts(JobListing $job): void
    {
        $job->loadMissing('tags:id');
        $notifier = app(NotificationService::class);

        \App\Models\SavedSearch::with('user:id')
            ->where('alerts', true)
            ->get()
            ->filter(fn ($s) => $s->matchesJob($job))
            ->groupBy('user_id')
            ->each(function ($searches, $userId) use ($job, $notifier) {
                $notifier->notify(
                    user:  (int) $userId,
                    type:  'job_alert',
                    title: 'New job matches your saved search',
                    body:  \Illuminate\Support\Str::limit($job->title, 100),
                    url:   '/jobs/' . $job->slug,
                    icon:  '🔔',
                );
            });
    }

    /**
     * Update an existing job listing (company edits their job).
     */
    public function updateJob(JobListing $job, array $validated): JobListing
    {
        $job->update([
            'title'            => $validated['title'],
            'description'      => $validated['description'],
            'requirements'     => $validated['requirements'] ?? null,
            'benefits'         => $validated['benefits'] ?? null,
            'job_type'         => $validated['job_type'],
            'work_mode'        => $validated['work_mode'],
            'location'         => $validated['location'] ?? null,
            'experience_level' => $validated['experience_level'] ?? null,
            'experience_range' => $validated['experience_range'] ?? null,
            'salary_min'       => $validated['salary_min'] ?? null,
            'salary_max'       => $validated['salary_max'] ?? null,
            'salary_currency'  => $validated['salary_currency'] ?? 'INR',
            'salary_period'    => $validated['salary_period'] ?? 'yearly',
            'status'           => $validated['status'],
        ]);
    
        // Sync tags (replaces existing tags entirely)
        if (isset($validated['tags'])) {
            $job->tags()->sync($validated['tags']);
        } else {
            $job->tags()->detach();
        }
    
        return $job->fresh();
    }

    /**
     * Soft delete a job
     */
    public function deleteJob(JobListing $job): void
    {
        $job->delete();
    }

    /**
     * Get approved tags for job form dropdown
     */
    public function getApprovedTags(): \Illuminate\Database\Eloquent\Collection
    {
        return Tag::approved()
            ->orderBy('name')
            ->select('id', 'name', 'slug')
            ->get();
    }

    /**
     * Get public job listings with filters
     */
    public function getPublicJobs(?string $search = null, $jobType = null, $workMode = null, $experience = null, ?int $tagId = null, int $perPage = 15)
    {
        // Filters may arrive as a single value or an array (multi-select).
        $jobType    = array_values(array_filter((array) $jobType));
        $workMode   = array_values(array_filter((array) $workMode));
        $experience = array_values(array_filter((array) $experience));

        $query = JobListing::with([
            'company:id,name,company_name,trust_score',
            'tags:id,name,slug',
        ])
        ->withCount('applications')
        ->where('status', 'active')
        ->where('expires_at', '>', now());

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%")
                  ->orWhere('location', 'like', "%{$search}%")
                  // Search by company too (the search box advertises it).
                  ->orWhereHas('company', function ($c) use ($search) {
                      $c->where('company_name', 'like', "%{$search}%");
                  });
            });
        }

        if (! empty($jobType)) {
            $query->whereIn('job_type', $jobType);
        }

        if (! empty($workMode)) {
            $query->whereIn('work_mode', $workMode);
        }

        if (! empty($experience)) {
            $query->whereIn('experience_level', $experience);
        }

        if ($tagId) {
            $query->whereHas('tags', function ($q) use ($tagId) {
                $q->where('tags.id', $tagId);
            });
        }

        return $query->orderByDesc('is_featured')->orderByDesc('published_at')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Get single public job by slug
     */
    public function getPublicJob(string $slug)
    {
        return JobListing::with([
            'company:id,name,company_name,company_website,company_size,industry,trust_score,company_description',
            'tags:id,name,slug',
        ])
        ->withCount('applications')
        ->where('slug', $slug)
        ->where('status', 'active')
        ->firstOrFail();
    }

    /**
     * Apply to a job
     */
    public function applyToJob($user, int $jobId, array $data): array
    {
        $job = \App\Models\JobListing::where('id', $jobId)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->firstOrFail();

        // Check monthly limit
        if (!$user->canApplyToJob()) {
            return ['success' => false, 'message' => 'You have reached your monthly application limit (5).'];
        }

        // Check duplicate
        $exists = \App\Models\JobApplication::where('jobs_listing_id', $jobId)
            ->where('user_id', $user->id)
            ->exists();

        if ($exists) {
            return ['success' => false, 'message' => 'You have already applied to this job.'];
        }

        // Stored only now, so a refused application leaves no file behind.
        $resume     = $data['resume'] ?? null;
        $resumePath = $resume instanceof CandidateDocument
            ? $resume->copyForApplication()
            : $resume?->store('resumes', 'local');
        if ($resume && ! $resumePath) {
            return ['success' => false, 'message' => 'Your résumé could not be attached. Please upload it again.'];
        }

        // Create application
        $application = \App\Models\JobApplication::create([
            'jobs_listing_id' => $jobId,
            'user_id' => $user->id,
            'cover_letter' => $data['cover_letter'] ?? null,
            'resume_path' => $resumePath,
            'shared_fields' => $data['shared_fields'] ?? [],
            'status' => 'applied',
        ]);

        // Increment monthly counter
        $user->increment('monthly_job_applications');

        // Update job application count
        $job->increment('applications_count');

        // Notify the company of the new applicant.
        app(NotificationService::class)->notify(
            user:    $job->user_id,
            type:    'new_application',
            title:   'New applicant for ' . Str::limit($job->title, 60),
            body:    Str::limit(($user->name ?? 'A candidate') . ' applied to ' . $job->title . '.', 140),
            url:     '/company/jobs/' . $job->id . '/applicants',
            icon:    '📥',
            actorId: $user->id,
        );

        return ['success' => true, 'message' => 'Application submitted successfully!', 'application' => $application];
    }

    /**
     * Check if user has applied to a job
     */
    public function hasApplied(int $userId, int $jobId): bool
    {
        return \App\Models\JobApplication::where('jobs_listing_id', $jobId)
            ->where('user_id', $userId)
            ->exists();
    }

    /**
     * All applicants for one job (company view), pipeline-ordered.
     */
    public function getJobApplicants(JobListing $job)
    {
        $cutoff = now()->subDays((int) config('devrank.sla.response_days', 14));

        $applications = $job->applications()
            ->with([
                'candidate:id,name,email,phone,github_url,linkedin_url,total_rank_score,human_score,headline,location',
                'hireOutcome:id,job_application_id,status,offered_salary,salary_currency,salary_period',
            ])
            ->orderByRaw("FIELD(status,'applied','reviewing','shortlisted','interview','offered','hired','rejected','withdrawn')")
            ->orderByDesc('created_at')
            ->paginate(20)
            ->withQueryString();
        $ranks = $this->ranksOf($applications);

        return $applications->through(function ($app) use ($cutoff, $ranks) {
                $c = $app->candidate;

                $awaiting = $app->status === 'applied' && $app->responded_at === null;

                // Only the contact fields the candidate consented to share at
                // apply time (server-side gate — never leak the rest).
                $sf = $app->shared_fields ?? [];
                $sharedContact = array_filter([
                    'email'        => in_array('email', $sf, true) ? $c?->email : null,
                    'phone'        => in_array('phone', $sf, true) ? $c?->phone : null,
                    'location'     => in_array('location', $sf, true) ? $c?->location : null,
                    'github_url'   => in_array('github', $sf, true) ? $c?->github_url : null,
                    'linkedin_url' => in_array('linkedin', $sf, true) ? $c?->linkedin_url : null,
                ], fn ($v) => ! empty($v));

                return [
                    'id'            => $app->id,
                    'status'        => $app->status,
                    'cover_letter'  => $app->cover_letter,
                    'rejection_reason' => $app->rejection_reason,
                    'has_resume'    => (bool) $app->resume_path,
                    'shared_contact' => $sharedContact ?: null,
                    'applied_at'    => optional($app->created_at)->diffForHumans(),
                    'awaiting_response' => $awaiting,
                    'sla_overdue'   => $awaiting && $app->created_at !== null && $app->created_at->lte($cutoff),
                    'hire'          => $app->hireOutcome ? [
                        'status'          => $app->hireOutcome->status,
                        'offered_salary'  => $app->hireOutcome->offered_salary,
                        'salary_currency' => $app->hireOutcome->salary_currency,
                        'salary_period'   => $app->hireOutcome->salary_period,
                    ] : null,
                    'candidate'     => $c ? [
                        'id'          => $c->id,
                        'name'        => $c->name,
                        'initials'    => $this->initials($c->name),
                        'headline'    => $c->headline,
                        'rank_score'  => (int) $c->total_rank_score,
                        'rank_position' => $ranks[$c->total_rank_score] ?? null,
                        'human_score' => (float) $c->human_score,
                    ] : null,
                ];
            });
    }

    /**
     * SLA counts for a job's applicants (computed over ALL applications, not just
     * the current page — the applicants list is now paginated).
     */
    public function getApplicantSlaCounts(JobListing $job): array
    {
        $cutoff = now()->subDays((int) config('devrank.sla.response_days', 14));

        $awaiting = $job->applications()
            ->where('status', 'applied')
            ->whereNull('responded_at');

        return [
            'awaiting' => (clone $awaiting)->count(),
            'overdue'  => (clone $awaiting)->where('created_at', '<=', $cutoff)->count(),
        ];
    }

    /**
     * Recent applicants across all of a company's jobs (dashboard widget).
     */
    public function getRecentApplicants(User $company, int $limit = 6)
    {
        $jobIds = $company->jobListings()->pluck('id');

        if ($jobIds->isEmpty()) {
            return collect();
        }

        $applications = \App\Models\JobApplication::whereIn('jobs_listing_id', $jobIds)
            ->with(['candidate:id,name,total_rank_score', 'jobListing:id,title'])
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
        $ranks = $this->ranksOf($applications);

        return $applications->map(fn ($app) => [
                'id'                 => $app->id,
                'job_id'             => $app->jobs_listing_id,
                'candidate_name'     => $app->candidate->name ?? 'Unknown',
                'candidate_initials' => $this->initials($app->candidate->name ?? '?'),
                'candidate_score'    => (int) ($app->candidate->total_rank_score ?? 0),
                'candidate_rank'     => $ranks[$app->candidate->total_rank_score ?? 0] ?? null,
                'job_title'          => $app->jobListing->title ?? '—',
                'applied_at'         => optional($app->created_at)->diffForHumans(),
                'status'             => $app->status,
            ]);
    }

    /** Leaderboard positions of these applicants, keyed by score. */
    private function ranksOf($applications): array
    {
        return app(CredentialService::class)->ranksForScores($applications->pluck('candidate.total_rank_score'));
    }

    /**
     * Move an applicant through the hiring pipeline.
     *
     * The first move off "applied" stamps `responded_at` (the company has
     * acknowledged the candidate), which stops the SLA clock, and the company's
     * trust_score is recomputed so responsive/unresponsive conduct is reflected.
     */
    public function updateApplicationStatus(\App\Models\JobApplication $application, string $status, ?string $rejectionReason = null): void
    {
        $data = ['status' => $status];

        if ($status === 'rejected') {
            $data['rejection_reason'] = $rejectionReason;
        }

        // First response to the candidate stops the SLA clock.
        if ($status !== 'applied' && $application->responded_at === null) {
            $data['responded_at'] = now();
        }

        $application->update($data);

        // Notify the candidate of the response — closes the SLA/"zero ghosting"
        // loop so a status change (incl. a mandatory-reason rejection) actually
        // reaches them. 'hired' is handled by the verified-hire flow, and a
        // candidate-initiated 'withdrawn' needs no ping.
        $labels = [
            'reviewing'   => 'is reviewing your application',
            'shortlisted' => 'shortlisted you',
            'interview'   => 'invited you to interview',
            'offered'     => 'sent you an offer',
            'rejected'    => 'has responded to your application',
        ];
        if (isset($labels[$status])) {
            $job = $application->jobListing;
            $companyName = $job?->company?->company_name ?: ($job?->company?->name ?? 'A company');
            app(NotificationService::class)->notify(
                user:  $application->user_id,
                type:  'application_status',
                title: ucfirst($labels[$status]) . ' · ' . Str::limit((string) $job?->title, 50),
                body:  Str::limit($companyName . ' ' . $labels[$status] . ' for ' . $job?->title . '.', 140),
                url:   '/jobs/' . ($job?->slug ?? ''),
                icon:  $status === 'rejected' ? '📩' : '✅',
                actorId: $job?->user_id,
            );
        }

        // Reflect the company's hiring conduct in their trust score.
        $company = $application->jobListing?->company;
        if ($company) {
            app(ScoreService::class)->updateTrustScoreForUser($company);
        }
    }

    /**
     * Two-letter initials from a display name.
     */
    private function initials(?string $name): string
    {
        return Str::of($name ?? '?')
            ->explode(' ')
            ->filter()
            ->map(fn ($p) => Str::substr($p, 0, 1))
            ->take(2)
            ->implode('') ?: '?';
    }
}