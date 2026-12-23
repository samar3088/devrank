<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class JobApplication extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'jobs_listing_id',
        'user_id',
        'cover_letter',
        'resume_path',
        'shared_fields',
        'status',
        'rejection_reason',
        'company_notes',
        'responded_at',
    ];

    protected $casts = [
        'responded_at'  => 'datetime',
        'reply_reminded_at' => 'datetime',
        'job_closes_at' => 'datetime',
        'shared_fields' => 'array',
    ];

    /** Applicants the company still can and must answer: not those of a closed account or a deleted job. */
    public function scopeAwaitingReply($query)
    {
        return $query->where('status', 'applied')->whereNull('responded_at')->whereHas('user')
            ->whereHas('jobListing', fn ($job) => $job->whereNull('deleted_at'));
    }

    /** Still waiting after the days a company has to answer. */
    public function scopeOverdue($query)
    {
        return $query->awaitingReply()->where('created_at', '<=', now()->subDays((int) config('devrank.sla.response_days', 14)));
    }

    public function jobListing()
    {
        // A deleted job keeps its applications, and they still belong to its company.
        return $this->belongsTo(JobListing::class, 'jobs_listing_id')->withTrashed();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function candidate()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function hireOutcome()
    {
        return $this->hasOne(HireOutcome::class, 'job_application_id');
    }
}