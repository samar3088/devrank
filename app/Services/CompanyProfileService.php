<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class CompanyProfileService
{
    /**
     * Update company profile
     */
    public function updateProfile(User $user, array $data): User
    {
        $user->update([
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'company_name' => $data['company_name'],
            'company_website' => $data['company_website'] ?? null,
            'company_size' => $data['company_size'] ?? null,
            'industry' => $data['industry'] ?? null,
            'company_description' => $data['company_description'] ?? null,
            'location' => $data['location'] ?? null,
            'bio' => $data['bio'] ?? null,
        ]);

        return $user->fresh();
    }

    /** False when the picture cannot be read; the old logo then stays. */
    public function updateLogo(User $user, UploadedFile $logo): bool
    {
        $path = app(ForumImageService::class)->store($logo, 'company-logos');
        if (! $path) {
            return false;
        }

        $old = $user->company_logo;
        $user->update(['company_logo' => $path]);
        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return true;
    }
}