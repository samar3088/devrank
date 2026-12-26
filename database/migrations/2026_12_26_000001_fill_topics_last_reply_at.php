<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Questions nobody answered had no time here, so the forum list put them below every answered one. */
    public function up(): void
    {
        DB::statement('UPDATE topics SET last_reply_at = created_at WHERE last_reply_at IS NULL');
    }

    public function down(): void
    {
        // Nothing to undo: older code reads these times without trouble.
    }
};
