<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Equal scores now share a rank, so the old positions would look like climbs.
        DB::table('users')->update(['last_rank_position' => null]);
    }

    public function down(): void
    {
        // Nothing to undo: the nightly job fills the column again.
    }
};
