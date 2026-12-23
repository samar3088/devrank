<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** A résumé file or cover letter a candidate keeps for applying to jobs. */
class CandidateDocument extends Model
{
    /** How many of each type one person can keep. */
    public const MAX_PER_TYPE = 3;

    protected $fillable = ['user_id', 'type', 'name', 'body', 'path'];

    /** The employer gets their own copy, so later changes here never touch a sent application. */
    public function copyForApplication(): ?string
    {
        $copy = 'resumes/'.Str::random(40).'.'.pathinfo($this->path, PATHINFO_EXTENSION);

        return Storage::disk('local')->copy($this->path, $copy) ? $copy : null;
    }
}
