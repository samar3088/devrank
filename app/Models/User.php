<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements \Illuminate\Contracts\Auth\MustVerifyEmail
{
    use HasFactory, Notifiable, HasRoles, SoftDeletes;

    protected $fillable = [
        'name', 'email', 'password', 'phone', 'avatar', 'bio',
        'location', 'show_location', 'website', 'github_url', 'linkedin_url',
        'headline', 'experience_level', 'years_of_experience',
        'open_to_work', 'anonymous', 'preferred_job_type', 'preferred_location', 'salary_expectation',
        'company_name', 'company_website', 'company_size', 'industry',
        'company_description', 'company_logo',
        'is_active', 'consented_at',
        'github_id', 'github_username', 'github_verified_at', 'github_stats',
        'last_rank_position',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'open_to_work' => 'boolean',
            'anonymous' => 'boolean',
            'show_location' => 'boolean',
            'total_rank_score' => 'integer',
            'human_score' => 'decimal:2',
            'trust_score' => 'integer',
            'limits_reset_at' => 'date',
            'consented_at' => 'datetime',
            'github_verified_at' => 'datetime',
            'github_stats' => 'array',
        ];
    }

    // ── Forum Relations ─────────────────────────────
    public function topics()
    {
        return $this->hasMany(Topic::class);
    }

    public function replies()
    {
        return $this->hasMany(Reply::class);
    }

    public function likes()
    {
        return $this->hasMany(Like::class);
    }

    // ── Job Relations ───────────────────────────────
    public function documents()
    {
        return $this->hasMany(CandidateDocument::class);
    }

    public function jobListings()
    {
        return $this->hasMany(JobListing::class);
    }

    public function jobApplications()
    {
        return $this->hasMany(JobApplication::class);
    }

    // ── Interest Relations ──────────────────────────
    public function sentInterests()
    {
        return $this->hasMany(InterestRequest::class, 'company_id');
    }

    public function receivedInterests()
    {
        return $this->hasMany(InterestRequest::class, 'candidate_id');
    }

    // ── Bookmarked jobs (candidate) ─────────────────
    public function savedJobs()
    {
        return $this->belongsToMany(JobListing::class, 'saved_jobs', 'user_id', 'jobs_listing_id')->withTimestamps();
    }

    // ── Saved job searches (candidate) ──────────────
    public function savedSearches()
    {
        return $this->hasMany(SavedSearch::class);
    }

    // ── Helper Methods ──────────────────────────────

    /**
     * Take rank points away, never below zero. The column is unsigned, so MySQL
     * rejects "score - points" when it dips under zero, even inside GREATEST().
     */
    public static function deductRankPoints(int $userId, int $points): void
    {
        static::whereKey($userId)->update([
            'total_rank_score' => \Illuminate\Support\Facades\DB::raw("GREATEST(total_rank_score, {$points}) - {$points}"),
        ]);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(['super_admin', 'sub_admin']);
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole('super_admin');
    }

    public function isCompany(): bool
    {
        return $this->hasRole('company');
    }

    public function isCandidate(): bool
    {
        return $this->hasRole('candidate');
    }

    public function canApplyToJob(): bool
    {
        return $this->monthly_job_applications < config('devrank.limits.monthly_applications', 5);
    }

    public function canPostJob(): bool
    {
        return $this->monthly_job_posts < config('devrank.limits.monthly_job_posts', 5);
    }

    /**
     * Send custom password reset notification
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new \App\Notifications\ResetPasswordNotification($token));
    }

    /**
     * Send custom email verification notification
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new \App\Notifications\VerifyEmailNotification());
    }
}