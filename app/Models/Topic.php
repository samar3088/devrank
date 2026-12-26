<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Topic extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'category_id',
        'title',
        'slug',
        'body',
        'status',
        'is_pinned',
        'edited_at',
    ];

    protected function casts(): array
    {
        return [
            'is_pinned' => 'boolean',
            'views_count' => 'integer',
            'replies_count' => 'integer',
            'likes_count' => 'integer',
            'last_reply_at' => 'datetime',
            'edited_at' => 'datetime',
        ];
    }

    /** The forum list is sorted by last activity, and asking is the first of it. */
    protected static function booted(): void
    {
        static::creating(fn (Topic $topic) => $topic->last_reply_at ??= $topic->created_at ?? now());
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function tags()
    {
        return $this->belongsToMany(Tag::class, 'topic_tag');
    }

    public function replies()
    {
        return $this->hasMany(Reply::class);
    }

    public function reports()
    {
        return $this->morphMany(ForumReport::class, 'reportable');
    }

    /** Questions visitors can see: everything an admin has not hidden. */
    public function scopeListed($query)
    {
        return $query->whereIn('topics.status', ['open', 'closed']);
    }
}