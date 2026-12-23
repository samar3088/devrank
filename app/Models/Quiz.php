<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Quiz extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'tag_id', 'created_by', 'title', 'slug', 'description',
        'difficulty', 'time_limit_minutes', 'passing_score',
        'total_marks', 'max_attempts', 'status',
        'is_challenge', 'season_id', 'challenge_starts_at', 'challenge_ends_at',
    ];

    protected function casts(): array
    {
        return [
            'time_limit_minutes'  => 'integer',
            'passing_score'       => 'integer',
            'total_marks'         => 'integer',
            'max_attempts'        => 'integer',
            'is_challenge'        => 'boolean',
            'challenge_starts_at' => 'datetime',
            'challenge_ends_at'   => 'datetime',
        ];
    }

    public function season()
    {
        return $this->belongsTo(Season::class);
    }

    /** Why a challenge cannot be started right now, or null when it can. */
    public function closedReason(): ?string
    {
        return match (true) {
            ! $this->is_challenge                     => null,
            (bool) $this->challenge_starts_at?->isFuture() => 'This challenge has not opened yet.',
            (bool) $this->challenge_ends_at?->isPast()     => 'This challenge has ended.',
            default                                   => null,
        };
    }

    // ── Relations ────────────────────────────────────────────
    public function tag()
    {
        return $this->belongsTo(Tag::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function questions()
    {
        return $this->hasMany(QuizQuestion::class)->orderBy('order_column');
    }

    public function attempts()
    {
        return $this->hasMany(QuizAttempt::class);
    }

    // ── Scopes ───────────────────────────────────────────────
    public function scopePublished($query)
    {
        return $query->where('status', 'published');
    }

    // ── Helpers ──────────────────────────────────────────────

    /**
     * Recalculate and save total marks from all questions.
     * Called after adding or removing questions.
     */
    public function recalculateTotalMarks(): void
    {
        $total = $this->questions()->sum('marks');
        $this->update(['total_marks' => $total]);
    }
}