<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/** Résumés used to sit in the public folder, open to anyone with the address. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Storage::disk('public')->files('resumes') as $path) {
            // The stored path stays the same, so applications keep pointing at their file.
            // Stop on any failure, so the migration stays pending and can be run again.
            $file = Storage::disk('public')->get($path);
            if ($file === null || ! Storage::disk('local')->put($path, $file) || ! Storage::disk('public')->delete($path)) {
                throw new RuntimeException("Could not move {$path} to private storage. Check the folder permissions, then run migrate again.");
            }
        }
    }

    public function down(): void
    {
        // Left empty on purpose: going back would publish people's résumés again.
    }
};
