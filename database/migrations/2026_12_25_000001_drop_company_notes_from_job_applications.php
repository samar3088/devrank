<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // No page ever read or wrote this column.
    public function up(): void
    {
        Schema::table('job_applications', fn (Blueprint $table) => $table->dropColumn('company_notes'));
    }

    public function down(): void
    {
        Schema::table('job_applications', fn (Blueprint $table) => $table->text('company_notes')->nullable()->after('rejection_reason'));
    }
};
