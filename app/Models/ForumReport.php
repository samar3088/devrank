<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One person's report of a question or an answer; removed once an admin has decided. */
class ForumReport extends Model
{
    protected $fillable = ['user_id', 'reason'];

    public function reportable()
    {
        return $this->morphTo();
    }
}
