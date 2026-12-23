<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The quiz page could not save answers before this release, and the server now
 * closes attempts that run out of time. Release old open attempts that hold no
 * answers, so nobody loses an attempt they were never able to use.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('quiz_attempts')
            ->where('status', 'in_progress')
            ->where('started_at', '<', now()->subDay())
            ->whereNotExists(fn ($q) => $q->from('quiz_answers')->whereColumn('quiz_answers.attempt_id', 'quiz_attempts.id'))
            ->update(['status' => 'abandoned', 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Data fix only: the released attempts held nothing to restore.
    }
};
