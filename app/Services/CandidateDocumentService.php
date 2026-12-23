<?php

namespace App\Services;

use App\Models\CandidateDocument;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class CandidateDocumentService
{
    /** Saved résumés and letters, oldest first, without file paths. */
    public function forUser(User $user): array
    {
        $documents = $user->documents()->oldest('id')->get(['id', 'type', 'name', 'body']);

        return [
            'resumes' => $documents->where('type', 'resume')->map->only(['id', 'name'])->values(),
            'letters' => $documents->where('type', 'cover_letter')->map->only(['id', 'name', 'body'])->values(),
        ];
    }

    /** False when the person already has the most they can keep. */
    public function add(User $user, string $type, string $name, ?string $body, ?UploadedFile $file): bool
    {
        return DB::transaction(function () use ($user, $type, $name, $body, $file) {
            // Lock the person's row so two uploads at once cannot both take the last place.
            User::whereKey($user->id)->lockForUpdate()->first(['id']);
            if ($user->documents()->where('type', $type)->count() >= CandidateDocument::MAX_PER_TYPE) {
                return false;
            }

            $path = $type === 'resume' ? $file->store('resumes', 'local') : null;
            if ($path === false) {
                throw ValidationException::withMessages(['file' => 'The file could not be saved. Please try again.']);
            }

            $user->documents()->create([
                'type' => $type,
                'name' => $name,
                'body' => $type === 'cover_letter' ? $body : null,
                'path' => $path,
            ]);

            return true;
        });
    }

    public function delete(CandidateDocument $document): void
    {
        $document->delete();
        $this->deleteFiles(array_filter([$document->path]));
    }

    /** The disk stays silent on failure, and a private file left behind must not go unnoticed. */
    public function deleteFiles(array $paths): void
    {
        $left = array_values(array_filter($paths, fn ($path) => ! Storage::disk('local')->delete($path)));
        if ($left) {
            Log::error('Private files could not be deleted; remove them by hand.', ['paths' => $left]);
        }
    }
}
