<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What a reply earned when posted, so deleting it takes back exactly that. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('replies', function (Blueprint $table) {
            $table->unsignedSmallInteger('points_awarded')->default(0)->after('likes_count');
            $table->index(['user_id', 'created_at']); // the daily limit counts today's replies
        });

        // Every reply posted before the daily limit existed earned the full amount.
        DB::table('replies')->update(['points_awarded' => (int) config('devrank.points.reply_posted', 5)]);
    }

    public function down(): void
    {
        Schema::table('replies', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'created_at']);
            $table->dropColumn('points_awarded');
        });
    }
};
