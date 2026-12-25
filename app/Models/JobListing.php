<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class JobListing extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'jobs_listing';

    // The same lists for the page are in resources/js/lib/jobOptions.js.
    public const EXPERIENCE_LEVELS = ['junior', 'mid', 'senior', 'lead', 'principal', 'manager'];

    public const CURRENCIES = ['INR', 'USD', 'EUR', 'GBP'];

    protected $fillable = [
        'user_id',
        'title',
        'slug',
        'description',
        'requirements',
        'benefits',
        'job_type',
        'work_mode',
        'location',
        'experience_level',
        'experience_range',
        'salary_min',
        'salary_max',
        'salary_currency',
        'salary_period',
        'status',
        'is_featured',
        'published_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'is_featured' => 'boolean',
            'salary_min' => 'integer',
            'salary_max' => 'integer',
            'views_count' => 'integer',
            'applications_count' => 'integer',
            'published_at' => 'datetime',
            'expires_at' => 'datetime',
            'closed_for_silence_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (JobListing $job) {
            if (! $job->isDirty('status') || $job->status !== 'active') {
                return;
            }
            if ($job->needsNewPeriod()) {
                $job->published_at = now();
                $job->expires_at = now()->addDays((int) config('devrank.jobs.expiry_days', 30));
            } elseif ($job->closed_for_silence_at) {
                // Give back the days it was closed for silence.
                $job->expires_at = $job->expires_at?->addSeconds((int) $job->closed_for_silence_at->diffInSeconds(now()));
            }
            $job->closed_for_silence_at = null;
        });
    }

    public function company()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function tags()
    {
        return $this->belongsToMany(Tag::class, 'job_tag', 'jobs_listing_id', 'tag_id');
    }

    public function applications()
    {
        return $this->hasMany(JobApplication::class, 'jobs_listing_id');
    }

    /** Open for applications: listed, before its end date, and the company can answer (not blocked or closed). */
    public function scopeActive($query)
    {
        return $query->where('status', 'active')->where('expires_at', '>', now())
            ->whereHas('company', fn ($company) => $company->where('is_active', true));
    }

    /** The same rule as scopeActive for one loaded job; its company needs `is_active`. */
    public function isOpen(): bool
    {
        return $this->status === 'active' && ! $this->isExpired() && (bool) $this->company?->is_active;
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    /** Its company left applicants waiting past the closing date: they get their answers before it opens again. */
    public function mustAnswerFirst(): bool
    {
        return $this->status !== 'active' && $this->applications()->awaitingReply()
            ->when(! $this->closed_for_silence_at, fn ($q) => $q->where('job_closes_at', '<=', now()))
            ->exists();
    }

    /** Its end date had passed (days closed for silence do not count): opening it starts a new listing period. */
    public function needsNewPeriod(): bool
    {
        return (bool) $this->expires_at?->lt($this->closed_for_silence_at ?? now());
    }

    public function isExpired(): bool
    {
        return $this->expires_at && $this->expires_at->isPast();
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user_id === $user->id;
    }
}