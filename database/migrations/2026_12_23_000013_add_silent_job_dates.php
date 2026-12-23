<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_applications', function (Blueprint $table) {
            // When the company was told that this applicant is still waiting.
            $table->timestamp('reply_reminded_at')->nullable()->after('responded_at');
            // The closing date given in that notice; empty while the job was not open.
            $table->timestamp('job_closes_at')->nullable()->after('reply_reminded_at');
        });
        Schema::table('jobs_listing', function (Blueprint $table) {
            // Set only when the job was closed for leaving applicants waiting.
            $table->timestamp('closed_for_silence_at')->nullable()->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('job_applications', fn (Blueprint $table) => $table->dropColumn(['reply_reminded_at', 'job_closes_at']));
        Schema::table('jobs_listing', fn (Blueprint $table) => $table->dropColumn('closed_for_silence_at'));
    }
};
