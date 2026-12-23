<?php

namespace App\Http\Controllers;

use App\Models\CandidateDocument;
use App\Services\CandidateDocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Saved résumés and cover letters. Every lookup goes through the signed-in person's own list. */
class CandidateDocumentController extends Controller
{
    public function __construct(private CandidateDocumentService $documents) {}

    public function store(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', 'in:resume,cover_letter'],
            'name' => ['required', 'string', 'max:80'],
            'body' => ['required_if:type,cover_letter', 'nullable', 'string', 'max:2000'],
            'file' => ['required_if:type,resume', 'nullable', 'file', 'mimes:pdf,doc,docx', 'max:5120'], // 5 MB
        ], [
            'body.required_if' => 'Write the cover letter first.',
            'file.required_if' => 'Choose a résumé file.',
        ]);

        $added = $this->documents->add($request->user(), $data['type'], $data['name'], $data['body'] ?? null, $request->file('file'));
        if (! $added) {
            return back()->withErrors(['name' => 'You can keep up to '.CandidateDocument::MAX_PER_TYPE.'. Delete one to add another.']);
        }

        return back()->with('success', $data['type'] === 'resume' ? 'Résumé saved.' : 'Cover letter saved.');
    }

    public function show(Request $request, int $document)
    {
        $document = $request->user()->documents()->where('type', 'resume')->findOrFail($document);
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        return Storage::disk('local')->download(
            $document->path,
            (Str::slug($document->name) ?: 'resume').'.'.pathinfo($document->path, PATHINFO_EXTENSION),
        );
    }

    /** Cover letters are edited in place; a résumé is replaced by uploading a new one. */
    public function update(Request $request, int $document)
    {
        $letter = $request->user()->documents()->where('type', 'cover_letter')->findOrFail($document);
        $letter->update($request->validate([
            'name' => ['required', 'string', 'max:80'],
            'body' => ['required', 'string', 'max:2000'],
        ]));

        return back()->with('success', 'Cover letter saved.');
    }

    public function destroy(Request $request, int $document)
    {
        $this->documents->delete($request->user()->documents()->findOrFail($document));

        return back()->with('success', 'Deleted.');
    }
}
