<?php

namespace App\Http\Controllers;

use App\Models\JobApplication;
use App\Services\JobService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Every job a candidate applied to, where it stands, and why it ended. */
class MyApplicationController extends Controller
{
    public function index(Request $request)
    {
        $applications = $request->user()->jobApplications()
            ->select('id', 'jobs_listing_id', 'status', 'rejection_reason', 'responded_at', 'created_at')
            ->with(['jobListing:id,user_id,title,slug,deleted_at', 'jobListing.company:id,name,company_name', 'hireOutcome:id,job_application_id,status'])
            ->latest()->orderByDesc('id')
            ->paginate(15)
            ->through(fn (JobApplication $application) => [
                'id'          => $application->id,
                'title'       => $application->jobListing?->title,
                // A deleted job has no page to open.
                'slug'        => $application->jobListing?->trashed() ? null : $application->jobListing?->slug,
                'company'     => $application->jobListing?->company?->company_name ?? $application->jobListing?->company?->name,
                'status'      => $application->status,
                'reason'      => $application->status === 'rejected' ? $application->rejection_reason : null,
                'applied_at'  => $application->created_at,
                'answered_at' => $application->responded_at,
                'can_withdraw' => $application->canBeWithdrawn(),
            ]);

        return Inertia::render('Candidate/Applications', ['applications' => $applications]);
    }

    public function withdraw(Request $request, JobApplication $application, JobService $jobs)
    {
        abort_unless($application->user_id === $request->user()->id, 403);

        return $jobs->withdrawApplication($application)
            ? back()->with('success', 'Your application is withdrawn. The company no longer has your résumé, letter or contact details.')
            : back()->with('error', 'This application can no longer be withdrawn.');
    }
}
