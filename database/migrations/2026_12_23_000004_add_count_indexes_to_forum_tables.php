<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Let the forum sidebar counts and the skill rankings be answered from an index. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('topics', fn (Blueprint $table) => $table->index(['category_id', 'deleted_at'], 'idx_topics_category_count'));
        Schema::table('replies', fn (Blueprint $table) => $table->index(['topic_id', 'status', 'deleted_at', 'user_id', 'likes_count'], 'idx_replies_tag_ranking'));
    }

    public function down(): void
    {
        Schema::table('replies', fn (Blueprint $table) => $table->dropIndex('idx_replies_tag_ranking'));
        Schema::table('topics', fn (Blueprint $table) => $table->dropIndex('idx_topics_category_count'));
    }
};
