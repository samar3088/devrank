<?php

namespace App\Http\Controllers;

use App\Models\JobApplication;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Every job a candidate applied to, where it stands, and why it ended. */
class MyApplicationController extends Controller
{
    public function index(Request $request)
    {
        $applications = $request->user()->jobApplications()
            ->select('id', 'jobs_listing_id', 'status', 'rejection_reason', 'responded_at', 'created_at')
            ->with(['jobListing:id,user_id,title,slug,deleted_at', 'jobListing.company:id,name,company_name'])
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
            ]);

        return Inertia::render('Candidate/Applications', ['applications' => $applications]);
    }
}
