<?php

namespace App\Http\Controllers;

use App\Services\CandidateDocumentService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Candidates view and correct their own details (DPDP right to correction). */
class CandidateProfileController extends Controller
{
    private const RULES = [
        'name'                => ['required', 'string', 'max:255'],
        'phone'               => ['nullable', 'string', 'max:20'],
        'headline'            => ['nullable', 'string', 'max:255'],
        'bio'                 => ['nullable', 'string', 'max:1000'],
        'location'            => ['nullable', 'string', 'max:255'],
        'show_location'       => ['sometimes', 'boolean'],
        'website'             => ['nullable', 'url:http,https', 'max:255'],
        'github_url'          => ['nullable', 'url:http,https', 'max:255'],
        'linkedin_url'        => ['nullable', 'url:http,https', 'max:255'],
        'experience_level'    => ['nullable', 'in:junior,mid,senior,lead,principal'],
        'years_of_experience' => ['nullable', 'integer', 'min:0', 'max:60'],
        'preferred_job_type'  => ['nullable', 'in:full-time,part-time,contract,freelance,internship'],
        'preferred_location'  => ['nullable', 'string', 'max:255'],
        'salary_expectation'  => ['nullable', 'string', 'max:100'],
    ];

    public function edit(Request $request, CandidateDocumentService $documents)
    {
        return Inertia::render('Candidate/Profile', [
            'profile'   => $request->user()->only(array_keys(self::RULES)),
            'documents' => $documents->forUser($request->user()),
        ]);
    }

    public function update(Request $request)
    {
        $request->user()->update($request->validate(self::RULES));

        return back()->with('success', 'Profile updated.');
    }
}
