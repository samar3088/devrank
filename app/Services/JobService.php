<?php

namespace App\Services;

use App\Models\CandidateDocument;
use App\Models\JobApplication;
use App\Models\JobListing;
use App\Models\SavedSearch;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
        $job->loadMissing('tags:id,name', 'company:id,company_name');

        app(NotificationService::class)->notifyMany(
            userIds: SavedSearch::where('alerts', true)->select('id', 'user_id', 'filters')->lazyById(1000)
                ->filter(fn ($search) => $search->matchesJob($job))->pluck('user_id'),
            type:  'job_alert',
            title: 'New job matches your saved search',
            body:  Str::limit($job->title, 100),
            url:   '/jobs/' . $job->slug,
            icon:  '🔔',
        );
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

        $query = JobListing::active()
            ->with([
                'company:id,name,company_name,trust_score',
                'tags:id,name,slug',
            ])
            ->withCount('applications');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%")
                  ->orWhere('location', 'like', "%{$search}%")
                  // The search box offers skill and company too.
                  ->orWhereHas('tags', fn ($t) => $t->where('name', 'like', "%{$search}%"))
                  ->orWhereHas('company', fn ($c) => $c->where('company_name', 'like', "%{$search}%"));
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
     * Get single public job by slug. Someone who applied can open it after it closed.
     */
    public function getPublicJob(string $slug, ?int $viewerId = null)
    {
        return JobListing::with([
            'company:id,name,company_name,company_website,company_size,industry,trust_score,company_description,is_active',
            'tags:id,name,slug',
        ])
        ->withCount('applications')
        ->where('slug', $slug)
        ->where(fn ($q) => $q->active()
            ->when($viewerId, fn ($q) => $q->orWhereHas('applications', fn ($a) => $a->where('user_id', $viewerId))))
        ->firstOrFail();
    }

    /**
     * Apply to a job
     */
    public function applyToJob($user, int $jobId, array $data): array
    {
        $job = JobListing::active()->findOrFail($jobId);

        // Check monthly limit
        if (!$user->canApplyToJob()) {
            return ['success' => false, 'message' => 'You have used all ' . config('devrank.limits.monthly_applications', 5) . ' applications for this month.'];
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

        try {
            $application = DB::transaction(function () use ($user, $job, $data, $resumePath) {
                $application = JobApplication::create([
                    'jobs_listing_id' => $job->id,
                    'user_id' => $user->id,
                    'cover_letter' => $data['cover_letter'] ?? null,
                    'resume_path' => $resumePath,
                    'shared_fields' => $data['shared_fields'] ?? [],
                    'status' => 'applied',
                ]);
                $user->increment('monthly_job_applications');
                $job->increment('applications_count');

                return $application;
            });
        } catch (\Throwable $e) {
            // No application, so its copy of the résumé must not stay behind.
            app(CandidateDocumentService::class)->deleteFiles(array_filter([$resumePath]));
            if ($e instanceof UniqueConstraintViolationException) { // a second click in the same moment
                return ['success' => false, 'message' => 'You have already applied to this job.'];
            }
            throw $e;
        }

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

        $awaiting = $job->applications()->awaitingReply();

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
    public function updateApplicationStatus(JobApplication $application, string $status, ?string $rejectionReason = null): void
    {
        $moved = $application->status !== $status;
        $data  = ['status' => $status];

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
        // reaches them. 'hired' is handled by the verified-hire flow.
        $labels = [
            'reviewing'   => 'is reviewing your application',
            'shortlisted' => 'shortlisted you',
            'interview'   => 'invited you to interview',
            'offered'     => 'sent you an offer',
            'rejected'    => 'has responded to your application',
        ];
        if ($moved && isset($labels[$status])) {
            $job = $application->jobListing;
            $companyName = $job?->company?->company_name ?: ($job?->company?->name ?? 'A company');
            app(NotificationService::class)->notify(
                user:  $application->user_id,
                type:  'application_status',
                title: ucfirst($labels[$status]) . ' · ' . Str::limit((string) $job?->title, 50),
                body:  Str::limit($companyName . ' ' . $labels[$status] . ' for ' . $job?->title . '.', 140),
                url:   '/my-applications',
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
     * The candidate steps back. The company no longer needs the résumé, the letter
     * or the contact details, so they go.
     */
    public function withdrawApplication(JobApplication $application): bool
    {
        $resume = DB::transaction(function () use ($application) {
            $current = JobApplication::whereKey($application->id)->lockForUpdate()->first();
            if (! $current->canBeWithdrawn()) {
                return false;
            }
            $path = $current->resume_path;
            $current->update(['status' => 'withdrawn', 'resume_path' => null, 'cover_letter' => null, 'shared_fields' => null]);

            return [$path];
        });
        if ($resume === false) {
            return false;
        }
        app(CandidateDocumentService::class)->deleteFiles(array_filter($resume));

        $job = $application->jobListing;
        app(NotificationService::class)->notify(
            user:  $job->user_id,
            type:  'application_withdrawn',
            title: 'An applicant withdrew',
            body:  Str::limit('Someone withdrew their application for ' . $job->title . '.', 140),
            url:   $job->trashed() ? null : "/company/jobs/{$job->id}/applicants",
            icon:  '↩️',
            actorId: $application->user_id,
        );
        if ($job->company) {
            app(ScoreService::class)->updateTrustScoreForUser($job->company);
        }

        return true;
    }

    /**
     * Days this company usually takes to answer an applicant: the middle value,
     * rounded up. Null until it has answered three. Applicants left waiting past
     * the reply limit count with the days they have waited so far.
     */
    public function replyDays(int $companyId): ?int
    {
        // Deleted jobs count too, as they do in the trust score.
        $applications = JobApplication::whereIn('jobs_listing_id', JobListing::withTrashed()->where('user_id', $companyId)->select('id'))
            ->where(fn ($q) => $q->whereNotNull('responded_at')->orWhere(fn ($w) => $w->overdue()))
            ->get(['created_at', 'responded_at']);

        if ($applications->whereNotNull('responded_at')->count() < 3) {
            return null;
        }
        $seconds = $applications->map(fn ($a) => $a->created_at->diffInSeconds($a->responded_at ?? now()));

        return max(1, (int) ceil($seconds->median() / 86400));
    }

    /**
     * Nightly: tell companies about applicants who have waited too long, and close
     * the jobs whose applicants are still waiting on the date given in that notice.
     */
    public function closeSilentJobs(): array
    {
        $remindAfter = (int) config('devrank.sla.response_days', 14);
        $closesAt    = now()->addDays(max(1, Setting::limit('silent_job_days') - $remindAfter))->startOfDay();
        $notifier    = app(NotificationService::class);
        $reminded = $closed = 0;

        // Closing comes first, so a notice never gives a date that has passed.
        $silent = fn () => JobListing::where('status', 'active')
            ->whereIn('id', JobApplication::awaitingReply()->where('job_closes_at', '<=', now())->select('jobs_listing_id'));

        $silent()->chunkById(200, function ($jobs) use ($silent, $notifier, &$closed) {
            foreach ($jobs as $job) {
                DB::transaction(function () use ($job, $silent, $notifier, &$closed) {
                    // Checked again here: the company may have answered since this list was read.
                    if (! $silent()->whereKey($job->id)->lockForUpdate()->first()) {
                        return;
                    }
                    $job->forceFill(['status' => 'closed', 'closed_for_silence_at' => now()])->save();
                    $notifier->notify(
                        user:  $job->user_id,
                        type:  'job_closed_silent',
                        title: 'Your job was closed',
                        body:  '"' . Str::limit($job->title, 60) . '" closed because applicants waited too long for an answer. Answer them all to reopen it.',
                        url:   "/company/jobs/{$job->id}/applicants",
                        icon:  '🔒',
                    );
                    $closed++;
                });
            }
        });

        // Open jobs get a closing date (again, if the first notice had none); the others only a notice.
        foreach ([true, false] as $open) {
            $due = fn () => JobApplication::overdue()->whereNull($open ? 'job_closes_at' : 'reply_reminded_at');

            JobListing::where('status', $open ? '=' : '!=', 'active')->whereHas('company')->whereIn('id', $due()->select('jobs_listing_id'))
                ->withMin(['applications as first_date' => fn ($q) => $q->awaitingReply()], 'job_closes_at')
                ->chunkById(200, function ($jobs) use ($open, $due, $remindAfter, $closesAt, $notifier, &$reminded) {
                    foreach ($jobs as $job) {
                        DB::transaction(function () use ($job, $open, $due, $remindAfter, $closesAt, $notifier, &$reminded) {
                            $count = $due()->where('jobs_listing_id', $job->id)
                                ->update(['reply_reminded_at' => now()] + ($open ? ['job_closes_at' => $closesAt] : []));
                            if (! $count) {
                                return;
                            }
                            // Someone who applied earlier may already have set an earlier date.
                            $first = min($closesAt, Carbon::parse($job->first_date ?? $closesAt));
                            $notifier->notify(
                                user:  $job->user_id,
                                type:  'applicants_waiting',
                                title: 'Applicants are waiting for your answer',
                                body:  $count . ' ' . Str::plural('applicant', $count) . ' for "' . Str::limit($job->title, 60) . "\" waited {$remindAfter} days or more."
                                    . ($open ? ' Answer by ' . $first->copy()->subDay()->format('j M Y') . ' or the job closes.' : ''),
                                url:   "/company/jobs/{$job->id}/applicants",
                                icon:  '⏰',
                            );
                            $reminded++;
                        });
                    }
                });
        }

        return ['reminded' => $reminded, 'closed' => $closed];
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