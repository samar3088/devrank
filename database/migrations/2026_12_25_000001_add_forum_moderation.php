<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forum_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->morphs('reportable');
            $table->string('reason', 500);
            $table->timestamps();
            $table->unique(['user_id', 'reportable_type', 'reportable_id']);
        });

        Schema::table('topics', function (Blueprint $table) {
            $table->timestamp('edited_at')->nullable();
            $table->boolean('was_closed')->default(false);   // what a hidden question goes back to
            // "Hot" is worked out from recent answers now.
            $table->dropColumn('is_hot');
            // The two orders of the forum list, so a page is read without sorting every question.
            $table->index(['deleted_at', 'is_pinned', 'last_reply_at', 'created_at'], 'idx_topics_list');
            $table->index(['deleted_at', 'created_at'], 'idx_topics_latest');
            // Counts per category read only this index, which also does the work of the two older ones.
            $table->index(['category_id', 'status', 'deleted_at'], 'idx_topics_counts');
            $table->dropIndex('topics_category_id_status_index');
            $table->dropIndex('idx_topics_category_count');
        });

        Schema::table('replies', fn (Blueprint $table) => $table->timestamp('edited_at')->nullable());

        // The stored number becomes the only one shown, so start it from the truth.
        DB::statement("UPDATE topics SET replies_count = (SELECT COUNT(*) FROM replies
            WHERE replies.topic_id = topics.id AND replies.status = 'visible' AND replies.deleted_at IS NULL)");
    }

    public function down(): void
    {
        Schema::table('replies', fn (Blueprint $table) => $table->dropColumn('edited_at'));
        Schema::table('topics', function (Blueprint $table) {
            $table->index(['category_id', 'status']);
            $table->index(['category_id', 'deleted_at'], 'idx_topics_category_count');
            $table->dropIndex('idx_topics_counts');
            $table->dropIndex('idx_topics_list');
            $table->dropIndex('idx_topics_latest');
            $table->dropColumn(['edited_at', 'was_closed']);
            $table->boolean('is_hot')->default(false);
        });
        Schema::dropIfExists('forum_reports');
    }
};
